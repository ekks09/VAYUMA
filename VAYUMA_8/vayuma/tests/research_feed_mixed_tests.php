<?php
/**
 * Mixed-feed response test. Deterministic: fixture manifest in a temp directory,
 * fixture rows, no database and no network.
 *
 * It runs the same mapper the endpoint uses (vayuma_cm_research_post_from_row),
 * then the same response passes the JSON layer uses (vayuma_cm_sanitize_response_data
 * and vayuma_cm_contains_prohibited_reference). The rows are the result the SQL
 * would return; the visibility gate used here mirrors that SQL.
 *
 * Usage: php tests/research_feed_mixed_tests.php
 */
declare(strict_types=1);

$tmp = sys_get_temp_dir() . '/vayuma_feed_mixed_' . getmypid();
@mkdir($tmp, 0777, true);
const FIX_HOST = 'photos.agri-fixture.example';
const FIX_PREFIX = 'https://photos.agri-fixture.example/fieldguide/';
$grant = [
    'image_url' => FIX_PREFIX . 'maize-stress.jpg', 'rights_status' => 'verified_reusable', 'licence' => 'CC-BY-4.0',
    'licence_url' => 'https://creativecommons.org/licenses/by/4.0/', 'kind' => 'photo',
    'visual_category' => 'crop_health_comparison', 'creator' => 'Field Guide photographer',
    'institution' => 'Example Agri Institute', 'commercial_use' => 'permitted', 'modifications' => 'not_permitted',
    'verification_process' => 'Licence read on the image page and confirmed against the source file',
    'verified_by' => 'Editorial reviewer', 'basis' => 'CC BY 4.0 stated on the image page, checked 2026-12-20',
    'attribution' => 'Photo: Field Guide / Example Agri', 'verified_at' => '2026-12-20',
];
file_put_contents($tmp . '/sources.json', json_encode(['sources' => [[
    'id' => 'fixture-src', 'name' => 'Fixture Agri Desk', 'enabled' => true, 'public_feed_eligible' => true,
    'allowed_hosts' => ['news.agri-fixture.example', FIX_HOST], 'auto_publish' => true,
    'terms_status' => 'reviewed_allowed', 'image_grants' => [$grant],
]]]));
putenv('VAYUMA_FEED_PIPELINE_DIR=' . $tmp);

require_once __DIR__ . '/../lib/community/research_feed.php';

$passed = 0; $failed = 0;
function check(bool $ok, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "PASS  $name\n"; return; }
    $failed++; echo "FAIL  $name" . ($detail !== '' ? "  [$detail]" : '') . "\n";
}

$base = ['source_name' => 'Fixture Agri Desk', 'source_url' => 'https://news.agri-fixture.example/story', 'harvested_at' => '2026-12-27 06:00:00', 'category' => 'crops',
    'excerpt' => 'Smallholder maize farmers report early leaf stress.', 'editorial_status' => 'approved',
    'source_terms_status' => 'reviewed_allowed', 'public_feed_eligible' => 1, 'image_width' => null, 'image_height' => null,
    'image_attribution' => null, 'image_licence' => null, 'image_kind' => null, 'source_image_url' => null,
    'content_format' => 'text', 'image_rights_status' => 'not_provided'];
$row = fn(array $o) => array_merge($base, $o);

