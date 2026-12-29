<?php
/**
 * Deterministic tests for image rights, probing and read-time output.
 * No network, no database: the probe uses mock transport and DNS resolver.
 * Usage: php tests/research_image_tests.php
 */
declare(strict_types=1);
require __DIR__ . '/../lib/community/research_image.php';

$passed = 0; $failed = 0;
function check(bool $ok, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "PASS  $name\n"; return; }
    $failed++; echo "FAIL  $name" . ($detail !== '' ? "  [$detail]" : '') . "\n";
}

// --- Fixtures -----------------------------------------------------------------
const HOST = 'photos.agri-fixture.example';
const PREFIX = 'https://photos.agri-fixture.example/fieldguide/';
function jpeg_bytes(int $w, int $h): string { $i = imagecreatetruecolor($w, $h); ob_start(); imagejpeg($i); return (string)ob_get_clean(); }
function png_bytes(int $w, int $h): string { $i = imagecreatetruecolor($w, $h); ob_start(); imagepng($i); return (string)ob_get_clean(); }

// A grant names ONE file. Every traceability field is required.
$validGrant = [
    'image_url' => PREFIX . 'maize-stress.jpg', 'rights_status' => 'verified_reusable', 'licence' => 'CC-BY-4.0',
    'licence_url' => 'https://creativecommons.org/licenses/by/4.0/', 'kind' => 'photo',
    'visual_category' => 'crop_health_comparison', 'creator' => 'Field Guide photographer',
    'institution' => 'Example Agri Institute', 'commercial_use' => 'permitted', 'modifications' => 'not_permitted',
    'verification_process' => 'Licence read on the image page and confirmed against the source file',
    'verified_by' => 'Editorial reviewer', 'basis' => 'CC BY 4.0 stated on the image page, checked 2026-12-20',
    'attribution' => 'Photo: Field Guide / Example Agri', 'verified_at' => '2026-12-20',
];
$hosts = [HOST];
$normalGrant = vayuma_research_grant_normalise($validGrant, $hosts);
check($normalGrant !== null, 'a complete, verified grant on a source host is accepted');
$sourceGrants = ['fixture-src' => ['hosts' => $hosts, 'grants' => [$normalGrant]]];

// --- URL safety -----------------------------------------------------------------
check(vayuma_research_image_url_is_safe(PREFIX . 'maize-stress.jpg'), 'https URL on a public hostname is safe');
check(!vayuma_research_image_url_is_safe('http://' . HOST . '/a.jpg'), 'plain http is rejected');
check(!vayuma_research_image_url_is_safe('https://user:pw@' . HOST . '/a.jpg'), 'URL with credentials is rejected');
check(!vayuma_research_image_url_is_safe('https://' . HOST . ':8443/a.jpg'), 'non-443 port is rejected');
check(!vayuma_research_image_url_is_safe('https://127.0.0.1/a.jpg'), 'IPv4 literal is rejected');
check(!vayuma_research_image_url_is_safe('https://[::1]/a.jpg'), 'IPv6 literal is rejected');
check(!vayuma_research_image_url_is_safe('https://localhost/a.jpg'), 'localhost is rejected');
check(!vayuma_research_image_url_is_safe('https://intranet.internal/a.jpg'), 'internal-only name is rejected');
check(!vayuma_research_image_url_is_safe('https://' . HOST . '/a/../b.jpg'), 'dot-dot path segment is rejected');
check(!vayuma_research_image_url_is_safe('https://' . HOST . '/a b.jpg'), 'whitespace is rejected');
check(!vayuma_research_image_url_is_safe('https://' . HOST . '/' . str_repeat('x', 1200) . '.jpg'), 'over-long URL is rejected');
check(!vayuma_research_image_url_is_safe('javascript:alert(1)'), 'javascript scheme is rejected');

// --- Public address check ---------------------------------------------------------
foreach (['10.0.0.1', '192.168.1.5', '172.16.9.9', '127.0.0.1', '169.254.169.254', '0.0.0.0', '::1', 'fc00::1', 'fe80::1'] as $ip) {
    check(!vayuma_research_ip_is_public($ip), "private or reserved address $ip is not public");
}
check(vayuma_research_ip_is_public('8.8.8.8'), 'public IPv4 is public');

