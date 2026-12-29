<?php
/**
 * Pure logic for the mixed Community feed (farmer posts + verified research posts).
 *
 * No database, no network, so every rule here is tested directly
 * (tests/mixed_feed_tests.php). The SQL that feeds these functions lives in
 * mixed_feed_db.php. Architecture and contracts: docs/community_mixed_feed_architecture.md.
 *
 * Ordering contract (chronological, "new"):
 *   key = publication_time | source_rank | id_key
 *   publication_time: user posts created_at; research COALESCE(published_at, harvested_at)
 *   source_rank:      '1' farmer post, '0' research (farmer sorts first on equal times)
 *   id_key:           user id zero-padded to 20 digits; research external_id (64 hex)
 *   Ordering is descending by key, which is unique per record.
 *
 * Ordering contract (trending): descending by [trend_score, publication_time, id_key].
 */
declare(strict_types=1);

// For You merge rules (cursor dispatch) are pure too; the endpoint's For You branch uses them.
require_once __DIR__ . '/foryou_merge.php';

const VAYUMA_MF_CURSOR_VERSION = 1;
// Source rank in the ordering key. Descending order must put farmer posts first at an
// identical publication time, so farmer = '1' and research = '0'.
const VAYUMA_MF_RANK_FARMER = '1';
const VAYUMA_MF_RANK_RESEARCH = '0';
const VAYUMA_MF_CURSOR_MAX_BYTES = 1024;
const VAYUMA_MF_TREND_WINDOW_SECONDS = 1209600;   // 14 days
const VAYUMA_MF_TREND_POOL = 300;                 // bounded candidate pool per request
const VAYUMA_MF_TREND_GRAVITY = 1.5;              // decay exponent
const VAYUMA_MF_TREND_HOURS_OFFSET = 2.0;         // stops brand-new posts dividing by ~0

/** Kenya's 47 counties (Constitution of Kenya 2010, Schedule 4). Closed list. */
const VAYUMA_MF_KENYA_COUNTIES = [
    'Mombasa', 'Kwale', 'Kilifi', 'Tana River', 'Lamu', 'Taita Taveta', 'Garissa', 'Wajir', 'Mandera',
    'Marsabit', 'Isiolo', 'Meru', 'Tharaka-Nithi', 'Embu', 'Kitui', 'Machakos', 'Makueni', 'Nyandarua',
    'Nyeri', 'Kirinyaga', "Murang'a", 'Kiambu', 'Turkana', 'West Pokot', 'Samburu', 'Trans Nzoia',
    'Uasin Gishu', 'Elgeyo-Marakwet', 'Nandi', 'Baringo', 'Laikipia', 'Nakuru', 'Narok', 'Kajiado',
    'Kericho', 'Bomet', 'Kakamega', 'Vihiga', 'Bungoma', 'Busia', 'Siaya', 'Kisumu', 'Homa Bay',
    'Migori', 'Kisii', 'Nyamira', 'Nairobi',
];
/** Stored county_tag values that mean "national, Kenya-wide". */
const VAYUMA_MF_KENYA_NATIONAL_TAGS = ['all kenya', 'kenya'];

// ---------------------------------------------------------------------------
// Keys and ordering
// ---------------------------------------------------------------------------

/** Canonical 'Y-m-d H:i:s' UTC string, or '' when invalid. */
function vayuma_mf_time_key(mixed $value): string
{
    $s = trim((string)$value);
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $s) !== 1) return '';
    return $s;
}

/** Ordering key for a farmer post row. */
function vayuma_mf_user_key(string $time, int $id): string
{
    return $time . '|' . VAYUMA_MF_RANK_FARMER . '|' . str_pad((string)max(0, $id), 20, '0', STR_PAD_LEFT);
}

/** Ordering key for a research row. */
function vayuma_mf_research_key(string $time, string $externalId): string
{
    return $time . '|' . VAYUMA_MF_RANK_RESEARCH . '|' . $externalId;
}

/** Strict external_id shape (64 lowercase hex). Anything else is rejected. */
function vayuma_mf_valid_external_id(string $id): bool
{
    return preg_match('/^[a-f0-9]{64}$/D', $id) === 1;
}