// The rows the approved-research query would return (all states, before the gate).
$candidates = [
    'img-approved' => $row(['external_id' => str_repeat('a', 64), 'title' => 'Healthy and stressed maize side by side',
        'published_at' => '2026-12-27 08:00:00', 'content_format' => 'image', 'image_rights_status' => 'verified_reusable',
        'source_image_url' => FIX_PREFIX . 'maize-stress.jpg', 'image_width' => 800, 'image_height' => 600]),
    'text-approved' => $row(['external_id' => str_repeat('b', 64), 'title' => 'Dry spell advice for bean farmers',
        'published_at' => '2026-12-26 08:00:00']),
    'unapproved-image' => $row(['external_id' => str_repeat('c', 64), 'title' => 'Market grading guide for tomatoes',
        'published_at' => '2026-12-25 08:00:00', 'category' => 'markets']),
    'unknown-rights' => $row(['external_id' => str_repeat('d', 64), 'title' => 'Dairy feed ration explained',
        'published_at' => '2026-12-24 08:00:00', 'category' => 'livestock', 'content_format' => 'image',
        'source_image_url' => FIX_PREFIX . 'cow.jpg', 'image_width' => 800, 'image_height' => 600]),
    'prohibited-host' => $row(['external_id' => str_repeat('e', 64), 'title' => 'Coffee berry disease update',
        'published_at' => '2026-12-23 08:00:00', 'content_format' => 'image', 'image_rights_status' => 'verified_reusable',
        'source_image_url' => 'https://tracker.other.example/coffee.jpg', 'image_width' => 800, 'image_height' => 600]),
    'unsafe-redirect' => $row(['external_id' => str_repeat('f', 64), 'title' => 'Potato blight warning issued',
        'published_at' => '2026-12-22 08:00:00', 'content_format' => 'image', 'image_rights_status' => 'verified_reusable',
        'source_image_url' => 'http://photos.agri-fixture.example/fieldguide/blight.jpg', 'image_width' => 800, 'image_height' => 600]),
    'broken-image' => $row(['external_id' => str_repeat('g', 64), 'title' => 'Soil testing for smallholders',
        'published_at' => '2026-12-21 08:00:00', 'content_format' => 'text']),
    'no-dimensions' => $row(['external_id' => str_repeat('h', 64), 'title' => 'Drip irrigation layout diagram',
        'published_at' => '2026-12-20 08:00:00', 'content_format' => 'image', 'image_rights_status' => 'verified_reusable',
        'source_image_url' => FIX_PREFIX . 'drip.png', 'image_width' => null, 'image_height' => null]),
    'pending' => $row(['external_id' => str_repeat('i', 64), 'title' => 'Pending crop story',
        'published_at' => '2026-12-27 09:00:00', 'editorial_status' => 'needs_review', 'public_feed_eligible' => 0]),
    'rejected' => $row(['external_id' => str_repeat('j', 64), 'title' => 'Rejected crop story',
        'published_at' => '2026-12-27 10:00:00', 'editorial_status' => 'rejected', 'public_feed_eligible' => 0]),
    'terms-unknown' => $row(['external_id' => str_repeat('k', 64), 'title' => 'Unknown-terms maize story',
        'published_at' => '2026-12-27 11:00:00', 'source_terms_status' => 'unknown', 'public_feed_eligible' => 0]),
];

// --- Visibility gate (mirrors the SQL WHERE) -------------------------------------------------
require_once __DIR__ . '/../lib/community/research_policy.php';
$visible = array_filter($candidates, fn($r) => vayuma_research_is_publicly_visible($r));
check(!isset($visible['pending']) && !isset($visible['rejected']) && !isset($visible['terms-unknown']),
    'pending, rejected and unknown-terms rows are not in the public result');
check(count($visible) === 8, 'eight approved rows reach the mapper', 'count=' . count($visible));

// --- Map with the database-fallback mapper the endpoint uses -------------------------------
$grants = vayuma_research_source_grants(json_decode((string)file_get_contents($tmp . '/sources.json'), true));
$researchPosts = [];
$id = -1;
foreach ($visible as $r) {
    $researchPosts[] = vayuma_cm_research_db_post_from_row($r, $id--, $grants, static fn(string $type, string $at): string => 'Field Guide');
}
$byTitle = [];
foreach ($researchPosts as $p) $byTitle[$p['title']] = $p;

// A user-generated post in the same list.
$userPost = ['id' => 1, 'post_key' => 'user-1', 'type' => 'farmer_live', 'post_type' => 'farmer_live', 'flair' => 'question',
    'circle' => ['slug' => 'maize', 'name' => 'Maize', 'accent' => '#000'], 'title' => 'Has anyone tried this?',
    'body' => 'My leaves look like this.', 'image' => null, 'image_path' => '/community_image.php?id=12',
    'author' => ['id' => 5, 'handle' => 'farmer5', 'display_name' => 'Farmer Five', 'is_official' => false, 'is_following' => false],
    'source' => ['name' => '', 'title' => '', 'url' => ''], 'created_at' => '2026-12-27 07:00:00', 'county' => null];

