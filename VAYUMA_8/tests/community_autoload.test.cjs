'use strict';
// Community setup self-heals required schema and converges distinct starter
// content after deployment. Requests always answer the
// JSON envelope (an HTML 500 misreads as "You're offline").
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('feed uses the published artifact read path and fails closed without mutating publication state', () => {
  const feed = read('api/community/feed.php');
  const loader = read('lib/community/feed_artifact.php');
  assert.ok(feed.includes('vayuma_cm_load_feed_artifact()'), 'feed reads the atomically published artifact');
  assert.ok(feed.includes('if (empty($artifactResult[\'ok\']))'), 'artifact availability is handled before selecting a response source');
  assert.ok(feed.includes('vayuma_cm_feed_database_response($conn, $profile)'),
    'unavailable fixture/artifact falls back to the authenticated database feed');
  assert.ok(feed.includes("vayuma_cm_fail('server', 'Community feed is temporarily unavailable. Please retry shortly.', 503)"),
    'database feed failures use the API error envelope');
  assert.ok(loader.includes("'code' => 'migrate'"), 'missing artifacts remain distinct from empty artifacts');
  assert.ok(loader.includes("'code' => 'server'"), 'malformed artifacts fail closed');
  assert.ok(!feed.includes('vayuma_setup_autoload('),
    'the request path does not write/republish artifacts or synthesize feed rows');
  assert.ok(feed.includes("'pool_version' => $poolVersion"), 'published pool metadata reaches the client');
  assert.ok(feed.includes("'since_seq' => $latestPublishedKey"), 'freshness cursor is the exact latest post key');
});

test('community setup uses the distinct-fact seed and converges idempotently', () => {
  const lib = read('lib/setup_databases.php');
  assert.ok(lib.includes('function vayuma_setup_autoload'), 'self-heal helper');
  assert.ok(lib.includes('$target = 182'), 'reports the distinct knowledge seed target');
  // Pin override (2026-12-15 fresh start (user): file corpus retired — community content ships as TiDB SQL): the file-corpus batch importer is retired.
  assert.ok(!lib.includes('function vayuma_setup_seed_batch'), 'batch importer retired');
  assert.ok(lib.includes('function vayuma_setup_community_converge'), 'SQL convergence kept');
  // Pin override (2026-12-15 fresh start): idempotent inserts live in the SQL.
  assert.ok(read('database/migrations/community/2026_12_14_full_rebuild.sql').includes('INSERT IGNORE INTO community_posts'), 'idempotent inserts');
  assert.ok(lib.includes('seed_key'), 'SQL starter seeds idempotent on seed_key');
});

test('community page heals before rendering and survives a broken circles query', () => {
  const page = read('community.php');
  assert.ok(page.includes('vayuma_setup_autoload($conn, 700)'), 'page autoloads');
  assert.ok(page.includes("require_once __DIR__ . '/lib/setup_databases.php'"), 'setup lib loaded');
  assert.ok(/try \{[\s\S]{0,120}community_circles/.test(page), 'circles query guarded');
});

test('the client shows one clean empty state instead of contradictory stacked states', () => {
  // Pin override 2026-12-14 (user: "contradictory empty states ... misleading
  // fake counter"): the "0 of 50000+" loading box and the always-on "all
  // caught up" note are REMOVED — an empty feed shows exactly one card.
  const js = read('assets/js/community.js');
  assert.ok(!js.includes('feed_loading'), 'fake counter copy removed');
  assert.ok(js.includes("t('empty_feed')"), 'single localized empty card');
  assert.ok(js.includes('state.rendered.size > 0) renderEndModule()'), 'caught-up note only after real posts');
  const admin = read('admin_setup.php');
  // Pin override (2026-12-15 fresh start (user): file corpus retired — community content ships as TiDB SQL): the setup button now runs SQL convergence.
  assert.ok(admin.includes('vayuma_setup_community_converge'), 'admin button seeds from SQL');
});
