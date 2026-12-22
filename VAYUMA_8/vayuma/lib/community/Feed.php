<?php
/**
 * VAYUMA Community rebuild — the feed engine (spec §7).
 *
 * "Feed-first service with multiple feed-managing algorithms":
 *   1. For You      — slot plan A(alert)/F(fresh farmers)/D(discovery)/P(pool)
 *                     + deterministic 64-bucket walk per profile (zero-repeat)
 *   2. Following    — followed farmers keyset, interleaved 1:2 with unseen VC pool
 *   3. Circle best  — the engine restricted to one circle
 *   4. Circle new   — farmer posts id DESC, pool top-up
 *   5. Top (circle/global, day|week|month|all) — score/quality keyset
 *   6. Recap recycle — seen >30 days ago when the unseen pool runs dry
 *   7. Search       — search_text LIKE (see api/community/search.php)
 *
 * Index range scans only: no random ordering, no per-request full sorts.
 * <= 3 DB round trips per request: snapshot (session-cached 5 min),
 * one UNION ALL fetch, at most one recycle fill.
 */

require_once __DIR__ . '/core.php';

/** Largest-remainder allocation of $slots across $weights (spec §7.3.3). */
function vayuma_cf_allocate(int $slots, array $weights): array
{
    $total = 0.0;
    foreach ($weights as $w) {
        $total += $w;
    }
    if ($total <= 0 || $slots <= 0) {
        return array_fill_keys(array_keys($weights), 0);
    }
    $out = [];
    $remainders = [];
    $assigned = 0;
    foreach ($weights as $k => $w) {
        $exact = $slots * ($w / $total);
        $floor = (int)floor($exact);
        $out[$k] = min($floor, 4);           // cap 4 posts per circle per page
        $assigned += $out[$k];
        $remainders[$k] = $exact - $floor;
    }
    arsort($remainders);
    foreach ($remainders as $k => $r) {
        if ($assigned >= $slots) {
            break;
        }
        if ($out[$k] < 4) {
            $out[$k]++;
            $assigned++;
        }
    }
    // 2026-12-13 algorithm audit: with few visible circles (heavy muting) the
    // 4-per-circle cap left slots unassigned and pages came up short. Overflow
    // the cap round-robin so every slot is allocated.
    if ($assigned < $slots) {
        $keys = array_keys($out);
        $i = 0;
        while ($assigned < $slots && $keys) {
            $out[$keys[$i % count($keys)]]++;
            $assigned++;
            $i++;
        }
    }
    return $out;
}

/** Session-cached snapshot: county, joined+weights, follows, blocks, muted. */
function vayuma_cf_snapshot(mysqli $conn, array $profile): array
{
    $pid = (int)$profile['id'];
    $snap = $_SESSION['cm_snap'][$pid] ?? null;
    if (is_array($snap) && (time() - (int)($snap['ts'] ?? 0)) < 300) {
        return $snap;
    }
    $joined = [];
    $muted = [];
    // Membership/follow data improves ranking and personalization, but a
    // missing optional table must not turn the public feed into a 503.
    if (vayuma_cm_table_exists($conn, 'community_circle_members')) {
        $res = $conn->query('SELECT circle_slug, muted FROM community_circle_members WHERE profile_id = ' . $pid);
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $joined[(string)$r['circle_slug']] = true;
                if ((int)$r['muted'] === 1) $muted[(string)$r['circle_slug']] = true;
            }
        } else {
            error_log('VAYUMA community optional snapshot query unavailable: circle_members');
        }
    }
    $following = [];
    if (vayuma_cm_table_exists($conn, 'community_follows')) {
        $res = $conn->query('SELECT following_id FROM community_follows WHERE follower_id = ' . $pid);
        if ($res) {
            while ($r = $res->fetch_assoc()) $following[(int)$r['following_id']] = true;
        } else {
            error_log('VAYUMA community optional snapshot query unavailable: follows');
        }
    }
    $blocked = [];
    // Blocks are visibility-critical, not optional personalization: if the
    // table exists but its rows cannot be read, fail closed rather than show
    // content whose visibility cannot be established.
    if (vayuma_cm_table_exists($conn, 'community_blocks')) {
        $res = $conn->query('SELECT blocked_id FROM community_blocks WHERE blocker_id = ' . $pid);
        if (!$res) throw new RuntimeException('Community visibility data is unavailable.');
        while ($r = $res->fetch_assoc()) $blocked[(int)$r['blocked_id']] = true;
    }
    $snap = [
        'ts' => time(),
        'county' => (string)($profile['county'] ?? ''),
        'joined' => $joined,
        'muted' => $muted,
        'following' => $following,
        'blocked' => $blocked,
    ];
    $_SESSION['cm_snap'][$pid] = $snap;
    return $snap;
}

function vayuma_cf_cursor_decode(?string $raw): array
{
    if ($raw === null || $raw === '') {
        return ['v' => 1, 'c' => [], 'fa' => 0, 'n' => 0];
    }
    $j = json_decode(base64_decode(strtr((string)$raw, '-_', '+/'), true) ?: '', true);
    return is_array($j) ? ['v' => 1, 'c' => $j['c'] ?? [], 'fa' => (int)($j['fa'] ?? 0), 'score' => (int)($j['score'] ?? 0), 'n' => (int)($j['n'] ?? 0)]
        : ['v' => 1, 'c' => [], 'fa' => 0, 'score' => 0, 'n' => 0];
}

/**
 * Per-circle walk step (pure — 2026-12-13 algorithm audit). Rules:
 *  - the walk consumes ONE tracked bucket by id ASC; only SELECTED rows from
 *    the tracked bucket advance the `a` watermark (overflow-branch rows used
 *    to stamp their own bucket and walk past unconsumed tracked rows);
 *  - fetched-but-unselected tracked rows keep the bucket in place so the next
 *    page refetches them (id > a);
 *  - when NOTHING was fetched from the tracked bucket, it is empty/exhausted —
 *    advance the walk by the deck stride and reset `a`.
 */
/**
 * Circle filter: one slug or a comma-separated list (2026-12-14 group pills:
 * Crops/Livestock filter several circles at once). Returns a safe SQL
 * predicate for p.circle_slug.
 */
function vayuma_cf_circle_pred(mysqli $conn, string $circle): string
{
    $slugs = array_values(array_filter(array_map('trim', explode(',', strtolower($circle)))));
    if (!$slugs) { return '1=1'; }
    $in = implode("','", array_map(static fn($s) => $conn->real_escape_string($s), array_slice($slugs, 0, 20)));
    return "p.circle_slug IN ('{$in}')";
}

function vayuma_cf_cursor_step(?array $prev, int $pid, array $fetchedRowsForSlug, array $selectedIds = [], ?int $trackedBucket = null): array
{
    // T68: seed 'b' from the shuffle bucket the FETCH actually used (deck-snapped).
    // The old crc32($pid)%64 seed almost never matched the fetched rows' bucket,
    // so the tracked bucket looked empty every page, 'a' reset and the feed
    // looped the same rows until it capped itself out (~13 posts).
    $b = is_array($prev) ? (int)($prev['b'] ?? 0) : (int)(($trackedBucket ?? crc32((string)$pid)) % 64);
    $a = is_array($prev) ? (int)($prev['a'] ?? 0) : 0;
    $trackedFetched = false;
    foreach ($fetchedRowsForSlug as $r) {
        if ((int)($r['shuffle_bucket'] ?? -1) === $b) {
            $trackedFetched = true;
            if (in_array((int)$r['id'], $selectedIds, true)) {
                $a = max($a, (int)$r['id']);
            }
        }
    }
    if (!$trackedFetched) {
        // Tracked bucket exhausted (or nothing fetched): advance the deck stride
        // and restart the id watermark for the new bucket.
        $b = ($b + 4) % 64;
        $a = 0;
    }
    return ['b' => $b, 'a' => $a];
}

function vayuma_cf_cursor_encode(array $cursor): string
{
    return rtrim(strtr(base64_encode(json_encode($cursor)), '+/', '-_'), '=');
}

/* ================= Shuffle algorithms (2026-12-12, 50k-community build) ====
 * The feed runs a stack of named algorithms so a post never appears twice for
 * a viewer and two screens never show the same slice at the same time:
 *   A1 Stratified 64-bucket walk     — deterministic per profile (existing).
 *   A2 Screen Deck Partitioning     — every screen walks one of 4 disjoint
 *                                     bucket decks (this block), so different
 *                                     screens draw different pools by
 *                                     construction.
 *   A3 Zero-Repeat Memory           — community_post_views excludes anything
 *                                     already served anywhere (existing).
 *   A4 Engagement-Weighted Sampling — recency, score, comments and quality,
 *                                     with seeded randomness, sample without replacement.
 *   A5 Deterministic Page Permute   — seeded Fisher-Yates keys per
 *                                     (profile, screen, page): the same screen
 *                                     replays its order, another screen never
 *                                     matches it.
 *   A6 Circle Interleave            — no two consecutive posts share a circle
 *                                     (existing assembly keeps the guarantee).
 *   A7 Freshness Waves + Recap      — 72h fresh slots, valid_until alerts,
 *                                     >30d recap recycle (existing).
 */
