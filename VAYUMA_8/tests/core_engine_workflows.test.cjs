/**
 * core_engine_workflows — the "unbreakable workflow" pins: standardized API
 * envelopes, offline idempotency (client_request_uuid -> vayuma_sync_receipts),
 * task snooze/karma/badges, quote settle + in-app notification, moderation
 * RBAC, the reminder+digest worker, the next-action analyzer, the guided
 * setup chain, and offline save-and-return on every setup-family form.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const app = path.join(__dirname, '..', 'vayuma');
const read = (p) => fs.readFileSync(path.join(app, p), 'utf8');
const count = (h, n) => h.split(n).length - 1;

test('migration 002_core_workflows is idempotent and real-schema', () => {
  const sql = read('database/migrations/002_core_workflows.sql');
  assert.ok(sql.includes('ADD COLUMN IF NOT EXISTS client_request_uuid'), 'activity uuid column');
  assert.ok(sql.includes('uq_farm_activities_uuid'), 'uuid unique index');
  assert.ok(sql.includes('information_schema.statistics'), 'index guards');
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS vayuma_sync_receipts'), 'receipts table');
  assert.ok(sql.includes('snoozed_count') && sql.includes('reminder_sent_at'), 'task snooze columns');
  assert.ok(sql.includes('group_key') && sql.includes('agronomy_tip') && sql.includes('action_url'), 'digest columns');
  assert.ok(sql.includes('badge_tier') && sql.includes('logger_earned_at'), 'badge columns');
  assert.ok(sql.includes('input_cost_kes') && sql.includes('labor_hours') && sql.includes('yield_kg'), 'economics columns');
  assert.ok(sql.includes('market_quote'), 'notification type categories');
  for (const sync of ['database/TIDB_SYNC_2026-12-10.sql', 'database/TIDB_SYNC_2026-12-10_ALL_IN_ONE.sql']) {
    assert.ok(read(sync).includes('002_core_workflows'), sync + ' carries the migration');
  }
});

test('api envelope + idempotency receipts are shared infrastructure', () => {
  const api = read('includes/api_response.php');
  for (const fn of ['vayuma_api_envelope', 'vayuma_api_json', 'vayuma_idempotency_begin']) {
    assert.ok(api.includes('function ' + fn), fn);
  }
  assert.ok(api.includes("'retryable'") && api.includes("'status'") && api.includes("'message'"), 'envelope keys');
  assert.ok(api.includes('vayuma_sync_receipts'), 'receipt claim');
});

test('agronomy rules: deterministic tips + interval-based next actions', () => {
  const rules = read('includes/agronomy_rules.php');
  assert.ok(rules.includes('function vayuma_agro_tip_for'), 'tip lookup');
  assert.ok(rules.includes('function vayuma_agro_next_actions'), 'analyzer');
  assert.ok(rules.includes('2 weeks after emergence'), 'beans weeding tip');
  assert.ok(rules.includes("'schedule_payload'"), '1-click scheduling payload');
  assert.ok(rules.includes('second weeding'), 'weeding interval rule');
});

test('quick activity log: offline-uuid idempotency + envelope', () => {
  const q = read('api/fd_activity_quick.php');
  assert.ok(q.includes('client_request_uuid'), 'uuid accepted');
  assert.ok(q.includes('vayuma_idempotency_begin'), 'receipt guard');
  assert.ok(q.includes('Already saved earlier'), 'duplicate answer');
  assert.ok(q.includes("'retryable'"), 'envelope');
  assert.ok(q.includes('is_uploaded_file') && q.includes('gps_lat') && q.includes('photo_path'), 'deck pins kept');
});

test('task actions: snooze, karma, badges, harvest listing prompt', () => {
  const t = read('api/fd_task_actions.php');
  assert.ok(t.includes("action === 'snooze'"), 'snooze action');
  assert.ok(t.includes('snoozed_count = snoozed_count + 1'), 'snooze counter');
  assert.ok(t.includes('remind_at = NULL, reminder_sent_at = NULL'), 'reminder reset');
  assert.ok(t.includes('karma_points = karma_points + 2'), 'verified logging pays +2 karma');
  assert.ok(t.includes('badge_tier') && t.includes('consistent_logger'), 'badge promotion');
  assert.ok(t.includes('prompt_market_listing') && t.includes('listing_prefill'), 'harvest -> listing');
  assert.ok(t.includes('vayuma_idempotency_begin'), 'done is idempotent');
  for (const pin of ['remind_24h', "'select_crop'", "'cadence'", "action === 'done'", 'completed_lat']) {
    assert.ok(t.includes(pin), 'kept: ' + pin);
  }
});

test('quote state machine settles the listing and notifies in-app', () => {
  const q = read('api/fd_market_quote.php');
  assert.ok(q.includes('UPDATE produce_listings'), 'listing settle');
  assert.ok(q.includes('"sold"') && q.includes('"reserved"'), 'reserved/sold states');
  assert.ok(q.includes('vayuma_notification_push'), 'in-app buyer notification');
  assert.ok(q.includes('quote_') && q.includes('_accepted'), 'deduped notification key');
  for (const pin of ['market_quotes', "'accept'", "'counter'"]) assert.ok(q.includes(pin), pin);
  assert.ok(!q.includes('KSh'), 'no KSh');
});

test('community moderation is admin-gated (2026-12-12 rebuild, spec §10.4)', () => {
  // Pin rewrite 2026-12-12: the community was rebuilt from scratch on user
  // order; moderation is now admin-only with approve/hide/remove/ban/dismiss
  // actions (spec §10.4) — the old pin/flag/accept + role-allowlist pins
  // retired with the dropped design.
  const m = read('api/community/moderate.php');
  for (const lit of ["'approve'", "'hide'", "'remove'", "'ban'", "'dismiss'", 'vayuma_cm_require_csrf', "'mod_action'"]) {
    assert.ok(m.includes(lit), lit);
  }
  assert.ok(m.includes('is_admin'), 'admin gate');
  const ht = read('api/community/.htaccess');
  assert.ok(/bootstrap\|feed/.test(ht) && /\|vote\|/.test(ht) && /moderate/.test(ht), 'feed service endpoints reachable');
  assert.ok(/mark_seen/.test(ht) && /set_handle/.test(ht) && /report/.test(ht) && /block/.test(ht), 'write endpoints reachable');
});

test('next-action endpoint is live and allowlisted', () => {
  const ep = read('api/next_action.php');
  assert.ok(ep.includes('vayuma_agro_next_actions'), 'analyzer wired');
  assert.ok(ep.includes('vayuma_api_json'), 'envelope');
  const ht = read('api/.htaccess');
  assert.ok(ht.includes('fd_activity_quick|fd_task_actions|fd_market_prices|fd_market_quote|next_action'), 'allowlist');
});

test('reminder + digest worker: cadence, tips, grouping, idempotent', () => {
  const c = read('cron/process_reminders_and_digests.php');
  assert.ok(c.includes("PHP_SAPI !== 'cli'"), 'CLI-only');
  assert.ok(c.includes('remind_24h = 1') && c.includes('reminder_sent_at IS NULL'), 'pending reminders');
  assert.ok(c.includes('high_only'), 'cadence filter');
  assert.ok(c.includes('vayuma_agro_tip_for'), 'agronomy tips attached');
  assert.ok(c.includes("'task_' . (int)$row['id'] . '_r24'"), 'per-task dedupe key');
  assert.ok(c.includes("digest_") && c.includes('price_shift'), 'daily digest grouping');
  assert.ok(c.includes('0.05'), 'price swing threshold');
  assert.ok(c.includes('vayuma_calendar_reminders_sweep'), 'shared sweeps reused');
});

test('guided setup chain: one direction with relevance, everywhere', () => {
  const rules = read('lib/next_steps_rules.php');
  for (const key of ['setup_farms', 'setup_location', 'setup_crops', 'setup_planting']) {
    assert.ok(rules.includes("'key' => '" + key + "'"), key);
  }
  assert.ok(rules.includes('farm_setup.php?step=identity&intent=new'), 'add-another-farm stays on the legacy flow (the wizard edits the primary farm)');
  // One setup journey (2026-12-22): the essentials point at setup_wizard.php, the
  // only flow that collects all six things the completion gate requires.
  assert.ok(rules.includes('setup_wizard.php?step=1'), 'location step link goes to the wizard');
  assert.ok(rules.includes('setup_wizard.php?step=2'), 'enterprise step link goes to the wizard');
  assert.ok(rules.includes('crops_enterprises.php'), 'crops step link');
  assert.ok(rules.includes('wards-accurate weather') || rules.includes('ward-accurate weather'), 'relevance copy');
  for (const p of ['farm_edit.php', 'crops_enterprises.php', 'my_farms.php']) {
    assert.ok(read(p).includes('vayuma_setup_strip_for_page'), p + ' shows progress');
  }
  assert.ok(read('includes/setup_progress.php').includes('vayuma_fd_render_setup'), 'shared strip');
});

test('post-save flow: progress banner + continue direction + relevance', () => {
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.includes('Continue setup'), 'banner continues the chain');
  assert.ok(read('auth/update_farm.php').includes('weather and advisories now target your ward'), 'location relevance');
  assert.ok(read('auth/save_farm_step.php').includes('spray windows and playbooks now use your farm'), 'setup relevance');
  assert.ok(read('auth/log_harvest.php').includes('season report and market suggestions'), 'harvest relevance');
});

test('offline save-and-return on every setup-family form', () => {
  const js = read('frontend/js/offline-queue.js');
  assert.ok(js.includes('client_request_uuid'), 'idempotency key minted');
  assert.ok(js.includes('localStorage'), 'queue persists across sessions');
  assert.ok(js.includes("addEventListener('online'"), 'syncs on reconnect');
  assert.ok(js.includes('data-offline-status'), 'visible save state');
  assert.ok(read('includes/pwa.php').includes('offline-queue.js'), 'loaded globally');
  assert.ok(count(read('farm_setup.php'), 'data-offline-queue="save_farm_step"') === 4, 'all 4 wizard forms');
  assert.ok(read('farm_edit.php').includes('data-offline-queue="update_farm"'), 'farm details form');
  const ce = read('crops_enterprises.php');
  assert.ok(ce.includes('data-offline-queue="update_farm_crops"') && ce.includes('data-offline-queue="log_harvest"'), 'enterprise forms');
});

test('next-action analyzer surfaces on the dashboard deck', () => {
  const deck = read('includes/dashboard_command.php');
  assert.ok(deck.includes('vayuma_agro_next_actions'), 'analyzer called');
  assert.ok(deck.includes('calendar.php#fc-add-h'), '1-click scheduling link');
});
