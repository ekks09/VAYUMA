<?php
declare(strict_types=1);

/**
 * VAYUMA — build identity: the single source of truth for versioning.
 *
 * ---------------------------------------------------------------------------
 * THE PROBLEM THIS SOLVES
 * ---------------------------------------------------------------------------
 * 149 PHP files used to hand-mint their own cache tokens (`?v=2`, `?v=brand-2`,
 * `?v=20261218`, …) and the service worker carried a hand-bumped literal
 * (`vayuma-public-v54`). Nothing connected the three, so a deploy could ship a
 * new shell while browsers kept the HTML, the CSS and the cached asset bundle of
 * the previous release — the "I edited it but the app still shows the old
 * version" class of bug.
 *
 * ---------------------------------------------------------------------------
 * THE CONTRACT
 * ---------------------------------------------------------------------------
 * 1. One build identity per deploy: `vayuma_version_token()`. Resolution order,
 *    first hit wins (see vayuma_version_info()):
 *      env BUILD_SHA / RENDER_GIT_COMMIT / APP_VERSION / GIT_SHA  → real commit
 *      content hash of the shipped shell (sw.js, manifest.json, this file)
 *                                                                  → deterministic
 *    Render injects RENDER_GIT_COMMIT automatically, so a merged commit always
 *    produces its own identity with no extra configuration.
 * 2. Every browser-facing document is never cached, and every static asset URL
 *    carries a token derived from the FILE'S CONTENTS (plus the build identity).
 *    Content-hashed URLs are what makes `immutable` safe: the URL cannot outlive
 *    the bytes it describes. `admin-control.css?v=2` becomes
 *    `admin-control.css?v=2-9f3a1c2b7d`.
 * 3. HTML (`<meta name="app-version">`), JSON (`api/version.php`), the response
 *    header (`X-Vayuma-Version`) and the service worker cache name
 *    (`vayuma-static-<token>`) all report the SAME string, so a mismatch is
 *    detectable by the client (assets/js/vayuma-version-watch.js) and by CI
 *    (.github/workflows/production-smoke.yml → version-consistency job).
 *
 * Note this is *build* identity, not `includes/build_context.php`, which
 * classifies the *rendering surface* (web build vs installed PWA build).
 *
 * @package VAYUMA
 * @since   2026-12-22 consistent versioning enforcement
 */

/** Environment variables that may carry the deployed commit, in priority order. */
const VAYUMA_VERSION_ENV_KEYS = ['BUILD_SHA', 'RENDER_GIT_COMMIT', 'GIT_SHA', 'APP_VERSION', 'GITHUB_SHA'];

/** Files whose bytes define the shipped shell; used when no commit is available. */
const VAYUMA_SHELL_PROBES = ['sw.js', 'manifest.json', 'includes/app_version.php', 'includes/pwa.php'];

/** Static asset families that may be fingerprinted and cached immutably. */
const VAYUMA_ASSET_EXTENSIONS = ['css', 'js', 'mjs', 'woff2', 'woff', 'ttf', 'webp', 'png', 'jpg', 'jpeg', 'svg', 'gif', 'ico', 'avif', 'mp4', 'webm', 'm4v'];

/**
 * Application document root (the directory Apache serves, where sw.js lives).
 */
function vayuma_app_root(): string
{
    return dirname(__DIR__);
}

/**
 * Sanitise a candidate identity: commit-ish strings only, capped length.
 */
function vayuma_normalise_identity(string $candidate): string
{
    $candidate = trim($candidate);
    if ($candidate === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]{3,63}$/', $candidate)) {
        return '';
    }
    // Full 40-char SHAs are noisy in URLs and headers; 12 is unambiguous in practice.
    if (preg_match('/^[0-9a-f]{40}$/i', $candidate)) {
        $candidate = substr(strtolower($candidate), 0, 12);
    }
    return strtolower(str_replace('/', '-', $candidate));
}

/**
 * Content hash of the shipped shell, used when the deploy provides no commit.
 *
 * Deterministic across rebuilds of the same tree, and it changes whenever a
 * file that the browser must not reuse changes — which is exactly the property
 * a cache token needs.
 */
function vayuma_shell_hash(): string
{
    $root = vayuma_app_root();
    $material = '';
    foreach (VAYUMA_SHELL_PROBES as $probe) {
        $path = $root . '/' . $probe;
        if (is_file($path)) {
            $material .= $probe . ':' . (string)filesize($path) . ':' . sha1_file($path) . ';';
        }
    }
    return $material === '' ? '' : substr(sha1($material), 0, 12);
}

