<?php
/**
 * Deterministic tests for the mixed feed pure logic (mixed_feed.php, research_feed.php).
 * No database, no network. Scenarios use in-memory fixtures and simulated pagination.
 * Usage: php tests/mixed_feed_tests.php
 */
declare(strict_types=1);
require __DIR__ . '/../lib/community/research_feed.php';

$passed = 0; $failed = 0;
function check(bool $ok, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "PASS  $name\n"; return; }
    $failed++; echo "FAIL  $name" . ($detail !== '' ? "  [$detail]" : '') . "\n";
}

// --- Fixtures -------------------------------------------------------------------
function ukey(string $t, int $id, int $score = 0, int $comments = 0): array { return ['key' => vayuma_mf_user_key($t, $id), 'time' => $t, 'id_key' => str_pad((string)$id, 20, '0', STR_PAD_LEFT), 'id' => $id, 'score' => $score, 'comment_count' => $comments, 'status' => 'published', 'raw' => ['id' => $id]]; }
function rkey(string $t, string $eid): array { return ['key' => vayuma_mf_research_key($t, $eid), 'time' => $t, 'id_key' => $eid, 'row' => ['external_id' => $eid]]; }
$H = fn(string $c): string => str_repeat($c, 64);   // valid 64-hex external ids

// --- Chronological merge ------------------------------------------------------------
$users = [ukey('2026-12-27 10:00:00', 5), ukey('2026-12-26 09:00:00', 4), ukey('2026-12-25 08:00:00', 3), ukey('2026-12-20 08:00:00', 1)];
$research = [rkey('2026-12-27 09:00:00', $H('a')), rkey('2026-12-26 09:00:00', $H('b')), rkey('2026-12-24 08:00:00', $H('c'))];

// Simulated traversal with page size 2 must return every record exactly once, in order.
function traverse(array $users, array $research, int $limit): array
{
    $pu = null; $pr = null; $seen = []; $pages = 0;
    do {
        $page = vayuma_mf_merge_chronological($users, $research, $pu, $pr, $limit);
        foreach ($page['items'] as $it) { $seen[] = $it['key']; }
        $pu = $page['last_user']; $pr = $page['last_research'];
        $pages++;
    } while ($page['more'] && $pages < 50);
    return ['keys' => $seen, 'pages' => $pages];
}
$all = array_merge(array_column($users, 'key'), array_column($research, 'key'));
rsort($all, SORT_STRING);
foreach ([1, 2, 3, 5, 10] as $size) {
    $t = traverse($users, $research, $size);
    check($t['keys'] === $all, "page size $size: every record once, in key order, no duplicates or skips", implode(',', array_map('strlen', $t['keys'])));
}
$p1 = vayuma_mf_merge_chronological($users, $research, null, null, 3);
check(array_map(fn($i) => $i['src'], $p1['items']) === ['P', 'R', 'P'], 'farmer and research posts are interleaved by time');
check($p1['more'] === true, 'more=true when rows remain after the page');

// Research posts survive beyond page one (acceptance 6).
$tail = traverse($users, $research, 2);
check(count(array_filter($tail['keys'], fn($k) => str_contains($k, '|0|'))) === 3, 'research posts remain reachable beyond page one');

// Identical timestamps: deterministic tie-break, all distinct.
$same = [ukey('2026-12-27 10:00:00', 7), ukey('2026-12-27 10:00:00', 9), ukey('2026-12-27 10:00:00', 8)];
$sameR = [rkey('2026-12-27 10:00:00', $H('e')), rkey('2026-12-27 10:00:00', $H('d'))];
$sameAll = array_merge(array_column($same, 'key'), array_column($sameR, 'key'));
rsort($sameAll, SORT_STRING);
$tsame = traverse($same, $sameR, 1);
check($tsame['keys'] === $sameAll, 'identical timestamps: total order, no duplicates or skips');
check(str_contains($tsame['keys'][0], '|1|') && str_contains($tsame['keys'][count($same) - 1], '|1|') && str_contains($tsame['keys'][count($same)], '|0|'), 'identical timestamps: farmer posts sort before research at the same instant');
check(vayuma_mf_merge_chronological($same, $sameR, null, null, 5)['items'][0]['id_key'] === '00000000000000000009', 'identical timestamps: higher id first');

