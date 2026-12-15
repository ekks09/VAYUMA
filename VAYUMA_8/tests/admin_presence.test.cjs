'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '..', 'vayuma');
const read = (name) => fs.readFileSync(path.join(root, name), 'utf8');

test('admin presence is privacy-minimal and throttled, never blocks authentication', () => {
  const migration = read('database/migrations/2026_12_user_presence.sql');
  assert.match(migration, /CREATE TABLE IF NOT EXISTS user_presence/);
  assert.match(migration, /last_seen DATETIME NOT NULL/);
  assert.doesNotMatch(migration, /session_id|ip_address|route|user_agent/i);
  const guard = read('includes/auth_session_guard.php');
  assert.match(guard, /vayuma_presence_touched_at/);
  assert.match(guard, /INSERT INTO user_presence/);
  assert.match(guard, /catch \(Throwable \$ignored\).*dashboard reports no presence/s);
  const setup = read('lib/setup_databases.php');
  assert.match(setup, /2026_12_user_presence\.sql/);
});

test('admin control room reports online and onboarding counts as five-minute activity', () => {
  const dashboard = read('admin_dashboard.php');
  assert.match(dashboard, /user_presence WHERE last_seen >= DATE_SUB\(UTC_TIMESTAMP\(\), INTERVAL 5 MINUTE\)/);
  assert.match(dashboard, /Onboarding staff active/);
  assert.match(dashboard, /onboarding_records r ON r\.onboarded_by_user_id=p\.user_id/);
  assert.match(dashboard, /Online = active in last 5 minutes/);
  assert.match(dashboard, /class="ac-metric/);
  assert.match(dashboard, /href="admin_dashboard\.php"/);
});