/**
 * Full build identity.
 *
 * @return array{token:string, source:string, env_key:?string, app_version:string, resolved_at:string}
 */
function vayuma_version_info(bool $refresh = false): array
{
    static $info = null;
    if ($info !== null && !$refresh) {
        return $info;
    }

    $token = '';
    $source = 'shell-hash';
    $envKey = null;
    $appVersion = '';

    foreach (VAYUMA_VERSION_ENV_KEYS as $key) {
        $value = getenv($key);
        if (!is_string($value) || trim($value) === '') {
            continue;
        }
        // APP_VERSION is a release label, not necessarily a commit: keep it as a
        // companion field, and only use it as the identity when it looks like one.
        $normalised = vayuma_normalise_identity($value);
        if ($key === 'APP_VERSION' && $normalised === '') {
            $appVersion = substr(preg_replace('/[^A-Za-z0-9._-]/', '', $value), 0, 32);
            continue;
        }
        if ($normalised !== '') {
            $token = $normalised;
            $source = 'env';
            $envKey = $key;
            break;
        }
    }

    if ($token === '') {
        $gitHead = vayuma_app_root() . '/.git/HEAD';
        if (is_file($gitHead)) {
            // Only readable inside a git checkout (never in the deployed image).
            $head = trim((string)file_get_contents($gitHead));
            if (preg_match('/^ref:\s*(.+)$/i', $head, $m) && is_file(vayuma_app_root() . '/.git/' . $m[1])) {
                $candidate = vayuma_normalise_identity(trim((string)file_get_contents(vayuma_app_root() . '/.git/' . $m[1])));
                if ($candidate !== '') {
                    $token = $candidate;
                    $source = 'git';
                }
            } elseif (preg_match('/^[0-9a-f]{40}$/i', $head)) {
                $token = substr(strtolower($head), 0, 12);
                $source = 'git';
            }
        }
    }

    if ($token === '') {
        $token = vayuma_shell_hash();
        $source = 'shell-hash';
    }
    if ($token === '') {
        // Last resort: process-stable so a single request never emits two tokens.
        static $fallback = null;
        $fallback ??= 'dev-' . substr(sha1(microtime(true) . PHP_VERSION), 0, 10);
        $token = $fallback;
        $source = 'fallback';
    }

    $info = [
        'token' => $token,
        'source' => $source,
        'env_key' => $envKey,
        'app_version' => $appVersion !== '' ? $appVersion : $token,
        'resolved_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    return $info;
}

/** The canonical build identity token (what every surface must agree on). */
function vayuma_version_token(): string
{
    return (string)vayuma_version_info()['token'];
}

/** Public JSON payload for api/version.php (no paths, no environment dump). */
function vayuma_version_payload(): array
{
    $info = vayuma_version_info();
    return [
        'version' => $info['token'],
        'app_version' => $info['app_version'],
        'identity_source' => $info['source'],
        'sw_cache_name' => vayuma_sw_cache_name(),
        'asset_token' => $info['token'],
        'server_time' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
}

/** The cache bucket a matching service worker build must use. */
function vayuma_sw_cache_name(): string
{
    return 'vayuma-static-' . preg_replace('/[^a-z0-9._-]/i', '-', vayuma_version_token());
}

/* --------------------------------------------------------------------------
 * Asset fingerprinting
 * ------------------------------------------------------------------------ */

/**
 * Resolve a page-relative asset URL to a filesystem path inside the document
 * root. Escapes, absolute paths and unknown extensions return null so the URL
 * is left untouched.
 */
function vayuma_asset_path(string $url): ?string
{
    $path = preg_replace('/[?#].*$/', '', $url);
    if ($path === null || $path === '' || preg_match('#^(?:https?:|data:|mailto:|tel:|blob:|//)#i', $path)) {
        return null;
    }
    $path = rawurldecode(ltrim($path, './'));
    if ($path === '' || str_contains($path, "\0") || str_starts_with($path, '/')) {
        return null;
    }
    $root = vayuma_app_root();
    $full = realpath($root . '/' . $path);
    if ($full === false || !is_file($full) || !str_starts_with($full, realpath($root) . DIRECTORY_SEPARATOR)) {
        return null;
    }
    $extension = strtolower(pathinfo($full, PATHINFO_EXTENSION));
    return in_array($extension, VAYUMA_ASSET_EXTENSIONS, true) ? $full : null;
}

/**
 * Request-local asset hash map, hydrated once from the shared temp file and
 * persisted once at shutdown — so rendering a page with 30 assets costs one
 * small file read and one atomic write, not 30 of each.
 *
 * @return array<string, array{size:int, mtime:int, hash:string}>
 */
function &vayuma_asset_map(): array
{
    static $map = null;
    static $loaded = false;
    if ($map === null) {
        $map = [];
    }
    if (!$loaded) {
        $loaded = true;
        $file = vayuma_asset_cache_file();
        if ($file !== null && is_file($file)) {
            $decoded = json_decode((string)file_get_contents($file), true);
            if (is_array($decoded)) {
                /** @var array<string, array{size:int, mtime:int, hash:string}> $decoded */
                $map = $decoded;
            }
        }
        register_shutdown_function('vayuma_asset_cache_flush');
    }
    return $map;
}

/** Persist the memoised hashes (atomic; best-effort — a read-only /tmp is fine). */
function vayuma_asset_cache_flush(): void
{
    static $flushed = false;
    $file = vayuma_asset_cache_file();
    if ($file === null || $flushed) {
        return;
    }
    $flushed = true;
    $map = vayuma_asset_map();
    if ($map === []) {
        return;
    }
    // Bound the map: it only ever needs the assets this deploy ships, and an
    // unbounded file is the kind of leak that turns into an ops incident.
    if (count($map) > 4000) {
        $map = array_slice($map, -4000, null, true);
    }
    $temp = $file . '.' . getmypid() . '.tmp';
    $json = json_encode($map, JSON_UNESCAPED_SLASHES);
    if ($json !== false && @file_put_contents($temp, $json) !== false) {
        @rename($temp, $file);
    }
}

function vayuma_asset_cache_file(): ?string
{
    $dir = sys_get_temp_dir();
    if (!is_dir($dir) || !is_writable($dir)) {
        return null;
    }
    // Keyed by build identity: a new deploy starts from a clean map, so a file
    // replaced by a different file of the same size cannot inherit its hash.
    return $dir . '/vayuma-asset-hashes-' . preg_replace('/[^a-z0-9._-]/i', '-', vayuma_version_token()) . '.json';
}

/**
 * Content hash for an asset file, 10 hex characters.
 *
 * Reused across requests through the memoised map, keyed by (path, size, mtime):
 * a deploy pays one scan of the assets it actually serves, and every later
 * request is served from the map.
 *
 * @param array<string, array{size:int, mtime:int, hash:string}> $map
 */
function vayuma_asset_hash(string $absolutePath, array &$map): string
{
    $size = (int)@filesize($absolutePath);
    $mtime = (int)@filemtime($absolutePath);
    $entry = $map[$absolutePath] ?? null;
    if (is_array($entry) && $entry['size'] === $size && $entry['mtime'] === $mtime) {
        return $entry['hash'];
    }
    $hash = substr(sha1_file($absolutePath) ?: sha1($absolutePath . $mtime), 0, 10);
    $map[$absolutePath] = ['size' => $size, 'mtime' => $mtime, 'hash' => $hash];
    return $hash;
}

/**
 * Stamp a page-relative asset URL with its content hash.
 *
 *   assets/css/brand.css?v=4            → assets/css/brand.css?v=4-6c1f2a9b8d
 *   frontend/js/pwa.js                  → frontend/js/pwa.js?v=build-<token>
 *
 * Idempotent: an already-stamped URL is returned unchanged. URLs that do not
 * resolve to a static asset inside the document root (API calls, uploads,
 * absolute links, data URIs) are returned untouched.
 */
function vayuma_asset_url(string $url): string
{
    if (trim($url) === '') {
        return $url;
    }
    $file = vayuma_asset_path($url);
    if ($file === null) {
        return $url;
    }
    $map = &vayuma_asset_map();
    $hash = vayuma_asset_hash($file, $map);
    $token = preg_replace('/[^a-z0-9._-]/i', '-', vayuma_version_token());

    // Split the URL into path, the existing ?v= token and any other parameters.
    $path = $url;
    $query = '';
    if (str_contains($url, '?')) {
        [$path, $query] = explode('?', $url, 2);
    }
    $fragment = '';
    if (str_contains($path, '#')) {
        [$path, $fragment] = explode('#', $path, 2);
        $fragment = '#' . $fragment;
    }
    $params = [];
    $version = '';
    parse_str($query, $params);
    if (isset($params['v'])) {
        $version = (string)$params['v'];
        unset($params['v']);
    }
    if ($version !== '' && str_ends_with($version, '-' . $hash)) {
        $params['v'] = $version;
        return $path . vayuma_build_query($params) . $fragment;
    }
    $base = $version !== '' ? $version : 'build-' . $token;
    $params['v'] = $base . '-' . $hash;
    return $path . vayuma_build_query($params) . $fragment;
}

/**
 * @param array<string, string|int> $params
 */
function vayuma_build_query(array $params): string
{
    if ($params === []) {
        return '';
    }
    $pairs = [];
    foreach ($params as $key => $value) {
        $pairs[] = rawurlencode((string)$key) . '=' . rawurlencode((string)$value);
    }
    return '?' . implode('&', $pairs);
}

/**
 * Stamp every fingerprintable relative asset URL inside an HTML document.
 *
 * Used by scripts/versioning/build_stamp.php (offline normalisation and the CI
 * check). Runtime pages call vayuma_asset_url() at the point of output instead,
 * so no request-time output buffering wraps the 187 page scripts.
 */
function vayuma_stamp_html(string $html): string
{
    $map = &vayuma_asset_map();
    $stamped = preg_replace_callback(
        '/(href|src)=(["\'])([^"\'\s]+\.(?:css|js|woff2|woff|png|jpe?g|webp|svg|gif|ico|avif|mjs))(?:\?[^"\'\s]*)?\2/i',
        static function (array $m) use (&$map): string {
            $candidate = $m[3];
            if (preg_match('#^(?:https?:|data:|//)#i', $candidate) || str_contains($candidate, 'php')) {
                return $m[0];
            }
            $file = vayuma_asset_path($candidate);
            if ($file === null) {
                return $m[0];
            }
            $hash = vayuma_asset_hash($file, $map);
            $query = '';
            if (preg_match('/\?([^"\'\s]*)$/', $candidate, $q)) {
                $query = $q[1];
            }
            $version = '';
            if ($query !== '' && preg_match('/(?:^|&)v=([^&]*)/', $query, $v)) {
                $version = rawurldecode($v[1]);
            }
            if ($version !== '' && str_ends_with($version, '-' . $hash)) {
                return $m[0];
            }
            $base = $version !== '' ? $version : 'build-' . preg_replace('/[^a-z0-9._-]/i', '-', (string)vayuma_version_info()['token']);
            $bare = preg_replace('/\?.*$/', '', $candidate);
            return $m[1] . '=' . $m[2] . $bare . '?v=' . rawurlencode($base . '-' . $hash) . $m[2];
        },
        $html
    ) ?? $html;
    return $stamped;
}

/* --------------------------------------------------------------------------
 * Document wiring
 * ------------------------------------------------------------------------ */

/**
 * Response headers that enforce the contract on every HTML document.
 *
 *   X-Vayuma-Version  — the identity the client compares against the page's meta
 *   Cache-Control     — HTML is never reused, even by a CDN holding a default TTL
 *
 * Safe to call repeatedly and from CLI (no-op). Pages that already declare a
 * stricter policy (47 scripts set `private, no-store` today) keep theirs: this
 * is a floor, applied only while no Cache-Control has been sent.
 */
function vayuma_version_headers(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    static $sent = false;
    if ($sent) {
        return;
    }
    $sent = true;
    header('X-Vayuma-Version: ' . preg_replace('/[^a-z0-9._-]/i', '-', vayuma_version_token()));
    $existing = null;
    foreach (headers_list() as $line) {
        if (stripos($line, 'cache-control:') === 0) {
            $existing = $line;
            break;
        }
    }
    if ($existing === null) {
        // no-store (not just no-cache): an account page must never be written to
        // a shared or bfcache-visible copy on a device used by several farmers.
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
}

/**
 * <head> metadata: the identity of the bundle that is about to be parsed.
 *
 * @return string markup for the meta tags (call sites escape nothing; values are
 *                already restricted to [a-z0-9._-]).
 */
function vayuma_version_meta(): string
{
    $info = vayuma_version_info();
    $clean = static fn(string $value): string => htmlspecialchars(preg_replace('/[^A-Za-z0-9._: -]/i', '', $value) ?? '', ENT_QUOTES, 'UTF-8');
    return '<meta name="app-version" content="' . $clean($info['token']) . '">' . "\n"
        . '<meta name="app-build" content="' . $clean($info['source']) . '">' . "\n"
        . '<meta name="app-cache" content="' . $clean(vayuma_sw_cache_name()) . '">' . "\n";
}

/** Convenience for templates: `<link rel="stylesheet" href="<?= vayuma_asset(...) ?>">`. */
function vayuma_asset(string $url): string
{
    return htmlspecialchars(vayuma_asset_url($url), ENT_QUOTES, 'UTF-8');
}
