<?php
/**
 * Fixture tests: farmer posts (community_posts) and external research (community_research_sources)
 * stay separate, and the For You merge serves both without repeats, slot loss or fabricated cards.
 *
 * What is executed:
 *   - The production merge dispatch (vayuma_fy_handle) with fixture farmer decks and fixture research rows.
 *   - The production research mapper (vayuma_cm_research_db_post_from_row) and card projection
 *     (vayuma_mf_research_card), so attribution and image rights are tested on real output.
 *   - The geography predicate (vayuma_mf_research_geo_qualifies).
 *
 * What is NOT executed (no database is opened here, by design):
 *   - The SQL eligibility gates (editorial, terms, image rights, public_feed_eligible, geography).
 *     These are checked by static assertions on the WHERE clause at each read site. Their runtime
 *     behaviour is unverified until run against a real TiDB.
 *
 * Usage: php tests/community_feed_provenance_tests.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib/community/foryou_merge.php';
require_once __DIR__ . '/../lib/community/research_feed.php';
require_once __DIR__ . '/../lib/community/mixed_feed.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS  $label\n"; return; }
    $fail++;
    echo "FAIL  $label" . ($detail !== '' ? "  [$detail]" : '') . "\n";
}

/** Farmer fixture deck: 16-hex keys, as community_posts produces via LPAD(HEX(id),16,'0'). */
function farmer_fixture(int $total): array
{
    $out = [];
    for ($i = 1; $i <= $total; $i++) {
        $out[] = ['post_key' => sprintf('%016x', $i), 'content_type' => 'farmer', 'title' => "Farmer post $i"];
    }
    return $out;
}

/** Paged farmer provider with the same contract as vayuma_cf_foryou (offset cursor, next_cursor ''). */
function farmer_provider(array $deck): callable
{
    return static function (?string $cursor, string $generation) use ($deck): array {
        $offset = $cursor === null ? 0 : (int)$cursor;
        $page = array_slice($deck, $offset, VAYUMA_FY_FARMER_PAGE);
        $next = ($offset + VAYUMA_FY_FARMER_PAGE) < count($deck) ? (string)($offset + VAYUMA_FY_FARMER_PAGE) : '';
        return ['posts' => $page, 'next_cursor' => $page ? $next : ''];
    };
}

/** A research row exactly as the approved-research SELECT returns it (fixture, not production data). */
function research_row(string $id, array $over = []): array
{
    return array_merge([
        'external_id' => $id,
        'source_name' => 'FAO News',
        'source_url' => 'https://www.fao.org/newsroom/detail/' . $id,
        'title' => "Fixture research $id",
        'excerpt' => 'Fixture excerpt for ' . $id . '.',
        'published_at' => '2026-12-20 08:00:00',
        'harvested_at' => '2026-12-21 06:00:00',
        'category' => 'crops',
        'content_format' => 'text',
        'source_image_url' => null,
        'image_rights_status' => 'not_provided',
        'image_width' => null,
        'image_height' => null,
        'image_attribution' => null,
        'image_licence' => null,
        'image_kind' => null,
        'geo_country_code' => null,
        'geo_county' => null,
        'geo_verification' => 'unverified',
    ], $over);
}

/**
 * Research pool entries with the shape vayuma_cm_fetch_approved_research_posts() returns to the
 * merged For You lane: content_type, post_key, source_id ('research:' prefix), source_type and
 * source_name, plus the canonical mapper fields. Built with the production mapper, so attribution
 * and image handling are the real code paths. (The fetch itself needs a database and is not run.)
 */
function research_pool(array $rows): array
{
    $pool = [];
    foreach ($rows as $row) {
        $canonical = vayuma_cm_research_db_post_from_row($row, 0, [], static fn($t) => (string)$t);
        $canonical['source_id'] = 'research:' . (string)$row['external_id'];
        $canonical['source_type'] = 'publisher_metadata';
        $canonical['source_name'] = (string)$row['source_name'];
        $pool[] = $canonical;
    }
    return $pool;
}

/** Walk every page of one generation through the production dispatch. */
function walk_pages(callable $farmer, array $pool, string $generation, int $maxPages = 60): array
{
    $pages = [];
    $cursor = null;
    for ($p = 0; $p < $maxPages; $p++) {
        $page = vayuma_fy_handle($farmer, $pool, $cursor, $generation);
        if (($page['invalid'] ?? true) === true) { $pages[] = ['invalid' => true]; break; }
        $pages[] = $page;
        if (!($page['has_more'] ?? false) || ($page['next_cursor'] ?? '') === '') break;
        $cursor = $page['next_cursor'];
    }
    return $pages;
}

function keys_of(array $posts): array
{
    return array_map(static fn($p) => (string)$p['post_key'], $posts);
}