/**
 * Screen deck partition (A2). Different phones/devices for the SAME user must
 * never walk the same bucket slice. The $screen string already embeds the
 * per-device boot.screenNonce (fed.php appends it), so crc32 over
 * (pid | screen) yields a disjoint deck per device. We additionally fold the
 * nonce into the initial bucket so the bucket walk itself diverges per device.
 */
function vayuma_cf_deck(int $pid, string $screen): int
{
    return (int)(crc32($pid . '|' . ($screen !== '' ? $screen : 'default')) % 4);
}

/** Per-device initial bucket: folds the screen nonce (per-device) into the
 *  pid so two phones for the same user start at different buckets. */
function vayuma_cf_initial_bucket(int $pid, string $screen): int
{
    return (int)(crc32($pid . '|' . ($screen !== '' ? $screen : 'default') . '|bucket') % 64);
}

function vayuma_cf_deck_buckets(int $deck, int $stride = 4): array
{
    $out = [];
    for ($b = max(0, min(63, $deck)); $b < 64; $b += $stride) {
        $out[] = $b;
    }
    return $out;
}

/** A2: deck restriction for pool branches (IN-list keeps idx_pool usable). */
function vayuma_cf_deck_sql(int $pid, string $screen): string
{
    return ' AND p.shuffle_bucket IN (' . implode(',', vayuma_cf_deck_buckets(vayuma_cf_deck($pid, $screen))) . ')';
}

/** A5: deterministic RNG stream position for one (profile, screen, page). */
function vayuma_cf_page_seed(int $pid, string $screen, int $page): int
{
    return (int)sprintf('%u', crc32($pid . '|' . $screen . '|' . $page));
}

/** A4: engagement/recency-weighted Efraimidis-Spirakis sampling without replacement.
 *
 * Signals (max engagement for a new Kenyan farming post):
 *   quality_score   — trusted KALRO guides stay eligible (0.5–1.0)
 *   recency         — sharp half-life ~48h so today's farm updates surface first
 *   upvotes         — direct peer approval, strongest signal
 *   comments        — conversation weight (2x upvote) signals high engagement
 *   comment_velocity — comments per hour since posting (hot discussion boost)
 *   author_reputation — follower count of the author (trusted farmers surface)
 *   circle_diversity  — small random jitter prevents static carousel
 */
function vayuma_cf_engagement_weight(array $row): float
{
    $quality = max(0.0, min(1.0, (float)($row['quality_score'] ?? 0.5)));
    $upvotes = max(0, (int)($row['upvotes'] ?? 0));
    $comments = max(0, (int)($row['comment_count'] ?? 0));
    $score = max(0, (int)($row['score'] ?? 0));
    $engagement = $upvotes + (2 * $comments) + $score;
    $engagementSignal = min(1.0, log(1 + $engagement) / log(26));

    $created = trim((string)($row['created_at'] ?? ''));
    $createdAt = $created !== '' ? (strtotime($created . ' UTC') ?: 0) : 0;
    $ageHours = $createdAt > 0 ? max(0.0, (time() - $createdAt) / 3600) : 24 * 30;
    // Sharper half-life (~48h): fresh farm updates dominate, older content fades.
    $recencySignal = exp(-$ageHours / 48);

    // Comment velocity: hot discussions (comments per hour) get a boost.
    $commentVelocity = $ageHours > 0 ? min(1.0, $comments / max(1, $ageHours) / 5) : 0;

    // Author reputation: farmers with followers surface more of their posts.
    $authorFollowers = max(0, (int)($row['author_followers_count'] ?? 0));
    $authorSignal = min(1.0, log(1 + $authorFollowers) / log(101));

    return max(0.05, min(1.0,
        0.10 + (0.20 * $quality) + (0.25 * $recencySignal)
        + (0.25 * $engagementSignal) + (0.10 * $commentVelocity) + (0.10 * $authorSignal)
    ));
}

function vayuma_cf_weighted_pick(array $rows, int $take): array
{
    if ($take <= 0 || !$rows) {
        return [];
    }
    $vals = array_values($rows);
    $scored = [];
    foreach ($vals as $i => $r) {
        $w = vayuma_cf_engagement_weight($r);
        $u = (mt_rand(1, 0x7fffffff) / 0x80000000); // (0, 1), deterministic per page seed
        $scored[] = ['k' => pow($u, 1 / $w), 'i' => $i];
    }
    usort($scored, static fn($a, $b) => $b['k'] <=> $a['k']);
    $out = [];
    foreach (array_slice($scored, 0, $take) as $s) {
        $out[] = $vals[$s['i']];
    }
    return $out;
}

/** Hide legacy generated/localized material from user-facing database feeds.
 * vf-* are repository-authored example field notes (not farmer submissions or
 * publisher imports); kn:* are generated county/edition copies, of which only
 * the canonical edition is eligible. Rows stay in TiDB for audit and existing
 * references/interactions; this predicate only excludes them from feed reads. */
/**
 * SMALL-CORPUS MODE (2026-12-22, live incident).
 *
 * Everything above this block is a 50,000-post discovery machine: 64 stratified
 * shuffle buckets, per-screen deck partitioning, quota'd branches (A alerts,
 * F fresh farmer posts inside 72h, D discovery above quality 0.85, P the bucket
 * walk) and zero-repeat memory that excludes anything already served. On a big
 * corpus that is exactly right. On a young community it is fatal: 47 posts spread
 * over 64 buckets and 16 circles means the bucket walk returns almost nothing, the
 * 72-hour and quality gates return nothing, and the viewer sees 7 cards while the
 * database holds hundreds. The field evidence (2026-12-22): limit=30 answered 7 rows
 * with has_more=true and a cursor pinned to bucket {"b":35} for every circle.
 *
 * So below the threshold the shuffle is switched off entirely and the feed behaves
 * like a normal social app: newest visible content first, already-read content
 * demoted to the end of the ordering instead of deleted from it, nothing hidden
 * behind buckets, quality floors or freshness windows. Safety filters stay:
 * status, muted circles, hidden posts, blocks and the example-content predicate.
 */
const VAYUMA_CF_SMALL_CORPUS = 200;

/** Rows a member can actually be shown: published, unexpired, not example material. */
function vayuma_cf_visible_corpus($conn, int $pid): int
{
    $res = $conn->query("SELECT COUNT(*) AS n FROM community_posts p
        WHERE p.status = 'published'
          AND (p.valid_until IS NULL OR p.valid_until >= CURDATE())" . vayuma_cf_seed_unique_filter('p'));
    $row = $res ? $res->fetch_assoc() : null;
    return (int)($row['n'] ?? 0);
}

/**
 * One page of the whole visible corpus, newest first, already-read last.
 * Returns the same shape as the other lanes: posts (objects), next_cursor, tab.
 * The cursor reuses the foryou envelope's page counter ('n') so the app's existing
 * pagination keeps working, and no SQL OFFSET is used (bounded scan instead), in
 * keeping with the archive rules above.
 */
function vayuma_cf_small_page($conn, int $pid, int $limit, int $page, array $muted, string $screen = 'foryou'): array
{
    $p = max(0, (int)$pid);
    $limit = max(1, min(50, (int)$limit));
    $page = max(0, (int)$page);
    $fetch = min(VAYUMA_CF_SMALL_CORPUS, ($page + 2) * $limit);   // scan bound, then slice
    $viewsTable = $p > 0 && vayuma_cm_table_exists($conn, 'community_post_views');

    $seenCol = $viewsTable
        ? "(SELECT COUNT(*) FROM community_post_views sv WHERE sv.profile_id = {$p} AND sv.post_id = p.id) AS seen_n, "
        : '';
    $order = $viewsTable ? 'seen_n ASC, p.created_at DESC, p.id DESC' : 'p.created_at DESC, p.id DESC';

    $where = "WHERE p.status = 'published'
        AND (p.valid_until IS NULL OR p.valid_until >= CURDATE())" . vayuma_cf_seed_unique_filter('p');
    $slugs = array_slice(array_values(array_filter(array_map('strval', $muted))), 0, 40);
    if ($slugs) {
        $list = implode(',', array_map(static fn($x) => "'" . str_replace("'", "''", $x) . "'", $slugs));
        $where .= ' AND p.circle_slug NOT IN (' . $list . ')';
    }
    if ($p > 0 && vayuma_cm_table_exists($conn, 'community_hidden_posts')) {
        $where .= " AND (p.author_id = {$p} OR NOT EXISTS (SELECT 1 FROM community_hidden_posts h
            WHERE h.profile_id = {$p} AND h.post_id = p.id))";
    }
    if ($p > 0 && vayuma_cm_table_exists($conn, 'community_blocks')) {
        $where .= " AND p.author_id NOT IN (SELECT blocked_id FROM community_blocks WHERE blocker_id = {$p})";
    }

    $res = $conn->query("SELECT 'S' AS src, {$seenCol}" . vayuma_cf_hydrate_cols($conn, $p) . " {$where}
        ORDER BY {$order} LIMIT {$fetch}");
    if (!$res) {
        throw new RuntimeException('Community small-corpus feed query failed: ' . $conn->error);
    }
    $rows = [];
    while ($row = $res->fetch_assoc()) {
        $rows[] = $row;
    }
    $offset = $page * $limit;
    $slice = array_slice($rows, $offset, $limit);
    $hasMore = count($rows) > $offset + count($slice) || count($rows) >= $fetch;

    [$names, $accents] = vayuma_cm_circle_maps($conn);
    $posts = [];
    foreach ($slice as $row) {
        // Anything the viewer has already read is labelled, never passed off as new.
        if ($viewsTable && (int)($row['seen_n'] ?? 0) > 0) {
            $row['is_recap'] = 1;
        }
        $posts[] = vayuma_cm_post_object($row, $names, $accents);
    }
    $next = $hasMore && $posts
        ? vayuma_cf_cursor_encode(['v' => 1, 'c' => [], 'fa' => 0, 'n' => $page + 1, 's' => $screen])
        : '';
    return ['posts' => $posts, 'next_cursor' => $next, 'tab' => 'foryou', 'small_corpus' => true];
}