/**
 * Merge two already-descending streams into one page of `$limit` items.
 *
 * Each input is a list of rows with 'key' (see above). Rows at or after the side's
 * continuation key are dropped first, so a stale or repeated page cannot re-emit
 * records. Returns the page and the last key taken from each side, which becomes
 * the continuation state. Lookahead is preserved by construction: only the rows
 * actually returned advance the cursor, so unreturned rows are offered again.
 *
 * @param list<array{key:string}> $user
 * @param list<array{key:string}> $research
 * @return array{items:list<array>, last_user:?string, last_research:?string, more:bool}
 */
function vayuma_mf_merge_chronological(array $user, array $research, ?string $afterUser, ?string $afterResearch, int $limit): array
{
    $limit = max(1, min(50, $limit));
    $u = array_values(array_filter($user, static fn($r) => $afterUser === null || strcmp($r['key'], $afterUser) < 0));
    $r = array_values(array_filter($research, static fn($r) => $afterResearch === null || strcmp($r['key'], $afterResearch) < 0));
    usort($u, static fn($a, $b) => strcmp($b['key'], $a['key']));
    usort($r, static fn($a, $b) => strcmp($b['key'], $a['key']));

    $items = [];
    $i = 0; $j = 0;
    $lastUser = null; $lastResearch = null;
    while (count($items) < $limit && ($i < count($u) || $j < count($r))) {
        $takeUser = $j >= count($r) || ($i < count($u) && strcmp($u[$i]['key'], $r[$j]['key']) > 0);
        if ($takeUser) {
            $items[] = $u[$i] + ['src' => 'P'];
            $lastUser = $u[$i]['key'];
            $i++;
        } else {
            $items[] = $r[$j] + ['src' => 'R'];
            $lastResearch = $r[$j]['key'];
            $j++;
        }
    }
    // More exists if any unreturned row remains on either side.
    $more = $i < count($u) || $j < count($r);
    return ['items' => $items, 'last_user' => $lastUser ?? $afterUser, 'last_research' => $lastResearch ?? $afterResearch, 'more' => $more];
}

// ---------------------------------------------------------------------------
// Cursor
// ---------------------------------------------------------------------------

/**
 * Filter context: every parameter that changes the result set. A cursor issued for
 * one context is rejected under any other, so filters cannot be swapped mid-scroll.
 *
 * @param array{sort:string, geo:string, circle:string, tab:string} $params
 */
function vayuma_mf_context(array $params): string
{
    $canon = [
        'sort' => (string)($params['sort'] ?? 'new'),
        'geo' => (string)($params['geo'] ?? ''),
        'circle' => (string)($params['circle'] ?? ''),
        'tab' => (string)($params['tab'] ?? 'foryou'),
        'county' => (string)($params['county'] ?? ''),
    ];
    return substr(hash('sha256', 'vayuma-mf|' . json_encode($canon, JSON_UNESCAPED_SLASHES)), 0, 32);
}

/** Encode a validated cursor state as an opaque, URL-safe string. */
function vayuma_mf_cursor_encode(array $state): string
{
    $state['v'] = VAYUMA_MF_CURSOR_VERSION;
    $json = json_encode($state, JSON_UNESCAPED_SLASHES);
    return rtrim(strtr(base64_encode((string)$json), '+/', '-_'), '=');
}

/**
 * Decode and STRICTLY validate a cursor. Returns null for anything unexpected:
 * wrong version, wrong filter context, bad types, bad key shapes or oversize input.
 * Callers return a 400 on null; they never trust a partially valid cursor.
 *
 * @return array{v:int,c:string,m:string,pu:?string,pr:?string,phase:string,tk:?array,as:int}|null
 */
