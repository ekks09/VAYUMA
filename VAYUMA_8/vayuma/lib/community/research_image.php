<?php
/**
 * Image rights, validation and output for externally sourced Community items.
 *
 * Rule: an image is shown only when it has its OWN verified rights grant.
 * A publisher's domain being approved does not authorise every image hosted
 * there, and a source-level text-reuse flag never authorises an image.
 *
 * Lifecycle (each step has a single owner):
 *   1. extraction      scripts/community_seed_pipeline/fetch_sources.py proposes a candidate
 *   2. grant lookup    vayuma_research_grant_for_url(): the URL must sit under a verified grant
 *   3. probe           vayuma_research_image_probe(): HTTPS, redirects, host, type, dimensions
 *                      (ingest time only; never on a farmer's feed request)
 *   4. persistence     research_staging.php stores the grant's rights metadata with the image
 *   5. read            vayuma_research_image_output(): re-checks grant and URL, then emits `image`
 *   6. sanitise        feed_safety.php allows exactly that one URL under `image.url`
 *   7. CSP             community.php allows only the grant hosts as image origins
 *
 * Pure functions. The probe takes its network transport and DNS resolver as
 * parameters so tests can run without the network.
 */
declare(strict_types=1);
require_once __DIR__ . '/research_policy.php';

const VAYUMA_RESEARCH_IMAGE_TYPES = ['image/jpeg' => IMAGETYPE_JPEG, 'image/png' => IMAGETYPE_PNG, 'image/webp' => IMAGETYPE_WEBP];
const VAYUMA_RESEARCH_IMAGE_MAX_BYTES = 5242880;
const VAYUMA_RESEARCH_IMAGE_MIN_EDGE = 200;
const VAYUMA_RESEARCH_IMAGE_MAX_REDIRECTS = 3;
// Short identifiers only. No free text, no URLs.
const VAYUMA_RESEARCH_IMAGE_LICENCES = ['CC0-1.0', 'CC-BY-4.0', 'CC-BY-SA-4.0', 'written-permission', 'publisher-embed'];
// 'ai_generated' and 'logo' are deliberately absent: they can never be shown as a field photograph or main image.
const VAYUMA_RESEARCH_IMAGE_KINDS = ['photo', 'diagram', 'infographic', 'illustration'];

/** Syntactic and policy checks for any image URL. No network. */
function vayuma_research_image_url_is_safe(string $url): bool
{
    if ($url === '' || strlen($url) > 1200 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
        return false;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https') return false;
    if (isset($parts['user']) || isset($parts['pass'])) return false;
    if (isset($parts['port']) && (int)$parts['port'] !== 443) return false;
    $host = strtolower((string)($parts['host'] ?? ''));
    if ($host === '' || $host === 'localhost' || !str_contains($host, '.')) return false;
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) return false;
    if (preg_match('/\.(local|internal|localdomain|lan)$/', $host) === 1) return false;
    if (preg_match('/^[a-z0-9.-]+$/', $host) !== 1) return false;
    foreach (explode('/', (string)($parts['path'] ?? '')) as $segment) {
        if ($segment === '.' || $segment === '..') return false;
    }
    return true;
}