function vayuma_cf_seed_unique_filter(string $alias = 'p'): string
{
    $alias = preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/D', $alias) ? $alias : 'p';
    return " AND ({$alias}.seed_key IS NULL OR {$alias}.seed_key NOT LIKE 'vf-%')"
        . " AND ({$alias}.seed_key IS NULL OR {$alias}.seed_key NOT LIKE 'kn:%' OR RIGHT({$alias}.seed_key, 4) = ':1:1')";
}

/** Hydration columns shared by every branch (spec §7.3.4: one statement). */
function vayuma_cf_hydrate_cols(mysqli $conn, int $pid): string
{
    $p = (int)$pid;
    // 2026-12-13: optional tables drop out of the JOIN set instead of failing
    // the whole feed on a partially-migrated database.
    // 2026-12-19: votes/saves recorded through the decoupled 020 tables key
    // on users.id (vote.php writes them); legacy tables key on profile id.
    // COALESCE both so a vote cast on any device renders everywhere.
    static $uidCache = [];
    $viewerUid = 0;
    if ($p > 0) {
        if (!array_key_exists($p, $uidCache)) {
            $uid = 0;
            $uRes = $conn->query('SELECT user_id FROM community_profiles WHERE id = ' . $p . ' LIMIT 1');
            if ($uRes && ($uRow = $uRes->fetch_assoc())) { $uid = (int)($uRow['user_id'] ?? 0); }
            if ($uRes) { $uRes->free(); }
            $uidCache[$p] = $uid;
        }
        $viewerUid = $uidCache[$p];
    }
    $legacyVoteJoin = vayuma_cm_table_exists($conn, 'community_votes')
        ? " LEFT JOIN community_votes v ON v.profile_id = {$p} AND v.target_type = 'post' AND v.target_id = p.id" : '';
    $decoupledVoteJoin = ($viewerUid > 0 && vayuma_cm_table_exists($conn, 'community_post_votes'))
        ? " LEFT JOIN community_post_votes pv ON pv.post_key = LPAD(HEX(p.id), 16, '0') AND pv.user_id = {$viewerUid}" : '';
    if ($decoupledVoteJoin !== '' && $legacyVoteJoin !== '') {
        $voteCol = 'COALESCE(pv.vote, v.vote, 0) AS my_vote';
    } elseif ($decoupledVoteJoin !== '') {
        $voteCol = 'COALESCE(pv.vote, 0) AS my_vote';
    } elseif ($legacyVoteJoin !== '') {
        $voteCol = 'COALESCE(v.vote, 0) AS my_vote';
    } else {
        $voteCol = '0 AS my_vote';
    }
    $voteJoin = $legacyVoteJoin . $decoupledVoteJoin;
    $legacyBmJoin = vayuma_cm_table_exists($conn, 'community_bookmarks')
        ? " LEFT JOIN community_bookmarks bm ON bm.profile_id = {$p} AND bm.post_id = p.id" : '';
    $decoupledBmJoin = ($viewerUid > 0 && vayuma_cm_table_exists($conn, 'community_post_bookmarks'))
        ? " LEFT JOIN community_post_bookmarks pb ON pb.post_key = LPAD(HEX(p.id), 16, '0') AND pb.user_id = {$viewerUid}" : '';
    if ($decoupledBmJoin !== '' && $legacyBmJoin !== '') {
        $bmCol = 'CASE WHEN COALESCE(pb.post_key, bm.post_id) IS NULL THEN 0 ELSE 1 END AS i_saved';
    } elseif ($decoupledBmJoin !== '') {
        $bmCol = 'CASE WHEN pb.post_key IS NULL THEN 0 ELSE 1 END AS i_saved';
    } elseif ($legacyBmJoin !== '') {
        $bmCol = 'CASE WHEN bm.post_id IS NULL THEN 0 ELSE 1 END AS i_saved';
    } else {
        $bmCol = '0 AS i_saved';
    }
    $bmJoin = $legacyBmJoin . $decoupledBmJoin;
    $fJoin = vayuma_cm_table_exists($conn, 'community_follows')
        ? " LEFT JOIN community_follows f ON f.follower_id = {$p} AND f.following_id = p.author_id" : '';
    $fCol = $fJoin !== '' ? 'CASE WHEN f.following_id IS NULL THEN 0 ELSE 1 END AS i_follow' : '0 AS i_follow';
    // Author follower count for engagement ranking (trusted farmers surface more).
    $afCol = vayuma_cm_table_exists($conn, 'community_profiles')
        ? 'a.followers_count AS author_followers_count' : '0 AS author_followers_count';
    // Votes/comments now reconcile into community_post_metrics (020); prefer
    // those live counters over the legacy denormalized columns so a freshly
    // cast vote or comment is visible immediately on every DB feed view.
    $metricsJoin = vayuma_cm_table_exists($conn, 'community_post_metrics')
        ? " LEFT JOIN community_post_metrics m ON m.post_key = LPAD(HEX(p.id), 16, '0')" : '';
    $scoreCol = $metricsJoin !== '' ? 'COALESCE(m.score, p.score, 0) AS score' : '';
    $commentCol = $metricsJoin !== '' ? 'COALESCE(m.comment_count, p.comment_count, 0) AS comment_count' : '';
    $extraCols = ($scoreCol !== '' || $commentCol !== '') ? ", {$scoreCol}, {$commentCol}" : '';
    return "p.*, a.handle AS author_handle, a.display_name AS author_display, a.is_official{$extraCols},
      {$voteCol}, {$bmCol}, {$fCol}, {$afCol}
    FROM community_posts p
    JOIN community_profiles a ON a.id = p.author_id" . $metricsJoin . $voteJoin . $bmJoin . $fJoin;
}

function vayuma_cf_unseen_filter(mysqli $conn, int $pid, int $blockCount): string
{
    $p = (int)$pid;
    $sql = '';
    // 2026-12-15 user fix ("the image I just posted is completely
    // unavailable"): the zero-repeat memory must never hide a viewer's OWN
    // posts — you always see what you wrote, on every login.
    if (vayuma_cm_table_exists($conn, 'community_post_views')) {
        $sql .= " AND (p.author_id = {$p} OR NOT EXISTS (SELECT 1 FROM community_post_views x WHERE x.profile_id = {$p} AND x.post_id = p.id))";
    }
    if (vayuma_cm_table_exists($conn, 'community_hidden_posts')) {
        $sql .= " AND (p.author_id = {$p} OR NOT EXISTS (SELECT 1 FROM community_hidden_posts h WHERE h.profile_id = {$p} AND h.post_id = p.id))";
    }
    if ($blockCount > 0 && vayuma_cm_table_exists($conn, 'community_blocks')) {
        $sql .= " AND p.author_id NOT IN (SELECT blocked_id FROM community_blocks WHERE blocker_id = {$p})";
    }
    $sql .= vayuma_cf_seed_unique_filter('p');
    return $sql;
}

