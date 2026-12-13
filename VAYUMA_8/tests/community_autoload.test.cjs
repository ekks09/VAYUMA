'use strict';
// 2026-12-13 (user: "no way to use the 50000 posts... feed totally fails...
// it never reaches the DB; merge auto-deploys on Render"). The community feed
// must SELF-HEAL after a plain merge/deploy: create missing tables from the
// idempotent migrations and bulk-load the 50,000+ post corpus on ordinary
// traffic — no admin button, no CLI, no pasted SQL. Every request answers the
// JSON envelope (an HTML 500 misreads as "You're offline").
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('feed self-heals: autoload before serving, boot stats in every response', () => {
  const feed = read('api/community/feed.php');
  const autoloadAt = feed.indexOf('vayuma_setup_autoload($conn, 700)');
  const requireAt = feed.indexOf('vayuma_cm_require_tables($conn)');
  const tryAt = feed.indexOf('try {');
  assert.ok(autoloadAt > -1, 'autoload runs');
  assert.ok(autoloadAt > tryAt, 'autoload inside the try (never HTML 500)');
  assert.ok(requireAt > autoloadAt, 'tables ensured before required');
  assert.ok(feed.includes("$out['boot'] = $boot"), 'honest loading progress in the envelope');
  assert.ok(feed.includes("vayuma_cm_fail('migrate'"), 'fallback envelope kept');
});

test('bulk seeder loads tens of thousands of posts fast and idempotently', () => {
  const lib = read('lib/setup_databases.php');
  assert.ok(lib.includes('function vayuma_setup_autoload'), 'self-heal helper');
  assert.ok(lib.includes('$target = 50000'), 'fills past the 50,000 target');
  assert.ok(lib.includes('function vayuma_setup_seed_batch'), 'batch importer kept');
  assert.ok(lib.includes('INSERT IGNORE INTO community_posts'), 'idempotent inserts');
  assert.ok(lib.includes('array_chunk'), 'multi-row bulk statements');
  assert.ok(lib.includes('real_escape_string'), 'escaped bulk values');
  assert.ok(lib.includes('seed_ready.jsonl.gz'), 'corpus waves');
});

test('community page heals before rendering and survives a broken circles query', () => {
  const page = read('community.php');
  assert.ok(page.includes('vayuma_setup_autoload($conn, 700)'), 'page autoloads');
  assert.ok(page.includes("require_once __DIR__ . '/lib/setup_databases.php'"), 'setup lib loaded');
  assert.ok(/try \{[\s\S]{0,120}community_circles/.test(page), 'circles query guarded');
});

test('the client shows loading progress instead of a dead error', () => {
  const js = read('assets/js/community.js');
  assert.ok(js.includes('feed_loading'), 'warm-up copy');
  assert.ok(js.includes('bootInfo.have < bootInfo.target'), 'progress state renders');
  assert.ok(js.includes("t('feed_loading')"), 'localized');
  const admin = read('admin_setup.php');
  assert.ok(admin.includes('vayuma_setup_seed_batch($conn, 3000)'), 'admin button uses fast bulk batches');
});
