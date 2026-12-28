// Static checks for the final corrective pass (PR #141). Source-text only: these
// do NOT prove runtime behaviour. Runtime behaviour is covered by
// offline_stage_queue.test.cjs and stage_idempotency.test.cjs.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const app = path.join(__dirname, '../vayuma');
const read = (p) => fs.readFileSync(path.join(app, p), 'utf8');

const APPROVED_CONFIRM = "Once locked, you will no longer be able to change this crop's growth stage manually. VAYUMA will retain the recorded stage and use available agricultural intelligence to provide relevant guidance. Automated stage progression is not currently available. For assistance with changing a locked crop, contact the VAYUMA Administrator.";

test('lock UI: approved button label and exact confirmation wording', () => {
  const page = read('crops_enterprises.php');
  assert.ok(page.includes('>Lock Current Growth Stage</button>'), 'approved label');
  assert.ok(page.includes('<p>' + APPROVED_CONFIRM + '</p>'), 'approved confirmation, verbatim');
});

test('lock UI: no copy claims automated progression exists', () => {
  const files = ['crops_enterprises.php', 'frontend/js/farm-workspace.js', 'auth/update_farm_crops.php', 'lib/crop_stage_service.php'];
  const banned = [/VAYUMA manages/i, /takes over the management/i, /Intelligence takes over/i, /manages (this|its) (growth )?stage/i, /automated progression (is|for locked crops is) (now )?(active|running|available)\b/i];
  for (const f of files) {
    const src = read(f);
    for (const re of banned) assert.doesNotMatch(src, re, f + ' ' + re);
  }
});

test('clear-stage form is online-only (never queued without a stage check)', () => {
  const page = read('crops_enterprises.php');
  const line = page.split('\n').find((l) => l.includes('class="fw-stage__unlock"'));
  assert.ok(line, 'clear form present');
  assert.doesNotMatch(line, /data-offline-queue/);
});

