<?php
/**
 * Tests for the publisher-URL allowance in the feed's zero-link safety check.
 * Deterministic: uses the repository manifest, no network.
 * Usage: php tests/feed_publisher_url_tests.php
 */
declare(strict_types=1);
require __DIR__ . '/../lib/community/feed_safety.php';

$passed = 0; $failed = 0;
function check(bool $ok, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "PASS  $name\n"; return; }
    $failed++; echo "FAIL  $name" . ($detail !== '' ? "  [$detail]" : '') . "\n";
}

// Production image layout: the pipeline is copied to /opt. The resolver must look there.
$candidates = vayuma_cm_publisher_manifest_candidates();
check(in_array('/opt/vayuma/community_seed_pipeline/sources.json', $candidates, true), 'resolver checks the production /opt pipeline path');

// Use the repository manifest through the same env hook the ingestion uses.
putenv('VAYUMA_FEED_PIPELINE_DIR=' . realpath(__DIR__ . '/../../scripts/community_seed_pipeline'));
check(vayuma_cm_publisher_manifest() !== null, 'repository manifest is found through VAYUMA_FEED_PIPELINE_DIR');

check(vayuma_cm_is_approved_publisher_url('https://www.fao.org/news/story-1'), 'https URL on an enabled manifest host is approved');
check(!vayuma_cm_is_approved_publisher_url('https://evil.example.com/story'), 'https URL on a host outside the manifest is not approved');
check(!vayuma_cm_is_approved_publisher_url('http://www.fao.org/news/story-1'), 'plain http on a manifest host is not approved');
check(!vayuma_cm_is_approved_publisher_url('https://user:pw@www.fao.org/news/x'), 'URL with credentials is not approved');
check(!vayuma_cm_is_approved_publisher_url('https://www.fao.org.evil.example.com/x'), 'look-alike host is not approved');

// Zero-link assertion: approved publisher attribution passes, everything else still fails closed.
$approvedPost = ['title' => 'Maize story', 'source' => ['name' => 'FAO', 'url' => 'https://www.fao.org/news/story-1'], 'summary' => 'Text only.'];
check(vayuma_cm_contains_prohibited_reference($approvedPost) === false, 'approved publisher attribution does not fail the feed');

$badSource = ['title' => 'Maize story', 'source' => ['name' => 'X', 'url' => 'https://evil.example.com/x'], 'summary' => 'Text.'];
check(vayuma_cm_contains_prohibited_reference($badSource) === true, 'unapproved source link still fails the feed (fail-closed kept)');

$externalImage = ['title' => 'Maize story', 'image_path' => 'https://img.example.org/a.jpg', 'summary' => 'Text.'];
check(vayuma_cm_contains_prohibited_reference($externalImage) === true, 'external image URL still fails the feed (fail-closed kept)');

$inlineLink = ['title' => 'See https://example.com for more', 'summary' => 'x'];
check(vayuma_cm_contains_prohibited_reference($inlineLink) === true, 'external link in body text still fails the feed');

$sanitised = vayuma_cm_sanitize_response_data(['image_path' => 'https://img.example.org/a.jpg', 'title' => 'T']);
check(!isset($sanitised['image_path']), 'sanitiser drops an external image_path');

putenv('VAYUMA_FEED_PIPELINE_DIR');
echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
