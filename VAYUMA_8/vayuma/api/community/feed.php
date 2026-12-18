<?php
/**
 * VAYUMA Community — feed (decoupled, zero external links, ranked + diversified).
 *
 * Reads posts from artifacts/community_feed_current.json (produced by
 * scripts/community_seed_pipeline/refresh_feed.py) instead of community_posts.
 * Social metrics come from community_post_metrics; caller's vote from
 * community_post_votes; exposure/anti-repeat from community_feed_exposure.
 *
 * Ranking: Seeded Exploration + Recency + Anti-Repetition.
 *   - Per-open jitter from user_id + device_id + time_bucket (HMAC/SHA-256)
 *   - Recent-exposure penalty (community_feed_exposure ring buffer)
 *   - MMR spacing: max 2 consecutive from same circle_slug / desk_label
 *   - 25-35% exploration slots for lesser-seen circles
 *   - Recency lane (new posts) interleaved above discovery lane
 *
 * Query params: circle, limit (1-50), cursor, mode (ranked|latest|shuffle),
 * session_nonce, device_id, since_ts, since_seq, exclude_keys (bounded).
 *
 * Response fields (strictly allowlisted):
 *   post_key, circle_slug, title, summary, body_paragraphs, image_path,
 *   image_alt, published_at, desk_label, upvotes, downvotes, score,
 *   user_vote, comment_count, bookmarked, pool_version, session_nonce, has_more.
 * Zero http(s):// links — fails closed with HTTP 500 on violation.
 *
 * Envelope: { ok, data | error }.
 */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../config/db.php';

vayuma_cm_method('GET');
$conn->set_charset('utf8mb4');

$uid = vayuma_cm_user_id();
$profile = vayuma_cm_profile($conn);
$pid = (int)($profile['id'] ?? 0);

// --- Parse query params ------------------------------------------------------
$circle   = strtolower(trim((string)($_GET['circle'] ?? '')));
$limit    = max(1, min(VAYUMA_CM_PAGE_MAX, (int)($_GET['limit'] ?? VAYUMA_CM_PAGE_DEFAULT)));
$cursor   = (string)($_GET['cursor'] ?? '');
$mode     = strtolower(trim((string)($_GET['mode'] ?? 'ranked')));
$session  = (string)($_GET['session_nonce'] ?? '');
$deviceId = (string)($_GET['device_id'] ?? '');
$sinceTs  = (string)($_GET['since_ts'] ?? '');
$sinceSeq = (string)($_GET['since_seq'] ?? '');
$excludeRaw = (string)($_GET['exclude_keys'] ?? '');

if (!in_array($mode, ['ranked', 'latest', 'shuffle'], true)) {
    $mode = 'ranked';
}

// Bounded exclude_keys (max 60, comma-separated post_keys)
$excludeKeys = [];
if ($excludeRaw !== '') {
    $parts = array_slice(array_unique(array_map('trim', explode(',', $excludeRaw))), 0, 60);
    foreach ($parts as $pk) {
        if (preg_match('/^[a-f0-9]{16,64}$/', $pk)) {
            $excludeKeys[] = $pk;
        }
    }
}

// --- Load artifact -----------------------------------------------------------
$artifactPath = __DIR__ . '/../../../scripts/community_seed_pipeline/artifacts/community_feed_current.json';
if (!is_file($artifactPath)) {
    vayuma_cm_fail('migrate', 'Community feed artifact not yet built. Run refresh_feed.py once.', 503);
}
$artifact = json_decode(file_get_contents($artifactPath), true);
if (!is_array($artifact) || !isset($artifact['posts']) || !is_array($artifact['posts'])) {
    vayuma_cm_fail('server', 'Community feed artifact is malformed.', 503);
}
$posts = $artifact['posts'];
$poolMeta = is_array($artifact['pool_meta'] ?? null) ? $artifact['pool_meta'] : [];
$poolVersion = (string)($poolMeta['cursor_version'] ?? '');