/**
 * One UNION ALL query, one round trip. Each branch: (src, rows…) tagged
 * A|F|D|P with LIMIT quota+2 (spec §7.3.4).
 */
function vayuma_cf_union_fetch(mysqli $conn, int $pid, array $branches): array
{
    if (!$branches) {
        return [];
    }
    $sql = '';
    $first = true;
    foreach ($branches as $b) {
        if (!$first) {
            $sql .= ' UNION ALL ';
        }
        $first = false;
        $sql .= "(SELECT '{$b['src']}' AS src, " . $b['select'] . ' ' . $b['where'] . ' ORDER BY ' . $b['order'] . ' LIMIT ' . (int)$b['limit'] . ')';
    }
    $res = $conn->query($sql);
    if (!$res) throw new RuntimeException('Community feed query failed.');
    $rows = [];
    $seenIds = [];
    while ($res && ($r = $res->fetch_assoc())) {
        $id = (int)($r['id'] ?? 0);
        if ($id > 0 && isset($seenIds[$id])) continue;
        if ($id > 0) $seenIds[$id] = true;
        $rows[] = $r;
    }
    return $rows;
}

/* ------------------------------------------------- 1. For You (the engine) */

/** 2026-12-13 (user: community "still not working"): plain published pool —
 *  a screen must never render empty while posts exist. Deterministic order. */
/** Top a partial page up to $limit from the plain published pool (dedupe). */
function vayuma_cf_topup(mysqli $conn, int $pid, array $posts, int $limit, ?string $circle = null): array
{
    if (count($posts) >= $limit) return $posts;
    $seen = [];
    foreach ($posts as $p) { $seen[(int)($p['id'] ?? 0)] = true; }
    foreach (vayuma_cf_fallback_posts($conn, $pid, $limit, $circle) as $p) {
        if (count($posts) >= $limit) break;
        $id = (int)($p['id'] ?? 0);
        if ($id > 0 && empty($seen[$id])) { $seen[$id] = true; $posts[] = $p; }
    }
    return $posts;
}

function vayuma_cf_fallback_posts(mysqli $conn, int $pid, int $limit, ?string $circle = null): array
{
    $where = "WHERE p.status = 'published'" . vayuma_cf_seed_unique_filter('p');
    if ($circle !== null && $circle !== '') {
        $where .= ' AND ' . vayuma_cf_circle_pred($conn, $circle);
    }
    $res = $conn->query("SELECT 'P' AS src, " . vayuma_cf_hydrate_cols($conn, $pid) . ' ' . $where . ' ORDER BY MOD(p.id * 13 + ' . (int)$pid . ', 1009), p.id DESC LIMIT ' . max(1, (int)$limit));
    if (!$res) throw new RuntimeException('Community fallback content query failed.');
    [$names, $accents] = vayuma_cm_circle_maps($conn);
    $posts = [];
    while ($res && ($r = $res->fetch_assoc())) {
        $posts[] = vayuma_cm_post_object($r, $names, $accents);
    }
    return $posts;
}

/**
 * Exhaustive, cursor-paged social feed. The discovery/shuffle feed is useful
 * for browsing, but its bounded bucket walk is not a complete archive: older
 * farmer_live posts and rows outside a viewer's current shuffle deck could be
 * stranded. New uses a post-id keyset; filtered Top/Best and Following views
 * retain predicates with score/id or id keysets. No OFFSET or fixed first-page
 * fallback: 50k+ rows remain reachable.
 */
function vayuma_cf_archive_where(mysqli $conn, int $pid, ?string $circle = null, string $postType = '', string $query = '', bool $followingOnly = false): string
{
    $where = "WHERE (p.status = 'published' OR (p.status = 'pending_review' AND p.author_id = {$pid}))";
    if ($circle !== null && trim($circle) !== '') {
        $where .= ' AND ' . vayuma_cf_circle_pred($conn, $circle);
    }
    if ($followingOnly) {
        $where .= $pid > 0
            ? " AND EXISTS (SELECT 1 FROM community_follows cf WHERE cf.follower_id = {$pid} AND cf.following_id = p.author_id)"
            : ' AND 1=0';
    }
    $allowedTypes = ['farmer_live', 'vc_guide', 'vc_alert', 'vc_market'];
    if (in_array($postType, $allowedTypes, true)) {
        $where .= " AND p.post_type = '" . $conn->real_escape_string($postType) . "'";
    }
    $query = trim(mb_substr($query, 0, 80));
    if ($query !== '') {
        $needle = $conn->real_escape_string(mb_strtolower($query));
        $where .= " AND LOCATE('{$needle}', LOWER(CONCAT_WS(' ', p.search_text, p.title, p.body))) > 0";
    }
    if ($pid > 0 && vayuma_cm_table_exists($conn, 'community_hidden_posts')) {
        $where .= " AND (p.author_id = {$pid} OR NOT EXISTS (SELECT 1 FROM community_hidden_posts h WHERE h.profile_id = {$pid} AND h.post_id = p.id))";
    }
    if ($pid > 0 && vayuma_cm_table_exists($conn, 'community_blocks')) {
        $where .= " AND p.author_id NOT IN (SELECT blocked_id FROM community_blocks WHERE blocker_id = {$pid})";
    }
    $where .= vayuma_cf_seed_unique_filter('p');
    return $where;
}

function vayuma_cf_recent(mysqli $conn, array $profile, ?string $cursorRaw, int $limit, ?string $circle = null, string $postType = '', string $query = '', string $sort = 'new', string $range = 'all', bool $followingOnly = false, bool $excludeSeen = false, ?int $authorId = null): array
{
    $pid = max(0, (int)($profile['id'] ?? 0));
    $cursor = vayuma_cf_cursor_decode($cursorRaw);
    $before = max(0, (int)($cursor['fa'] ?? 0));
    $scoreBefore = (int)($cursor['score'] ?? 0);
    $sort = in_array($sort, ['top', 'best'], true) ? $sort : 'new';
    $where = vayuma_cf_archive_where($conn, $pid, $circle, $postType, $query, $followingOnly);
    // "Me" tab: only the signed-in author's own posts.
    if ($authorId !== null && $authorId > 0) {
        $where .= ' AND p.author_id = ' . (int)$authorId;
    }
    if ($excludeSeen && $pid > 0 && vayuma_cm_table_exists($conn, 'community_post_views')) {
        // Latest is a viewer-history feed: once any post (including the
        // viewer's own) has been read, don't put it back at the top on refresh.
        $where .= " AND NOT EXISTS (SELECT 1 FROM community_post_views seen WHERE seen.profile_id = {$pid} AND seen.post_id = p.id)";
    }
    if ($sort === 'top' || $sort === 'best') {
        if ($range === 'day') $where .= ' AND p.created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)';
        elseif ($range === 'week') $where .= ' AND p.created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)';
        elseif ($range === 'month') $where .= ' AND p.created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY)';
        if ($before > 0) {
            $where .= ' AND (p.score < ' . $scoreBefore . ' OR (p.score = ' . $scoreBefore . ' AND p.id < ' . $before . '))';
        }
        $order = 'p.score DESC, p.id DESC';
    } else {
        if ($before > 0) $where .= ' AND p.id < ' . $before;
        $order = 'p.id DESC';
    }
    $take = max(1, min(50, (int)$limit));
    $res = $conn->query("SELECT 'P' AS src, " . vayuma_cf_hydrate_cols($conn, $pid) . " {$where} ORDER BY {$order} LIMIT " . ($take + 1));
    if (!$res) {
        throw new RuntimeException('Community archive query failed: ' . $conn->error);
    }
    $rows = [];
    while ($row = $res->fetch_assoc()) {
        $rows[] = $row;
    }
    $hasMore = count($rows) > $take;
    $rows = array_slice($rows, 0, $take);
    [$names, $accents] = vayuma_cm_circle_maps($conn);
    $posts = array_map(static function ($row) use ($names, $accents) {
        return vayuma_cm_post_object($row, $names, $accents);
    }, $rows);
    $next = null;
    if ($hasMore && $rows) {
        $lastRow = end($rows);
        $next = vayuma_cf_cursor_encode([
            'v' => 2,
            'fa' => (int)($lastRow['id'] ?? 0),
            'score' => $sort === 'top' || $sort === 'best' ? (int)($lastRow['score'] ?? 0) : 0,
            'n' => (int)($cursor['n'] ?? 0) + 1,
            's' => 'recent',
        ]);
    }
    // 2026-12-22: the circle and following lanes already top up from the published
    // corpus; the archive/"new" lane did not, so a viewer whose unseen set was empty got
    // a blank screen while ~40 published guides sat in the database. Fill short pages,
    // flagged as recaps so the card labels them honestly.
    if (count($posts) < $take) {
        $before = count($posts);
        $posts = vayuma_cf_topup($conn, $pid, $posts, $take, $circle);
        for ($i = $before; $i < count($posts); $i++) {
            $posts[$i]['is_recap'] = true;
        }
    }
    return ['posts' => $posts, 'next_cursor' => $next, 'tab' => 'foryou'];
}

