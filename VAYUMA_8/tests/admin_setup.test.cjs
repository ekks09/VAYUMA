'use strict';
// 2026-12-13 (user report: community empty, photos dead, marketplace bricked at
// verification, profile saves failing). Pins the one-tap repair path: an
// admin-only Database Setup page that applies the repo's idempotent migrations,
// seeds distinct community guide facts, and loads sample
// produce listings — plus the migrate-aware feed error that points at it.
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('admin setup page is admin-only, CSRF-protected and idempotent', () => {
  const page = read('admin_setup.php');
  assert.ok(page.includes('vayuma_admin_panel_access()'), 'shared Staff Access admin gate');
  assert.ok(page.includes("header('Location: login.php')"), 'guests sent to login');
  assert.ok(page.includes('vayuma_csrf_valid()'), 'CSRF on every action');
  for (const label of ['Apply Database Setup', 'Seed starter content (SQL)']) {
    assert.ok(page.includes(label), label);
  }
  // 2026-12-13 user order: no hardcoded sample items — the button is gone.
  assert.ok(!page.includes('Load Sample Produce Listings'), 'no sample-listing button');
  assert.ok(page.includes('idempotent'), 'safe to press repeatedly');
});

test('setup runner applies the repo migrations and imports seed content', () => {
  const lib = read('lib/setup_databases.php');
  assert.ok(lib.includes('multi_query'), 'whole migration files execute natively');
  assert.ok(lib.includes('community/001_core.sql'), 'community core schema');
  assert.ok(lib.includes('stakeholder_profiles.sql'), 'verification storage');
  assert.ok(lib.includes('profile_onboarding_tables.sql'), 'role profile storage');
  // Pin override (2026-12-15 fresh start (user): file corpus retired — community content ships as TiDB SQL): corpus files are gone; starter content is SQL.
  assert.ok(lib.includes('seed_key'), 'SQL starter seeds');
  assert.ok(!lib.includes('seed_ready.jsonl.gz'), 'corpus retired');
  assert.ok(read('database/migrations/community/2026_12_14_full_rebuild.sql').includes('INSERT IGNORE INTO community_posts'), 'idempotent seed inserts');
  // 2026-12-13 user order: NO hardcoded items or prices anywhere — the demo
  // listings (Dry White Maize KES 3,800 etc.) are removed entirely; the
  // market shows only real farmer listings.
  assert.ok(!lib.includes('vayuma_setup_demo_listings'), 'demo seeder removed');
  assert.ok(!lib.includes('Kienyeji') && !lib.includes('3800.00') && !lib.includes('6200.00'), 'no hardcoded products or prices');
  assert.ok(!read('admin_setup.php').includes('Load Sample Produce Listings'), 'no sample-listing button');
  assert.ok(!lib.includes('phone_number') && !lib.includes('is_negotiable'), 'no phantom columns');
});

// Pin override (2026-12-15 fresh start (user): file corpus retired — community content ships as TiDB SQL)
test('setup shows database counts and seeds from SQL safely', () => {
  const lib = read('lib/setup_databases.php');
  assert.ok(!lib.includes('vayuma_setup_corpus_status'), 'corpus census retired');
  assert.ok(lib.includes('vayuma_setup_community_converge'), 'convergence kept');
  const page = read('admin_setup.php');
  assert.ok(page.includes('community starter seed (SQL)'), 'seed action runs the SQL');
  assert.ok(page.includes('Posts in the database'), 'honest post count on the checklist');
  assert.ok(page.includes('TiDB SQL'), 'content source stated honestly');
  assert.ok(!page.includes('still to import'), 'no corpus remainder language');
});

test('category seeds use only verified names', () => {
  for (const f of ['database/migrations/2026_12_marketplace_store.sql', 'database/migrations/2026_12_market_store_categories.sql']) {
    const sql = read(f);
    assert.ok(!sql.includes('Herbs & Spices'), f + ' avoids the banned name');
  }
  assert.ok(read('database/migrations/2026_12_marketplace_store.sql').includes('Spices & Herbs'), 'verified name used');
  const media = read('database/migrations/2026_12_community_media_profiles.sql');
  assert.ok(media.includes("information_schema.TABLES\n  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stakeholder_profiles'") || media.includes("TABLE_NAME = 'stakeholder_profiles') = 0"), 'stakeholder ALTERs are table-aware');
  const stake = read('database/migrations/stakeholder_profiles.sql');
  assert.ok(stake.includes('sub_county VARCHAR(120)') && stake.includes('ward VARCHAR(120)') && stake.includes('tags VARCHAR(255)'), 'fresh stakeholder CREATE carries profile columns');
});

test('feed failures name the fix instead of claiming offline', () => {
  const feed = read('api/community/feed.php');
  assert.ok(feed.includes("vayuma_cm_fail('migrate'"), 'schema problems answer migrate');
  assert.ok(feed.includes('Admin > Database Setup'), 'points at the repair page');
  const ht = read('api/community/.htaccess');
  assert.ok(ht.includes('upload_media'), 'photo uploads allowlisted (was 403)');
});