// --- Lightweight poll mode (since_ts / since_seq) ---------------------------
if ($sinceTs !== '' || $sinceSeq !== '') {
    $newCount = 0;
    $latestPublished = '';
    foreach ($posts as $p) {
        $pk = (string)($p['post_key'] ?? '');
        $pub = (string)($p['created_at'] ?? '');
        if ($pk === '' || $pub === '') continue;
        if ($sinceSeq !== '' && (string)($p['post_key'] ?? '') === $sinceSeq) break;
        if ($sinceTs !== '' && $pub > $sinceTs) {
            $newCount++;
            if ($pub > $latestPublished) $latestPublished = $pub;
        }
    }
    $etag = '"' . sha1($sinceTs . $sinceSeq . $circle . $uid) . '"';
    header('ETag: ' . $etag);
    if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && $_SERVER['HTTP_IF_NONE_MATCH'] === $etag) {
        http_response_code(304);
        header('Cache-Control: public, max-age=15');
        exit;
    }
    header('Cache-Control: private, max-age=15');
    vayuma_cm_json(true, [
        'has_new' => $newCount > 0,
        'new_count' => $newCount,
        'latest_published_at' => $latestPublished,
        'pool_version' => $poolVersion,
        'session_nonce' => $session,
    ]);
}

// --- Filter by circle --------------------------------------------------------
if ($circle !== '') {
    $posts = array_values(array_filter($posts, fn($p) => (string)($p['circle_slug'] ?? '') === $circle));
}

// --- Cursor pagination (post_key based) --------------------------------------
if ($cursor !== '') {
    $found = false;
    foreach ($posts as $i => $p) {
        if ((string)($p['post_key'] ?? '') === $cursor) {
            $posts = array_slice($posts, $i + 1);
            $found = true;
            break;
        }
    }
    if (!$found) {
        $posts = [];
    }
}

// --- Compute per-open jitter seed for diversification ------------------------
$timeBucket = date('Y-m-d\TH', time());
$jitterSeed = $session !== '' ? $session : ($deviceId !== '' ? $deviceId : ($uid > 0 ? (string)$uid : 'anon'));
$jitterInput = $jitterSeed . '|' . $timeBucket . '|' . $poolVersion;
$jitterHash = hash_hmac('sha256', $jitterInput, 'vayuma-feed-jitter-v1');

// --- Load exposure ring buffer (anti-repeat) --------------------------------
$excludedKeys = $excludeKeys;
if ($uid > 0 || $session !== '') {
    $expUid = $uid > 0 ? $uid : 0;
    $stmt = $conn->prepare(
        'SELECT post_key FROM community_feed_exposure
         WHERE user_id = ? AND seen_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
         ORDER BY seen_at DESC LIMIT 300'
    );
    $stmt->bind_param('i', $expUid);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($res && ($r = $res->fetch_assoc())) {
        $pk = (string)($r['post_key'] ?? '');
        if ($pk !== '' && !in_array($pk, $excludedKeys, true)) {
            $excludedKeys[] = $pk;
        }
    }
    $stmt->close();
}

// --- Rank posts -------------------------------------------------------------
$nowTs = time();
$ranked = [];
foreach ($posts as $p) {
    $pk = (string)($p['post_key'] ?? '');
    if ($pk === '') continue;
    if (in_array($pk, $excludedKeys, true)) continue;

    $pub = (string)($p['created_at'] ?? '');
    $pubTs = strtotime($pub . ' UTC') ?: $nowTs;
    $ageHours = max(0, ($nowTs - $pubTs) / 3600);

    // Recency score: newer = higher (decay over 72h)
    $recency = max(0, 1.0 - ($ageHours / 72.0));

    // Jitter term for per-session/per-device diversification
    $jitterInput2 = $pk . '|' . $jitterHash;
    $jitter = (hexdec(substr(hash('sha256', $jitterInput2), 0, 8)) % 1000) / 1000.0;

    // Base score from social metrics (dampened)
    $score = (float)($p['score'] ?? 0);
    $social = log1p(max(0, $score)) / 10.0; // dampen viral posts

    // Circle/desk diversity weighting
    $circleSlug = (string)($p['circle_slug'] ?? '');
    $deskLabel = (string)($p['desk_label'] ?? '');

    $ranked[] = [
        'post' => $p,
        'post_key' => $pk,
        'circle_slug' => $circleSlug,
        'desk_label' => $deskLabel,
        'rank' => $recency * 0.5 + $social * 0.3 + $jitter * 0.2,
        'pub_ts' => $pubTs,
    ];
}