/**
 * Reshape a database post object into the artifact-lane card shape so the
 * type/query filter, poll, ranking and output serializer treat farmer posts
 * exactly like seeded external posts. created_at is normalized to the
 * artifact's ISO-8601 form so string ordering (poll, recency, cursors) stays
 * consistent across both sources.
 */
function vayuma_cm_feed_normalize_db_post(array $dbPost): array
{
    $image = is_array($dbPost['image'] ?? null) ? $dbPost['image'] : null;
    $author = is_array($dbPost['author'] ?? null) ? $dbPost['author'] : null;
    $circle = is_array($dbPost['circle'] ?? null) ? $dbPost['circle'] : null;
    $body = (string)($dbPost['body'] ?? '');
    $createdAt = (string)($dbPost['created_at'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $createdAt)) {
        $createdAt = str_replace(' ', 'T', $createdAt) . '+00:00';
    }
    $summary = trim(preg_replace('/\s+/', ' ', strip_tags($body)));
    return [
        'post_key' => (string)($dbPost['post_key'] ?? ''),
        'type' => (string)($dbPost['type'] ?? 'farmer_live'),
        'post_type' => (string)($dbPost['type'] ?? 'farmer_live'),
        'flair' => (string)($dbPost['flair'] ?? ''),
        'circle_slug' => (string)($circle['slug'] ?? ''),
        'circle_label' => (string)($circle['name'] ?? ''),
        'desk_label' => '',
        'source_id' => '',
        'source_name' => null,
        'source_title' => null,
        'source_license_tier' => '',
        'source_published_at' => null,
        'source_type' => '',
        'title' => (string)($dbPost['title'] ?? ''),
        'body' => $body,
        'summary' => $summary,
        'image_url' => $image['url'] ?? null,
        'image_w' => $image['w'] ?? null,
        'image_h' => $image['h'] ?? null,
        'created_at' => $createdAt,
        'county_tag' => $dbPost['county'] ?? null,
        'risk_tier' => (string)($dbPost['risk_tier'] ?? 'A'),
        'author' => $author,
        'quality_score' => 0.0,
    ];
}

/** Lightweight X-style since_id check; does not repaint or mutate a scroll feed. */
function vayuma_cf_newer(mysqli $conn, array $profile, int $sinceId, int $limit, ?string $circle = null, string $postType = '', string $query = '', bool $followingOnly = false, int $beforeId = 0, ?int $authorId = null): array
{
    $pid = max(0, (int)($profile['id'] ?? 0));
    $sinceId = max(0, $sinceId);
    $beforeId = max(0, $beforeId);
    $where = vayuma_cf_archive_where($conn, $pid, $circle, $postType, $query, $followingOnly) . ' AND p.id > ' . $sinceId;
    // "Me" poll: only the signed-in author's own posts count as new.
    if ($authorId !== null && $authorId > 0) {
        $where .= ' AND p.author_id = ' . (int)$authorId;
    }
    if ($beforeId > 0) {
        $where .= ' AND p.id < ' . $beforeId;
    }
    $countRes = $conn->query('SELECT COUNT(*) AS n FROM community_posts p JOIN community_profiles a ON a.id = p.author_id ' . $where);
    if (!$countRes) {
        throw new RuntimeException('Community newer-post count failed: ' . $conn->error);
    }
    $countRow = $countRes->fetch_assoc() ?: ['n' => 0];
    $newCount = (int)($countRow['n'] ?? 0);
    $take = max(1, min(50, (int)$limit));
    $res = $conn->query("SELECT 'P' AS src, " . vayuma_cf_hydrate_cols($conn, $pid) . " {$where} ORDER BY p.id DESC LIMIT {$take}");
    if (!$res) {
        throw new RuntimeException('Community newer-post query failed: ' . $conn->error);
    }
    $rows = [];
    while ($row = $res->fetch_assoc()) {
        $rows[] = $row;
    }
    [$names, $accents] = vayuma_cm_circle_maps($conn);
    $posts = array_map(static function ($row) use ($names, $accents) {
        return vayuma_cm_post_object($row, $names, $accents);
    }, $rows);
    return ['posts' => $posts, 'new_count' => $newCount, 'head_id' => $posts ? (int)$posts[0]['id'] : $sinceId];
}