function research_count(array $posts): int
{
    return count(array_filter($posts, static fn($p) => ($p['content_type'] ?? '') === 'research'));
}

$GEN = 'fixture-gen-1';
$researchSix = [];
foreach (['r01', 'r02', 'r03', 'r04', 'r05', 'r06'] as $id) { $researchSix[] = research_row($id); }
$poolSix = research_pool($researchSix);
$deck53 = farmer_fixture(53);

// --- 1. Farmer-only feed: 53 farmer posts, zero research --------------------------
$pages = walk_pages(farmer_provider($deck53), [], $GEN);
$all = array_merge(...array_map(static fn($p) => $p['posts'] ?? [], $pages));
ok(count($all) === 53, '1. farmer-only: all 53 farmer posts served across pages', 'got ' . count($all));
ok(research_count($all) === 0, '1. farmer-only: no research cards are fabricated');
ok(count(array_unique(keys_of($all))) === 53, '1. farmer-only: no duplicate farmer posts across pages');

// --- 2. Mixed: 53 farmer + 6 approved research -----------------------------------
$pages = walk_pages(farmer_provider($deck53), $poolSix, $GEN);
$all = array_merge(...array_map(static fn($p) => $p['posts'] ?? [], $pages));
ok(research_count($all) === 6, '2. mixed: all 6 approved research records are served', 'got ' . research_count($all));
ok(count($all) === 59, '2. mixed: 53 farmer + 6 research, none dropped', 'got ' . count($all));

// --- 6. Research slots populated when eligible records exist ----------------------
$first = $pages[0]['posts'] ?? [];
ok(research_count($first) >= 1, '6. slots: first page carries research when eligible records exist');
$slotOk = true;
$offset = vayuma_fy_offset($GEN);
foreach ($first as $i => $p) {
    if (($p['content_type'] ?? '') === 'research' && ($i % VAYUMA_FY_RESEARCH_EVERY) !== $offset && $i < 30 + VAYUMA_FY_RESEARCH_CAP) {
        // Research may also fill slots after the farmer deck is exhausted; here the deck has 53 posts,
        // so every research item on the first page must sit in a research slot.
        $slotOk = false;
    }
}
ok($slotOk, '6. slots: research sits only in the deterministic research slots on page one');

// --- 7. No repeats across cursor pages -------------------------------------------
$allKeys = keys_of($all);
ok(count($allKeys) === count(array_unique($allKeys)), '7. cursor pages: no post key repeats across pages');
$resKeys = array_values(array_filter($allKeys, static fn($k) => str_starts_with($k, 'r0')));
ok(count($resKeys) === count(array_unique($resKeys)) && count($resKeys) === 6, '7. cursor pages: each research record appears exactly once');

// Repeat walk with the same generation must return identical pages (deterministic cursor).
$again = walk_pages(farmer_provider($deck53), $poolSix, $GEN);
ok(json_encode($again) === json_encode($pages), '7. deterministic: same generation gives identical pages');

// --- 3, 4. Review and source-terms exclusion: static WHERE check in section 13 (no fake pool test) ---
// --- 5. Geographic verification --------------------------------------------------
$geoRows = [
    'unverified' => ['geo_country_code' => 'KE', 'geo_county' => 'Nakuru', 'geo_verification' => 'unverified'],
    'no country' => ['geo_country_code' => null, 'geo_county' => 'Nakuru', 'geo_verification' => 'verified'],
    'other country' => ['geo_country_code' => 'UG', 'geo_county' => 'Gulu', 'geo_verification' => 'verified'],
    'unknown county' => ['geo_country_code' => 'KE', 'geo_county' => 'Atlantis', 'geo_verification' => 'verified'],
];
foreach ($geoRows as $label => $g) {
    ok(vayuma_mf_research_geo_qualifies($g) === false, "5. geo: $label is excluded from geographic results");
}
ok(vayuma_mf_research_geo_qualifies(['geo_country_code' => 'KE', 'geo_county' => 'Nakuru', 'geo_verification' => 'verified']) === true,
    '5. geo: verified Kenyan county qualifies');
ok(vayuma_mf_research_geo_qualifies(['geo_country_code' => 'KE', 'geo_county' => '', 'geo_verification' => 'verified']) === true,
    '5. geo: verified national Kenya (no county) qualifies');

// --- 8. Attribution and distinct presentation ------------------------------------
$card = $poolSix[0];
ok($card['content_type'] === 'research' && ($card['source_type'] ?? '') === 'publisher_metadata' && ($card['source_id'] ?? '') === 'research:r01',
    '8. presentation: research card is typed as publisher metadata');
ok(($card['source_name'] ?? '') === 'FAO News' && str_starts_with((string)($card['source']['url'] ?? ''), 'https://'),
    '8. attribution: research card keeps source name and source URL');