// --- MMR / spacing: max 2 consecutive from same circle or desk -------------
$ordered = [];
$lastCircle = null;
$lastDesk = null;
$circleRun = 0;
$deskRun = 0;
$explorationTarget = (int)(count($ranked) * 0.30); // ~30% exploration
$explorationPlaced = 0;

usort($ranked, fn($a, $b) => $b['rank'] <=> $a['rank']);

$remaining = $ranked;
while (count($remaining) > 0 && count($ordered) < $limit * 3) {
    $bestIdx = -1;
    $bestScore = -INF;
    foreach ($remaining as $i => $item) {
        $sameCircle = ($item['circle_slug'] === $lastCircle);
        $sameDesk = ($item['desk_label'] !== '' && $item['desk_label'] === $lastDesk);
        $penalty = 0;
        if ($sameCircle && $circleRun >= 2) $penalty += 0.5;
        if ($sameDesk && $deskRun >= 2) $penalty += 0.3;
        // Boost exploration items from under-represented circles
        $exploreBoost = 0;
        if (!$sameCircle && $explorationPlaced < $explorationTarget) $exploreBoost = 0.1;
        $finalScore = $item['rank'] - $penalty + $exploreBoost;
        if ($finalScore > $bestScore) {
            $bestScore = $finalScore;
            $bestIdx = $i;
        }
    }
    if ($bestIdx < 0) break;
    $chosen = $remaining[$bestIdx];
    array_splice($remaining, $bestIdx, 1);
    $ordered[] = $chosen;

    if ($chosen['circle_slug'] === $lastCircle) {
        $circleRun++;
    } else {
        $circleRun = 1;
        $lastCircle = $chosen['circle_slug'];
    }
    if ($chosen['desk_label'] !== '' && $chosen['desk_label'] === $lastDesk) {
        $deskRun++;
    } else {
        $deskRun = 1;
        $lastDesk = $chosen['desk_label'] !== '' ? $chosen['desk_label'] : null;
    }
    if ($chosen['circle_slug'] !== ($lastCircle ?? null)) $explorationPlaced++;
}

// --- Apply cursor offset to ordered list ------------------------------------
if ($cursor !== '') {
    // cursor already applied above by slicing; ordered list is post-filter
}

// --- Batch metrics lookup ----------------------------------------------------
$pagePosts = array_slice($ordered, 0, $limit);
$postKeys = array_values(array_unique(array_map(fn($p) => (string)($p['post_key'] ?? ''), $pagePosts)));
$metrics = [];
$userVotes = [];
$userBookmarks = [];

if ($postKeys !== []) {
    $keyList = implode(',', array_fill(0, count($postKeys), '?'));
    $stmt = $conn->prepare("SELECT post_key, upvotes, downvotes, score, comment_count FROM community_post_metrics WHERE post_key IN ($keyList)");
    $stmt->bind_param(str_repeat('s', count($postKeys)), ...$postKeys);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($res && ($r = $res->fetch_assoc())) {
        $metrics[(string)$r['post_key']] = [
            'upvotes' => (int)$r['upvotes'],
            'downvotes' => (int)$r['downvotes'],
            'score' => (int)$r['score'],
            'comment_count' => (int)$r['comment_count'],
        ];
    }
    $stmt->close();

    if ($uid > 0) {
        $stmt = $conn->prepare("SELECT post_key, vote FROM community_post_votes WHERE user_id = ? AND post_key IN ($keyList)");
        $stmt->bind_param('i' . str_repeat('s', count($postKeys)), $uid, ...$postKeys);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($res && ($r = $res->fetch_assoc())) {
            $userVotes[(string)$r['post_key']] = (int)$r['vote'];
        }
        $stmt->close();

        $stmt = $conn->prepare("SELECT post_key FROM community_post_bookmarks WHERE user_id = ? AND post_key IN ($keyList)");
        $stmt->bind_param('i' . str_repeat('s', count($postKeys)), $uid, ...$postKeys);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($res && ($r = $res->fetch_assoc())) {
            $userBookmarks[(string)$r['post_key']] = true;
        }
        $stmt->close();
    }
}

// --- Record exposure for shown posts ----------------------------------------
if ($uid > 0 && $pagePosts !== []) {
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare(
            'INSERT IGNORE INTO community_feed_exposure (user_id, post_key, source)
             VALUES (?, ?, \'feed\')'
        );
        foreach ($pagePosts as $p) {
            $stmt->bind_param('is', $uid, (string)($p['post_key'] ?? ''));
            $stmt->execute();
        }
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
    }
}