/** True for any address that is not public (private, loopback, link-local, reserved, metadata). */
function vayuma_research_ip_is_public(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

/**
 * Validate one per-image rights record. Returns the normalised record or null.
 *
 * A grant names ONE image file (image_url), never a folder or a domain. It must carry
 * the traceability fields: creator, institution, licence URL, commercial and
 * modification status, verification process, verifier and date. A record missing any
 * of them is rejected, so an incomplete record can never authorise an image.
 */
function vayuma_research_grant_normalise(array $grant, array $sourceHosts): ?array
{
    $imageUrl = trim((string)($grant['image_url'] ?? ''));
    if (!vayuma_research_image_url_is_safe($imageUrl)) return null;
    if (preg_match('/\.(?:jpe?g|png|webp)$/i', (string)parse_url($imageUrl, PHP_URL_PATH)) !== 1) return null;
    $host = strtolower((string)parse_url($imageUrl, PHP_URL_HOST));
    if (!in_array($host, array_map('strtolower', $sourceHosts), true)) return null;
    if (($grant['rights_status'] ?? '') !== 'verified_reusable') return null;
    $licence = (string)($grant['licence'] ?? '');
    if (!in_array($licence, VAYUMA_RESEARCH_IMAGE_LICENCES, true)) return null;
    $kind = (string)($grant['kind'] ?? '');
    if (!in_array($kind, VAYUMA_RESEARCH_IMAGE_KINDS, true)) return null;
    $category = (string)($grant['visual_category'] ?? '');
    if (!vayuma_research_visual_category_valid($category)) return null;
    $basis = trim((string)($grant['basis'] ?? ''));
    if ($basis === '' || strlen($basis) > 255) return null;
    $attribution = trim((string)($grant['attribution'] ?? ''));
    if (strlen($attribution) < 3 || strlen($attribution) > 200) return null;
    // Attribution is displayed text: it must never carry a link or scheme.
    if (preg_match('~(?:https?|ftp)\s*:|www\.|//|[<>]~i', $attribution) === 1) return null;
    $verifiedAt = (string)($grant['verified_at'] ?? '');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $verifiedAt);
    if (!$date || $date->format('Y-m-d') !== $verifiedAt) return null;

    // Traceability fields (all required, all short plain text, no links).
    $text = static function (mixed $v, int $min, int $max): ?string {
        $t = trim((string)$v);
        if (strlen($t) < $min || strlen($t) > $max) return null;
        return preg_match('~(?:https?|ftp)\s*:|www\.|//|[<>]~i', $t) === 1 ? null : $t;
    };
    $creator = $text($grant['creator'] ?? '', 2, 120);
    $institution = $text($grant['institution'] ?? '', 2, 120);
    $verifiedBy = $text($grant['verified_by'] ?? '', 2, 80);
    $process = $text($grant['verification_process'] ?? '', 10, 200);
    if ($creator === null || $institution === null || $verifiedBy === null || $process === null) return null;
    $licenceUrl = trim((string)($grant['licence_url'] ?? ''));
    if (!vayuma_research_image_url_is_safe($licenceUrl)) return null;
    if (($grant['commercial_use'] ?? '') !== 'permitted') return null;
    if (!in_array(($grant['modifications'] ?? ''), ['permitted', 'not_permitted'], true)) return null;

    return [
        'image_url' => $imageUrl, 'host' => $host, 'licence' => $licence, 'kind' => $kind,
        'visual_category' => $category, 'basis' => $basis, 'attribution' => $attribution,
        'verified_at' => $verifiedAt, 'creator' => $creator, 'institution' => $institution,
        'licence_url' => $licenceUrl, 'commercial_use' => 'permitted',
        'modifications' => (string)$grant['modifications'], 'verification_process' => $process,
        'verified_by' => $verifiedBy,
    ];
}

/**
 * All valid grants for enabled, public-eligible sources, keyed by source id.
 * @param array<string,mixed> $manifest parsed sources.json
 * @return array<string, array{hosts: list<string>, grants: list<array>}>
 */
function vayuma_research_source_grants(array $manifest): array
{
    $out = [];
    foreach (($manifest['sources'] ?? []) as $source) {
        if (!is_array($source) || empty($source['enabled']) || empty($source['public_feed_eligible'])) continue;
        $hosts = array_map('strtolower', array_map('strval', (array)($source['allowed_hosts'] ?? [])));
        $grants = [];
        foreach ((array)($source['image_grants'] ?? []) as $raw) {
            if (!is_array($raw)) continue;
            $normal = vayuma_research_grant_normalise($raw, $hosts);
            if ($normal !== null) $grants[] = $normal;
        }
        if ($grants !== []) $out[(string)($source['id'] ?? '')] = ['hosts' => $hosts, 'grants' => $grants];
    }
    return $out;
}