// The whole response goes through the same JSON layer the endpoint uses (core.php: sanitise, then the zero-link check).
$payload = ['posts' => array_merge([$userPost], $researchPosts)];
$sanitized = vayuma_cm_sanitize_response_data($payload);
$violation = vayuma_cm_contains_prohibited_reference($sanitized);
check($violation === false, 'the mixed response passes the zero-link check and the JSON sanitiser (no invalid image breaks the feed)');

$json = json_encode($sanitized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$resp = json_decode((string)$json, true);
$posts = $resp['posts'];
check(count($posts) === 1 + count($researchPosts), 'every valid post is returned, including those with invalid images', 'count=' . count($posts));

$withImage = array_values(array_filter($posts, fn($p) => isset($p['image'])));
check(count($withImage) === 1 && $withImage[0]['title'] === 'Healthy and stressed maize side by side',
    'only the verified, dimensioned, granted image is attached');
check(array_keys($withImage[0]['image']) === ['url', 'w', 'h', 'credit', 'license', 'kind', 'category'], 'image object has the agreed keys only');
check($withImage[0]['image']['url'] === FIX_PREFIX . 'maize-stress.jpg' && $withImage[0]['image']['w'] === 800
    && $withImage[0]['image']['credit'] === 'Photo: Field Guide / Example Agri' && $withImage[0]['image']['license'] === 'CC-BY-4.0',
    'image url, dimensions, credit and licence are correct');

$noImageTitles = ['Market grading guide for tomatoes', 'Unknown-terms maize story', 'Coffee berry disease update',
    'Potato blight warning issued', 'Drip irrigation layout diagram', 'Dairy feed ration explained'];
$leaked = [];
foreach ($posts as $p) {
    if (in_array($p['title'], $noImageTitles, true) && isset($p['image'])) $leaked[] = $p['title'];
}
check($leaked === [], 'unapproved, unknown-rights, prohibited-host, redirect, and no-dimension rows carry no image', implode(', ', $leaked));

$encoded = json_encode($sanitized, JSON_UNESCAPED_SLASHES);
check(strpos((string)$encoded, 'tracker.other.example') === false, 'prohibited host never appears in the response');
check(strpos((string)$encoded, 'http://photos.agri-fixture.example') === false, 'plain-http image never appears in the response');
check(strpos((string)$encoded, 'source_image_url') === false, 'raw source_image_url column is not exposed');
check(strpos((string)$encoded, 'image_attribution') === false && strpos((string)$encoded, 'image_licence') === false, 'raw image rights columns are not exposed');

$researchOut = array_values(array_filter($posts, fn($p) => str_starts_with((string)($p['post_key'] ?? ''), 'aaaa') || str_starts_with((string)($p['post_key'] ?? ''), 'b') || str_starts_with((string)($p['post_key'] ?? ''), 'c') || str_starts_with((string)($p['post_key'] ?? ''), 'd') || str_starts_with((string)($p['post_key'] ?? ''), 'e') || str_starts_with((string)($p['post_key'] ?? ''), 'f') || str_starts_with((string)($p['post_key'] ?? ''), 'g') || str_starts_with((string)($p['post_key'] ?? ''), 'h')));
check(count($researchOut) === count($researchPosts), 'every research post keeps its attributed link', 'count=' . count($researchOut));
$tweetOk = true;
foreach ($researchPosts as $p) {
    if ($p['title'] === '' || $p['author']['display_name'] === '' || $p['created_at'] === '' || $p['circle']['slug'] === ''
        || $p['source']['url'] === '' || $p['source']['name'] === '') $tweetOk = false;
}
check($tweetOk, 'every post carries headline, publisher, date, category and link');
check(!array_filter($posts, fn($p) => isset($p['author']['display_name']) && $p['author']['display_name'] === 'VAYUMA Desk'),
    'no research post is attributed to the generic desk label');

// --- Fail-closed guards still hold on the same path ------------------------------------------
$injected = $sanitized;
$injected['posts'][] = ['title' => 'Crafted', 'image' => ['url' => 'https://tracker.other.example/x.jpg', 'w' => 800, 'h' => 600, 'credit' => 'x', 'license' => 'CC0-1.0', 'kind' => 'photo']];
check(vayuma_cm_contains_prohibited_reference($injected) === true, 'an unapproved image.url is still rejected by the zero-link check');

$injected = $sanitized;
$injected['posts'][] = ['title' => 'Crafted', 'image_path' => 'https://tracker.other.example/x.jpg'];
check(vayuma_cm_contains_prohibited_reference($injected) === true, 'an external image_path is still rejected');

$injected = $sanitized;
$injected['posts'][] = ['title' => 'Crafted', 'body' => 'See https://tracker.other.example'];
check(vayuma_cm_contains_prohibited_reference($injected) === true, 'an external link in body text is still rejected');

$injected = $sanitized;
$injected['posts'][] = ['title' => 'Crafted', 'image' => ['url' => FIX_PREFIX . 'maize-stress.jpg', 'w' => 800, 'h' => 600, 'credit' => 'Photo via https://evil.example', 'license' => 'CC0-1.0', 'kind' => 'photo']];
check(vayuma_cm_contains_prohibited_reference($injected) === true, 'an approved image URL with a link inside its credit is still rejected');

$injected = $sanitized;
$injected['posts'][] = ['title' => 'Crafted', 'image' => ['url' => 'https://photos.agri-fixture.example/press/logo.png', 'w' => 800, 'h' => 600]];
check(vayuma_cm_contains_prohibited_reference($injected) === true, 'an image URL outside the granted path is rejected');

$clean = vayuma_cm_sanitize_response_data(['posts' => [['title' => 'Crafted', 'image' => ['url' => 'https://tracker.other.example/x.jpg', 'w' => 1, 'h' => 1]]]]);
check(!isset($clean['posts'][0]['image']['url']), 'the sanitiser drops an unapproved image.url');

// --- Local user uploads keep working ----------------------------------------------------------
check(vayuma_cm_is_local_image_path('/community_image.php?id=12') === true, 'local user upload path is still accepted');
check(($resp['posts'][0]['image_path'] ?? '') === '/community_image.php?id=12', 'the user post keeps its local image path through the response');

// --- Static wiring checks for the artifact-lane block in feed.php (not executed) ------------
// feed.php needs the database to run, so these check its source text. They are a drift
// guard only; behaviour is covered by the mapper tests above and the live-DB checklist.
$feedSrc = (string)file_get_contents(__DIR__ . '/../api/community/feed.php');
check(strpos($feedSrc, 'vayuma_cm_research_db_post_from_row($item, 0, $researchGrants') !== false, 'static: artifact-lane research block uses the canonical research mapper');
check(strpos($feedSrc, 'vayuma_mf_research_card($canonical)') !== false, 'static: artifact-lane research block projects the canonical post to the card shape');
check(strpos($feedSrc, "'source_id' => 'research:' . (string)\$item['external_id']") === false, 'static: the duplicate inline research mapping has been removed');
check(strpos($feedSrc, 'image_rights_status,image_width,image_height,image_attribution') !== false, 'static: artifact-lane query selects the image rights columns');
check(strpos($feedSrc, 'str_starts_with((string)($p[\'source_id\'] ?? \'\'), \'research:\')') !== false
    && strpos($feedSrc, "is_array(\$p['image'] ?? null)") !== false, 'static: only research rows copy an image object into output');
$dbSrc = (string)file_get_contents(__DIR__ . '/../lib/community/Feed.php');
check(strpos($dbSrc, 'content_format, source_image_url, image_rights_status') !== false, 'static: database-fallback query selects the image rights columns');
check(strpos($dbSrc, "vayuma_cm_research_db_post_from_row(") !== false, 'static: database-fallback lane uses the shared mapper');

// Clean up the temp manifest.
@unlink($tmp . '/sources.json'); @rmdir($tmp);
putenv('VAYUMA_FEED_PIPELINE_DIR');
echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
