const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const bundle = fs.readFileSync(path.join(__dirname, '../vayuma/database/migrations/tidb_farmer_dashboard_weather_community.sql'), 'utf8');

test('TiDB feature bundle orders prerequisites before weather, intelligence, and community', () => {
  const sources = [
    'farms_core.sql',
    'identity_and_onboarding.sql',
    'agronomy_intelligence_core.sql',
    'farm_daily_plan.sql',
    '2026_11_ai_preferences_weather_triggers.sql',
    '2026_12_weather_calendar_subscription_suite.sql',
    '2026_12_farm_intelligence.sql',
    '2026_12_setup_wizard_sync.sql',
    '2026_12_intel_rules_seed.sql',
    '2026_12_farmer_stage_community_marketplace.sql',
    'stakeholder_profiles.sql',
    '2026_12_community_posts_repair.sql',
    '2026_12_community_media_profiles.sql',
    '2026_12_value_chain_community.sql',
    '2026_12_community_social.sql',
    '2026_12_notification_center.sql'
  ];
  let previous = -1;
  for (const source of sources) {
    const position = bundle.indexOf(`BEGIN SOURCE: ${source}`);
    assert.ok(position > previous, `${source} appears in the required order`);
    previous = position;
  }
});

test('community social migration has a real standalone recovery path', () => {
  const fs = require('node:fs');
  const path = require('node:path');
  const social = fs.readFileSync(path.join(__dirname, '../vayuma/database/migrations/2026_12_community_social.sql'), 'utf8');
  const runner = fs.readFileSync(path.join(__dirname, '../vayuma/run_migration.php'), 'utf8');
  assert.match(social, /php run_migration\.php database\/migrations\/2026_12_community_social\.sql/);
  assert.match(bundle, /BEGIN SOURCE: 2026_12_community_social\.sql/);
  assert.match(runner, /\$result === false/);
  assert.match(runner, /throw new RuntimeException/);
});

test('standalone onboarding repair SQL is ordered, complete and copy-paste ready', () => {
  const repair = fs.readFileSync(path.join(__dirname, '../vayuma/database/migrations/2026_12_onboarding_repair.sql'), 'utf8');
  const sources = ['1. IDENTITY, STAFF INTAKE AND CLAIM TABLES', '2. FARM SETUP TABLES', '3. FARM INTELLIGENCE BASE SCHEMA', '4. PERSISTED SETUP LIFECYCLE AND DASHBOARD SYNC', '7. VERIFICATION'];
  let previous = -1;
  for (const source of sources) {
    const position = repair.indexOf(source);
    assert.ok(position > previous, `${source} appears in the required order`);
    previous = position;
  }
  for (const table of ['onboarding_records', 'onboarding_phone_locks', 'onboarding_unlock_limits', 'farms', 'farm_locations', 'farm_crops', 'farmer_onboarding_progress', 'farmer_intelligence_profiles', 'enterprise_stage_states', 'farmer_daily_tasks']) {
    assert.match(repair, new RegExp(`CREATE TABLE IF NOT EXISTS ${table}\\b`), table);
  }
  assert.match(repair, /phone_identity/);
  assert.match(repair, /email_identity/);
  assert.match(repair, /farmer_id_ciphertext/);
  assert.match(repair, /setup_completed_at/);
  assert.match(repair, /Expected: found = expected/);
});

test('TiDB bundle includes the dashboard weather, task, intelligence, and community schema', () => {
  for (const table of [
    'farm_weather_cache',
    'onboarding_records',
    'onboarding_phone_locks',
    'onboarding_unlock_limits',
    'farmer_daily_tasks',
    'farm_calendar_activities',
    'farm_activity_events',
    'farm_daily_plans',
    'daily_farm_todos',
    'farmer_circle_posts',
    'community_post_media',
    'community_post_reactions',
    'community_connections',
    'community_inquiries'
  ]) {
    assert.match(bundle, new RegExp(`CREATE TABLE IF NOT EXISTS ${table}\\b`, 'i'), table);
  }
  assert.match(bundle, /incremental feature bundle, not a full database bootstrap/i);
});
