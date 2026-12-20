<?php
declare(strict_types=1);

require_once __DIR__ . '/../vayuma/lib/community/feed_safety.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$cases = [
    'plain https URL' => ['Farm update https://bad.example/path?x=1 today', 'Farm update today'],
    'uppercase URL' => ['See HTTPS://bad.example/news.', 'See'],
    'quoted anchor' => ['Read <a href="https://bad.example">the guide</a> now', 'Read the guide now'],
    'single-quoted anchor' => ["Read <a href='https://bad.example'>the guide</a> now", 'Read the guide now'],
    'unquoted and protocol-relative anchor' => ['Read <a href=//bad.example>the guide</a> now', 'Read the guide now'],
    'nested HTML entity URL' => ['Rain &amp;amp;#x68;ttps&amp;amp;#x3a;&amp;amp;#x2f;&amp;amp;#x2f;bad.example', 'Rain'],
    'percent-encoded URL' => ['Info https%253A%252F%252Fbad.example/path', 'Info'],
    'JSON escaped URL' => ['Info https\\u003a\\u002f\\u002f bad.example', 'Info'],
    'space-obfuscated scheme' => ['Info h t t p s : / /bad.example today', 'Info today'],
    'protocol-relative bare host' => ['Info //bad.example/path today', 'Info today'],
    'www link' => ['Info www.bad.example/path today', 'Info today'],
    'HTML element with malformed external attribute' => ['<a data-x="1" href=https://bad.example>Local label</a>', 'Local label'],
];
foreach ($cases as $name => [$input, $expected]) {
    $actual = strip_external_links_php($input);
    check($actual === $expected, "{$name}: expected [{$expected}], got [{$actual}]");
    check(!vayuma_cm_contains_prohibited_reference($actual), "{$name}: sanitized output still looks external");
}

check(vayuma_cm_is_local_image_path('/assets/community-media/abc123.webp'), 'local WebP path remains valid');
check(vayuma_cm_is_local_image_path('/assets/community-media/circles/maize.svg'), 'local circle SVG remains valid');
check(vayuma_cm_is_local_image_path('community_image.php?f=uploads/2026/12/0123456789012345678901234567890123456789.webp'), 'local uploaded community image endpoint remains valid');
check(!vayuma_cm_is_local_image_path('community_image.php?f=uploads/../../private.webp'), 'unsafe local image path is rejected');
check(!vayuma_cm_is_local_image_path('https://cdn.example/image.webp'), 'external image URL is rejected');
check(!vayuma_cm_is_local_image_path('//cdn.example/image.webp'), 'protocol-relative image URL is rejected');
check(!vayuma_cm_is_local_image_path('/assets/community-media/../uploads/private.jpg'), 'path traversal is rejected');
check(vayuma_cm_is_local_resource_reference('/community_image.php?id=42'), 'same-origin image endpoint remains valid');
check(vayuma_cm_is_local_resource_reference('community.php?view=feed'), 'same-origin relative route remains valid');

$sanitizedPayload = vayuma_cm_sanitize_response_data([
    'title' => 'Read https://bad.example for details',
    'source_url' => 'https://bad.example',
    'nested' => [
        'image' => ['url' => '/assets/community-media/circles/maize.svg'],
        'href' => '//bad.example/guide',
        'local_href' => 'community.php?view=feed',
    ],
]);
check(($sanitizedPayload['title'] ?? '') === 'Read for details', 'text fields are link-stripped');
check(!array_key_exists('source_url', $sanitizedPayload), 'source URL fields are omitted recursively');
check(!array_key_exists('href', $sanitizedPayload['nested'] ?? []), 'protocol-relative links are omitted recursively');
check(($sanitizedPayload['nested']['image']['url'] ?? '') === '/assets/community-media/circles/maize.svg', 'local image resources are preserved');
check(($sanitizedPayload['nested']['local_href'] ?? '') === 'community.php?view=feed', 'local route references are preserved');
check(!vayuma_cm_contains_prohibited_reference($sanitizedPayload), 'sanitized nested payload passes the final recursive guard');

$nestedBadValues = [
    ['posts' => [['title' => 'Nested https://bad.example/path']]],
    ['posts' => [['body_paragraphs' => ['escaped https%3A%2F%2Fbad.example']]]],
    ['posts' => [['body' => 'double escaped https:\/\/bad.example']]],
    ['posts' => [['source_url' => '']],],
    ['posts' => [['href' => '//bad.example/path']]],
    ['posts' => [['title' => '<a href="/local" target="_blank">link</a>']]],
];
foreach ($nestedBadValues as $index => $value) {
    check(vayuma_cm_contains_prohibited_reference($value), "nested prohibited case {$index} is detected");
}

