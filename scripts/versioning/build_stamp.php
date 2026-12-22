#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * VAYUMA — build stamp tool (deploy-time versioning gate).
 *
 *   php scripts/versioning/build_stamp.php --json
 *   php scripts/versioning/build_stamp.php --check
 *   php scripts/versioning/build_stamp.php --check --fail-on-drift
 *   php scripts/versioning/build_stamp.php --write
 *
 * WHY
 * includes/app_version.php is the source of truth, and the shared <head> emits
 * content-hashed URLs. But 149 page scripts still carry hand-minted tokens
 * (`?v=2`, `?v=20261218`) that do not change when the file changes — the exact
 * drift that makes a deploy look like it "didn't take".
 *
 * WHAT IT DOES
 *   --json    print the resolved build identity (what CI/Render records per deploy)
 *   --check   report every static asset URL whose token is not the file's content
 *             hash, i.e. an asset a browser can legitimately keep serving stale.
 *             Exits 0 by default so it can annotate a build without blocking it.
 *   --write   normalise those URLs in place (deterministic, idempotent): appends
 *             the content hash to the existing token, leaving release intent
 *             `?v=20261218` readable as `?v=20261218-83d8c0d54f`.
 *
 * It only rewrites quoted href/src attributes pointing at assets that exist under
 * the document root. PHP endpoints, absolute URLs, uploads and data URIs are left
 * exactly as they are.
 */

$root = dirname(__DIR__, 2);
require_once $root . '/VAYUMA_8/vayuma/includes/app_version.php';

$argvv = array_slice($argv, 1);
$flags = static fn(string $flag): bool => in_array($flag, $argvv, true);
$quiet = $flags('--quiet');

/** @return string[] php files under the web root, excluding vendor/test fixtures */
function vayuma_stamp_targets(string $root): array
{
    $skip = ['node_modules', 'uploads', 'backups', '.git', 'vendor', 'staging'];
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root . '/VAYUMA_8/vayuma', FilesystemIterator::SKIP_DOTS),
            static function ($current) use ($skip): bool {
                $name = $current->getFilename();
                if ($current->isDir()) {
                    return !in_array($name, $skip, true);
                }
                return substr($name, -4) === '.php';
            }
        ),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $file) {
        if ($file->isFile()) {
            $files[] = $file->getPathname();
        }
    }
    sort($files);
    return $files;
}

if ($flags('--json')) {
    echo json_encode(vayuma_version_payload() + ['app_root' => vayuma_app_root()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

$targets = vayuma_stamp_targets($root);
$driftFiles = 0;
$driftUrls = 0;
$examples = [];

foreach ($targets as $file) {
    $original = (string)file_get_contents($file);
    $stamped = vayuma_stamp_html($original);
    if ($stamped === $original) {
        continue;
    }
    $driftFiles++;
    preg_match_all('/(href|src)="((?:assets|frontend)\/[^"]+\.(?:css|js|woff2|png|jpe?g|webp|svg|gif|ico)[^"]*)"/', $stamped, $found);
    $driftUrls += count($found[2]);
    if (count($examples) < 8) {
        foreach (array_slice($found[2], 0, 2) as $url) {
            $examples[] = str_replace($root . '/', '', $file) . '  →  ' . $url;
        }
    }
    if ($flags('--write')) {
        file_put_contents($file, $stamped);
    }
}
vayuma_asset_cache_flush();

if ($flags('--write')) {
    printf("build identity %s (%s)\nnormalised asset tokens in %d file(s)\n",
        vayuma_version_token(), (string)vayuma_version_info()['source'], $driftFiles);
    // Measured 2026-12-22: a repo-wide rewrite touches 139 page scripts and
    // invalidates 18 audit suites that pin exact `?v=` strings with terminators
    // (e.g. `?v=20261218"`). It is idempotent and safe to re-run, but land it as
    // its own reviewed commit with `node --test VAYUMA_8/tests/*.test.cjs` in front
    // of you — never folded into a feature branch.
    echo "CAUTION: run the VAYUMA_8 test suite after --write; audit suites pin exact token strings.\n";
    exit(0);
}

if (!$quiet) {
    printf("VAYUMA build identity: %s  (source: %s, sw cache: %s)\n",
        vayuma_version_token(), (string)vayuma_version_info()['source'], vayuma_sw_cache_name());
    printf("page scripts whose asset tokens are not content hashes: %d (URLs: %d)\n", $driftFiles, $driftUrls);
    foreach ($examples as $example) {
        echo "  " . $example . "\n";
    }
    if ($driftFiles > 0) {
        echo "  Run `php scripts/versioning/build_stamp.php --write` to normalise them in one commit.\n";
        echo "  Until then those URLs are served with max-age=0, must-revalidate (never immutable),\n";
        echo "  so a changed file is picked up on the next conditional request.\n";
    }
}
exit($flags('--fail-on-drift') && $driftFiles > 0 ? 1 : 0);
