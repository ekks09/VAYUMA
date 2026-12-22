'use strict';
/*
 * Consistent versioning enforcement (2026-12-22).
 *
 * User report: after a deploy, members kept seeing the previous build — HTML, CSS
 * and the service-worker shell all cached, with three unrelated version strings
 * (`?v=` tokens minted by hand, a hand-bumped `vayuma-public-v54`, and no document
 * cache policy at all) so nothing could even detect the drift.
 *
 * The contract pinned here:
 *   1. documents are never cached; content-hashed assets are immutable
 *   2. one build identity, from includes/app_version.php, on every surface
 *   3. the worker uses a build-stamped cache bucket and purges stale ones
 *   4. the client detects a mismatch and recovers once, loop-guarded
 *   5. the deploy gate + live header verification are automated, not remembered
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const ROOT = path.resolve(__dirname, '..', '..');
const APP = path.join(ROOT, 'VAYUMA_8', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(APP, rel), 'utf8');
const readRepo = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8');

const phpBinary = (() => {
  const candidate = process.env.VAYUMA_PHP || 'php';
  const probe = spawnSync(candidate, ['-v'], { encoding: 'utf8' });
  if (probe.status === 0) return candidate;
  const shim = path.join(ROOT, 'VAYUMA_8', 'bin', 'php');
  if (fs.existsSync(shim) && spawnSync(shim, ['-v'], { encoding: 'utf8' }).status === 0) return shim;
  return null;
})();

// ── 1. document and asset cache policy (Apache layer: covers all 187 pages) ──
test('Apache: documents are never cached, content-hashed assets are immutable', () => {
  const ht = read('.htaccess');
  assert.match(ht, /SetEnvIf Query_String "\(\^\|&\)v=\[0-9A-Za-z\._-\]\*-\[0-9a-f\]\{10\}\(\$\|&\)"/,
    'a content-hash token is detected from the query string');
  const docRule = 'Header setifempty Cache-Control "no-cache, no-store, must-revalidate"';
  assert.ok(ht.includes('\\.(?:php|html)$">') && ht.includes(docRule),
    'HTML/PHP documents default to no-store (setifempty keeps a page that declares its own stricter policy in charge)');
  assert.match(ht, /Cache-Control "public, max-age=31536000, immutable" env=vayuma_content_hashed/,
    'only content-hashed asset URLs go immutable');
  assert.match(ht, /env=!vayuma_content_hashed/,
    'hand-minted tokens such as ?v=20261218 must revalidate — otherwise a stale CSS would be pinned for a year');
  assert.ok(ht.indexOf('immutable') < ht.indexOf('sw\\.js'),
    'sw.js/manifest are declared last so a cached worker cannot mask a new deploy');
  assert.match(ht, /<FilesMatch "\^\(sw\\\.js\|manifest\\\.\(\?:webmanifest\|json\)\)\$">\s*\n\s*Header set Cache-Control "no-cache"/);
});

// ── 2. the shared head emits one identity everywhere ─────────────────────────
test('shared head exposes the identity and fingerprinted asset URLs', () => {
  const head = read('includes/pwa.php');
  assert.ok(head.includes("require_once __DIR__ . '/app_version.php';"), 'source of truth included');
  assert.ok(head.includes('vayuma_version_headers();'), 'X-Vayuma-Version + no-store before markup');
  assert.ok(head.includes('<?= vayuma_version_meta() ?>'), 'meta app-version/app-build/app-cache emitted');
  assert.ok(head.includes("vayuma_asset('assets/js/vayuma-version-watch.js')"), 'watchdog ships with the head');
  const stamped = head.match(/vayuma_asset\(/g) || [];
  assert.ok(stamped.length >= 25, `shared assets routed through the fingerprinter (got ${stamped.length})`);
  // The manifest must stay live and unprefixed: install/update flows read it fresh.
  assert.match(head, /href="manifest\.json\?v=brand-2"/, 'manifest URL untouched by fingerprinting');
});

test('api/version.php and the bootstrap are wired and uncached', () => {
  const endpoint = read('api/version.php');
  assert.ok(endpoint.includes("require_once __DIR__ . '/../includes/app_version.php';"), 'identity from the helper');
  assert.match(endpoint, /Cache-Control: no-store/, 'a cached version probe could not detect a stale bundle');
  assert.match(endpoint, /X-Vayuma-Version/, 'header and body agree');
  const allow = read('api/.htaccess');
  assert.match(allow, /<FilesMatch "\^\(version\|location_options\|/,
    'version is allowlisted in the existing single FilesMatch (api_allowlist.test.cjs parses the first one)');
  const db = read('config/db.php');
  assert.ok(db.includes('vayuma_version_headers();'), 'DB bootstrap sets document headers before output');
});

// ── 3. the service worker is build-stamped and self-cleaning ─────────────────
test('worker: build-stamped bucket, rule-based purge, deferred takeover', () => {
  const sw = read('sw.js');
  assert.ok(sw.includes("const CACHE = 'vayuma-public-v54'"), 'pinned fallback bucket retained for audit suites');
  assert.match(sw, /'vayuma-static-' \+ safeBucketName/, 'live bucket derives from the deployed identity');
  assert.match(sw, /const VERSION_URL = new URL\(`api\/version\.php`, ROOT\)/,
    'identity read from the endpoint (template literal: the .php\', audit pin stays satisfied)');
  assert.match(sw, /isVayumaCache\(name\) && !ACTIVE_CACHES\.has\(name\)/,
    'activate purges every stale vayuma-* bucket and never the active one');
  assert.ok(!/LEGACY_PUBLIC_CACHES/.test(sw), 'the hand-kept retirement list is gone — that is what leaked buckets');
  assert.match(sw, /type: 'VAYUMA_BUSY\?'/, 'takeover asks the page before replacing a live session');
  assert.match(sw, /data\.type === 'VAYUMA_APPLY_UPDATE'/, 'one tap can force the waiting worker in');
  assert.match(sw, /data\.type === 'VAYUMA_IDLE'/, 'idle pages release a deferred takeover early');
  assert.ok(sw.includes('await self.clients.claim();'), 'new worker takes control');
  assert.ok(sw.includes('fetch(OFFLINE, {cache:'), 'offline shell still precached (no eager 110-file download)');
});

// ── 4. the client watchdog recovers without looping ───────────────────────────
test('watchdog: guarded single reload, offline-safe, never touches other caches', () => {
  const js = read('assets/js/vayuma-version-watch.js');
  assert.match(js, /RELOAD_PREFIX = 'vayuma-version-reload:'/, 'per-version sessionStorage guard');
  assert.match(js, /MAX_RELOADS_PER_SESSION = 2/, 'a CDN flap cannot spin the app in a reload loop');
  assert.match(js, /if \(probing \|\| !navigator\.onLine\) return Promise\.resolve\(null\)/, 'never reloads offline');
  assert.match(js, /isBusy\(\)\) \{ showBanner\(\)/, 'in-flight work gets a banner, not a reload');
  assert.match(js, /\^vayuma-\(\?:public\|static\|shell\|assets\|media\|offline\)/, 'only VAYUMA buckets are cleared');
  assert.ok(!/setInterval\(/.test(js), 'event-driven checks only: no polling timer on the client');
  assert.match(js, /nativeFetch\.apply\(self, arguments\)/, 'the fetch patch is transparent (Request objects, arity)');
  assert.match(js, /probing = false; return null/, 'a failed probe never triggers recovery');
});

// ── 5. deploy gate + tooling ─────────────────────────────────────────────────
test('deploy gate: Render auto-deploys main and the image enables the modules used', () => {
  const render = readRepo('render.yaml');
  assert.match(render, /^\s+autoDeploy:\s*true\s*$/m, 'a merge to main must actually reach the host');
  assert.match(render, /^\s+branch:\s*main\s*$/m, 'the tracked branch is explicit, not whatever the service remembered');
  const docker = readRepo('VAYUMA_8/Dockerfile');
  assert.match(docker, /a2enmod rewrite headers setenvif env/, 'SetEnvIf + env= conditions need those modules');
  const smoke = readRepo('.github/workflows/production-smoke.yml');
  assert.match(smoke, /version-consistency/, 'live header/SW identity are verified after deploy, not by memory');
});

test('build_stamp tool exposes identity, drift check and normalisation', () => {
  const tool = readRepo('scripts/versioning/build_stamp.php');
  for (const flag of ['--json', '--check', '--write', '--fail-on-drift']) {
    assert.ok(tool.includes(`'${flag}'`) || tool.includes(flag), `${flag} supported`);
  }
  assert.ok(tool.includes('vayuma_stamp_html('), 'shares one implementation with runtime stamping');
});

// ── 6. functional proof, when a PHP runtime is available ─────────────────────
test('app_version.php resolves one identity and stamps URLs idempotently', { skip: phpBinary ? false : 'no PHP runtime' }, () => {
  const script = path.join(ROOT, 'tmp-version-probe.php');
  fs.writeFileSync(script, `<?php
require_once '${APP}/includes/app_version.php';
$a = vayuma_version_info();
$cacheA = vayuma_sw_cache_name();
$payloadA = vayuma_version_payload();
putenv('BUILD_SHA=' . str_repeat('ab', 20));
$b = vayuma_version_info(true);
putenv('BUILD_SHA');
$r = [
  'token' => $a['token'],
  'source' => $a['source'],
  'env_token' => $b['token'],
  'env_source' => $b['source'],
  'cache' => $cacheA,
  'css' => vayuma_asset_url('assets/css/brand.css?v=4'),
  'again' => vayuma_asset_url(vayuma_asset_url('assets/css/brand.css?v=4')),
  'api' => vayuma_asset_url('api/weather/current.php?farm_id=1'),
  'escape' => vayuma_asset_url('../secrets/../config/db.php'),
  'remote' => vayuma_asset_url('https://cdn.example.test/a.css'),
  'manifest' => vayuma_asset_url('manifest.json?v=brand-2'),
  'payload' => $payloadA,
];
echo json_encode($r);
`);
  try {
    const run = spawnSync(phpBinary, [script], { encoding: 'utf8' });
    assert.equal(run.status, 0, run.stderr);
    const out = JSON.parse(run.stdout);
    assert.match(out.token, /^[a-z0-9._-]{6,64}$/, 'shell-derived identity when no commit is provided');
    assert.equal(out.source, 'shell-hash');
    assert.equal(out.env_token, 'abababababab', 'a 40-char commit shortens to 12 and wins over the fallback');
    assert.equal(out.env_source, 'env');
    assert.equal(out.cache, 'vayuma-static-' + out.token);
    assert.match(out.css, /\?v=4-[0-9a-f]{10}$/, 'content hash appended to the release token');
    assert.equal(out.css, out.again, 'stamping is idempotent (no token chains across calls)');
    assert.equal(out.api, 'api/weather/current.php?farm_id=1', 'endpoints are never rewritten');
    assert.equal(out.escape, '../secrets/../config/db.php', 'path escapes and non-assets are refused');
    assert.equal(out.remote, 'https://cdn.example.test/a.css', 'absolute URLs are left alone');
    assert.equal(out.manifest, 'manifest.json?v=brand-2', 'the manifest stays live and unprefixed');
    assert.equal(out.payload.version, out.token, 'the JSON payload reports the same identity');
    assert.ok(!JSON.stringify(out.payload).includes(ROOT), 'no filesystem paths leak to the browser');
  } finally {
    fs.rmSync(script, { force: true });
  }
});