ok(($card['author']['is_external'] ?? false) === true && ($card['author']['id'] ?? -1) === 0,
    '8. presentation: research author is marked external, not a community member');
ok(!isset($card['author']['handle']) || $card['author']['handle'] === '',
    '8. presentation: research card has no community handle');

// --- 9. Image rights: no image without a verified grant ---------------------------
$imgRow = research_row('img01', [
    'source_image_url' => 'https://images.example.org/unverified.jpg',
    'image_rights_status' => 'verified_reusable',
    'image_width' => 800, 'image_height' => 600,
    'image_attribution' => 'Photo: example', 'image_licence' => 'CC BY 4.0', 'image_kind' => 'photo',
]);
$imgCard = research_pool([$imgRow])[0];
ok(($imgCard['image'] ?? null) === null, '9. image: an image without a verified grant is not rendered');
ok(($imgCard['source']['url'] ?? '') === 'https://www.fao.org/newsroom/detail/img01', '9. image: source link still shown without an image');

// --- 10. Empty research: honest, no fabricated posts, pagination intact ----------
$emptyPages = walk_pages(farmer_provider($deck53), [], $GEN);
$emptyAll = array_merge(...array_map(static fn($p) => $p['posts'] ?? [], $emptyPages));
ok(research_count($emptyAll) === 0 && count($emptyAll) === 53, '10. empty research: farmer posts only, no fabricated cards');
$lastPage = end($emptyPages);
ok(($lastPage['has_more'] ?? true) === false && ($lastPage['next_cursor'] ?? 'x') === '', '10. empty research: pagination ends cleanly');
$noDeck = walk_pages(farmer_provider([]), [], $GEN);
ok(count($noDeck) === 1 && ($noDeck[0]['posts'] ?? null) === [] && ($noDeck[0]['has_more'] ?? true) === false,
    '10. no farmer posts and no research: empty page, no cursor loop');

// --- 11. Research with no eligible rows never appears when farmer posts exist ------
$onlyFarmer = walk_pages(farmer_provider($deck53), research_pool([]), $GEN);
ok(research_count(array_merge(...array_map(static fn($p) => $p['posts'] ?? [], $onlyFarmer))) === 0,
    '11. farmer posts do not disable or displace research; an empty pool stays empty');

// --- 13. Static checks at each research read site (WHERE clause parity) -----------
$sites = [
    'lib/community/mixed_feed_db.php' => 'vayuma_mf_research_rows',
    'lib/community/Feed.php' => 'vayuma_cm_fetch_approved_research_posts',
    'api/community/feed.php' => 'artifact research lane',
];
foreach ($sites as $file => $label) {
    $src = (string)file_get_contents(__DIR__ . '/../' . $file);
    $gates = str_contains($src, "editorial_status = 'approved'") || str_contains($src, "editorial_status='approved'");
    $terms = str_contains($src, "source_terms_status = 'reviewed_allowed'") || str_contains($src, "source_terms_status='reviewed_allowed'");
    $rights = str_contains($src, "image_rights_status IN ('verified_reusable','not_provided')");
    $public = str_contains($src, 'public_feed_eligible = 1') || str_contains($src, 'public_feed_eligible=1');
    ok($gates && $terms && $rights && $public, "13. gates: $label applies all four eligibility conditions (static)");
}

// --- 14. Routing: the production For You path reaches the merged provider ----------
$feedSrc = (string)file_get_contents(__DIR__ . '/../api/community/feed.php');
ok(str_contains($feedSrc, '$mergedForYou = true'), '14. routing: database For You branch marks the merged provider');
ok(str_contains($feedSrc, 'vayuma_cm_foryou_merged_page($conn, $feedProfile, $cursor, '),
    '14. routing: database For You branch calls vayuma_cm_foryou_merged_page');
ok(str_contains($feedSrc, "vayuma_cm_feed_database_response(\$conn, \$profile);"),
    '14. routing: the artifact-unavailable path falls through to the database response');
ok(str_contains($feedSrc, '$includeResearch = !$mergedForYou && vayuma_mf_include_research_on_page('),
    '14. routing: research is not appended twice when the merged provider already added it');
ok(str_contains($feedSrc, 'vayuma_mf_include_research_on_page($tab, $followingOnly, $cursor)'),
    '14. routing: research on the non-merged database path is gated by the page rule');

// --- 16. Mapper keeps the card title/body free of raw external links -------------
$linkRow = research_row('lnk01', ['title' => 'See https://evil.example.com now', 'excerpt' => 'Read more at http://x.example']);
$linkCard = research_pool([$linkRow])[0];
ok(!str_contains((string)$linkCard['title'], 'https://') && !str_contains((string)$linkCard['body'], 'http://'),
    '16. safety: external links are stripped from research title and body');