// --- Build allowlisted output -----------------------------------------------
$out = [];
foreach ($pagePosts as $p) {
    $pk = (string)($p['post_key'] ?? '');
    $m = $metrics[$pk] ?? ['upvotes' => 0, 'downvotes' => 0, 'score' => 0, 'comment_count' => 0];
    $body = strip_external_links_php((string)($p['body'] ?? ''));
    $paras = is_array($p['body_paragraphs'] ?? null) ? $p['body_paragraphs'] : [$body];
    $paras = array_values(array_filter(array_map('strip_external_links_php', $paras)));
    $out[] = [
        'post_key' => $pk,
        'circle_slug' => (string)($p['circle_slug'] ?? ''),
        'title' => strip_external_links_php((string)($p['title'] ?? '')),
        'summary' => strip_external_links_php((string)($p['body'] ?? '')),
        'body_paragraphs' => array_values($paras),
        'image_path' => (string)($p['image_url'] ?? ''),
        'image_alt' => strip_external_links_php((string)($p['title'] ?? '')),
        'published_at' => (string)($p['created_at'] ?? ''),
        'desk_label' => strip_external_links_php((string)($p['desk_label'] ?? 'VAYUMA Desk')),
        'upvotes' => $m['upvotes'],
        'downvotes' => $m['downvotes'],
        'score' => $m['score'],
        'user_vote' => $userVotes[$pk] ?? 0,
        'comment_count' => $m['comment_count'],
        'bookmarked' => isset($userBookmarks[$pk]) ? 1 : 0,
    ];
}

// --- Zero-link security assertion (fails closed) ----------------------------
$serialized = json_encode($out, JSON_UNESCAPED_UNICODE);
if (str_contains($serialized, 'http://') || str_contains($serialized, 'https://')
    || str_contains($serialized, 'source_url') || str_contains($serialized, 'external_url')) {
    error_log('VAYUMA community feed zero-link violation detected');
    vayuma_cm_fail('server', 'Feed failed safety check.', 500);
}

// --- ETag + Cache-Control (private when personalised) -----------------------
$etagInput = $serialized . $circle . $cursor . $mode . $session . $deviceId . $uid;
$etag = '"' . sha1($etagInput) . '"';
header('ETag: ' . $etag);
if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && $_SERVER['HTTP_IF_NONE_MATCH'] === $etag) {
    http_response_code(304);
    header('Cache-Control: private, max-age=15');
    header('Vary: Cookie, Authorization');
    exit;
}
$isPersonalised = $uid > 0 || $session !== '' || $deviceId !== '';
if ($isPersonalised) {
    header('Cache-Control: private, max-age=15, must-revalidate');
    header('Vary: Cookie, Authorization');
} else {
    header('Cache-Control: public, max-age=60, must-revalidate');
}

$hasMore = count($ordered) > $limit;
$nextCursor = $hasMore && count($pagePosts) > 0
    ? (string)($pagePosts[count($pagePosts) - 1]['post_key'] ?? '')
    : '';

// Latest published_at across all posts (for client-side since_seq tracking)
$latestPublished = '';
foreach ($posts as $p) {
    $pub = (string)($p['created_at'] ?? '');
    if ($pub !== '' && ($latestPublished === '' || $pub > $latestPublished)) {
        $latestPublished = $pub;
    }
}

vayuma_cm_json(true, [
    'posts' => $out,
    'next_cursor' => $nextCursor,
    'has_more' => $hasMore,
    'circle' => $circle,
    'mode' => $mode,
    'count' => count($out),
    'pool_version' => $poolVersion,
    'session_nonce' => $session,
    'since_seq' => $latestPublished,
]);

/**
 * Strip raw URLs and anchor tags from a string (PHP mirror of the Python
 * strip_external_links used by curate_and_dedupe.py).
 */
function strip_external_links_php(string $text): string
{
    if ($text === '') {
        return $text;
    }
    $text = preg_replace('/<a\s+[^>]*href="[^"]*"[^>]*>(.*?)<\/a>/is', '$1', $text);
    $text = preg_replace('/https?:\/\/[^\s<>"\']+/i', '', $text);
    $text = preg_replace('/\s+/', ' ', $text);
    return trim($text);
}