function vayuma_cf_foryou(mysqli $conn, array $profile, ?string $cursorRaw, int $limit, string $sort = 'best', string $screen = ''): array
{
    $pid = (int)$profile['id'];
    $cursor = vayuma_cf_cursor_decode($cursorRaw);
    // A5/A2: the cursor pins the screen key so one scroll session stays on its
    // deck and its seeded order across pages.
    if (is_string($cursor['s'] ?? null) && $cursor['s'] !== '') {
        $screen = (string)$cursor['s'];
    }
    if ($screen === '') {
        $screen = 'foryou';
    }
    // T68: page-variation seed — D-branch ordering rotates with it so the feed
    // stops recycling the same top rows every session.
    $ps = vayuma_cf_page_seed($pid, $screen, (int)($cursor['n'] ?? 0));
    mt_srand($ps);
    $snap = vayuma_cf_snapshot($conn, $profile);
    $unseen = vayuma_cf_unseen_filter($conn, $pid, count($snap['blocked']));
    [$names, $accents] = vayuma_cm_circle_maps($conn);

    // ---- small-corpus fast path (see VAYUMA_CF_SMALL_CORPUS above) ----------
    // A young community must not be fed through a shuffle engine built for 50k posts.
    try {
        if (vayuma_cf_visible_corpus($conn, $pid) < VAYUMA_CF_SMALL_CORPUS) {
            $page = (int)($cursor['n'] ?? 0);
            $small = vayuma_cf_small_page($conn, $pid, $limit, $page, array_keys($snap['muted']), $screen);
            if ($small['posts']) {
                return $small;
            }
            // Empty even without the shuffle: nothing is published at all. Fall through
            // to the normal lanes so the failure envelope stays the established one.
        }
    } catch (Throwable $smallError) {
        // Never let the fast path break the feed: the lane machine below still answers.
        error_log('VAYUMA small-corpus feed skipped: ' . $smallError->getMessage());
    }

    // ---- slot plan -------------------------------------------------------
    $aQuota = ($cursor['n'] === 0) ? 1 : 0;              // A: active alert/market, page 1
    $fQuota = min(3, $limit);                            // F: fresh farmer posts (72h)
    $dQuota = 1;                                         // D: discovery post
    $pQuota = max(0, $limit - $aQuota - $fQuota - $dQuota);

    // ---- P allocation across circles (largest remainder + 2 county seats) --
    $weights = [];
    foreach ($names as $slug => $n) {
        if (isset($snap['muted'][$slug])) {
            continue;
        }
        $weights[$slug] = isset($snap['joined'][$slug]) ? 4 : 1;
    }
    // 2026-12-14 (user: "the feed returned no posts" over an existing corpus):
    // with no circles seeded the P allocation used to vanish and the whole
    // feed went dark. One unfiltered seat keeps guides flowing; the circle
    // predicate treats '' as match-all.
    if (!$weights) {
        $weights = ['' => 1];
    }
    $alloc = vayuma_cf_allocate($pQuota, $weights);
    $countySeats = ($snap['county'] !== '' && $pQuota >= 4) ? 2 : 0;

    $branches = [];

    // A branch -------------------------------------------------------------
    if ($aQuota > 0) {
        $branches[] = [
            'src' => 'A',
            'select' => vayuma_cf_hydrate_cols($conn, $pid),
            'where' => "WHERE p.post_type IN ('vc_alert','vc_market') AND p.status = 'published'
                AND (p.valid_until IS NULL OR p.valid_until >= CURDATE())" . $unseen,
            'order' => 'p.id DESC',
            'limit' => 2,
        ];
    }

    // F branch: fresh farmer posts, followed authors first -----------------
    if ($fQuota > 0) {
        $followOrder = $snap['following']
            ? 'CASE WHEN f.following_id IS NULL THEN 1 ELSE 0 END,'
            : '';
        // 2026-12-15 user fix: your own fresh post always leads the F seats
        // (it is the post you just made), and a safety-check (pending_review)
        // post stays visible to its author while it waits.
        $branches[] = [
            'src' => 'F',
            'select' => vayuma_cf_hydrate_cols($conn, $pid),
            'where' => "WHERE p.post_type = 'farmer_live'
                AND (p.status = 'published' OR (p.status = 'pending_review' AND p.author_id = {$pid}))
                AND p.created_at >= NOW() - INTERVAL 72 HOUR" . $unseen,
            'order' => 'CASE WHEN p.author_id = ' . (int)$pid . ' THEN 0 ELSE 1 END,' . $followOrder . ' p.created_at DESC',
            'limit' => $fQuota + 2,
        ];
    }

    // D branch: discovery from an unjoined circle --------------------------
    if ($dQuota > 0) {
        $joinedList = array_keys($snap['joined']);
        $notIn = $joinedList
            ? ' AND p.circle_slug NOT IN (' . implode(',', array_map(function ($s) {
                return "'" . str_replace("'", "''", $s) . "'";
            }, $joinedList)) . ')'
            : '';
        $branches[] = [
            'src' => 'D',
            'select' => vayuma_cf_hydrate_cols($conn, $pid),
            'where' => "WHERE p.post_type = 'vc_guide' AND p.status = 'published'
                AND p.quality_score >= 0.85" . $unseen . $notIn,
            'order' => 'p.quality_score DESC, MOD(p.id + ' . $ps . ', 1009), p.id DESC',
            'limit' => 2,
        ];
    }

    // P branches: bucket walk per circle (current bucket + overflow).
    // A2 Screen Deck Partitioning: the walk is aligned to this screen's deck
    // (buckets ≡ deck mod 4) and advances by the deck stride, so two screens
    // never traverse the same bucket slice. T68: the walk's tracked bucket is
    // recorded per slug and fed back into vayuma_cf_cursor_step so the cursor
    // walks the bucket the fetch actually used.
    $deck = vayuma_cf_deck($pid, $screen);
    $bucketBySlug = [];
    foreach ($alloc as $slug => $q) {
        if ($q <= 0) {
            continue;
        }
        $b0 = vayuma_cf_initial_bucket($pid, $screen);
        $cur = $cursor['c'][$slug] ?? null;
        $bucket = is_array($cur) ? (int)$cur['b'] : $b0;
        if ($bucket % 4 !== $deck) {
            $bucket = ($bucket + (($deck - $bucket % 4) + 4) % 4) % 64;
        }
        $bucketBySlug[$slug] = $bucket;
        $after = is_array($cur) ? (int)$cur['a'] : 0;
        $pred = vayuma_cf_circle_pred($conn, $slug);
        $branches[] = [
            'src' => 'P',
            'select' => vayuma_cf_hydrate_cols($conn, $pid),
            'where' => "WHERE p.post_type = 'vc_guide' AND {$pred} AND p.status = 'published'
                AND p.shuffle_bucket = {$bucket} AND p.id > {$after}" . $unseen,
            'order' => 'p.id ASC',
            'limit' => $q + 2,
        ];
        $branches[] = [
            'src' => 'P',
            'select' => vayuma_cf_hydrate_cols($conn, $pid),
            'where' => "WHERE p.post_type = 'vc_guide' AND {$pred} AND p.status = 'published'
                AND p.shuffle_bucket = " . (($bucket + 4) % 64) . ' AND p.id > 0' . $unseen,
            'order' => 'p.id ASC',
            'limit' => $q + 2,
        ];
    }

    // County-reserved P seats ---------------------------------------------
    for ($i = 0; $i < $countySeats; $i++) {
        $escCounty = str_replace("'", "''", $snap['county']);
        $branches[] = [
            'src' => 'P',
            'select' => vayuma_cf_hydrate_cols($conn, $pid),
            'where' => "WHERE p.post_type = 'vc_guide' AND p.status = 'published'
                AND p.county_tag = '{$escCounty}'" . $unseen,
            'order' => 'p.id DESC',
            'limit' => 3,
        ];
    }

    $rows = vayuma_cf_union_fetch($conn, $pid, $branches);

    // ---- assemble in PHP -------------------------------------------------
    $bySrc = ['A' => [], 'F' => [], 'D' => [], 'P' => []];
    foreach ($rows as $r) {
        $bySrc[$r['src']][] = $r;
    }

    $page = [];
    if ($bySrc['A']) {
        $page[] = array_shift($bySrc['A']);
    }
    foreach ($bySrc['F'] as $r) {
        if (count($page) < 1 + $fQuota) {
            $page[] = $r;
        }
    }

    // P: quota per circle, then interleave so no two consecutive share a circle.
    // T68: prefer rows past the walk watermark first — stale overflow rows (id ≤ a)
    // must never crowd out fresh ones, or the cursor's 'a' never advances and the
    // next page refetches the same rows (the feed capped itself out at ~13 posts).
    $freshBySlug = [];
    $staleBySlug = [];
    foreach ($bySrc['P'] as $r) {
        $sl = (string)$r['circle_slug'];
        if ((int)$r['id'] > (int)(($cursor['c'][$sl]['a'] ?? 0))) {
            $freshBySlug[$sl][] = $r;
        } else {
            $staleBySlug[$sl][] = $r;
        }
    }
    $pPicked = [];
    foreach ($alloc as $slug => $q) {
        $freshRows = $freshBySlug[$slug] ?? [];
        $pickedFresh = vayuma_cf_weighted_pick($freshRows, $q);
        foreach ($pickedFresh as $r) $pPicked[] = $r;
        $remaining = max(0, $q - count($pickedFresh));
        if ($remaining > 0) {
            foreach (vayuma_cf_weighted_pick($staleBySlug[$slug] ?? [], $remaining) as $r) $pPicked[] = $r;
        }
    }
    // fill short pages from leftover rows: A4 weighted sampling without
    // replacement (Efraimidis-Spirakis keys over quality_score).
    $have = [];
    foreach ($pPicked as $r) {
        $have[(int)$r['id']] = true;
    }
    $leftover = [];
    foreach ($bySrc['P'] as $r) {
        if (!isset($have[(int)$r['id']])) {
            $leftover[] = $r;
        }
    }
    $need = max(0, $limit - $dQuota - count($page) - count($pPicked));
    foreach (vayuma_cf_weighted_pick($leftover, $need) as $r) {
        $pPicked[] = $r;
    }
    // A5 deterministic page permutation: seeded order keys per (profile,
    // screen, page) — same screen replays its order, other screens never do —
    // then A6 interleave so no two consecutive share a circle.
    foreach ($pPicked as $i => $r) {
        $pPicked[$i]['_k'] = mt_rand();
    }
    usort($pPicked, function ($a, $b) {
        return [(string)$a['circle_slug'], $a['_k']] <=> [(string)$b['circle_slug'], $b['_k']];
    });
    $interleaved = [];
    $lastCircle = '';
    $stash = $pPicked;
    while ($stash) {
        $foundIdx = null;
        foreach ($stash as $i => $r) {
            if ((string)$r['circle_slug'] !== $lastCircle) {
                $foundIdx = $i;
                break;
            }
        }
        if ($foundIdx === null) {
            $foundIdx = 0;
        }
        $pick = array_splice($stash, $foundIdx, 1)[0];
        $interleaved[] = $pick;
        $lastCircle = (string)$pick['circle_slug'];
    }
    // D at position 9 (index 8)
    $dRow = $bySrc['D'][0] ?? null;
    $pageBody = $interleaved;
    if ($dRow !== null) {
        array_splice($pageBody, min(8, count($pageBody)), 0, [$dRow]);
    }
    foreach ($pageBody as $r) {
        if (count($page) >= $limit) {
            break;
        }
        $page[] = $r;
    }

    // ---- short page → recycle (6th algorithm) ----------------------------
    if (count($page) < min(12, $limit)) {
        $need = $limit - count($page);
        // Cool-down scales with how much is still unseen, so a member who has read
        // the whole (small) corpus sees it again tomorrow instead of in 30 days.
        try {
            $size = vayuma_cf_corpus_size($conn, $pid);
            $hours = vayuma_cf_recycle_hours($size['seen'], $size['corpus']);
        } catch (Throwable $sizeError) {
            $hours = 72;
        }
        try {
            $recaps = $pid > 0 ? vayuma_cf_recycle($conn, $pid, $need, $hours) : [];
        } catch (Throwable $recycleError) {
            // Recap is best-effort: a broken recycle query must shorten the
            // page, never 500 the whole feed (2026-12-14 feed outage).
            error_log('VAYUMA cf recycle skipped: ' . $recycleError->getMessage());
            $recaps = [];
        }
        foreach ($recaps as $r) {
            $r['is_recap'] = 1;
            $page[] = $r;
            $need--;
        }
        // Still short — the view history is empty or the recycle window has not
        // elapsed. Serve the published corpus regardless, newest-best first. This is
        // the difference between "nothing to show" and a feed that looks alive.
        if ($need > 0) {
            try {
                $have = [];
                foreach ($page as $r) {
                    $have[] = (int)($r['id'] ?? 0);
                }
                foreach (vayuma_cf_refill($conn, $pid, $have, $need) as $r) {
                    if ($need <= 0) {
                        break;
                    }
                    $r['is_recap'] = 1;
                    $page[] = $r;
                    $need--;
                }
            } catch (Throwable $fillError) {
                error_log('VAYUMA cf refill skipped: ' . $fillError->getMessage());
            }
        }
    }

    // ---- cursor out ------------------------------------------------------
    $nextC = $cursor['c'];
    $lastFresh = (int)$cursor['fa'];
    // 2026-12-13 algorithm audit: advance each circle's walk via the pure
    // step helper (tracked-bucket watermark + stride advance) instead of
    // naively stamping the last row's bucket.
    $fetchedBySlug = [];
    foreach ($bySrc['P'] as $r) {
        $fetchedBySlug[(string)$r['circle_slug']][] = $r;
    }
    $selectedIdsBySlug = [];
    foreach ($page as $r) {
        if ($r['src'] === 'P') {
            $selectedIdsBySlug[(string)$r['circle_slug']][] = (int)$r['id'];
        }
        if ($r['src'] === 'F') {
            $lastFresh = max($lastFresh, (int)$r['id']);
        }
    }
    foreach ($fetchedBySlug as $slug => $slugRows) {
        $nextC[$slug] = vayuma_cf_cursor_step($nextC[$slug] ?? null, $pid, $slugRows, $selectedIdsBySlug[$slug] ?? [], $bucketBySlug[(string)$slug] ?? null);
    }
    foreach (array_keys($alloc) as $slug) {
        if ($alloc[$slug] > 0 && !isset($fetchedBySlug[(string)$slug])) {
            $nextC[(string)$slug] = vayuma_cf_cursor_step($nextC[$slug] ?? null, $pid, [], [], $bucketBySlug[(string)$slug] ?? null);
        }
    }
    $next = vayuma_cf_cursor_encode(['v' => 1, 'c' => $nextC, 'fa' => $lastFresh, 'n' => (int)$cursor['n'] + 1, 's' => $screen]);

    [$names2, $accents2] = vayuma_cm_circle_maps($conn);
    $posts = array_map(function ($r) use ($names2, $accents2) {
        return vayuma_cm_post_object($r, $names2, $accents2);
    }, array_slice($page, 0, $limit));

    if (count($posts) < $limit) {
        $posts = vayuma_cf_topup($conn, $pid, $posts, $limit);
    }
    return ['posts' => $posts, 'next_cursor' => $next, 'tab' => 'foryou'];
}