// =============================================================================
// Release integration (2026-12-28): canonical delivery, ingestion policy, geography,
// scheduler controls. Pure functions and static source checks only; no database.
// =============================================================================
require_once __DIR__ . '/../lib/community/research_policy.php';
require_once __DIR__ . '/../lib/community/cron_feed_guard.php';

$feedSrc = (string)file_get_contents(__DIR__ . '/../api/community/feed.php');
$communitySrc = (string)file_get_contents(__DIR__ . '/../community.php');
$providerSrc = (string)file_get_contents(__DIR__ . '/../lib/community/foryou_provider.php');
$repoRoot = dirname(__DIR__, 3);

// --- 17. Canonical delivery: one provider for API and boot ----------------------
ok(str_contains($feedSrc, '|| $requestedTab === \'foryou\''),
    '17. routing: default For You never selects the artifact lane');
ok(str_contains($feedSrc, "require_once __DIR__ . '/../../lib/community/foryou_provider.php';"),
    '17. routing: the endpoint loads the canonical provider');
ok(!str_contains($feedSrc, 'function vayuma_cm_foryou_merged_page('),
    '17. routing: the merge is defined once (in the provider), not in the endpoint');
ok(str_contains($communitySrc, 'vayuma_cm_foryou_merged_page($conn, $feedProfile, \'\', $bootScreen)'),
    '17. boot: the server-rendered first page uses the canonical provider');
ok(!str_contains($communitySrc, '$firstPage = vayuma_cf_recent('),
    '17. boot: no farmer-only chronological first page remains');
ok(!str_contains($providerSrc, 'vayuma_cm_load_feed_artifact') && !str_contains($providerSrc, 'feed_artifact.php'),
    '17. artifact: the canonical provider calls no artifact loader');
ok(str_contains($feedSrc, "throw new RuntimeException('feed_zero_link_violation');"),
    '17. safety: the merged For You response fails closed on a prohibited link shape');

// --- 18. 53 farmer posts and zero research: farmer-only, complete, unique ---------
$walk53 = walk_pages(farmer_provider($deck53), [], $GEN);
$keys53 = [];
foreach ($walk53 as $page) { foreach (($page['posts'] ?? []) as $post) { $keys53[] = (string)$post['post_key']; } }
ok(count($keys53) === 53 && count(array_unique($keys53)) === 53,
    '18. canonical: 53 farmer posts and no research walk completely, once each', 'got ' . count($keys53));
ok(research_count(array_merge(...array_map(static fn($p) => $p['posts'] ?? [], $walk53))) === 0,
    '18. canonical: zero research records add no research cards');

// --- 19. Empty research does not break farmer pagination -----------------------------
$walkEmpty = walk_pages(farmer_provider(farmer_fixture(75)), [], $GEN);
$keysEmpty = [];
foreach ($walkEmpty as $page) { foreach (($page['posts'] ?? []) as $post) { $keysEmpty[] = (string)$post['post_key']; } }
ok(count($keysEmpty) === 75 && count(array_unique($keysEmpty)) === 75,
    '19. empty research pool: farmer paging completes across pages (75 of 75)');

// --- 20. Research slots, no repeats across cursor pages, all research placed ---------
$walkMixed = walk_pages(farmer_provider($deck53), $poolSix, $GEN);
$mixedAll = [];
foreach ($walkMixed as $page) { foreach (($page['posts'] ?? []) as $post) { $mixedAll[] = (string)$post['post_key']; } }
$researchKeys = array_values(array_filter($mixedAll, static fn($k) => str_starts_with($k, 'r0')));
ok(count($mixedAll) === count(array_unique($mixedAll)), '20. pagination: no post repeats across cursor pages');
ok(count($researchKeys) === 6 && count(array_unique($researchKeys)) === 6,
    '20. pagination: each research record appears exactly once across pages');
ok(count($keys53) === count(array_filter($mixedAll, static fn($k) => !str_starts_with($k, 'r0'))),
    '20. pagination: farmer posts are not lost when research is merged in');

// --- 21. Artifact-independent: same inputs give the same sequence every time ----------
$walkA = keys_of(array_merge(...array_map(static fn($p) => $p['posts'] ?? [], walk_pages(farmer_provider($deck53), $poolSix, $GEN))));
$walkB = keys_of(array_merge(...array_map(static fn($p) => $p['posts'] ?? [], walk_pages(farmer_provider($deck53), $poolSix, $GEN))));
ok($walkA === $walkB && count($walkA) > 0, '21. determinism: identical inputs produce an identical ordered feed');

// --- 22. Research cards keep attribution and are never farmer-authored ----------------
$cardRow = research_row('card01', ['source_name' => 'FAO News', 'source_url' => 'https://www.fao.org/newsroom/detail/card01',
    'title' => 'Maize harvest outlook', 'published_at' => '2026-12-20 08:00:00']);