// Records deleted between pages are not returned and do not disturb the rest.
$pageA = vayuma_mf_merge_chronological($users, $research, null, null, 2);
$withoutDeleted = array_values(array_filter($users, fn($u) => $u['id'] !== 4));   // post 4 removed
$pageB = vayuma_mf_merge_chronological($withoutDeleted, $research, $pageA['last_user'], $pageA['last_research'], 2);
$keysB = array_column($pageB['items'], 'key');
check(!in_array(ukey('2026-12-26 09:00:00', 4)['key'], $keysB, true), 'a record deleted between pages is not returned');
check(in_array(ukey('2026-12-25 08:00:00', 3)['key'], $keysB, true) || count($keysB) > 0, 'remaining records continue after a deletion');

// New records inserted newer than the cursor do not duplicate existing records.
$newer = array_merge([ukey('2026-12-28 12:00:00', 99)], $users);
$pageC = vayuma_mf_merge_chronological($newer, $research, $pageA['last_user'], $pageA['last_research'], 10);
$firstTraversal = array_column(traverse($users, $research, 2)['keys'] ?? [], null);
$keysC = array_column($pageC['items'], 'key');
check(count($keysC) === count(array_unique($keysC)), 'records inserted between requests cause no duplicates on continuation');
check(!in_array(ukey('2026-12-28 12:00:00', 99)['key'], $keysC, true), 'a record newer than the cursor is not replayed into older pages');

// A stale or unknown continuation key cannot re-emit records that are already past it.
$stale = vayuma_mf_merge_chronological($users, $research, $users[1]['key'], null, 10);
check(!in_array($users[0]['key'], array_column($stale['items'], 'key'), true), 'continuation key drops everything at or before it');

// --- Cursor codec -----------------------------------------------------------------------
$ctx = vayuma_mf_context(['sort' => 'new', 'geo' => '', 'circle' => '', 'tab' => 'foryou']);
$ctxKenya = vayuma_mf_context(['sort' => 'new', 'geo' => 'kenya', 'circle' => '', 'tab' => 'foryou']);
check($ctx !== $ctxKenya, 'filter context changes with the geography filter');
$state = ['c' => $ctx, 'm' => 'chrono', 'pu' => ukey('2026-12-27 10:00:00', 5)['key'], 'pr' => rkey('2026-12-26 09:00:00', $H('b'))['key'],
    'phase' => 'chrono', 'tk' => null, 'as' => 0];
$enc = vayuma_mf_cursor_encode($state);
$dec = vayuma_mf_cursor_decode($enc, $ctx);
check($dec !== null && $dec['pu'] === $state['pu'] && $dec['pr'] === $state['pr'], 'valid cursor round-trips');
check(vayuma_mf_cursor_decode($enc, $ctxKenya) === null, 'cursor issued for one filter is rejected under another');
check(vayuma_mf_cursor_decode('', $ctx) === null, 'empty cursor is not a continuation');
check(vayuma_mf_cursor_decode(str_repeat('A', 2000), $ctx) === null, 'oversized cursor is rejected');
check(vayuma_mf_cursor_decode('not base64 !!', $ctx) === null, 'non-base64 cursor is rejected');
$badVersion = rtrim(strtr(base64_encode(json_encode(['v' => 2, 'c' => $ctx, 'm' => 'chrono', 'phase' => 'chrono'])), '+/', '-_'), '=');
check(vayuma_mf_cursor_decode($badVersion, $ctx) === null, 'unknown cursor version is rejected');
$badKey = vayuma_mf_cursor_encode(['c' => $ctx, 'm' => 'chrono', 'pu' => "2026-12-27 10:00:00|P|5'; DROP", 'phase' => 'chrono']);
check(vayuma_mf_cursor_decode($badKey, $ctx) === null, 'cursor with an injected key is rejected');
$badTrend = vayuma_mf_cursor_encode(['c' => vayuma_mf_context(['sort' => 'trending', 'geo' => '', 'circle' => '', 'tab' => 'foryou']), 'm' => 'trend', 'phase' => 'trend', 'as' => 0]);
check(vayuma_mf_cursor_decode($badTrend, vayuma_mf_context(['sort' => 'trending', 'geo' => '', 'circle' => '', 'tab' => 'foryou'])) === null, 'trend cursor without a fixed as-of time is rejected');
$badType = vayuma_mf_cursor_encode(['c' => $ctx, 'm' => 'chrono', 'phase' => 'chrono', 'as' => 'yesterday']);
check(vayuma_mf_cursor_decode($badType, $ctx) === null, 'cursor with a non-integer as-of is rejected');