// --- Grant validation ---------------------------------------------------------------
$bad = [
    'rights unverified' => ['rights_status' => 'unverified'],
    'rights not reusable' => ['rights_status' => 'not_reusable'],
    'licence not allowed' => ['licence' => 'all-rights-reserved'],
    'kind is logo' => ['kind' => 'logo'],
    'kind is AI generated' => ['kind' => 'ai_generated'],
    'empty basis' => ['basis' => '  '],
    'attribution carries a URL' => ['attribution' => 'Photo via https://evil.example.com'],
    'attribution carries markup' => ['attribution' => 'Photo <b>X</b>'],
    'bad verified date' => ['verified_at' => '20/12/2026'],
    'file on another host' => ['image_url' => 'https://other.example/fieldguide/maize-stress.jpg'],
    'file over http' => ['image_url' => 'http://photos.agri-fixture.example/fieldguide/maize-stress.jpg'],
    'folder, not a file' => ['image_url' => PREFIX],
    'no visual category' => ['visual_category' => ''],
    'unknown visual category' => ['visual_category' => 'disease_diagnosis'],
    'missing creator' => ['creator' => ''],
    'missing institution' => ['institution' => ''],
    'missing licence URL' => ['licence_url' => ''],
    'commercial use not permitted' => ['commercial_use' => 'not_permitted'],
    'modification status unknown' => ['modifications' => 'unknown'],
    'verification process missing' => ['verification_process' => 'ok'],
    'verifier missing' => ['verified_by' => ''],
    'AI-generated kind via visual category' => ['kind' => 'ai-generated'],
];
foreach ($bad as $label => $change) {
    check(vayuma_research_grant_normalise(array_merge($validGrant, $change), $hosts) === null, "grant rejected: $label");
}

// --- Per-image matching (domain approval is not image approval) --------------------
check(vayuma_research_grant_for_url(PREFIX . 'maize-stress.jpg', $sourceGrants) !== null, 'the exact granted file is matched');
check(vayuma_research_grant_for_url(PREFIX . 'other-photo.jpg', $sourceGrants) === null,
    'sibling file in the same folder is NOT matched (each file needs its own grant)');
check(vayuma_research_grant_for_url('https://photos.agri-fixture.example/press/logo.png', $sourceGrants) === null,
    'same publisher host, different path: NOT matched (domain approval does not authorise its library)');
check(vayuma_research_grant_for_url('https://photos.agri-fixture.example.evil.example/fieldguide/x.jpg', $sourceGrants) === null,
    'look-alike host with the same prefix string is not matched');
check(vayuma_research_grant_for_url('https://other.example/fieldguide/x.jpg', $sourceGrants) === null, 'other host is not matched');
check(vayuma_research_grant_for_url('https://photos.agri-fixture.example/fieldguide/../press/x.jpg', $sourceGrants) === null,
    'path traversal out of the grant is not matched');

// --- Probe: approved image ------------------------------------------------------------
$pinned = [];
$okTransport = static function (string $url, string $ip) use (&$pinned): array {
    $pinned[] = $ip;
    return ['status' => 200, 'location' => null, 'content_type' => 'image/jpeg; charset=binary', 'body' => jpeg_bytes(800, 600)];
};
$publicResolver = static fn(string $host): array => ['93.184.216.34'];

$p = vayuma_research_image_probe(PREFIX . 'maize-stress.jpg', $okTransport, $publicResolver, $hosts);
check($p['ok'] === true && $p['width'] === 800 && $p['height'] === 600 && $p['content_type'] === 'image/jpeg',
    'approved JPEG probes OK with its real dimensions', json_encode($p));
check($pinned === ['93.184.216.34'], 'connection is pinned to the validated address');

$pngTransport = static fn(string $u, string $ip): array => ['status' => 200, 'location' => null, 'content_type' => 'image/png', 'body' => png_bytes(640, 480)];
$p = vayuma_research_image_probe(PREFIX . 'a.png', $pngTransport, $publicResolver, $hosts);
check($p['ok'] === true && $p['width'] === 640, 'approved PNG probes OK');

// --- Probe: rejections --------------------------------------------------------------------
$probe = static fn(callable $t, ?callable $r = null) => vayuma_research_image_probe(PREFIX . 'a.jpg', $t, $r ?? $publicResolver, $hosts);

$r = $probe(static fn() => ['status' => 404, 'location' => null, 'content_type' => 'text/html', 'body' => '']);
check(!$r['ok'] && $r['reason'] === 'http_status_404', 'broken image (HTTP 404) is rejected', $r['reason']);

$r = $probe(static fn() => ['status' => 200, 'location' => null, 'content_type' => 'text/html', 'body' => '<html>']);
check(!$r['ok'] && $r['reason'] === 'content_type_not_image', 'HTML response is not treated as an image');

$r = $probe(static fn() => ['status' => 200, 'location' => null, 'content_type' => 'image/png', 'body' => jpeg_bytes(800, 600)]);
check(!$r['ok'] && $r['reason'] === 'bytes_do_not_match_type', 'declared PNG carrying JPEG bytes is rejected');

$r = $probe(static fn() => ['status' => 200, 'location' => null, 'content_type' => 'image/jpeg', 'body' => 'not an image at all']);
check(!$r['ok'] && $r['reason'] === 'bytes_do_not_match_type', 'corrupt bytes are rejected');

$r = $probe(static fn() => ['status' => 200, 'location' => null, 'content_type' => 'image/jpeg', 'body' => jpeg_bytes(120, 90)]);
check(!$r['ok'] && $r['reason'] === 'too_small', 'tiny image (no usable dimensions) is rejected');

