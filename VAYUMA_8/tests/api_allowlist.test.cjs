// Apache denies everything in vayuma/api/ except an explicit allowlist
// (api/.htaccess). Endpoints missing from it answer 403 "client denied by
// server configuration" in production before PHP even runs — this broke the
// notification centre and the dashboard Today hub on Render. Every endpoint
// the browser calls must be listed, and every listed endpoint must guard
// itself (session/CSRF) in PHP.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const app = path.join(__dirname, '../vayuma');
const read = (p) => fs.readFileSync(path.join(app, p), 'utf8');

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (['tests', 'node_modules', 'uploads', 'backups', 'staging'].includes(e.name)) continue;
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p, out);
    else if (/\.(php|js)$/.test(e.name)) out.push(p);
  }
  return out;
}

const htaccess = read('api/.htaccess');
const allowed = new Set(((htaccess.match(/<FilesMatch "\^\(([^)]+)\)\\\.php\$">/) || [])[1] || '').split('|'));

test('api/.htaccess still denies by default', () => {
  assert.match(htaccess, /<Files \*>[\s\S]*Require all denied[\s\S]*<\/Files>/);
  assert.ok(allowed.size > 0, 'allowlist FilesMatch not found');
});

test('every api endpoint referenced by pages/scripts is allowlisted', () => {
  const missing = new Set();
  for (const file of walk(app)) {
    if (file.startsWith(path.join(app, 'api') + path.sep)) continue;
    const src = fs.readFileSync(file, 'utf8');
    for (const m of src.matchAll(/['"`(]\/?api\/([a-z0-9_]+)\.php/g)) {
      if (fs.existsSync(path.join(app, 'api', m[1] + '.php')) && !allowed.has(m[1])) missing.add(m[1] + ' (' + path.relative(app, file) + ')');
    }
  }
  assert.deepEqual([...missing], [], 'browser endpoints blocked by api/.htaccess');
});

test('every allowlisted endpoint exists and guards itself', () => {
  // location_options: public read-only county/ward catalogue used on registration.
  // version: public build identity (2026-12-22 consistent versioning) — it must be
  // readable signed-out, by the service worker during install and by the
  // stale-bundle watchdog, so a session guard would defeat its purpose.
  const PUBLIC = new Set(['location_options', 'version']);
  for (const name of allowed) {
    if (PUBLIC.has(name)) { assert.ok(fs.existsSync(path.join(app, 'api', name + '.php'))); continue; }
    const src = read('api/' + name + '.php');
    assert.match(src, /session_start\(\)|vayuma_[a-z_]*guard|api_denied|logged_in|user_id/, name + ' has no session guard');
  }
  for (const name of ['notification_center', 'calendar_events', 'weather_locations', 'daily_plan', 'calendar_task']) {
    assert.ok(allowed.has(name), name + ' must be reachable');
  }
});

test('every api subdirectory endpoint file is in its own .htaccess allowlist', () => {
  // The root test above only sees api/<name>.php references, so subdirectory
  // endpoints (api/market/quote.php, api/admin/community/heartbeat.php, ...)
  // slipped through: their files existed and their callers existed, but the
  // per-directory .htaccess never granted them, so Apache answered 403 in
  // production and marketplace checkout had no way to obtain a quote token.
  const apiDir = path.join(app, 'api');
  const blocked = [];
  const dirs = [];
  (function collect(d) {
    for (const e of fs.readdirSync(d, { withFileTypes: true })) {
      if (e.isDirectory()) collect(path.join(d, e.name));
    }
    if (fs.existsSync(path.join(d, '.htaccess')) && d !== apiDir) dirs.push(d);
  })(apiDir);
  for (const dir of dirs) {
    const entry = { name: path.relative(apiDir, dir) };
    const htPath = path.join(dir, '.htaccess');
    const rules = fs.readFileSync(htPath, 'utf8');
    const m = rules.match(/<FilesMatch "\^\(([^)]+)\)\\\.php\$">/);
    assert.ok(m, entry.name + '/.htaccess has no FilesMatch allowlist to parse');
    const subAllowed = new Set(m[1].split('|'));
    for (const f of fs.readdirSync(dir)) {
      if (!f.endsWith('.php') || f.startsWith('_')) continue; // _* are includes, never endpoints
      if (!subAllowed.has(f.replace(/\.php$/, ''))) blocked.push(entry.name + '/' + f);
    }
  }
  assert.deepEqual(blocked, [], 'subdirectory endpoints blocked by their .htaccess: ' + blocked.join(', '));
});

test('pages that die half-way show a Reload card and a searchable log ref', () => {
  assert.match(read('includes/pwa.php'), /require_once __DIR__ \. '\/page_fatal_guard\.php'/);
  const guard = read('includes/page_fatal_guard.php');
  assert.match(guard, /register_shutdown_function\('vayuma_page_fatal_guard'\)/);
  assert.match(guard, /VAYUMA FATAL ref=/);
  assert.match(guard, /text\/html/, 'non-HTML responses must stay untouched');
  assert.doesNotMatch(guard, /echo[^;]*\$e\['message'\]/, 'never print the raw error on the page');
});