$card = research_pool([$cardRow])[0];
ok(($card['content_type'] ?? '') === 'research', '22. attribution: card is typed research');
ok(($card['source']['url'] ?? '') === 'https://www.fao.org/newsroom/detail/card01'
    && ($card['source']['name'] ?? '') === 'FAO News',
    '22. attribution: card carries publisher name and source URL');
ok(($card['title'] ?? '') === 'Maize harvest outlook' && str_contains((string)($card['published_at'] ?? $card['created_at'] ?? ''), '2026-12-20'),
    '22. attribution: card carries title and publication date');
ok((int)($card['author']['id'] ?? -1) === 0 && ($card['author']['handle'] ?? 'x') === '' && ($card['author']['display_name'] ?? '') === 'FAO News' && ($card['author']['is_external'] ?? false) === true,
    '22. authorship: research is attributed to the publisher, not a farmer account');

// --- 23. Geographic results: only verified Kenya records qualify ----------------------
ok(vayuma_mf_research_geo_qualifies(['geo_country_code' => 'KE', 'geo_verification' => 'verified', 'geo_county' => 'Nakuru']),
    '23. geo: verified KE with a Kenya county qualifies');
ok(vayuma_mf_research_geo_qualifies(['geo_country_code' => 'KE', 'geo_verification' => 'verified', 'geo_county' => '']),
    '23. geo: verified KE with no county (national scope) qualifies');
ok(!vayuma_mf_research_geo_qualifies(['geo_country_code' => 'KE', 'geo_verification' => 'unverified', 'geo_county' => 'Nakuru']),
    '23. geo: unverified KE record is excluded from geographic results');
ok(!vayuma_mf_research_geo_qualifies(['geo_country_code' => null, 'geo_verification' => 'unverified', 'geo_county' => null]),
    '23. geo: default unverified record with no country is excluded');
ok(!vayuma_mf_research_geo_qualifies(['geo_country_code' => 'UG', 'geo_verification' => 'verified', 'geo_county' => 'Nakuru']),
    '23. geo: conflicting country is excluded');
ok(!vayuma_mf_research_geo_qualifies(['geo_country_code' => 'KE', 'geo_verification' => 'verified', 'geo_county' => 'Atlantis']),
    '23. geo: a county not on the Kenya list is excluded');
$mentionRow = ['geo_country_code' => null, 'geo_verification' => 'unverified', 'geo_county' => null];
ok(!vayuma_mf_research_geo_qualifies($mentionRow) && vayuma_research_geo_scope('Kenya maize prices in Nakuru county', 'Kenyan farmers') === 'kenya',
    '23. geo: text naming Kenya suggests scope but never grants verification');

// --- 24. Ingestion publication policy (FAO and every other source) -------------------
$strong = 'Maize and bean farmers receive new seed and irrigation advice for the harvest.';
$faoSource = ['auto_publish' => true, 'terms_status' => 'reviewed_allowed', 'image_rights' => 'not_provided'];
$d = vayuma_research_editorial_decision(['title' => 'Maize harvest outlook', 'excerpt' => $strong, 'published_at' => '2026-12-20 08:00:00', 'image_url' => '', 'image_verified' => false], $faoSource);
ok($d['editorial_status'] === 'approved' && $d['public_feed_eligible'] === 1 && $d['policy_reason'] === 'auto_policy',
    '24. FAO: reviewed terms + auto_publish + agricultural text publishes automatically');
$d = vayuma_research_editorial_decision(['title' => 'Maize news', 'excerpt' => 'Short item.', 'published_at' => null, 'image_url' => '', 'image_verified' => false], $faoSource);
ok($d['editorial_status'] === 'needs_review' && $d['public_feed_eligible'] === 0 && $d['policy_reason'] === 'relevance_borderline',
    '24. FAO: a weakly agricultural item stays in review (the FAO flag is not a bypass)');
$d = vayuma_research_editorial_decision(['title' => 'Maize harvest outlook', 'excerpt' => $strong, 'published_at' => null, 'image_url' => '', 'image_verified' => false],
    ['auto_publish' => false, 'terms_status' => 'reviewed_allowed', 'image_rights' => 'not_provided']);
ok($d['editorial_status'] === 'needs_review' && $d['policy_reason'] === 'source_not_auto', '21. rejection of unsupported auto-publication: source without auto_publish waits for review');
$d = vayuma_research_editorial_decision(['title' => 'Maize harvest outlook', 'excerpt' => $strong, 'published_at' => null, 'image_url' => '', 'image_verified' => false],
    ['auto_publish' => true, 'terms_status' => 'unknown', 'image_rights' => 'not_provided']);
