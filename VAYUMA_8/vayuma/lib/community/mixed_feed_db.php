<?php
/**
 * Database layer for the mixed Community feed. Requires Feed.php (for the archive
 * visibility filters and hydrate columns) and core.php (post objects, circle maps).
 *
 * Every value that enters SQL is validated first (times, integer ids, external ids,
 * circle slugs, geography keys). Keyset positions are compared with the same key
 * strings as mixed_feed.php, so the database order and the PHP merge order agree.
 *
 * NOT verified against a live TiDB. See docs/community_mixed_feed_architecture.md.
 */
declare(strict_types=1);

require_once __DIR__ . '/mixed_feed.php';
require_once __DIR__ . '/research_feed.php';

/** Does a column exist (guards the research geography columns on un-migrated databases)? */
function vayuma_mf_column_exists(mysqli $conn, string $table, string $column): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1');
    if (!$stmt) return false;
    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $res = $stmt->get_result();
    $found = $res && $res->fetch_row() !== null;
    $stmt->close();
    return $found;
}

/** SQL list of Kenya county keys (letters only, lowercase), matching vayuma_mf_county_key(). */
function vayuma_mf_kenya_sql_keys(mysqli $conn): string
{
    $keys = array_map(static fn(string $c): string => "'" . $conn->real_escape_string(vayuma_mf_county_key($c)) . "'", VAYUMA_MF_KENYA_COUNTIES);
    $keys[] = "'allkenya'";
    $keys[] = "'kenya'";
    return implode(',', $keys);
}

/** Lowercase letters-only SQL expression mirroring vayuma_mf_county_key() for common punctuation. */
const VAYUMA_MF_SQL_COUNTY_KEY = "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(IFNULL(p.county_tag,''),' ',''),'''',''),'-',''),'.',''))";

function vayuma_mf_circle_to_category(string $circle): ?string
{
    $map = array_flip(VAYUMA_MF_RESEARCH_CIRCLE);
    return $map[$circle] ?? null;
}

/**
 * Farmer-post candidates.
 *   mode 'chrono'   : approved-visibility posts, keyset on (created_at, id) descending.
 *   mode 'fallback' : chrono rows EXCLUDING engaged posts inside the trending window
 *                     (those belong to the trending pool), so no post appears twice.
 *   mode 'trend'    : engaged, published posts inside the window, bounded pool.
 * @return list<array{key:string,time:string,id_key:string,score:int,comment_count:int,status:string,raw:array}>
 */
function vayuma_mf_user_rows(mysqli $conn, int $pid, string $mode, ?string $after, int $take, string $circle, string $geo, int $asOfTs, string $tab = 'foryou', string $county = ''): array
{
    $take = max(1, min(VAYUMA_MF_TREND_POOL, $take));
    $circleArg = $circle !== '' ? $circle : null;
    if ($tab === 'me' && $pid <= 0) return [];
    $where = vayuma_cf_archive_where($conn, $pid, $circleArg, '', '', $tab === 'following');
    if ($tab === 'me') {
        // Own posts, including pending ones (archive_where already admits the author's own pending posts).
        $where .= " AND p.author_id = {$pid}";
    }
    if ($county !== '') {
        $where .= ' AND ' . VAYUMA_MF_SQL_COUNTY_KEY . " = '" . $conn->real_escape_string(vayuma_mf_county_key($county)) . "'";
    }
    $windowStart = gmdate('Y-m-d H:i:s', $asOfTs - VAYUMA_MF_TREND_WINDOW_SECONDS);
    $asOf = gmdate('Y-m-d H:i:s', $asOfTs);
    if ($geo === 'kenya') {
        $where .= ' AND ' . VAYUMA_MF_SQL_COUNTY_KEY . ' IN (' . vayuma_mf_kenya_sql_keys($conn) . ')';
    }
    if ($mode === 'trend') {
        $where .= " AND p.status = 'published' AND p.created_at >= '{$windowStart}' AND p.created_at <= '{$asOf}'"
            . ' AND (p.score > 0 OR p.comment_count > 0)';
        $order = 'p.score DESC, p.comment_count DESC, p.id DESC';
        $limit = VAYUMA_MF_TREND_POOL;
    } else {
        if ($mode === 'fallback') {
            $where .= " AND NOT (p.created_at >= '{$windowStart}' AND (p.score > 0 OR p.comment_count > 0))";
        }
        if ($after !== null) {
            $time = substr($after, 0, 19);
            // Defence in depth: the builder must not rely on the cursor decoder for SQL safety.
            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $time) !== 1) return [];
            $id = (int)substr($after, strrpos($after, '|') + 1);
            $where .= " AND (p.created_at < '{$time}' OR (p.created_at = '{$time}' AND p.id < {$id}))";
        }
        $order = 'p.created_at DESC, p.id DESC';
        $limit = $take;
    }
    $res = $conn->query("SELECT 'P' AS src, " . vayuma_cf_hydrate_cols($conn, $pid) . " {$where} ORDER BY {$order} LIMIT " . $limit);
    if (!$res) throw new RuntimeException('Community mixed feed query failed');
    $out = [];
    while ($row = $res->fetch_assoc()) {
        $time = vayuma_mf_time_key((string)($row['created_at'] ?? ''));
        $id = (int)($row['id'] ?? 0);
        if ($time === '' || $id <= 0) continue;
        $out[] = [
            'key' => vayuma_mf_user_key($time, $id), 'time' => $time,
            'id_key' => str_pad((string)$id, 20, '0', STR_PAD_LEFT),
            'score' => (int)($row['score'] ?? 0), 'comment_count' => (int)($row['comment_count'] ?? 0),
            'status' => (string)($row['status'] ?? ''), 'raw' => $row,
        ];
    }
    $res->free();
    return $out;
}