/**
 * The verified grant for this exact image file, or null. Matching is exact:
 * a folder or a sibling file is never covered by another file's grant.
 * @param array<string, array{hosts: list<string>, grants: list<array>}> $sourceGrants
 */
function vayuma_research_grant_for_url(string $url, array $sourceGrants): ?array
{
    if (!vayuma_research_image_url_is_safe($url)) return null;
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    foreach ($sourceGrants as $entry) {
        foreach ($entry['grants'] as $grant) {
            if ($grant['host'] === $host && $grant['image_url'] === $url) {
                return $grant;
            }
        }
    }
    return null;
}

/**
 * Allowed image origins for the CSP img-src directive. Only hosts that have at
 * least one verified grant. Returns [] when no grants exist, leaving the CSP unchanged.
 * @param array<string, array{hosts: list<string>, grants: list<array>}> $sourceGrants
 * @return list<string>
 */
function vayuma_research_approved_image_origins(array $sourceGrants): array
{
    $origins = [];
    foreach ($sourceGrants as $entry) {
        foreach ($entry['grants'] as $grant) {
            $origins['https://' . $grant['host']] = true;
        }
    }
    $list = array_keys($origins);
    sort($list);
    return $list;
}

/**
 * Probe one candidate image at ingest time. Validates each redirect hop, the
 * destination addresses, the HTTP status, the content type and the decoded
 * dimensions. The image bytes are inspected and then discarded; they are never stored.
 *
 * @param callable(string,string):array{status:int,location:?string,content_type:string,body:string} $transport
 *        ($url, $pinnedIp) => response. The real transport pins the connection to $pinnedIp.
 * @param callable(string):list<string> $resolver host => IP addresses
 * @param list<string> $allowedHosts hosts a redirect may land on (the grant's host only)
 * @return array{ok:bool, reason:string, width?:int, height?:int, content_type?:string, final_url?:string}
 */
function vayuma_research_image_probe(string $url, callable $transport, callable $resolver, array $allowedHosts): array
{
    $current = $url;
    $allowed = array_map('strtolower', $allowedHosts);
    for ($hop = 0; $hop <= VAYUMA_RESEARCH_IMAGE_MAX_REDIRECTS; $hop++) {
        if (!vayuma_research_image_url_is_safe($current)) return ['ok' => false, 'reason' => 'unsafe_url'];
        $host = strtolower((string)parse_url($current, PHP_URL_HOST));
        if (!in_array($host, $allowed, true)) return ['ok' => false, 'reason' => 'host_not_granted'];
        $ips = array_values(array_filter((array)$resolver($host), 'is_string'));
        if ($ips === []) return ['ok' => false, 'reason' => 'dns_failed'];
        foreach ($ips as $ip) {
            if (!vayuma_research_ip_is_public($ip)) return ['ok' => false, 'reason' => 'private_address'];
        }
        $response = $transport($current, $ips[0]);
        $status = (int)($response['status'] ?? 0);
        if ($status >= 300 && $status < 400) {
            $location = (string)($response['location'] ?? '');
            if ($location === '') return ['ok' => false, 'reason' => 'redirect_without_location'];
            $next = parse_url($location, PHP_URL_HOST) === null ? '' : $location;
            if ($next === '' || !vayuma_research_image_url_is_safe($next)) return ['ok' => false, 'reason' => 'unsafe_redirect'];
            $current = $next;
            continue;
        }
        if ($status !== 200) return ['ok' => false, 'reason' => 'http_status_' . $status];

        $declared = strtolower(trim(explode(';', (string)($response['content_type'] ?? ''))[0]));
        if (!array_key_exists($declared, VAYUMA_RESEARCH_IMAGE_TYPES)) return ['ok' => false, 'reason' => 'content_type_not_image'];
        $body = (string)($response['body'] ?? '');
        if ($body === '' || strlen($body) > VAYUMA_RESEARCH_IMAGE_MAX_BYTES) return ['ok' => false, 'reason' => 'size_out_of_range'];
        $info = @getimagesizefromstring($body);
        if (!is_array($info) || ($info[2] ?? 0) !== VAYUMA_RESEARCH_IMAGE_TYPES[$declared]) {
            return ['ok' => false, 'reason' => 'bytes_do_not_match_type'];
        }
        $width = (int)$info[0];
        $height = (int)$info[1];
        if ($width < VAYUMA_RESEARCH_IMAGE_MIN_EDGE || $height < VAYUMA_RESEARCH_IMAGE_MIN_EDGE) {
            return ['ok' => false, 'reason' => 'too_small'];
        }
        return ['ok' => true, 'reason' => 'verified', 'width' => $width, 'height' => $height,
            'content_type' => $declared, 'final_url' => $current];
    }
    return ['ok' => false, 'reason' => 'too_many_redirects'];
}

