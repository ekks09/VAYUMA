'use strict';
// 2026-12-13 (user report: community empty, photos dead, marketplace bricked at
// verification, profile saves failing). Pins the one-tap repair path: an
// admin-only Database Setup page that applies the repo's idempotent migrations,
// imports the 50,000+ community seed posts in web batches, and loads sample
// produce listings — plus the migrate-aware feed error that points at it.
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('admin setup page is admin-only, CSRF-protected and idempotent', () => {
  const page = read('admin_setup.php');
  assert.ok(page.includes('is_vayuma_admin('), 'admin gate');
  assert.ok(page.includes("header('Location: login.php')"), 'guests sent to login');
  assert.ok(page.includes('vayuma_csrf_valid()'), 'CSRF on every action');
  for (const label of ['Apply Database Setup', 'Import Community Posts', 'Load Sample Produce Listings']) {
    assert.ok(page.includes(label), label);
  }
  assert.ok(page.includes('idempotent'), 'safe to press repeatedly');
});

test('setup runner applies the repo migrations and imports seed content', () => {
  const lib = read('lib/setup_databases.php');
  assert.ok(lib.includes('multi_query'), 'whole migration files execute natively');
  assert.ok(lib.includes('community/001_core.sql'), 'community core schema');
  assert.ok(lib.includes('stakeholder_profiles.sql'), 'verification storage');
  assert.ok(lib.includes('profile_onboarding_tables.sql'), 'role profile storage');
  assert.ok(lib.includes('seed_ready.jsonl.gz'), '50k post corpus');
  assert.ok(lib.includes('INSERT IGNORE INTO community_posts'), 'idempotent seed inserts');
  assert.ok(lib.includes('isdsdssss'), 'demo listings use the verified 14-column schema');
  assert.ok(lib.includes('NOT EXISTS') || lib.includes('LIMIT 1'), 'demo listings idempotent');
  assert.ok(!lib.includes('phone_number') && !lib.includes('is_negotiable'), 'no phantom columns');
});

test('feed failures name the fix instead of claiming offline', () => {
  const feed = read('api/community/feed.php');
  assert.ok(feed.includes("vayuma_cm_fail('migrate'"), 'schema problems answer migrate');
  assert.ok(feed.includes('Admin > Database Setup'), 'points at the repair page');
  const ht = read('api/community/.htaccess');
  assert.ok(ht.includes('upload_media'), 'photo uploads allowlisted (was 403)');
});