/**
 * Research candidates: approved, terms-reviewed, eligible, keyset on
 * (COALESCE(published_at, harvested_at), external_id) descending. Research rows never
 * enter the trending pool (no stored engagement). Geography filters apply only when
 * the migration added the columns and the verified value says Kenya.
 * @return list<array{key:string,time:string,id_key:string,row:array}>
 */
function vayuma_mf_research_rows(mysqli $conn, ?string $after, int $take, string $circle, string $geo, string $county = ''): array
{
    if (!vayuma_cm_table_exists($conn, 'community_research_sources')) return [];
    $take = max(1, min(50, $take));
    // The research SELECT names the policy-migration columns (image_attribution, image_licence,
    // image_kind). Until 2026_12_30_community_research_policy.sql is applied they do not exist, and
    // the query would fail the whole mixed feed. Return no research rows instead, so farmer posts
    // still serve. This is graceful degradation, not a substitute for applying the migration.
    if (!vayuma_mf_column_exists($conn, 'community_research_sources', 'image_attribution')) return [];
    $hasGeo = vayuma_mf_column_exists($conn, 'community_research_sources', 'geo_verification');
    if (($geo === 'kenya' || $county !== '') && !$hasGeo) return [];   // no verified geography stored: nothing qualifies
    $geoCols = $hasGeo
        ? 'geo_country_code, geo_county, geo_verification'
        : 'NULL AS geo_country_code, NULL AS geo_county, NULL AS geo_verification';
    $ts = 'COALESCE(published_at, harvested_at)';
    $where = "WHERE editorial_status = 'approved' AND source_terms_status = 'reviewed_allowed'
        AND image_rights_status IN ('verified_reusable','not_provided') AND public_feed_eligible = 1";
    if ($circle !== '') {
        // A research post belongs to the circle its category maps to (VAYUMA_MF_RESEARCH_CIRCLE),
        // and to 'general' when the category is unmapped. Groups (crops, livestock) are lists.
        $slugs = array_values(array_filter(array_map('trim', explode(',', $circle)), 'strlen'));
        $knownCategories = array_keys(VAYUMA_MF_RESEARCH_CIRCLE);
        $included = [];
        foreach ($knownCategories as $cat) {
            if (in_array(VAYUMA_MF_RESEARCH_CIRCLE[$cat], $slugs, true)) $included[] = $cat;
        }
        $includeGeneral = in_array('general', $slugs, true);
        if ($included === [] && !$includeGeneral) return [];
        $quoted = static fn(array $xs): string => implode(',', array_map(
            static fn(string $x): string => "'" . $conn->real_escape_string($x) . "'", $xs));
        if ($includeGeneral) {
            $known = $included !== [] ? "category IN ({$quoted($included)}) OR " : '';
            $where .= " AND ({$known}category NOT IN ({$quoted($knownCategories)}))";
        } else {
            $where .= " AND category IN ({$quoted($included)})";
        }
    }
    if ($geo === 'kenya' || $county !== '') {
        $where .= " AND geo_country_code = 'KE' AND geo_verification = 'verified'";
    }
    if ($county !== '') {
        // $county is a canonical name from VAYUMA_MF_KENYA_COUNTIES (vayuma_mf_county_from_param).
        $where .= " AND geo_county = '" . $conn->real_escape_string($county) . "'";
    }
    if ($after !== null) {
        $time = substr($after, 0, 19);
        $eid = substr($after, strrpos($after, '|') + 1);
        // Defence in depth: validate both parts here before they reach SQL.
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $time) !== 1) return [];
        if (!vayuma_mf_valid_external_id($eid)) return [];
        $where .= " AND ({$ts} < '{$time}' OR ({$ts} = '{$time}' AND external_id < '{$eid}'))";
    }
    $sql = "SELECT external_id, source_name, source_url, title, excerpt, published_at, harvested_at, category,
            content_format, source_image_url, image_rights_status, image_width, image_height,
            image_attribution, image_licence, image_kind, {$geoCols}
            FROM community_research_sources {$where}
            ORDER BY {$ts} DESC, external_id DESC LIMIT {$take}";
    $res = $conn->query($sql);
    if (!$res) throw new RuntimeException('Community research query failed');
    $out = [];
    while ($row = $res->fetch_assoc()) {
        $time = vayuma_mf_time_key((string)($row['published_at'] ?: $row['harvested_at']));
        $eid = (string)($row['external_id'] ?? '');
        if ($time === '' || !vayuma_mf_valid_external_id($eid)) continue;
        $out[] = ['key' => vayuma_mf_research_key($time, $eid), 'time' => $time, 'id_key' => $eid, 'row' => $row];
    }
    $res->free();
    return $out;
}