$coreSource = file_get_contents(__DIR__ . '/../vayuma/lib/community/core.php');
check(is_string($coreSource) && str_contains($coreSource, 'vayuma_cm_contains_prohibited_reference($dataOrError)'), 'shared community JSON envelope validates every success payload');

$localResponse = [
    'posts' => [[
        'title' => 'Maize in Kiambu',
        'body_paragraphs' => ['Mulch conserves soil moisture.'],
        'image_path' => '/assets/community-media/circles/maize.svg',
    ]],
];
check(!vayuma_cm_contains_prohibited_reference($localResponse), 'local images and safe text remain serializable');

// --- Artifact metadata fail-closed (mirrors the pipeline invariant) --------
$endpointMetadata = [
    'pool_meta' => ['source_health' => ['sources' => [[
        'id' => 'open_meteo_agriculture',
        'endpoint' => 'https://api.open-meteo.com/v1/forecast',
        'status' => 'ok',
    ]]]],
];
check(vayuma_cm_contains_prohibited_reference($endpointMetadata), 'embedded source endpoint URLs are detected in artifact metadata');
$scrubbedMetadata = vayuma_cm_sanitize_response_data($endpointMetadata);
check(!vayuma_cm_contains_prohibited_reference($scrubbedMetadata), 'sanitized endpoint metadata passes the recursive guard');
check(($scrubbedMetadata['pool_meta']['source_health']['sources'][0]['status'] ?? '') === 'ok', 'non-link health fields survive sanitization');
check(!isset($scrubbedMetadata['pool_meta']['source_health']['sources'][0]['endpoint']) || $scrubbedMetadata['pool_meta']['source_health']['sources'][0]['endpoint'] === '', 'endpoint values never survive sanitization with content');

// --- Encoded, obfuscated, and markup forms in posts ------------------------
$hostilePosts = [
    'markdown link' => ['posts' => [['title' => '[Guide](https://bad.example/x)']]],
    'percent-encoded scheme' => ['posts' => [['note' => 'Info %68ttp%3A%2F%2Fbad.example/path']]],
    'space-obfuscated scheme' => ['posts' => [['body' => 'Info h t t p : / /bad.example today']]],
    'protocol-relative host' => ['posts' => [['note' => 'See //cdn.bad.example/x.png now']]],
    'www host' => ['posts' => [['note' => 'See www.bad.example/x now']]],
    'external image URL' => ['posts' => [['image_url' => 'https://cdn.bad.example/x.webp']]],
    'target blank markup' => ['posts' => [['title' => '<a href="/local" target="_blank">open</a>']]],
];
foreach ($hostilePosts as $name => $value) {
    check(vayuma_cm_contains_prohibited_reference($value), "hostile post case detected: {$name}");
}
$approvedMedia = [
    'posts' => [
        ['image_url' => '/assets/community-media/circles/maize.svg'],
        ['image_url' => '/assets/community-media/' . str_repeat('a', 16) . '.webp'],
        ['image_url' => 'community_image.php?f=uploads/2026/12/' . str_repeat('b', 40) . '.webp'],
    ],
];
check(!vayuma_cm_contains_prohibited_reference($approvedMedia), 'approved seed media and hashed upload endpoint remain allowed');
$publisherAttribution = ['source' => ['name' => 'FAO News', 'url' => 'https://www.fao.org/news/example']];
$publisherSanitized = vayuma_cm_sanitize_response_data($publisherAttribution);
check(($publisherSanitized['source']['url'] ?? '') === 'https://www.fao.org/news/example', 'allowlisted publisher URL is retained only inside source attribution');
check(!vayuma_cm_contains_prohibited_reference($publisherSanitized), 'allowlisted publisher attribution passes the scoped safety check');
$hostileAttribution = vayuma_cm_sanitize_response_data(['source' => ['url' => 'https://evil.example/post']]);
check(!isset($hostileAttribution['source']['url']), 'unapproved publisher URL is removed');

fwrite(STDOUT, "PASS community zero-link safety (" . count($cases) . " sanitizer cases, recursive response scan, local image path allowlist, artifact metadata guard, and encoded-form detection)\n");