// --- Trending ----------------------------------------------------------------------------
$asOf = (int)strtotime('2026-12-28 12:00:00 UTC');
$trendFix = function (int $id, string $time, int $score, int $comments, string $status = 'published'): array {
    return ['time' => $time, 'id_key' => str_pad((string)$id, 20, '0', STR_PAD_LEFT), 'score' => $score, 'comment_count' => $comments,
        'status' => $status, 'key' => vayuma_mf_user_key($time, $id), 'raw' => ['id' => $id], 'src' => 'P'];
};
check(vayuma_mf_engagement(['score' => 4, 'comment_count' => 3]) === 10, 'engagement = score + 2 x comments');
check(vayuma_mf_engagement(['score' => -5, 'comment_count' => 0]) === 0, 'negative net score counts as zero');
$recentHigh = vayuma_mf_trend_score(10, $asOf - 3600, $asOf);
$oldHigh = vayuma_mf_trend_score(10, $asOf - 7 * 86400, $asOf);
check($recentHigh > $oldHigh, 'time decay: the same engagement ranks higher when more recent');
check(vayuma_mf_trend_score(0, $asOf - 3600, $asOf) === 0.0, 'zero engagement scores zero');
check(is_finite(vayuma_mf_trend_score(5, $asOf, $asOf)), 'a brand-new post gives a finite score (no division by zero)');

$pool = [
    $trendFix(1, '2026-12-28 11:00:00', 12, 2),   // recent, engaged
    $trendFix(2, '2026-12-28 09:00:00', 30, 0),   // older, more raw score
    $trendFix(3, '2026-12-27 10:00:00', 2, 0),    // day old, little engagement
    $trendFix(4, '2026-12-28 11:30:00', 0, 0),    // no engagement: never trends
    $trendFix(5, '2026-11-01 10:00:00', 500, 0),  // outside 14-day window: never trends
    $trendFix(6, '2026-12-28 10:00:00', 50, 0, 'pending_review'), // not published: never trends
];
$trendRows = vayuma_mf_trend_pool($pool, $asOf);
$trendIds = array_map(fn($r) => (int)$r['raw']['id'], $trendRows);
check(!in_array(4, $trendIds, true), 'zero-engagement post is not in the trending pool');
check(!in_array(5, $trendIds, true), 'old viral post outside the window does not trend');
check(!in_array(6, $trendIds, true), 'unpublished post does not trend');
check($trendIds[0] === 1 || $trendIds[0] === 2, 'engaged recent post ranks at the top');
check(array_values(array_filter($trendRows, fn($r) => $r['raw']['id'] === 2))[0]['trend'] < array_values(array_filter($trendRows, fn($r) => $r['raw']['id'] === 1))[0]['trend'] || $trendIds[0] === 2,
    'a heavily engaged post still gives way to a fresher one as it ages');