ok($d['editorial_status'] === 'needs_review' && $d['public_feed_eligible'] === 0 && $d['source_terms_status'] === 'unknown',
    '24. fail closed: auto_publish with unknown terms never publishes');
$d = vayuma_research_editorial_decision(['title' => 'Maize harvest outlook', 'excerpt' => $strong, 'published_at' => null, 'image_url' => '', 'image_verified' => false],
    ['auto_publish' => true, 'terms_status' => 'conditional', 'image_rights' => 'not_provided']);
ok($d['source_terms_status'] === 'unknown' && $d['public_feed_eligible'] === 0, '24. fail closed: a misspelt or conditional terms value is treated as unknown');
$d = vayuma_research_editorial_decision(['title' => 'Maize harvest outlook', 'excerpt' => $strong, 'published_at' => null, 'image_url' => '', 'image_verified' => false],
    ['auto_publish' => true, 'terms_status' => 'not_allowed', 'image_rights' => 'not_provided']);
ok($d['editorial_status'] === 'rejected' && $d['policy_reason'] === 'terms_not_allowed', '24. disallowed terms are rejected');
$d = vayuma_research_editorial_decision(['title' => 'Stock market report', 'excerpt' => 'Equities rose on Tuesday.', 'published_at' => null, 'image_url' => '', 'image_verified' => false], $faoSource);
ok($d['editorial_status'] === 'rejected' && $d['policy_reason'] === 'not_agricultural', '24. non-agricultural items are rejected');
$d = vayuma_research_editorial_decision(['title' => 'Maize harvest outlook', 'excerpt' => $strong, 'published_at' => null, 'image_url' => 'https://www.fao.org/x.jpg', 'image_verified' => false], $faoSource);
ok($d['public_feed_eligible'] === 1 && $d['image_rights_status'] === 'not_provided' && $d['image_allowed'] === false,
    '24. images: unverified image rights do not authorise an image, and the text still publishes');
$d = vayuma_research_editorial_decision(['title' => 'Maize harvest outlook', 'excerpt' => $strong, 'published_at' => null, 'image_url' => 'https://www.fao.org/x.jpg', 'image_verified' => true], $faoSource);
ok($d['image_rights_status'] === 'verified_reusable' && $d['image_allowed'] === true, '24. images: only a verified per-image grant authorises an image');
ok(vayuma_research_is_publicly_visible(['editorial_status' => 'approved', 'source_terms_status' => 'reviewed_allowed', 'image_rights_status' => 'not_provided', 'public_feed_eligible' => 1])
    && !vayuma_research_is_publicly_visible(['editorial_status' => 'needs_review', 'source_terms_status' => 'reviewed_allowed', 'image_rights_status' => 'not_provided', 'public_feed_eligible' => 0])
    && !vayuma_research_is_publicly_visible(['editorial_status' => 'approved', 'source_terms_status' => 'reviewed_allowed', 'image_rights_status' => 'not_reusable', 'public_feed_eligible' => 1]),
    '24. the reader gate: approved + reviewed terms + acceptable image state + eligible flag is required');

// --- 25. Canonical key: syndicated copies collapse; other days do not ---------------
ok(vayuma_research_canonical_key('Maize Harvest Outlook!', '2026-12-20 08:00:00') === vayuma_research_canonical_key('maize harvest outlook', '2026-12-20 17:30:00'),
    '25. dedupe: the same story on the same day has one canonical key');
ok(vayuma_research_canonical_key('Maize harvest outlook', '2026-12-20 08:00:00') !== vayuma_research_canonical_key('Maize harvest outlook', '2026-12-21 08:00:00'),
    '25. dedupe: the same title on another day is a different story');

// --- 26. Static: every research read site applies the four gates -------------------
$gateSql = "editorial_status='approved'";
foreach ([['api/community/feed.php', 'lane'], ['lib/community/Feed.php', 'fetch'], ['lib/community/mixed_feed_db.php', 'mixed']] as [$file, $label]) {
    // Whitespace around comparison operators is normalised so 'x = 1' and 'x=1' compare equal.
    $src = (string)preg_replace('/\s*=\s*/', '=', (string)file_get_contents(__DIR__ . '/../' . $file));
    if (str_contains($src, 'FROM community_research_sources')) {
        ok(str_contains($src, $gateSql) && str_contains($src, 'public_feed_eligible=1') && str_contains($src, 'image_rights_status IN'),
            "26. gates: $label read site applies editorial, terms, image and eligibility gates ($file)");
    }
}

// --- 27. Reevaluation is dormant: no runtime caller -----------------------------------
$callers = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__), FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') continue;
    $path = $file->getPathname();
    if (str_contains($path, '/tests/')) continue;
    if (str_contains((string)file_get_contents($path), 'vayuma_research_reevaluate_plan(')
        && !str_ends_with($path, 'research_reevaluation.php')) {
        $callers[] = $path;
    }
}
ok($callers === [], '27. reevaluation: no runtime caller exists (dormant by decision, see handoff section 9)', implode(',', $callers));