test('stage writes: update_farm_crops and field_action claim atomically through the service', () => {
  const upd = read('auth/update_farm_crops.php');
  const set = upd.slice(upd.indexOf("if ($action === 'set_stage')"), upd.indexOf("if ($action === 'lock_stage')") > 0 ? upd.indexOf("if ($action === 'lock_stage')") : upd.indexOf("/* Explicit, audited lock"));
  assert.match(set, /vayuma_crop_stage_set\([^;]*\$syncKey !== '' \? \$syncKey : null\)/, 'key passed into the shared transaction');
  assert.doesNotMatch(set, /vayuma_sync_seen\(/, 'no separate pre-check');
  assert.doesNotMatch(set, /vayuma_sync_record\(/, 'no separate post-commit record');
  const fa = read('api/field_action.php');
  assert.match(fa, /\$action !== 'set_stage' && vayuma_sync_seen/, 'generic pre-check skips set_stage');
  const branch = fa.slice(fa.indexOf("if ($action === 'set_stage')"), fa.indexOf("if ($action === 'advance_stage')"));
  assert.match(branch, /vayuma_crop_stage_set\(/);
  assert.doesNotMatch(branch, /\$record\(\)/, 'no separate record after the service');
});

test('service: claim, change, result and audit share one transaction', () => {
  const svc = read('lib/crop_stage_service.php');
  const fn = svc.slice(svc.indexOf('function vayuma_crop_stage_set('), svc.indexOf('function vayuma_crop_stage_lock('));
  const order = ['begin_transaction', 'vayuma_sync_claim(', 'UPDATE farm_crops SET current_stage', 'vayuma_sync_finish(', 'vayuma_farm_activity_log(', '->commit()'].map((t) => fn.indexOf(t));
  assert.ok(order.every((i) => i > 0), 'all steps present: ' + order);
  for (let i = 1; i < order.length; i++) assert.ok(order[i] > order[i - 1], 'ordered step ' + i);
  assert.match(svc, /vayuma_sync_ready\(\$conn\)/, 'fails closed without the migration');
});

test('service: a transaction conflict is retryable; a stale stage is not', () => {
  const svc = read('lib/crop_stage_service.php');
  assert.match(svc, /'status' => 409, 'error' => 'This crop was being changed[^]*?'retryable' => true/);
  assert.match(svc, /'status' => 409, 'error' => 'This crop was updated elsewhere[^]*?'retryable' => false/);
});

test('recovery panel: present on the Crops page, built without innerHTML', () => {
  const page = read('crops_enterprises.php');
  assert.match(page, /data-recovery[\s\S]*data-recovery-count[\s\S]*data-recovery-list/);
  const js = read('frontend/js/farm-workspace.js');
  const block = js.slice(js.indexOf('Recovery for rejected stage saves'), js.indexOf('Replay results from the canonical queue'));
  assert.ok(block.length > 2000, 'recovery block present');
  assert.doesNotMatch(block, /innerHTML|insertAdjacentHTML|outerHTML/, 'no HTML injection from stored data');
  assert.doesNotMatch(block, /\.error\b|\.stack\b/, 'raw server error text is not displayed');
});

test('recovery panel: never offers retry for locked or invalid changes', () => {
  const js = read('frontend/js/farm-workspace.js');
  const cat = js.slice(js.indexOf('var CAN_CHECK'), js.indexOf('var CAN_CHECK') + 120);
  assert.match(cat, /stale: true, auth: true, unconfirmed: true/);
  assert.doesNotMatch(cat, /locked: true|invalid: true/);
});

test('stale retries are checked against the server before they are applied', () => {
  const js = read('frontend/js/farm-workspace.js');
  const check = js.slice(js.indexOf('function checkCurrent'), js.indexOf('renderRecovery();\n\n'));
  assert.match(check, /fetch\('crops_enterprises\.php\?farm_id='/, 'reads the current server state');
  assert.match(check, /data-stored-stage|storedStage/);
  assert.match(check, /Apply my change/, 'applying needs an explicit farmer action');
  assert.match(check, /expected_stage: stored/, 'applies against the freshly read stage');
});

test('cache versions bumped so installed PWAs load the new queue code', () => {
  assert.match(read('crops_enterprises.php'), /crops-enterprises\.css\?v=4/);
  assert.match(read('crops_enterprises.php'), /farm-workspace\.js\?v=5/);
  assert.match(read('includes/pwa.php'), /offline-queue\.js\?v=2/);
});

test('migration: idempotency columns are additive and guarded; nothing dropped', () => {
  const mig = read('database/migrations/2026_12_synced_mutation_fingerprint.sql');
  assert.match(mig, /CREATE TABLE IF NOT EXISTS synced_mutations/);
  assert.match(mig, /request_hash CHAR\(64\) NULL/);
  assert.match(mig, /result_json VARCHAR\(255\) NULL/);
  assert.equal((mig.match(/information_schema/gi) || []).length >= 2, true);
  // ON DELETE CASCADE is part of the copied table definition, not a destructive statement.
  assert.doesNotMatch(mig.replace(/ON DELETE CASCADE/gi, ''), /\b(DROP|DELETE|TRUNCATE|RENAME)\b/i);
});

test('idempotency helpers: reuse is refused, not replayed; no endpoint in identity', () => {
  const helpers = read('includes/sync_idempotency.php');
  assert.match(helpers, /hash_equals\(\(string\)\$row\['request_hash'\], \$fingerprint\)/);
  assert.match(helpers, /return \['state' => 'reused'\]/);
  const fp = helpers.slice(helpers.indexOf('function vayuma_sync_fingerprint'), helpers.indexOf('function vayuma_sync_ready'));
  assert.doesNotMatch(fp, /endpoint/i);
});

test('farm-workspace stage path: one toast outcome per tap (queue or server, never both)', () => {
  const js = read('frontend/js/farm-workspace.js');
  const fn = js.slice(js.indexOf('function stageRequest'), js.indexOf("/* ---------- Recovery"));
  assert.match(fn, /if \(navigator\.onLine === false && queueable\) \{ queueIt\(/);
  assert.match(fn, /if \(queueable\) \{ queueIt\('The connection dropped\.'\); return; \}/);
});