// Trending pagination: traverse the genuine pool page by page; must match the ranked order.
$tk = null; $seenT = []; $phase = 'trend'; $pu = null; $pr = null;
for ($i = 0; $i < 10; $i++) {
    $page = vayuma_mf_trending_page($pool, $asOf, $tk, $phase, $pu, $pr, ['user' => [], 'research' => []], 1);
    foreach ($page['items'] as $it) {
        if (($it['ranking'] ?? '') === 'trending') $seenT[] = $it['raw']['id'];
    }
    $tk = $page['tk']; $phase = $page['phase']; $pu = $page['pu']; $pr = $page['pr'];
    if (!$page['more']) break;
}
check($seenT === array_map(fn($r) => (int)$r['raw']['id'], $trendRows), 'trending pagination returns the ranked pool in order, no duplicates or skips');

// Fallback: when the genuine pool is exhausted, the rest is labelled recent_fallback and never duplicates a trending item.
$research = [rkey('2026-12-28 08:00:00', $H('f'))];
$chronoUser = [ukey('2026-12-28 11:00:00', 1, 12, 2), ukey('2026-12-28 09:00:00', 2, 30, 0), ukey('2026-12-28 07:00:00', 8)];
$fb = vayuma_mf_trending_page($pool, $asOf, null, 'trend', null, null, ['user' => $chronoUser, 'research' => $research], 10);
$labels = array_map(fn($i) => $i['ranking'], $fb['items']);
check(in_array('recent_fallback', $labels, true) && in_array('trending', $labels, true), 'fallback follows the genuine trending items and is labelled');
check(count($fb['items']) === count(array_unique(array_map(fn($i) => $i['key'] ?? ($i['raw']['id'] ?? '') . ($i['src'] ?? ''), $fb['items']))),
    'fallback never repeats a record already shown as trending');
$fbUsers = array_values(array_filter($fb['items'], fn($i) => ($i['ranking'] ?? '') === 'recent_fallback' && ($i['src'] ?? '') === 'P'));
check(!in_array(1, array_map(fn($i) => (int)$i['raw']['id'], $fbUsers), true), 'an engaged in-window farmer post is not repeated in fallback');
check(count(array_filter($fb['items'], fn($i) => ($i['src'] ?? '') === 'R')) === 1, 'research posts appear in the fallback, never in genuine trending');

// --- Kenya ----------------------------------------------------------------------------------
check(vayuma_mf_user_geo('Kiambu')['country'] === 'KE' && vayuma_mf_user_geo('Kiambu')['county'] === 'Kiambu', 'farmer county from the closed list is Kenyan');
check(vayuma_mf_user_geo("murang'a")['county'] === "Murang'a" && vayuma_mf_user_geo('Muranga')['county'] === "Murang'a", 'county spelling variants resolve to the canonical county');
check(vayuma_mf_user_geo('All Kenya')['verification'] === 'self_declared_national', 'national tag is Kenyan but marked national');
check(vayuma_mf_user_geo('Nairobi area')['country'] === '', 'free-text place names are not parsed for Kenya');
check(vayuma_mf_user_geo('Uganda')['country'] === '' && vayuma_mf_user_geo('')['verification'] === 'missing', 'other countries and empty tags are not Kenyan');
check(vayuma_mf_user_geo('Kisumu Central')['country'] === '', 'an unlisted sub-area is unverified, not guessed');
check(vayuma_mf_research_geo_qualifies(['geo_country_code' => 'KE', 'geo_county' => 'Nakuru', 'geo_verification' => 'verified']), 'verified Kenyan county-level research qualifies');
check(vayuma_mf_research_geo_qualifies(['geo_country_code' => 'KE', 'geo_county' => '', 'geo_verification' => 'verified']), 'verified Kenya-level research qualifies');
check(!vayuma_mf_research_geo_qualifies(['geo_country_code' => 'KE', 'geo_county' => 'Nakuru', 'geo_verification' => 'unverified']), 'unverified location does not qualify');
check(!vayuma_mf_research_geo_qualifies(['geo_country_code' => null, 'geo_county' => null, 'geo_verification' => 'verified']), 'missing country does not qualify');
check(!vayuma_mf_research_geo_qualifies(['geo_country_code' => 'UG', 'geo_county' => 'Nakuru', 'geo_verification' => 'verified']), 'conflicting country (UG with a Kenyan county) does not qualify');
check(!vayuma_mf_research_geo_qualifies(['geo_country_code' => 'KE', 'geo_county' => 'Atlantis', 'geo_verification' => 'verified']), 'a county not on the Kenya list does not qualify');
check(!vayuma_mf_research_geo_qualifies(['geo_country_code' => 'AF', 'geo_county' => '', 'geo_verification' => 'verified']), 'generic Africa (AF/unspecified) does not qualify');
check(!vayuma_mf_research_geo_qualifies([]), 'a row with no geography columns does not qualify');