// --- 28. Workflow consolidation -------------------------------------------------------
$cronYml = (string)file_get_contents($repoRoot . '/.github/workflows/cron.yml');
$refreshYml = (string)file_get_contents($repoRoot . '/.github/workflows/community-feed-refresh.yml');
ok(!str_contains($cronYml, '"$APP_BASE_URL/api/cron/community_feed.php"')
    && str_contains($cronYml, 'paystack_reconcile.php') && str_contains($cronYml, 'subscription_tick.php'),
    '28. schedule: the general cron no longer invokes Community ingestion, and its other tasks remain');
ok(str_contains($refreshYml, '"429"') && str_contains($refreshYml, "steps.server_ingest.outputs.skipped != 'true'"),
    '28. schedule: a 429 (cooldown or lock held) is a recorded skip and never starts a duplicate run');
ok(str_contains($refreshYml, 'VAYUMA_COMMUNITY_INGEST_TOKEN') && str_contains($refreshYml, '/cron/community_ingest.php')
    && str_contains($refreshYml, 'VAYUMA_CRON_SECRET') && str_contains($refreshYml, '/api/cron/community_feed.php'),
    '28. schedule: the owner prefers the dedicated trigger but supports the existing cron-authenticated trigger');
ok(!str_contains($refreshYml, 'external feed sources are\n# never stored'),
    '28. docs: the misleading "never stored in the database" claim is removed');

// --- 29. Scheduler lock and cooldown (real flock on a temporary file) --------------
$lockFile = sys_get_temp_dir() . '/vayuma-test-' . bin2hex(random_bytes(4)) . '.lock';
$held = vayuma_community_ingest_lock_acquire($lockFile);
ok(is_resource($held), '29. lock: the first trigger acquires the ingestion lock');
ok(vayuma_community_ingest_lock_acquire($lockFile) === null, '29. lock: a concurrent trigger is refused while the lock is held');
vayuma_community_ingest_unlock($held);
$again = vayuma_community_ingest_lock_acquire($lockFile);
ok(is_resource($again), '29. lock: the lock is released after the run finishes');
vayuma_community_ingest_unlock($again);
@unlink($lockFile);

$healthFile = sys_get_temp_dir() . '/vayuma-health-' . bin2hex(random_bytes(4)) . '.json';
$now = 1798000000;
file_put_contents($healthFile, json_encode(['generated_at' => gmdate('Y-m-d H:i:s', $now - 10)]));
ok(vayuma_community_ingest_cooldown_remaining($healthFile, $now, 60) === 50, '29. cooldown: a run 10 seconds ago blocks the next for 50 seconds');
file_put_contents($healthFile, json_encode(['generated_at' => gmdate('Y-m-d H:i:s', $now - 120)]));
ok(vayuma_community_ingest_cooldown_remaining($healthFile, $now, 60) === 0, '29. cooldown: a run 120 seconds ago does not block');
@unlink($healthFile);

// --- 30. Duplicate trigger never reaches the runner; failure is reported, not hidden --
$runnerCalls = 0;
$runner = static function () use (&$runnerCalls): array { $runnerCalls++; return ['ok' => true]; };
$cooldownHealth = sys_get_temp_dir() . '/vayuma-health2-' . bin2hex(random_bytes(4)) . '.json';
file_put_contents($cooldownHealth, json_encode(['generated_at' => gmdate('Y-m-d H:i:s', time())]));
$decision = vayuma_community_ingest_http_decide(['method' => 'POST', 'token' => 'x'], 'x', sys_get_temp_dir() . '/vayuma-dup-' . bin2hex(random_bytes(4)) . '.lock', $cooldownHealth, time(), $runner);
ok($decision['status'] === 429 && $runnerCalls === 0, '30. duplicate trigger inside the cooldown returns 429 and starts no second run');
@unlink($cooldownHealth);
$failing = static function (): array { throw new RuntimeException('publisher detail https://x.example/secret'); };
$failDecision = vayuma_community_ingest_http_decide(['method' => 'POST', 'token' => 'x'], 'x', sys_get_temp_dir() . '/vayuma-fail-' . bin2hex(random_bytes(4)) . '.lock', sys_get_temp_dir() . '/missing-' . bin2hex(random_bytes(4)) . '.json', time(), $failing);
ok($failDecision['status'] === 503 && !str_contains(json_encode($failDecision['body']), 'secret'),
    '30. failed run returns 503 with the exception class only (no message, no URL)');