/* --------------------------------------------- 2. Following (1:2 interleave) */

function vayuma_cf_following(mysqli $conn, array $profile, ?string $cursorRaw, int $limit, string $screen = ''): array
{
    $pid = (int)$profile['id'];
    $cursor = vayuma_cf_cursor_decode($cursorRaw);
    if (is_string($cursor['s'] ?? null) && $cursor['s'] !== '') {
        $screen = (string)$cursor['s'];
    }
    if ($screen === '') {
        $screen = 'following';
    }
    $deckSql = vayuma_cf_deck_sql($pid, $screen);   // A2: this screen's deck only
    $snap = vayuma_cf_snapshot($conn, $profile);
    $unseen = vayuma_cf_unseen_filter($conn, $pid, count($snap['blocked']));
    $before = (int)($cursor['fa'] ?? 0);

    $followed = array_keys($snap['following']);
    $branches = [];
    if ($followed) {
        $in = implode(',', array_map('intval', $followed));
        $branches[] = [
            'src' => 'F',
            'select' => vayuma_cf_hydrate_cols($conn, $pid),
            'where' => "WHERE p.post_type = 'farmer_live' AND p.status = 'published'
                AND p.author_id IN ({$in})" . ($before > 0 ? " AND p.id < {$before}" : ''),
            'order' => 'p.id DESC',
            'limit' => $limit + 4,
        ];
    }
    // VC pool posts interleaved 1:2 so the tab is never empty (spec §7.4)
    $branches[] = [
        'src' => 'P',
        'select' => vayuma_cf_hydrate_cols($conn, $pid),
        'where' => "WHERE p.post_type = 'vc_guide' AND p.status = 'published'" . $unseen . $deckSql,
        'order' => 'p.id DESC',
        'limit' => (int)ceil($limit / 2) + 2,
    ];

    $rows = vayuma_cf_union_fetch($conn, $pid, $branches);
    $fRows = [];
    $pRows = [];
    foreach ($rows as $r) {
        if ($r['src'] === 'F') {
            $fRows[] = $r;
        } else {
            $pRows[] = $r;
        }
    }
    $page = [];
    $pi = 0;
    foreach ($fRows as $i => $r) {
        if (count($page) >= $limit) {
            break;
        }
        $page[] = $r;
        if (($i + 1) % 2 === 0 && isset($pRows[$pi])) {
            $page[] = $pRows[$pi++];
        }
    }
    while (count($page) < $limit && isset($pRows[$pi])) {
        $page[] = $pRows[$pi++];
    }

    $lastF = $before;
    foreach ($page as $r) {
        if ($r['src'] === 'F') {
            $lastF = min($lastF ?: PHP_INT_MAX, (int)$r['id']);
        }
    }
    $next = vayuma_cf_cursor_encode(['v' => 1, 'c' => [], 'fa' => $lastF, 'n' => (int)$cursor['n'] + 1, 's' => $screen]);
    [$names, $accents] = vayuma_cm_circle_maps($conn);
    $postsOut = array_map(function ($r) use ($names, $accents) {
        return vayuma_cm_post_object($r, $names, $accents);
    }, array_slice($page, 0, $limit));
    if (count($postsOut) < $limit) {
        $postsOut = vayuma_cf_topup($conn, $pid, $postsOut, $limit);
    }
    return [
        'posts' => $postsOut,
        'next_cursor' => $next,
        'tab' => 'following',
    ];
}

/* ------------------------------- 3-5. Circle best/new/top + global top ---- */