/**
 * Build one mixed page. Returns null when the cursor is invalid for this filter context.
 * Output posts use the existing farmer post object and the canonical research contract.
 *
 * @param array{sort:string,geo:string,circle:string,tab:string} $params
 * @param array<string, array{hosts: list<string>, grants: list<array>}> $grants
 * @return array{posts:list<array>, next_cursor:string, has_more:bool, mode:string}|null
 */
function vayuma_mf_build_page(mysqli $conn, int $pid, array $params, ?string $cursorRaw, int $limit, array $grants, callable $displayTime, int $nowTs, bool $researchEnabled = true): ?array
{
    $ctx = vayuma_mf_context($params);
    $sort = $params['sort'] === 'trending' ? 'trend' : 'chrono';
    $limit = max(1, min(50, $limit));
    $take = $limit + 1;     // one lookahead row per side reveals "more" exactly
    $state = ['pu' => null, 'pr' => null, 'phase' => $sort === 'trend' ? 'trend' : 'chrono', 'tk' => null, 'as' => 0];
    $asOf = $nowTs;
    if ($cursorRaw !== null && $cursorRaw !== '') {
        $decoded = vayuma_mf_cursor_decode($cursorRaw, $ctx);
        if ($decoded === null) return null;
        if (($decoded['m'] === 'trend') !== ($sort === 'trend')) return null;
        $state = ['pu' => $decoded['pu'], 'pr' => $decoded['pr'], 'phase' => $decoded['phase'], 'tk' => $decoded['tk'], 'as' => $decoded['as']];
        if ($sort === 'trend') $asOf = $decoded['as'];
    }
    $circle = $params['circle'];
    $geo = $params['geo'];
    $tab = (string)($params['tab'] ?? 'foryou');
    $county = (string)($params['county'] ?? '');
    // Research appears on For You only; personal tabs are farmer-only (see vayuma_mf_research_enabled_for_tab).
    $researchOn = $researchEnabled && vayuma_mf_research_enabled_for_tab($tab);
    [$names, $accents] = vayuma_cm_circle_maps($conn);
    $toPost = static function (array $item) use ($names, $accents, $grants, $displayTime): array {
        if (($item['src'] ?? '') === 'R') {
            $post = vayuma_cm_research_db_post_from_row($item['row'], 0, $grants, $displayTime);
            return $post;
        }
        return vayuma_cm_post_object($item['raw'], $names, $accents);
    };

    if ($sort === 'chrono') {
        $user = vayuma_mf_user_rows($conn, $pid, 'chrono', $state['pu'], $take, $circle, $geo, $nowTs, $tab, $county);
        $research = $researchOn ? vayuma_mf_research_rows($conn, $state['pr'], $take, $circle, $geo, $county) : [];
        $page = vayuma_mf_merge_chronological(
            array_map(static fn($r) => $r, $user), array_map(static fn($r) => ['key' => $r['key'], 'row' => $r['row'], 'time' => $r['time'], 'id_key' => $r['id_key']], $research),
            $state['pu'], $state['pr'], $limit
        );
        $next = ['pu' => $page['last_user'], 'pr' => $page['last_research'], 'phase' => 'chrono', 'tk' => null, 'as' => 0];
        $posts = array_map($toPost, $page['items']);
        return ['posts' => $posts, 'next_cursor' => $page['more'] ? vayuma_mf_encode_state($ctx, 'chrono', $next) : '',
            'has_more' => $page['more'], 'mode' => 'chrono'];
    }

    // Trending: the pool is fixed to $asOf (stored in the cursor), so continuation is stable.
    $trendRows = vayuma_mf_user_rows($conn, $pid, 'trend', null, VAYUMA_MF_TREND_POOL, $circle, $geo, $asOf, $tab, $county);
    $fallbackUser = vayuma_mf_user_rows($conn, $pid, 'fallback', $state['phase'] === 'fallback' ? $state['pu'] : null, $take, $circle, $geo, $asOf, $tab, $county);
    $fallbackResearch = $researchOn ? vayuma_mf_research_rows($conn, $state['phase'] === 'fallback' ? $state['pr'] : null, $take, $circle, $geo, $county) : [];
    $trendInput = array_map(static fn($r) => ['time' => $r['time'], 'id_key' => $r['id_key'], 'score' => $r['score'],
        'comment_count' => $r['comment_count'], 'status' => $r['status'], 'key' => $r['key'], 'raw' => $r['raw'], 'src' => 'P'], $trendRows);
    $chronoUser = array_map(static fn($r) => ['key' => $r['key'], 'time' => $r['time'], 'id_key' => $r['id_key'], 'raw' => $r['raw']], $fallbackUser);
    $chronoResearch = array_map(static fn($r) => ['key' => $r['key'], 'time' => $r['time'], 'id_key' => $r['id_key'], 'row' => $r['row']], $fallbackResearch);
    $page = vayuma_mf_trending_page($trendInput, $asOf, $state['tk'], $state['phase'], $state['pu'], $state['pr'],
        ['user' => $chronoUser, 'research' => $chronoResearch], $limit);
    $posts = [];
    foreach ($page['items'] as $item) {
        $post = $toPost($item);
        $post['ranking'] = (string)$item['ranking'];
        $posts[] = $post;
    }
    $next = ['pu' => $page['pu'], 'pr' => $page['pr'], 'phase' => $page['phase'], 'tk' => $page['tk'], 'as' => $asOf];
    return ['posts' => $posts, 'next_cursor' => $page['more'] ? vayuma_mf_encode_state($ctx, 'trend', $next) : '',
        'has_more' => $page['more'], 'mode' => 'trend'];
}

