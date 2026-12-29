<?php
/**
 * Shared safety functions for the serialized, zero-link community feed.
 * This policy is applied after the output allowlist is built, not merely while
 * ingesting records, so compromised or stale artifacts cannot leak links.
 */

declare(strict_types=1);

require_once __DIR__ . '/research_image.php';

/** Decode common nested encodings only for detection/sanitization. */
function vayuma_cm_decode_link_encodings(string $value): string
{
    for ($i = 0; $i < 6; $i++) {
        $before = $value;
        $value = str_replace(
            ['\\/', '\\u002f', '\\u002F', '\\u003a', '\\u003A'],
            ['/', '/', '/', ':', ':'],
            $value
        );
        $value = preg_replace_callback('/\\\\u00([0-9a-f]{2})/i', static function (array $m): string {
            return chr(hexdec($m[1]));
        }, $value) ?? $value;
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = rawurldecode($value);
        if ($value === $before) {
            break;
        }
    }
    return $value;
}

/** Remove external URL forms and markup while retaining readable anchor text. */
function strip_external_links_php(string $text): string
{
    if ($text === '') {
        return '';
    }

    $text = vayuma_cm_decode_link_encodings($text);
    // Remove markup first. This covers quoted, unquoted, single-quoted, nested,
    // and malformed anchor attributes; only visible text is retained.
    $text = strip_tags($text);
    // A control/space-tolerant scheme matcher catches obfuscated schemes such
    // as `h t t p : / /host` without removing surrounding sentence text.
    $text = preg_replace(
        '~(?:h\s*t\s*t\s*p\s*s?|f\s*t\s*p|m\s*a\s*i\s*l\s*t\s*o|t\s*e\s*l|j\s*a\s*v\s*a\s*s\s*c\s*r\s*i\s*p\s*t|d\s*a\s*t\s*a|f\s*i\s*l\s*e)\s*:\s*/?\s*/?\s*[^\s<>"\']*~iu',
        '',
        $text
    ) ?? $text;
    // Protocol-relative and www links can be clickable without an explicit
    // scheme. Do not strip ordinary slash-led local application paths.
    $text = preg_replace('~(?<![\w/])//(?:www\.)?(?:[a-z0-9-]+\.)+[a-z]{2,}(?:[^\s<>"\']*)?~iu', '', $text) ?? $text;
    $text = preg_replace('~(?<![\w@])www\.(?:[a-z0-9-]+\.)+[a-z]{2,}(?:[^\s<>"\']*)?~iu', '', $text) ?? $text;
    $text = preg_replace('/[\x00-\x20\x7f]+/u', ' ', $text) ?? $text;
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    return trim($text);
}

/** True only for a first-party path/reference; external URLs fail closed. */
function vayuma_cm_is_local_resource_reference(string $reference): bool
{
    $reference = trim(vayuma_cm_decode_link_encodings($reference));
    if ($reference === '' || preg_match('/[\\x00-\\x20\\x7f\\\\]/u', $reference)) {
        return false;
    }
    if ($reference[0] === '#') {
        return true;
    }
    if (str_starts_with($reference, '//') || preg_match('~^[a-z][a-z0-9+.-]*:~i', $reference)) {
        return false;
    }
    $path = parse_url($reference, PHP_URL_PATH);
    if (!is_string($path)) {
        return false;
    }
    foreach (explode('/', $path) as $segment) {
        if ($segment === '.' || $segment === '..') {
            return false;
        }
    }
    return true;
}

/**
 * Where the source manifest may be. Must match the ingestion resolver in
 * lib/community/ingest.php: in the production image the pipeline lives at
 * /opt/vayuma/community_seed_pipeline, which the old lookup never checked. A
 * missed manifest made every approved publisher URL look external, and the
 * zero-link assertion then failed the whole feed with a 500.
 *
 * @return list<string>
 */
function vayuma_cm_publisher_manifest_candidates(): array
{
    $candidates = [];
    $env = trim((string)(getenv('VAYUMA_FEED_PIPELINE_DIR') ?: ''));
    if ($env !== '') {
        $candidates[] = $env . '/sources.json';
    }
    $candidates[] = '/opt/vayuma/community_seed_pipeline/sources.json';
    $candidates[] = dirname(__DIR__, 4) . '/scripts/community_seed_pipeline/sources.json';
    return array_values(array_unique($candidates));
}

/** The first readable publisher manifest, or null. */
function vayuma_cm_publisher_manifest(): ?array
{
    foreach (vayuma_cm_publisher_manifest_candidates() as $file) {
        if (!is_file($file) || !is_readable($file)) {
            continue;
        }
        $manifest = json_decode((string)@file_get_contents($file), true);
        return is_array($manifest) ? $manifest : null;
    }
    return null;
}

/** True only for an HTTPS attribution URL on an enabled manifest publisher host. */
function vayuma_cm_is_approved_publisher_url(string $url): bool
{
    $parts = parse_url(trim($url));
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return false;
    $host = strtolower((string)$parts['host']);
    $manifest = vayuma_cm_publisher_manifest();
    foreach (($manifest['sources'] ?? []) as $source) {
        if (empty($source['enabled']) || empty($source['public_feed_eligible'])) continue;
        foreach ((array)($source['allowed_hosts'] ?? []) as $allowed) {
            if ($host === strtolower((string)$allowed)) return true;
        }
    }
    return false;
}