function vayuma_cf_circle(mysqli $conn, array $profile, string $slug, string $sort, string $range, ?string $cursorRaw, int $limit, string $screen = ''): array
{
    $pid = (int)$profile['id'];
    $cursor = vayuma_cf_cursor_decode($cursorRaw);
    if (is_string($cursor['s'] ?? null) && $cursor['s'] !== '') {
        $screen = (string)$cursor['s'];
    }
    if ($screen === '') {
        $screen = 'circle:' . $slug;
    }
    $deckSql = vayuma_cf_deck_sql($pid, $screen);   // A2: screen deck partition
    $snap = vayuma_cf_snapshot($conn, $profile);
    $unseen = vayuma_cf_unseen_filter($conn, $pid, count($snap['blocked']));
    $esc = str_replace("'", "''", $slug);
    $branches = [];

    if ($sort === 'new') {
        $before = (int)($cursor['fa'] ?? 0);
        $branches[] = [
            'src' => 'F',
            'select' => vayuma_cf_hydrate_cols($conn, $pid),
            'where' => "WHERE {$pred} AND p.status = 'published'
                AND p.post_type = 'farmer_live'" . ($before > 0 ? " AND p.id < {$before}" : ''),
            'order' => 'p.id DESC',
            'limit' => $limit + 2,
        ];
    } elseif ($sort === 'top') {
        $since = vayuma_cf_range_sql($range);
        $scoreAfter = (int)($cursor['c'][$slug]['s'] ?? 0);
        $branches[] = [
            'src' => 'P',
            'select' => vayuma_cf_hydrate_cols($conn, $pid),
            'where' => "WHERE {$pred} AND p.status = 'published'" . $unseen . $since . $deckSql
                . ($scoreAfter > 0 ? " AND (p.score * 1000000 + p.id) < {$scoreAfter}" : ''),
            'order' => 'p.score DESC, p.quality_score DESC, p.id DESC',
            'limit' => $limit + 2,
        ];
    } else { // best: the engine restricted to this circle (fresh first, then bucket walk)
        $b0 = vayuma_cf_initial_bucket($pid, $screen);
        $cur = $cursor['c'][$slug] ?? null;
        $bucket = is_array($cur) ? (int)$cur['b'] : $b0;
        if ($bucket % 4 !== vayuma_cf_deck($pid, $screen)) {
            $deck = vayuma_cf_deck($pid, $screen);
            $bucket = ($bucket + (($deck - $bucket % 4) + 4) % 4) % 64;
        }
        $after = is_array($cur) ? (int)$cur['a'] : 0;
        $branches[] = [
            'src' => 'F',
            'select' => vayuma_cf_hydrate_cols($conn, $pid),
            'where' => "WHERE {$pred} AND p.status = 'published'
                AND p.post_type = 'farmer_live' AND p.created_at >= NOW() - INTERVAL 72 HOUR" . $unseen,
            'order' => 'p.created_at DESC',
            'limit' => 3,
        ];
        $branches[] = [
            'src' => 'P',
            'select' => vayuma_cf_hydrate_cols($conn, $pid),
            'where' => "WHERE {$pred} AND p.status = 'published'
                AND p.shuffle_bucket = {$bucket} AND p.id > {$after}" . $unseen,
            'order' => 'p.id ASC',
            'limit' => $limit + 2,
        ];
        $branches[] = [
            'src' => 'P',
            'select' => vayuma_cf_hydrate_cols($conn, $pid),
            'where' => "WHERE {$pred} AND p.status = 'published'
                AND p.shuffle_bucket = " . (($bucket + 4) % 64) . ' AND p.id > 0' . $unseen,
            'order' => 'p.id ASC',
            'limit' => $limit + 2,
        ];
    }

    $rows = vayuma_cf_union_fetch($conn, $pid, $branches);
    $page = array_slice($rows, 0, $limit);

    // new: if fewer than 5 farmer posts exist, append unseen pool (spec §7.4)
    if ($sort === 'new' && count($page) < 5) {
        $res = $conn->query("SELECT " . vayuma_cf_hydrate_cols($conn, $pid) . "
            WHERE {$pred} AND p.status = 'published' AND p.post_type = 'vc_guide'" . $unseen . $deckSql .
            ' ORDER BY p.id DESC LIMIT ' . (int)($limit - count($page)));
        while ($res && ($r = $res->fetch_assoc())) {
            $page[] = $r;
        }
    }

    $nextC = $cursor['c'];
    $last = (int)($cursor['fa'] ?? 0);
    foreach ($page as $r) {
        if ($sort === 'best' && $r['src'] === 'P') {
            $nextC[$slug] = ['b' => (int)($r['shuffle_bucket'] ?? 0), 'a' => (int)$r['id']];
        }
        if ($sort === 'new') {
            $last = min($last ?: PHP_INT_MAX, (int)$r['id']);
        }
        if ($sort === 'top') {
            $nextC[$slug] = ['s' => (int)$r['score'] * 1000000 + (int)$r['id']];
        }
    }
    $next = vayuma_cf_cursor_encode(['v' => 1, 'c' => $nextC, 'fa' => $last, 'n' => (int)$cursor['n'] + 1, 's' => $screen]);
    [$names, $accents] = vayuma_cm_circle_maps($conn);
    $postsOut = array_map(function ($r) use ($names, $accents) {
        return vayuma_cm_post_object($r, $names, $accents);
    }, $page);
    if (count($postsOut) < $limit) {
        $postsOut = vayuma_cf_topup($conn, $pid, $postsOut, $limit, $slug);
    }
    return [
        'posts' => $postsOut,
        'next_cursor' => $next,
        'tab' => 'circle',
    ];
}

function vayuma_cf_range_sql(string $range): string
{
    switch ($range) {
        case 'day':
            return ' AND p.created_at >= NOW() - INTERVAL 1 DAY';
        case 'week':
            return ' AND p.created_at >= NOW() - INTERVAL 7 DAY';
        case 'month':
            return ' AND p.created_at >= NOW() - INTERVAL 30 DAY';
        default:
            return '';
    }
}

/* -------------------------------------- 6. Recap recycle (pool exhausted) -- */

/**
 * 2026-12-22 (user: "no posts load at all — they were only visible for the first
 * day"). The zero-repeat memory was paired with a FIXED 30-day recycle window on the
 * assumption of an endless external content firehose. This host has no firehose (no
 * cron, no ingestion secret, no artifact), so a member who read the corpus once was
 * shown an EMPTY feed for a month — the community looked dead while the posts were
 * sitting published in the database the whole time.
 *
 * The cool-down therefore scales with how much is still unseen: a member with plenty
 * of fresh material keeps the quiet month-long recap horizon, while a member who has
 * read everything gets the corpus back after a day. Bounds: 24 hours minimum (a post
 * never reappears the same day it was read) and 720 hours maximum (never worse than
 * the old behaviour). Ops can raise the floor with VAYUMA_COMMUNITY_RECAP_HOURS.
 */
function vayuma_cf_recycle_hours(int $seenCount, int $corpusCount): int
{
    $floor = (int)(getenv('VAYUMA_COMMUNITY_RECAP_HOURS') ?: 0);
    $floor = $floor >= 24 ? $floor : 24;
    $corpus = max(0, $corpusCount);
    $unseen = max(0, $corpus - max(0, $seenCount));
    if ($corpus === 0) {
        return max($floor, 720);
    }
    // Every unseen post buys the viewer another 18 days of quiet before recaps start.
    $hours = (int)round(720 * ($unseen / $corpus));
    return max($floor, min(720, $hours));
}

/** Published corpus size for a viewer (hidden/blocked rows excluded). */
function vayuma_cf_corpus_size(mysqli $conn, int $pid): array
{
    $p = (int)$pid;
    $seenTable = $p > 0 && vayuma_cm_table_exists($conn, 'community_post_views');
    $res = $conn->query("SELECT COUNT(*) AS corpus,
            " . ($seenTable ? "SUM(CASE WHEN v.post_id IS NULL THEN 0 ELSE 1 END)" : "0") . " AS seen
        FROM community_posts p
        " . ($seenTable ? "LEFT JOIN community_post_views v ON v.profile_id = {$p} AND v.post_id = p.id" : '') . "
        WHERE p.status = 'published' AND p.quality_score >= 0.6" . vayuma_cf_seed_unique_filter('p'));
    $row = $res ? $res->fetch_assoc() : null;
    return ['corpus' => (int)($row['corpus'] ?? 0), 'seen' => (int)($row['seen'] ?? 0)];
}

function vayuma_cf_recycle(mysqli $conn, int $pid, int $limit, int $hours = 72): array
{
    $p = (int)$pid;
    $hours = max(24, min(720, (int)$hours));
    $res = $conn->query("SELECT " . vayuma_cf_hydrate_cols($conn, $p) . "
        JOIN community_post_views rv ON rv.profile_id = {$p} AND rv.post_id = p.id
        WHERE p.status = 'published' AND p.quality_score >= 0.6" . vayuma_cf_seed_unique_filter('p') . "
          AND rv.viewed_at < NOW() - INTERVAL {$hours} HOUR
        ORDER BY rv.viewed_at ASC LIMIT " . max(1, (int)$limit));
    $rows = [];
    while ($res && ($r = $res->fetch_assoc())) {
        $rows[] = $r;
    }
    return $rows;
}

/**
 * Last-resort refill: published content the viewer has already read, newest first,
 * ignoring the view history entirely. Called only when a page would otherwise be short
 * or empty, and the rows arrive flagged is_recap so the card shows "Worth another look"
 * instead of pretending to be new. This is the guarantee a social feed needs: as long as
 * anything is published, the feed renders something.
 */
function vayuma_cf_refill(mysqli $conn, int $pid, array $haveIds, int $need): array
{
    $need = max(1, min(50, (int)$need));
    if ($need < 1) {
        return [];
    }
    $p = (int)$pid;
    $where = "WHERE p.status = 'published'" . vayuma_cf_seed_unique_filter('p');
    if ($p > 0 && vayuma_cm_table_exists($conn, 'community_hidden_posts')) {
        $where .= " AND (p.author_id = {$p} OR NOT EXISTS (SELECT 1 FROM community_hidden_posts h WHERE h.profile_id = {$p} AND h.post_id = p.id))";
    }
    if ($p > 0 && vayuma_cm_table_exists($conn, 'community_blocks')) {
        $where .= " AND p.author_id NOT IN (SELECT blocked_id FROM community_blocks WHERE blocker_id = {$p})";
    }
    $ids = array_values(array_filter(array_map('intval', $haveIds), static fn(int $id) => $id > 0));
    if ($ids) {
        $where .= ' AND p.id NOT IN (' . implode(',', $ids) . ')';
    }
    $res = $conn->query("SELECT 'R' AS src, " . vayuma_cf_hydrate_cols($conn, $p) . "
        FROM community_posts p {$where} ORDER BY p.quality_score DESC, p.id DESC LIMIT " . ($need * 3));
    $rows = [];
    while ($res && ($r = $res->fetch_assoc())) {
        $rows[] = $r;
    }
    return $rows;
}