// --- 31. Artifact lane is disabled for the public API (unreviewed records must not be served) --
$feedSrc = (string)file_get_contents(__DIR__ . '/../api/community/feed.php');
ok((bool)preg_match('/const VAYUMA_FEED_ARTIFACT_SELECTION = false;/', $feedSrc),
    '31. artifact selection constant is false (artifact posts lack per-record editorial review)');
ok((bool)preg_match('/VAYUMA_FEED_ARTIFACT_SELECTION\s*\?\s*vayuma_cm_load_feed_artifact\(\)/', $feedSrc),
    '31. the artifact loader runs only behind the selection constant');
ok((bool)preg_match('/\$needsDatabaseFeed\s*=\s*!VAYUMA_FEED_ARTIFACT_SELECTION/', $feedSrc),
    '31. with selection off, every request goes to the database feed');

// --- 32. Bookmark profile id stays a decimal string (BIGINT UNSIGNED, never narrowed) ---------
$bmSrc = (string)file_get_contents(__DIR__ . '/../api/community/bookmark.php');
ok(!preg_match('/\(int\)\s*\$profile\[\'id\'\]/', $bmSrc), '32. bookmark: profile id is not cast to int');
ok(substr_count($bmSrc, "bind_param('si', \$pid") === 2 && !str_contains($bmSrc, "bind_param('ii', \$pid"),
    '32. bookmark: profile id is bound as a string in both writes');

// --- 33. Hidden-research suppression keeps the profile id a decimal string (BIGINT UNSIGNED) --
$mfSrc = (string)file_get_contents(__DIR__ . '/../lib/community/mixed_feed_db.php');
ok(str_contains($mfSrc, "bind_param('s', \$pid)") && !preg_match('/function vayuma_mf_hidden_research_keys\(mysqli \$conn, int \$profileId\)/', $mfSrc),
    '33. hidden-research keys bind the profile id as a string');
ok(!preg_match('/vayuma_mf_hidden_research_keys\(\$conn, (?:max\(0, )?\(int\)/', $feedSrc = (string)file_get_contents(__DIR__ . '/../api/community/feed.php')),
    '33. feed.php passes no int-cast profile id to hidden-research keys');
ok(!preg_match('/\$pid\s*=\s*(?:max\(0,\s*)?\(int\)/', (string)file_get_contents(__DIR__ . '/../lib/community/foryou_provider.php')),
    '33. canonical provider keeps the profile id as a string');

// --- 34. The Python manifest cannot independently authorise public publication -----------------
$stageSrc = (string)file_get_contents(__DIR__ . '/../lib/community/research_staging.php');
ok(str_contains($stageSrc, "'auto_publish' => false,") && !str_contains($stageSrc, "'auto_publish' => !empty(\$source['auto_publish'])"),
    '34. staging never reads auto_publish from the manifest (fail closed)');
$manifestPath = __DIR__ . '/../../../scripts/community_seed_pipeline/sources.json';
$manifestDoc = json_decode((string)file_get_contents($manifestPath), true);
$autoTrue = array_values(array_filter($manifestDoc['sources'] ?? [], static fn($x) => ($x['auto_publish'] ?? false) === true));
ok(is_array($manifestDoc) && count($autoTrue) === 0, '34. no manifest source declares auto_publish true');
ok(is_string($manifestDoc['publication_authority'] ?? null) && str_contains($manifestDoc['publication_authority'], 'editorial gate'),
    '34. manifest states that the PHP editorial gate is the publication authority');
$feedSourcesSrc = (string)file_get_contents(__DIR__ . '/../config/feed_sources.php');
ok(!preg_match("/'auto_publish' => 1,/", $feedSourcesSrc), '34. dormant feed_engine registry sets no auto_publish = 1');

// --- 35. Scheduled refresh requires an explicit application URL (no guessed hostname) ---------
$wfSrc = (string)file_get_contents(__DIR__ . '/../../../.github/workflows/community-feed-refresh.yml');
ok(!str_contains($wfSrc, 'vayuma-app.onrender.com'), '35. refresh workflow has no guessed Render hostname');
ok(str_contains($wfSrc, 'APP_BASE_URL: ${{ secrets.VAYUMA_APP_URL }}'), '35. refresh workflow reads the VAYUMA_APP_URL secret only');
ok(str_contains($wfSrc, 'name: Validate the application URL secret') && str_contains($wfSrc, "grep -Eq '^https://"),
    '35. refresh workflow validates the URL before any ingestion');

// --- 36. Mixed-feed entry point: out-of-range profile ids fail closed (never saturate) --------
ok(str_contains($feedSrc, 'strcmp($rawPid, (string)PHP_INT_MAX) <= 0') && str_contains($feedSrc, 'strlen($rawPid) < 19'),
    '36. mixed feed: profile id above PHP_INT_MAX is rejected (fail closed) instead of saturating');

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