/**
 * True only for the exact image URL of a currently verified research grant.
 * Used for `image.url` only. Re-checked on every feed response.
 */
function vayuma_cm_is_approved_research_image_url(string $url): bool
{
    return vayuma_research_grant_for_url($url, vayuma_research_source_grants(vayuma_cm_publisher_manifest() ?? [])) !== null;
}

/** True only for the pipeline's first-party community media namespace. */
function vayuma_cm_is_local_image_path(string $path): bool
{
    $isSeedMedia = preg_match('~^/assets/community-media/[A-Za-z0-9._/-]+$~D', $path) === 1;
    $isCommunityUpload = preg_match(
        '~^/?community_image\\.php\\?f=uploads(?:/u)?/\\d{4}/\\d{2}/[a-f0-9]{40}\\.(?:webp|jpe?g|png)$~iD',
        $path
    ) === 1;
    $isDatabaseMedia = preg_match('~^/?community_image\\.php\\?id=[1-9][0-9]{0,18}$~D', $path) === 1;
    return ($isSeedMedia || $isCommunityUpload || $isDatabaseMedia) && vayuma_cm_is_local_resource_reference($path);
}

/** Recursively remove external references before the final response assertion. */
function vayuma_cm_sanitize_response_data(mixed $value, string $parentKey = ''): mixed
{
    if (is_array($value)) {
        $clean = [];
        foreach ($value as $key => $child) {
            $keyText = is_string($key) ? $key : '';
            if ($keyText !== '' && preg_match('/(?:^|_)(?:source|external)_?(?:url|link)(?:$|_)/i', $keyText)) {
                continue;
            }
            if ($keyText === 'url' && $parentKey === 'source' && is_string($child)
                && vayuma_cm_is_approved_publisher_url($child)) {
                $clean[$key] = trim($child);
                continue;
            }
            // The verified image object carries exactly one external URL: image.url,
            // and only when it matches a current per-image grant.
            if ($keyText === 'url' && $parentKey === 'image' && is_string($child)
                && vayuma_cm_is_approved_research_image_url($child)) {
                $clean[$key] = trim($child);
                continue;
            }
            if ($keyText !== '' && preg_match('/(?:url|link|href|src|image_path)$/i', $keyText)) {
                if (is_string($child) && vayuma_cm_is_local_resource_reference($child)) {
                    $clean[$key] = trim(vayuma_cm_decode_link_encodings($child));
                }
                continue;
            }
            $clean[$key] = vayuma_cm_sanitize_response_data($child, $keyText);
        }
        return $clean;
    }
    if (is_string($value)) {
        return strip_external_links_php($value);
    }
    return $value;
}

/** Detect encoded/escaped external references recursively in response values. */
function vayuma_cm_contains_prohibited_reference(mixed $value, string $parentKey = ''): bool
{
    if (is_array($value)) {
        foreach ($value as $key => $child) {
            if (is_string($key) && $key === 'url' && $parentKey === 'source'
                && is_string($child) && vayuma_cm_is_approved_publisher_url($child)) continue;
            if (is_string($key) && $key === 'url' && $parentKey === 'image'
                && is_string($child) && vayuma_cm_is_approved_research_image_url($child)) continue;
            if (is_string($key) && (preg_match('/(?:^|_)(?:source|external)_?(?:url|link)(?:$|_)/i', $key)
                || vayuma_cm_contains_prohibited_reference($key))) {
                return true;
            }
            if (vayuma_cm_contains_prohibited_reference($child, (string)$key)) {
                return true;
            }
        }
        return false;
    }
    if (!is_string($value)) {
        return false;
    }

    $decoded = vayuma_cm_decode_link_encodings($value);
    if (preg_match('~<[^>]*\btarget\s*=\s*["\']?_blank\b~i', $decoded)) {
        return true;
    }
    // Test a compact copy as well as the original: encoded whitespace, control
    // characters, and backslash escapes cannot make a scheme invisible.
    $compact = preg_replace('/[\x00-\x20\x7f\\\\]+/u', '', $decoded) ?? $decoded;
    if (preg_match('~(?:https?|ftp|mailto|tel|javascript|data|file)\s*:~i', $compact)) {
        return true;
    }
    // Protocol-relative and www hosts are tested on both the decoded original
    // and the compacted copy so removing whitespace cannot hide a host.
    foreach ([$decoded, $compact] as $candidate) {
        if (preg_match('~(?:^|[^a-z0-9])//(?:www\.)?(?:[a-z0-9-]+\.)+[a-z]{2,}~i', $candidate)) {
            return true;
        }
        if (preg_match('~(?:^|[^a-z0-9@])www\.(?:[a-z0-9-]+\.)+[a-z]{2,}~i', $candidate)) {
            return true;
        }
    }
    return false;
}