function vayuma_mf_cursor_decode(string $raw, string $expectedContext): ?array
{
    if ($raw === '') {
        return null;
    }
    if (strlen($raw) > VAYUMA_MF_CURSOR_MAX_BYTES || preg_match('/^[A-Za-z0-9_-]+$/D', $raw) !== 1) return null;
    $json = base64_decode(strtr($raw, '-_', '+/'), true);
    if ($json === false) return null;
    $s = json_decode($json, true);
    if (!is_array($s) || ($s['v'] ?? null) !== VAYUMA_MF_CURSOR_VERSION) return null;
    if (!isset($s['c']) || !is_string($s['c']) || !hash_equals($expectedContext, $s['c'])) return null;
    $mode = $s['m'] ?? null;
    if (!in_array($mode, ['chrono', 'trend'], true)) return null;

    $pu = $s['pu'] ?? null;
    $pr = $s['pr'] ?? null;
    if ($pu !== null && (!is_string($pu) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\|1\|\d{1,20}$/D', $pu) !== 1)) return null;
    if ($pr !== null && (!is_string($pr) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\|0\|[a-f0-9]{64}$/D', $pr) !== 1)) return null;

    $phase = $s['phase'] ?? 'chrono';
    if (!in_array($phase, ['trend', 'fallback', 'chrono'], true)) return null;
    $tk = $s['tk'] ?? null;
    if ($tk !== null) {
        $numeric = is_int($tk[0] ?? null) || is_float($tk[0] ?? null);
        $valid = is_array($tk) && count($tk) === 3 && $numeric && is_finite((float)$tk[0])
            && is_string($tk[1]) && is_string($tk[2])
            && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $tk[1]) === 1
            && preg_match('/^\d{1,20}$/D', $tk[2]) === 1;
        if (!$valid) return null;
        $tk = [(float)$tk[0], $tk[1], $tk[2]];
    }
    $as = $s['as'] ?? 0;
    if (!is_int($as) || $as < 0) return null;
    if ($mode === 'trend' && ($as === 0 || !in_array($phase, ['trend', 'fallback'], true))) return null;

    return ['v' => VAYUMA_MF_CURSOR_VERSION, 'c' => $expectedContext, 'm' => $mode, 'pu' => $pu, 'pr' => $pr,
        'phase' => $phase, 'tk' => $tk, 'as' => $as];
}

// ---------------------------------------------------------------------------
// Trending
// ---------------------------------------------------------------------------

/**
 * Engagement for a farmer post: stored net score plus twice the comment count.
 * Both fields are stored on community_posts (score, comment_count). Votes are unique
 * per profile and post, so one account cannot raise the total repeatedly. No shares
 * or views are used because the schema does not store them. Negative scores count as 0.
 */
function vayuma_mf_engagement(array $row): int
{
    return max(0, (int)($row['score'] ?? 0)) + 2 * max(0, (int)($row['comment_count'] ?? 0));
}

/**
 * Time-decayed trend score: engagement / (age_hours + 2)^1.5. Pure and deterministic
 * for a fixed $asOf. Zero engagement scores 0, and research rows never reach this
 * function because they have no stored engagement.
 */
function vayuma_mf_trend_score(int $engagement, int $createdTs, int $asOfTs): float
{
    $ageHours = max(0, $asOfTs - $createdTs) / 3600.0;
    return $engagement / pow($ageHours + VAYUMA_MF_TREND_HOURS_OFFSET, VAYUMA_MF_TREND_GRAVITY);
}

/** A farmer post is in the genuine Trending pool only when published, recent and engaged. */
function vayuma_mf_is_trend_eligible(array $row, int $asOfTs): bool
{
    $ts = strtotime(($row['time'] ?? '') . ' UTC');
    if ($ts === false || $ts > $asOfTs || $asOfTs - $ts > VAYUMA_MF_TREND_WINDOW_SECONDS) return false;
    return vayuma_mf_engagement($row) > 0 && (($row['status'] ?? 'published') === 'published');
}

/**
 * Ranked Trending pool: eligible rows scored and ordered by [trend, time, id_key]
 * descending, bounded to VAYUMA_MF_TREND_POOL. Rows carry 'time' and 'id_key'.
 *
 * @param list<array> $rows farmer post rows with time, id_key, score, comment_count, status
 * @return list<array> rows with 'trend' added, best first
 */
function vayuma_mf_trend_pool(array $rows, int $asOfTs): array
{
    $pool = [];
    foreach ($rows as $row) {
        if (!vayuma_mf_is_trend_eligible($row, $asOfTs)) continue;
        $ts = (int)strtotime($row['time'] . ' UTC');
        $row['trend'] = round(vayuma_mf_trend_score(vayuma_mf_engagement($row), $ts, $asOfTs), 9);
        $pool[] = $row;
    }
    usort($pool, static function ($a, $b) {
        return [$b['trend'], $b['time'], $b['id_key']] <=> [$a['trend'], $a['time'], $a['id_key']];
    });
    return array_slice($pool, 0, VAYUMA_MF_TREND_POOL);
}

/** Trend continuation: rows strictly after [trend, time, id_key] in the trending order. */
function vayuma_mf_trend_after(array $pool, ?array $tk): array
{
    if ($tk === null) return $pool;
    // The pool is descending, so rows that come later have a smaller tuple.
    return array_values(array_filter($pool, static function ($row) use ($tk) {
        $tuple = [$row['trend'], $row['time'], $row['id_key']];
        return ($tuple <=> $tk) < 0;
    }));
}

/**
 * One Trending page: genuine trending items first, then a clearly labelled recent
 * fallback once the genuine pool is exhausted. The fallback is the chronological
 * stream of everything NOT in the trending pool (research items, uncommented
 * farmer posts, and engaged posts older than the window), so no record appears in
 * both phases.
 *
 * @param list<array> $trendRows farmer rows for the trending pool (see vayuma_mf_trend_pool)
 * @param array{user:list<array>,research:list<array>} $chronoRows chronological candidates
 * @return array{items:list<array>, phase:string, tk:?array, pu:?string, pr:?string, more:bool}
 */
function vayuma_mf_trending_page(array $trendRows, int $asOfTs, ?array $tk, string $phase, ?string $pu, ?string $pr, array $chronoRows, int $limit): array
{
    $limit = max(1, min(50, $limit));
    $items = [];
    $pool = vayuma_mf_trend_pool($trendRows, $asOfTs);
    $remaining = vayuma_mf_trend_after($pool, $phase === 'trend' ? $tk : null);
    $cursorTk = $tk;
    if ($phase === 'trend') {
        foreach ($remaining as $row) {
            if (count($items) >= $limit) break;
            $items[] = $row + ['ranking' => 'trending'];
            $cursorTk = [$row['trend'], $row['time'], $row['id_key']];
        }
        if (count($items) < $limit && count($remaining) === count($items)) {
            // Genuine pool exhausted: switch to the labelled fallback in this same page.
            $phase = 'fallback'; $pu = null; $pr = null; $cursorTk = null;
        }
    }
    $fallbackPu = $phase === 'fallback' ? $pu : null;
    $fallbackPr = $phase === 'fallback' ? $pr : null;
    // Fallback never repeats a trending candidate: an engaged post inside the window is
    // eligible for the trending pool, so it is excluded here, exactly as the SQL does.
    $chronoRows['user'] = array_values(array_filter($chronoRows['user'],
        static fn(array $row): bool => !vayuma_mf_is_trend_eligible($row, $asOfTs)));
    $more = false;
    if (count($items) < $limit) {
        $need = $limit - count($items);
        $merged = vayuma_mf_merge_chronological($chronoRows['user'], $chronoRows['research'], $fallbackPu, $fallbackPr, $need);
        foreach ($merged['items'] as $row) {
            $items[] = $row + ['ranking' => 'recent_fallback'];
        }
        $fallbackPu = $merged['last_user'];
        $fallbackPr = $merged['last_research'];
        $more = $merged['more'];
        $phase = 'fallback';
        return ['items' => $items, 'phase' => $phase, 'tk' => null, 'pu' => $fallbackPu, 'pr' => $fallbackPr, 'more' => $more];
    }
    $more = count($remaining) > count($items) || $phase === 'trend';
    return ['items' => $items, 'phase' => $phase, 'tk' => $cursorTk, 'pu' => $fallbackPu, 'pr' => $fallbackPr, 'more' => $more];
}

// ---------------------------------------------------------------------------
// Kenya
// ---------------------------------------------------------------------------

function vayuma_mf_county_key(string $name): string
{
    return strtolower((string)preg_replace('/[^\pL]+/u', '', $name));
}

/** Feed tabs the mixed lane serves. Research never appears under a personal tab. */
const VAYUMA_MF_TABS = ['foryou', 'following', 'me'];

function vayuma_mf_valid_tab(string $tab): bool
{
    return in_array($tab, VAYUMA_MF_TABS, true);
}

/**
 * Research is a public, editorially approved lane. It has no author, no follows and no
 * owner, so it is shown only on For You. Following and My Posts are farmer-only.
 */
function vayuma_mf_research_enabled_for_tab(string $tab): bool
{
    return $tab === 'foryou';
}

/**
 * Canonical county name for a request value, or null. Only names on the closed 47-county
 * list are accepted, matched by letters-only key, so spelling variants ("Murang'a",
 * "Muranga") resolve to one entry and arbitrary text never reaches SQL.
 */
function vayuma_mf_county_from_param(string $raw): ?string
{
    $key = vayuma_mf_county_key(trim($raw));
    if ($key === '') return null;
    foreach (VAYUMA_MF_KENYA_COUNTIES as $county) {
        if (vayuma_mf_county_key($county) === $key) return $county;
    }
    return null;
}

/**
 * Farmer post geography. A county_tag from the closed 47-county list (or the national
 * tag) is accepted as self-declared, reliable metadata. Free text is never parsed for
 * a place name, so an unrecognised tag stays unverified and is excluded from Kenya.
 *
 * @return array{country:string,county:string,verification:string}
 */
function vayuma_mf_user_geo(?string $countyTag): array
{
    $raw = trim((string)$countyTag);
    if ($raw === '') {
        return ['country' => '', 'county' => '', 'verification' => 'missing'];
    }
    if (in_array(strtolower($raw), VAYUMA_MF_KENYA_NATIONAL_TAGS, true)) {
        return ['country' => 'KE', 'county' => '', 'verification' => 'self_declared_national'];
    }
    $key = vayuma_mf_county_key($raw);
    foreach (VAYUMA_MF_KENYA_COUNTIES as $county) {
        if (vayuma_mf_county_key($county) === $key) {
            return ['country' => 'KE', 'county' => $county, 'verification' => 'self_declared_county'];
        }
    }
    return ['country' => '', 'county' => '', 'verification' => 'unverified'];
}

/**
 * Research geography qualifies for the Kenya filter only when the stored country is
 * KE, the record is editorially verified, and any county is on the Kenya list.
 * Conflicting metadata (for example country UG with a Kenyan county) does NOT qualify.
 * Source name, article text and the word "Africa" are never used.
 *
 * @param array{geo_country_code?:?string, geo_county?:?string, geo_verification?:?string} $row
 */
function vayuma_mf_research_geo_qualifies(array $row): bool
{
    if (strtoupper((string)($row['geo_country_code'] ?? '')) !== 'KE') return false;
    if ((string)($row['geo_verification'] ?? '') !== 'verified') return false;
    $county = trim((string)($row['geo_county'] ?? ''));
    if ($county === '') return true;
    $key = vayuma_mf_county_key($county);
    foreach (VAYUMA_MF_KENYA_COUNTIES as $c) {
        if (vayuma_mf_county_key($c) === $key) return true;
    }
    return false;
}

/** Geography for a farmer post, as the filter sees it. */
function vayuma_mf_user_qualifies_kenya(?string $countyTag): bool
{
    return vayuma_mf_user_geo($countyTag)['country'] === 'KE';
}

// ---------------------------------------------------------------------------
// Default-route rules for api/community/feed.php (pure: no DB, testable).
// ---------------------------------------------------------------------------

/**
 * Should VAYUMA Research be merged into a database-fallback response?
 *
 * Research has no keyset cursor on the legacy lane. It is therefore appended to the FIRST
 * page only (cursor empty). Appending it on every page repeated the same research cards
 * across cursor boundaries. Following and My Posts never carry research.
 */
function vayuma_mf_include_research_on_page(string $tab, bool $followingOnly, string $cursor): bool
{
    return $tab !== 'me' && !$followingOnly && $cursor === '';
}

/**
 * Remove research posts the viewer has marked Not Interested. Research has no numeric id, so
 * hides are keyed by post_key. The list is applied after page assembly; cursors are positional,
 * so a page may be shorter but never repeats or skips items.
 *
 * @param array<int,array<string,mixed>> $posts
 * @param array<string,bool> $hiddenKeys  set of post_key => true
 * @return array<int,array<string,mixed>>
 */
function vayuma_mf_drop_hidden_research(array $posts, array $hiddenKeys): array
{
    if ($hiddenKeys === []) return $posts;
    $out = [];
    foreach ($posts as $post) {
        if (!is_array($post)) continue;
        $isResearch = (($post['content_type'] ?? '') === 'research')
            || str_starts_with((string)($post['source_id'] ?? ''), 'research:');
        $key = strtolower((string)($post['post_key'] ?? ''));
        if ($isResearch && $key !== '' && isset($hiddenKeys[$key])) continue;
        $out[] = $post;
    }
    return $out;
}