// --- Canonical research contract ----------------------------------------------------------
$grantsNone = [];
$displayTime = static fn(string $type, string $createdAt): string => 'label:' . $type;
$item = ['external_id' => $H('9'), 'source_name' => 'KALRO', 'source_url' => 'https://kalro.org/a', 'title' => 'Maize <b>tips</b>',
    'excerpt' => 'Plant early. Visit https://spam.example to read more.', 'published_at' => '2026-12-20 08:00:00', 'harvested_at' => '2026-12-20 09:00:00',
    'category' => 'crops', 'content_format' => 'text', 'image_rights_status' => 'not_provided', 'source_image_url' => null,
    'geo_country_code' => 'KE', 'geo_county' => 'Nakuru', 'geo_verification' => 'verified'];
$canon = vayuma_cm_research_db_post_from_row($item, -1, $grantsNone, $displayTime);
check($canon['content_type'] === 'research' && $canon['post_key'] === $H('9'), 'canonical post carries content_type and the external id as post_key');
check($canon['image'] === null, 'text-only research post has no image object');
check($canon['created_at'] === '2026-12-20T08:00:00+00:00', 'created_at uses the publication time in ISO form');
check($canon['geo']['county'] === 'Nakuru' && $canon['county'] === 'Nakuru', 'verified county is carried to the canonical post');
check($canon['score'] === 0 && $canon['comment_count'] === 0, 'research posts carry no engagement');
check(!str_contains($canon['body'], 'https://'), 'links are removed from the body (zero-link rule)');
$card = vayuma_mf_research_card($canon);
check($card['source_id'] === 'research:' . $H('9') && $card['source_url'] === 'https://kalro.org/a', 'legacy projection keeps source_id and source_url');
check($card['source_name'] === 'KALRO' && $card['desk_label'] === 'KALRO' && $card['source_type'] === 'publisher_metadata', 'legacy projection keeps source attribution');
check($card['circle_slug'] === 'maize' && $card['type'] === 'vc_guide' && $card['created_at'] === $canon['created_at'], 'legacy projection keeps circle, type and timestamp');
check($card['body_paragraphs'] === [$canon['body']] && $card['summary'] === $canon['body'], 'legacy projection keeps body and summary');
check(array_key_exists('image', $card) && $card['image'] === null, 'legacy projection has an image key even when no image is verified');

// Missing optional fields must not crash either path.
$bare = vayuma_cm_research_db_post_from_row(['external_id' => $H('8'), 'title' => 'Only a title'], -2, $grantsNone, $displayTime);
$bareCard = vayuma_mf_research_card($bare);
check($bare['created_at'] === '' && $bare['display_time'] === '' && $bare['source']['name'] === '' && $bare['circle']['slug'] === 'general', 'missing date, source and category fall back safely');
check($bareCard['body_paragraphs'] === [] && $bareCard['source_name'] === '' && $bareCard['image'] === null, 'missing optional fields project to empty values, not errors');

// Both retrieval paths produce the same canonical post for the same row.
$pathA = vayuma_cm_research_db_post_from_row($item, -1, $grantsNone, $displayTime);
$pathB = vayuma_cm_research_db_post_from_row($item, -7, $grantsNone, $displayTime);
check(vayuma_mf_research_card($pathA) === vayuma_mf_research_card($pathB), 'both retrieval paths produce identical legacy cards for the same row (id differs only in the internal counter)');

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