/**
 * Real HTTPS transport for ingest. Redirects are NOT followed by curl; the probe
 * handles them. The connection is pinned to the already-validated IP, which
 * defeats DNS rebinding between validation and fetch. Not exercised by the
 * sandbox tests (no publisher network access); see the deployment notes.
 */
function vayuma_research_http_transport(string $url, string $pinnedIp): array
{
    $host = (string)parse_url($url, PHP_URL_HOST);
    $headers = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_RESOLVE => [$host . ':443:' . $pinnedIp],
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
            $pos = strpos($line, ':');
            if ($pos !== false) $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$bodyBuffer): int {
            $bodyBuffer = ($bodyBuffer ?? '') . $chunk;
            return strlen($chunk);
        },
        CURLOPT_USERAGENT => 'VAYUMA-Community-ImageCheck/1.0',
    ]);
    $bodyBuffer = '';
    $ok = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $body = is_string($ok) || $ok === true ? $bodyBuffer : '';
    if (strlen($body) > VAYUMA_RESEARCH_IMAGE_MAX_BYTES) $body = '';
    return [
        'status' => $status,
        'location' => $headers['location'] ?? null,
        'content_type' => $headers['content-type'] ?? '',
        'body' => $body,
    ];
}

/** Real DNS resolver for ingest: all A and AAAA records for a host. */
function vayuma_research_dns_resolver(string $host): array
{
    $ips = (array)(gethostbynamel($host) ?: []);
    foreach ((array)(dns_get_record($host, DNS_AAAA) ?: []) as $record) {
        if (isset($record['ipv6'])) $ips[] = (string)$record['ipv6'];
    }
    return $ips;
}

/**
 * Read-time output for the feed. Re-checks the grant and URL. Returns the
 * frontend image object, or null. No network, and no dimensions are invented.
 *
 * @param array<string,mixed> $row a community_research_sources row
 * @param array<string, array{hosts: list<string>, grants: list<array>}> $sourceGrants
 * @return array{url:string,w:int,h:int,credit:string,license:string,kind:string,category:string}|null
 */
function vayuma_research_image_output(array $row, array $sourceGrants): ?array
{
    if (($row['content_format'] ?? '') !== 'image' || ($row['image_rights_status'] ?? '') !== 'verified_reusable') return null;
    $url = trim((string)($row['source_image_url'] ?? ''));
    $grant = vayuma_research_grant_for_url($url, $sourceGrants);
    if ($grant === null) return null;
    $w = (int)($row['image_width'] ?? 0);
    $h = (int)($row['image_height'] ?? 0);
    if ($w < VAYUMA_RESEARCH_IMAGE_MIN_EDGE || $h < VAYUMA_RESEARCH_IMAGE_MIN_EDGE) return null;
    return [
        'url' => $url,
        'w' => $w,
        'h' => $h,
        // The rights ledger is the source of truth for credit, not the row.
        'credit' => $grant['attribution'],
        'license' => $grant['licence'],
        'kind' => $grant['kind'],
        'category' => $grant['visual_category'],
    ];
}