/** Assemble the cursor state and encode it. */
function vayuma_mf_encode_state(string $ctx, string $mode, array $s): string
{
    return vayuma_mf_cursor_encode([
        'c' => $ctx, 'm' => $mode, 'pu' => $s['pu'] ?? null, 'pr' => $s['pr'] ?? null,
        'phase' => $s['phase'] ?? 'chrono', 'tk' => $s['tk'] ?? null, 'as' => (int)($s['as'] ?? 0),
    ]);
}

/**
 * Engagement counts for farmer posts on one page, keyed by post_key (sprintf('%016x', id)).
 * Ids are integers from the page rows; only placeholders are interpolated into the SQL.
 *
 * @param list<int> $ids
 * @return array<string,array{upvotes:int,downvotes:int,score:int,comment_count:int}>
 */
function vayuma_mf_farmer_metrics(mysqli $conn, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
    if ($ids === []) return [];
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare("SELECT id, upvotes, downvotes, score, comment_count FROM community_posts WHERE id IN ({$marks})");
    if (!$stmt) return [];
    $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
    $stmt->execute();
    $res = $stmt->get_result();
    $out = [];
    while ($res && ($r = $res->fetch_assoc())) {
        $out[sprintf('%016x', (int)$r['id'])] = [
            'upvotes' => (int)$r['upvotes'], 'downvotes' => (int)$r['downvotes'],
            'score' => (int)$r['score'], 'comment_count' => (int)$r['comment_count'],
        ];
    }
    $stmt->close();
    return $out;
}

/**
 * post_key set of research posts the viewer hid (Not Interested). Empty when the hidden-posts
 * table has no post_key column yet (migration 023 not applied): the feed then shows research
 * as before rather than failing.
 *
 * @return array<string,bool>
 */
function vayuma_mf_hidden_research_keys(mysqli $conn, $profileId): array
{
    // community_hidden_posts.profile_id is BIGINT UNSIGNED: the id stays a validated decimal
    // string and is bound as 's' (never narrowed to a 32-bit int). Accepts int or string.
    $pid = trim((string)$profileId);
    if (!preg_match('/^[1-9][0-9]{0,19}$/D', $pid)) return [];
    if (!vayuma_mf_column_exists($conn, 'community_hidden_posts', 'post_key')) return [];
    $keys = [];
    $stmt = $conn->prepare('SELECT post_key FROM community_hidden_posts WHERE profile_id = ? AND post_key IS NOT NULL LIMIT 5000');
    if (!$stmt) return [];
    $stmt->bind_param('s', $pid);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($res && ($row = $res->fetch_assoc())) {
        $k = strtolower((string)($row['post_key'] ?? ''));
        if (preg_match('/^[a-f0-9]{16,64}$/D', $k) === 1) $keys[$k] = true;
    }
    $stmt->close();
    return $keys;
}