$r = $probe(static fn() => ['status' => 200, 'location' => null, 'content_type' => 'image/jpeg', 'body' => str_repeat('x', VAYUMA_RESEARCH_IMAGE_MAX_BYTES + 1)]);
check(!$r['ok'] && $r['reason'] === 'size_out_of_range', 'oversized body is rejected before decoding');

$r = $probe(static fn() => ['status' => 200, 'location' => null, 'content_type' => 'image/jpeg', 'body' => '']);
check(!$r['ok'] && $r['reason'] === 'size_out_of_range', 'empty body is rejected');

// Redirects
$r = $probe(static fn() => ['status' => 302, 'location' => 'http://photos.agri-fixture.example/x.jpg', 'content_type' => '', 'body' => '']);
check(!$r['ok'] && $r['reason'] === 'unsafe_redirect', 'redirect to plain http is rejected');

$r = $probe(static fn() => ['status' => 302, 'location' => 'https://tracker.other.example/x.jpg', 'content_type' => '', 'body' => '']);
check(!$r['ok'] && $r['reason'] === 'host_not_granted', 'redirect to a different host is rejected');

$r = $probe(static fn() => ['status' => 302, 'location' => 'https://127.0.0.1/admin.jpg', 'content_type' => '', 'body' => '']);
check(!$r['ok'] && $r['reason'] === 'unsafe_redirect', 'redirect to an IP literal is rejected');

$r = $probe(static fn() => ['status' => 302, 'location' => null, 'content_type' => '', 'body' => '']);
check(!$r['ok'] && $r['reason'] === 'redirect_without_location', 'redirect with no target is rejected');

$loopCount = 0;
$r = $probe(static function () use (&$loopCount): array {
    $loopCount++;
    return ['status' => 301, 'location' => PREFIX . 'loop.jpg', 'content_type' => '', 'body' => ''];
});
check(!$r['ok'] && $r['reason'] === 'too_many_redirects' && $loopCount === VAYUMA_RESEARCH_IMAGE_MAX_REDIRECTS + 1,
    'redirect loop stops at the hop limit', "hops=$loopCount");

// Private network destinations
$r = $probe($okTransport, static fn(string $h): array => ['10.1.2.3']);
check(!$r['ok'] && $r['reason'] === 'private_address', 'host resolving to a private address is rejected');

$r = $probe($okTransport, static fn(string $h): array => ['169.254.169.254']);
check(!$r['ok'] && $r['reason'] === 'private_address', 'host resolving to cloud metadata address is rejected');

$r = $probe($okTransport, static fn(string $h): array => []);
check(!$r['ok'] && $r['reason'] === 'dns_failed', 'unresolvable host is rejected');

$r = vayuma_research_image_probe(PREFIX . 'a.jpg', $okTransport, $publicResolver, []);
check(!$r['ok'] && $r['reason'] === 'host_not_granted', 'probe refuses a host that has no grant');

// --- Read-time output ---------------------------------------------------------------------
$row = [
    'content_format' => 'image', 'image_rights_status' => 'verified_reusable', 'source_image_url' => PREFIX . 'maize-stress.jpg',
    'image_width' => 800, 'image_height' => 600, 'image_attribution' => 'Row-level text is ignored',
];
$img = vayuma_research_image_output($row, $sourceGrants);
check($img === ['url' => PREFIX . 'maize-stress.jpg', 'w' => 800, 'h' => 600, 'credit' => 'Photo: Field Guide / Example Agri',
    'license' => 'CC-BY-4.0', 'kind' => 'photo', 'category' => 'crop_health_comparison'], 'output uses the frontend image shape and the ledger credit, not the row text');

check(vayuma_research_image_output(array_merge($row, ['image_rights_status' => 'not_provided']), $sourceGrants) === null,
    'no verified rights in the row: no image');
check(vayuma_research_image_output(array_merge($row, ['content_format' => 'text']), $sourceGrants) === null,
    'text-format row: no image');
check(vayuma_research_image_output(array_merge($row, ['image_width' => null]), $sourceGrants) === null,
    'image without dimensions: no image (no invented size)');
check(vayuma_research_image_output(array_merge($row, ['image_height' => 0]), $sourceGrants) === null,
    'image with zero height: no image');
check(vayuma_research_image_output(array_merge($row, ['source_image_url' => 'https://photos.agri-fixture.example/press/logo.png']), $sourceGrants) === null,
    'image outside the granted path: no image');
check(vayuma_research_image_output($row, []) === null,
    'revoked grant (removed from the manifest): no image at read time');

// --- CSP origins -----------------------------------------------------------------------------
check(vayuma_research_approved_image_origins([]) === [], 'no grants: no extra image origins (CSP unchanged)');
check(vayuma_research_approved_image_origins($sourceGrants) === ['https://' . HOST], 'verified grant host becomes one CSP origin');

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
