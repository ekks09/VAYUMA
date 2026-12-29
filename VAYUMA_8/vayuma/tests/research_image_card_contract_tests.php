<?php
/**
 * Deterministic contract test: one verified external image travels from a rights grant
 * through the canonical research mapper, the card projection, and the sanitiser/zero-link
 * check, and an unapproved image is rejected without removing the post.
 *
 * No database, no network. The grant is supplied through a temporary sources.json that
 * VAYUMA_FEED_PIPELINE_DIR points at. Run: /tmp/phpbin/php tests/research_image_card_contract_tests.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/lib/community/research_policy.php';
require_once $root . '/lib/community/research_image.php';
require_once $root . '/lib/community/research_feed.php';
require_once $root . '/lib/community/feed_safety.php';

$fail = 0; $pass = 0;
function check(string $name, bool $ok): void {
    global $fail, $pass;
    if ($ok) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name\n"; }
}

$goodImage = 'https://images.example-kenya-agri.test/maize/healthy-leaf-2026.jpg';
$otherImage = 'https://images.example-kenya-agri.test/maize/unlisted-file.jpg';
$manifest = [
    'sources' => [[
        'id' => 'kalro_fixture',
        'name' => 'KALRO fixture publisher',
        'url' => 'https://www.example-kenya-agri.test/news',
        'enabled' => true,
        'public_feed_eligible' => true,
        'allowed_hosts' => ['images.example-kenya-agri.test'],
        'image_grants' => [[
            'image_url' => $goodImage,
            'rights_status' => 'verified_reusable',
            'licence' => 'CC-BY-4.0',
            'licence_url' => 'https://creativecommons.org/licenses/by/4.0/',
            'kind' => 'photo',
            'visual_category' => 'crop_health_comparison',
            'basis' => 'Creator licence stated on the file page',
            'attribution' => 'Photo: Test Farmer / KALRO, CC BY 4.0',
            'verified_at' => '2026-12-20',
            'creator' => 'Test Farmer',
            'institution' => 'KALRO',
            'verified_by' => 'Editor fixture',
            'verification_process' => 'Checked file page licence and creator line',
            'commercial_use' => 'permitted',
            'modifications' => 'permitted',
        ]],
    ]],
];
$dir = sys_get_temp_dir() . '/vayuma_card_contract_' . getmypid();
@mkdir($dir, 0700, true);
file_put_contents($dir . '/sources.json', json_encode($manifest));
putenv('VAYUMA_FEED_PIPELINE_DIR=' . $dir);

$grants = vayuma_research_source_grants($manifest);
check('grant for the listed file is accepted', vayuma_research_grant_for_url($goodImage, $grants) !== null);
check('sibling file on the same host is NOT covered by the grant', vayuma_research_grant_for_url($otherImage, $grants) === null);

// Canonical row as the database returns it (research_staging writes these columns).
$row = [
    'content_format' => 'image',
    'image_rights_status' => 'verified_reusable',
    'source_image_url' => $goodImage,
    'image_width' => 1200, 'image_height' => 800,
    'category' => 'crops',
    'title' => 'Healthy and stressed maize leaves compared',
    'excerpt' => 'Field comparison of leaf colour under drought stress.',
    'published_at' => '2026-12-20 08:00:00', 'harvested_at' => '2026-12-21 09:00:00',
    'source_url' => 'https://www.example-kenya-agri.test/news/maize-leaves',
    'source_name' => 'KALRO fixture publisher',
    'external_id' => 'fixture-0001',
    'geo_scope' => 'kenya', 'geo_country_code' => 'KE', 'geo_verification' => 'verified',
];
$img = vayuma_research_image_output($row, $grants);
check('verified image output is produced for the granted file', is_array($img));
check('image width and height come from the stored probe (no invented size)', ($img['w'] ?? 0) === 1200 && ($img['h'] ?? 0) === 800);
check('image credit comes from the rights ledger', ($img['credit'] ?? '') === 'Photo: Test Farmer / KALRO, CC BY 4.0');

$unverifiedRow = $row; $unverifiedRow['source_image_url'] = $otherImage;
check('image output is null for a file with no grant', vayuma_research_image_output($unverifiedRow, $grants) === null);
$unknownRights = $row; $unknownRights['image_rights_status'] = 'unknown';
check('image output is null when image rights are not verified', vayuma_research_image_output($unknownRights, $grants) === null);
$tooSmall = $row; $tooSmall['image_width'] = 120;
check('image output is null below the minimum edge (no empty media container)', vayuma_research_image_output($tooSmall, $grants) === null);

$displayTime = static fn(string $iso): string => substr($iso, 0, 16);
$canonical = vayuma_cm_research_db_post_from_row(array_merge($row, ['image' => $img]), 4242, $grants, $displayTime);
$card = vayuma_mf_research_card($canonical);
check('card keeps the title', $card['title'] === $row['title']);
check('card keeps the source name for the bottom-of-card credit', $card['source_name'] === 'KALRO fixture publisher');
check('card image object matches the rights ledger url', is_array($card['image']) && $card['image']['url'] === $goodImage);
check('card has no image_path (external images use the image object only)', $card['image_path'] === '');

$serialised = $card;
$serialised['image_alt'] = $card['title'];
check('zero-link check ALLOWS the granted image url under image.url', !vayuma_cm_contains_prohibited_reference(['image' => ['url' => $goodImage]], ''));
check('zero-link check BLOCKS an unlisted image url under image.url', vayuma_cm_contains_prohibited_reference(['image' => ['url' => $otherImage]], ''));
check('zero-link check still BLOCKS an external link in body text', vayuma_cm_contains_prohibited_reference(['body' => 'See https://evil.example/page'], ''));

// One invalid image must not remove the card or fail the feed page.
$badCanonical = vayuma_cm_research_db_post_from_row(array_merge($row, ['source_image_url' => $otherImage, 'image' => null]), 4243, $grants, $displayTime);
$badCard = vayuma_mf_research_card($badCanonical);
check('post without a verified image is still a card (image null, title kept)', $badCard['image'] === null && $badCard['title'] === $row['title']);

@unlink($dir . '/sources.json'); @rmdir($dir);
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
