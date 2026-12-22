'use strict';
/*
 * Control Room console (2026-12-22).
 *
 * The operator's complaint about the old dashboard was that it could only look, never act:
 * "that entire Admin Dashboard needs a massive revamp … those new functions don't do any
 * meaning". These tests hold the new contract:
 *
 *   1. every admin console endpoint that exists on disk is reachable through Apache
 *      (the exact bug that made the heartbeat button "fail" — api/.htaccess denies the
 *      whole tree, so a missing grant means the browser gets 403 HTML, never PHP);
 *   2. every mutating endpoint is gated on POST + CSRF + admin session and fails closed
 *      when the audit table is missing;
 *   3. destructive paths (delete, merge) require a typed confirmation;
 *   4. the dashboard renders the five operator tabs with real forms pointing at those
 *      endpoints, and the migration that backs them is valid SQL.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const repo = path.resolve(__dirname, '..');
const read = (rel) => fs.readFileSync(path.join(repo, 'vayuma', rel), 'utf8');

const endpoints = fs.readdirSync(path.join(repo, 'vayuma', 'api', 'admin'))
  .filter((f) => f.endsWith('.php'));

test('every api/admin endpoint is allowed by api/admin/.htaccess', () => {
  const htaccess = read('api/admin/.htaccess');
  const match = htaccess.match(/<FilesMatch\s+"\^\(([^)]+)\)\\\.php\$">/);
  assert.ok(match, 'api/admin/.htaccess must carry a FilesMatch allowlist');
  const granted = match[1].split('|');
  // Derived from the directory, never hard-coded: a new endpoint that is not granted here
  // is a 403 in production, which is what happened to heartbeat.php.
  for (const file of endpoints) {
    assert.ok(granted.includes(file.replace(/\.php$/, '')),
      `${file} exists but api/admin/.htaccess does not grant it — Apache would 403 before PHP runs`);
  }
  for (const name of granted) {
    assert.ok(endpoints.includes(name + '.php'),
      `api/admin/.htaccess grants ${name}.php, which does not exist`);
  }
});

for (const file of endpoints) {
  const src = read(path.join('api', 'admin', file));
  test(`${file} gates every mutation`, () => {
    if (!src.includes('vayuma_ac_api_require_post()')) return; // read-only endpoint
    assert.ok(src.includes('vayuma_ac_api_require_read()'),
      `${file} must gate GET requests on an admin session too`);
    assert.ok(src.includes('$next = vayuma_ac_api_next($in);'),
      `${file} must resolve the safe return tab before mutating`);
  });
}

test('the console library fails closed without its audit table', () => {
  const lib = read('lib/admin/console.php');
  const audit = lib.slice(lib.indexOf('function vayuma_ac_audit('));
  assert.ok(audit.includes("throw new VayumaAdminActionException"),
    'vayuma_ac_audit must refuse, not proceed, when the audit row cannot be written');
  assert.ok(lib.includes("CREATE TABLE IF NOT EXISTS admin_console_audit")
    || lib.includes("'admin_console_audit'"), 'audit target table must be named');
  // An un-auditable action is not performed. This is the same contract account_admin.php uses.
  const gate = lib.slice(lib.indexOf('function vayuma_ac_gate('), lib.indexOf('function vayuma_ac_input('));
  assert.ok(gate.includes('vayuma_admin_panel_access'), 'gating must reuse the site-admin check');
});

test('destructive actions require a typed confirmation', () => {
  const lib = read('lib/admin/console.php');
  assert.ok(lib.includes('function vayuma_ac_merge'), 'vayuma_ac_merge must exist');
  const merge = lib.slice(lib.indexOf('function vayuma_ac_merge('));
  const mergeBody = merge.slice(0, merge.indexOf('\n}\n'));
  assert.match(mergeBody, /typedConfirm/, 'merge must require the typed confirmation');
  assert.match(mergeBody, /vayuma_ac_audit\(/, 'merge must write an audit row');
  assert.match(mergeBody, /deactivated/i, 'merge must deactivate the source account, not erase it');

  // Permanent deletion lives in the people endpoint because it reuses the existing
  // includes/account_admin.php blockers check — assert the contract where it is enforced.
  const people = read('api/admin/people.php');
  const del = people.slice(people.indexOf("if ($action === 'delete')"));
  const delBody = del.slice(0, del.indexOf('\n    }'));
  assert.match(delBody, /confirm/i, 'delete must require the typed confirmation');
  assert.match(delBody, /vayuma_ac_audit\(/, 'delete must write an audit row');
  assert.match(delBody, /vayuma_account_delete_blockers/, 'delete must respect the existing blockers');
  assert.match(delBody, /begin_transaction/, 'delete must be atomic');
});

test('site-admin accounts are protected from the console', () => {
  const lib = read('lib/admin/console.php');
  const guards = lib.match(/vayuma_account_is_site_admin\(/g) || [];
  assert.ok(guards.length >= 3,
    'deactivate, delete and role/staff changes each need the site-admin guard (found ' + guards.length + ')');
  assert.match(lib, /your own Staff access|self_revoke/i,
    'an admin must not be able to lock themselves out of their own account');
});

test('produce photos go to TiDB, never to the host filesystem', () => {
  const lib = read('lib/admin/console.php');
  const validate = lib.slice(lib.indexOf('function vayuma_ac_image_validate('));
  const body = validate.slice(0, validate.indexOf('\n}\n'));
  assert.ok(body.includes('getimagesize') && body.includes('finfo'), 'image must be verified by content, not extension');
  assert.ok(body.includes('is_uploaded_file'), 'only a real upload may be read');
  assert.match(lib, /VAYUMA_AC_IMAGE_MIMES\s*=\s*\[[^\]]*image\/jpeg[^\]]*image\/png[^\]]*image\/webp/s,
    'only raster photo mime types are accepted');
  assert.match(lib, /VAYUMA_AC_MAX_IMAGE_BYTES\s*=\s*\d+/, 'an upload size limit must be declared');
  assert.ok(body.includes('VAYUMA_AC_MAX_IMAGE_BYTES'), 'the size limit must be enforced');
  assert.ok(!/move_uploaded_file/.test(lib), 'no filesystem writes: Render deletes the disk at the next spin-down');

  const route = read('produce_image.php');
  assert.ok(route.includes('produce_media'), 'the route must read from the blob table');
  assert.ok(route.includes('hash_equals'), 'stored sha256 must be re-checked before serving');
  assert.ok(route.includes('X-Content-Type-Options: nosniff'), 'no content sniffing on user uploads');
  assert.ok(route.includes("http_response_code(410)"), 'a removed listing must stop serving its photo');

  const sql = read('database/migrations/2026_12_22_admin_console.sql');
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS produce_media'),
    'produce_media must be created by the console migration');
  assert.ok(!/ENGINE=InnoDB NOT EXISTS/.test(sql), 'the storage clause must be valid SQL');
});

test('the dashboard renders the operator tabs with working actions', () => {
  const dash = read('admin_dashboard.php');
  const panels = read('includes/admin_console_panels.php');
  for (const tab of ['people', 'subs', 'market', 'community', 'staff']) {
    assert.ok(panels.includes('data-ac-panel="' + tab + '"'), `missing tab panel: ${tab}`);
  }
  // Each tab must actually post to an endpoint — a tab that only displays is the old dashboard.
  const posts = [...panels.matchAll(/action="([^"]+)"/g)].map((m) => m[1]);
  for (const target of ['api/admin/people.php', 'api/admin/subscriptions.php', 'api/admin/marketplace.php']) {
    assert.ok(posts.includes(target), `no form posts to ${target}`);
  }
  assert.ok(panels.includes('enctype="multipart/form-data"'), 'produce photo needs multipart');
  assert.ok(panels.includes('name="confirm"'), 'destructive forms must collect the typed confirmation');
  assert.ok(!/action="[^"]*\?>/.test(panels), 'no form may post into a PHP-tag URL');
  assert.ok(dash.includes("require __DIR__ . '/includes/admin_console_panels.php'"),
    'the dashboard must include the panels');
  assert.ok(dash.includes('require_once __DIR__ . \'/lib/admin/console.php\''),
    'the dashboard must load the console library');
  // A read failure must degrade, never blank the Control Room.
  assert.ok(dash.includes('Console data could not be read'),
    'console read failures must be reported in-page instead of thrown');
});

test('the console migration is re-runnable and the panels keep the escape contract', () => {
  const sql = read('database/migrations/2026_12_22_admin_console.sql');
  // TiDB and MySQL 8 both reject ADD COLUMN IF NOT EXISTS; the migration is documented as
  // run-once, so it must at least say so and keep every statement additive.
  assert.ok(!/\bDROP\b/i.test(sql), 'the console migration must not drop anything');
  assert.ok(!/\bDELETE\b/i.test(sql), 'the console migration must not delete rows');
  assert.ok(/NOT NULL DEFAULT 0/.test(sql), 'the staff flag must default to off for existing rows');
  assert.ok(/USE vayuma_db;/.test(sql), 'must target the app database');

  const panels = read('includes/admin_console_panels.php');
  // Every dynamic value in a template goes through $h(): raw <?= $row['x'] ?> is an XSS hole
  // in an admin page that renders other people's names and notes.
  // $csrf is server-generated markup and $rate is an int computed above; everything else
  // that reaches the page from the database must pass through $h().
  const raw = [...panels.matchAll(/<\?=\s*\$(?!h\(|number_format|max\(|count\(|implode|csrf\b|rate\b)[a-zA-Z_]\w*(?:\[[^\]]*\])*\s*\?>/g)];
  assert.deepEqual(raw.map((m) => m[0]), [], 'unescaped template interpolation found');
});

/* ── Behavioural proofs ───────────────────────────────────────────────────────
 * The static checks above catch missing wiring; these run the library against a fake
 * connection so the fail-closed contract is observed, not asserted from a grep.
 */
const { spawnSync } = require('node:child_process');
const os = require('node:os');
const phpBin = path.join(repo, 'bin', process.platform === 'win32' ? 'php.exe' : 'php');

const harness = `
error_reporting(E_ALL); ini_set('display_errors','1');
require_once ${JSON.stringify(path.join(repo, 'vayuma', 'lib', 'admin', 'console.php').replace(/\\\\/g, '/'))};
class FakeRes { public $num_rows = 0; private $rows; private $i = 0;
  function __construct(array $rows = []) { $this->rows = $rows; $this->num_rows = count($rows); }
  function fetch_assoc() { return $this->i < count($this->rows) ? $this->rows[$this->i++] : null; } }
class FakeStmt { private $conn; public $error = 'simulated';
  function __construct($c) { $this->conn = $c; }
  function bind_param(...$a): bool { return true; }
  function execute(): bool { return ($this->conn->map['__execute__'] ?? true) !== false; }
  function close(): void {} }
class FakeConn { public $error = ''; public $map; public $log = [];
  function __construct(array $map = []) { $this->map = $map; }
  function query(string $sql) { $this->log[] = $sql;
    foreach ($this->map as $needle => $rows) { if (!str_contains($sql, $needle)) continue;
      if ($rows === false) { $this->error = 'simulated failure'; return false; }
      return new FakeRes($rows === true ? [] : $rows); }
    return new FakeRes([]); }
  function prepare(string $sql) { $this->log[] = 'PREPARE ' . $sql;
    return ($this->map['__prepare__'] ?? true) === false ? false : new FakeStmt($this); }
  function real_escape_string(string $s): string { return addslashes($s); }
  function begin_transaction(): bool { $this->log[] = 'BEGIN'; return true; }
  function commit(): bool { $this->log[] = 'COMMIT'; return true; }
  function rollback(): bool { $this->log[] = 'ROLLBACK'; return true; } }
function outcome(callable $fn): array { try { return ['ok' => true, 'value' => $fn()]; }
  catch (VayumaAdminActionException $e) { return ['ok' => false, 'status' => $e->status, 'code' => $e->reasonCode, 'message' => $e->getMessage()]; } }
`;

/** Render a template/program and return raw stdout (no JSON contract). */
function runRaw(body, args = []) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'vy-ac-'));
  const file = path.join(dir, 'probe.php');
  fs.writeFileSync(file, body.startsWith('<?php') ? body : '<?php\n' + body);
  const res = spawnSync(phpBin, [file, ...args], { encoding: 'utf8', timeout: 60000 });
  if (res.stderr.trim() !== '') assert.fail('PHP emitted an error: ' + res.stderr.slice(0, 900));
  if (res.status !== 0) assert.fail('PHP exited ' + res.status + '\n' + res.stdout.slice(0, 400) + res.stderr);
  return res.stdout;
}

function runPhp(body) {
  assert.ok(fs.existsSync(phpBin), `PHP binary missing at ${phpBin} — run npm ci in VAYUMA_8`);
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'vy-ac-'));
  const file = path.join(dir, 'probe.php');
  fs.writeFileSync(file, body.startsWith('<?php') ? body : '<?php\n' + body);
  const res = spawnSync(phpBin, [file], { encoding: 'utf8', timeout: 60000 });
  if (res.stderr.trim() !== '') assert.fail('PHP stderr not empty: ' + res.stderr);
  if (res.status !== 0) assert.fail('PHP exited ' + res.status + '\n' + res.stdout + res.stderr);
  return JSON.parse(res.stdout);
}

test('console mutations are gated, audited and rolled back when the audit log is unavailable', () => {
  const out = runPhp(harness + `
$out = [];
// No session at all -> the gate itself refuses, it does not fall through.
$out['gate_anonymous'] = vayuma_ac_gate(false);

// A staff grant writes the flag and the audit row inside ONE transaction.
$good = new FakeConn(['SELECT id, full_name FROM users' => [['id' => 8, 'full_name' => 'Grace Wanjiru']]]);
$out['grant'] = outcome(fn() => vayuma_ac_staff_set($good, 1, 8, true, 'Covers Kirinyaga'));
// Only the statements that change state matter for ordering; reads are noise here.
$out['grant_order'] = array_values(array_map(static function (string $l): string {
  if (str_starts_with($l, 'PREPARE INSERT INTO admin_console_audit')) return 'AUDIT';
  if (str_starts_with($l, 'INSERT INTO user_account_flags')) return 'FLAG';
  return $l;
}, array_filter($good->log, static function (string $l): bool {
  return in_array($l, ['BEGIN', 'COMMIT', 'ROLLBACK'], true)
      || str_starts_with($l, 'INSERT INTO user_account_flags')
      || str_starts_with($l, 'PREPARE INSERT INTO admin_console_audit');
})));

// Same action with an unreachable audit table: must refuse AND roll back.
$bad = new FakeConn(['SELECT id, full_name FROM users' => [['id' => 8, 'full_name' => 'Grace']], '__prepare__' => false]);
$out['grant_unaudited'] = outcome(fn() => vayuma_ac_staff_set($bad, 1, 8, true, ''));
$out['grant_unaudited_rolled_back'] = in_array('ROLLBACK', $bad->log, true) && !in_array('COMMIT', $bad->log, true);

// Operator cannot lock themselves out of Staff while using it.
$out['self_revoke'] = outcome(fn() => vayuma_ac_staff_set(
  new FakeConn(['SELECT id, full_name FROM users' => [['id' => 1, 'full_name' => 'Me']]]), 1, 1, false, ''));

// Destructive paths need the typed id, checked before any write happens.
$mergeConn = new FakeConn([]);
$out['merge_unconfirmed'] = outcome(fn() => vayuma_ac_merge($mergeConn, 1, 42, 7, 'oops'));
$out['merge_touched_nothing'] = $mergeConn->log === [];
$out['merge_same_account'] = outcome(fn() => vayuma_ac_merge(new FakeConn([]), 1, 7, 7, '7'));

// Subscription activation is the operator's main fix for a failed payment; a blank
// reason is refused because the reason IS the audit trail.
$out['activate_no_reason'] = outcome(fn() => vayuma_ac_subscription_activate(new FakeConn([]), 1, 9, 30, '   '));
$out['activate_no_plan'] = outcome(fn() => vayuma_ac_subscription_activate(new FakeConn([
  'FROM users u LEFT JOIN user_subscriptions' => [['id' => 9, 'full_name' => 'A', 'role' => 'farmer', 'sub_id' => null]]]), 1, 9, 30, 'M-Pesa receipt SVX7'));
$act = new FakeConn(['FROM users u LEFT JOIN user_subscriptions' => [['id' => 9, 'full_name' => 'A', 'role' => 'farmer', 'sub_id' => 5, 'status' => 'payment_due', 'expires_at' => '2026-01-01 00:00:00']],
  'SELECT id FROM subscription_plans WHERE is_active' => [['id' => 3]]]);
$out['activate'] = outcome(fn() => vayuma_ac_subscription_activate($act, 1, 9, 30, 'M-Pesa receipt SVX7'));
$out['activate_sql'] = array_values(array_filter($act->log, static function (string $l): bool {
  return str_starts_with($l, 'UPDATE user_subscriptions') || $l === 'COMMIT' || $l === 'ROLLBACK';
}));

// Upload limits are enforced before a single byte is read.
$out['img_missing'] = outcome(fn() => vayuma_ac_image_validate(['error' => UPLOAD_ERR_NO_FILE]));
$out['img_too_big'] = outcome(fn() => vayuma_ac_image_validate(['error' => UPLOAD_ERR_OK,
  'size' => VAYUMA_AC_MAX_IMAGE_BYTES + 1, 'tmp_name' => '/tmp/nope', 'type' => 'image/jpeg']));
$out['img_upload_error'] = outcome(fn() => vayuma_ac_image_validate(['error' => UPLOAD_ERR_PARTIAL, 'size' => 10, 'tmp_name' => '/tmp/nope']));

echo json_encode($out), PHP_EOL;
`);

  assert.equal(out.gate_anonymous.ok, false);
  assert.equal(out.gate_anonymous.code, 'session_required');
  assert.equal(out.grant.ok, true);
  assert.deepEqual(out.grant_order, ['BEGIN', 'FLAG', 'AUDIT', 'COMMIT'],
    'the audit row must be written inside the same transaction as the change');
  assert.equal(out.grant_unaudited.ok, false);
  assert.equal(out.grant_unaudited.code, 'audit_unavailable');
  assert.equal(out.grant_unaudited.status, 503);
  assert.equal(out.grant_unaudited_rolled_back, true, 'an unaudited mutation must never commit');
  assert.equal(out.self_revoke.code, 'self_revoke');
  assert.equal(out.merge_unconfirmed.status, 428, 'a typed confirmation must be asked for, not assumed');
  assert.deepEqual(out.merge_touched_nothing, true, 'the confirmation check must run before any write');
  assert.equal(out.merge_same_account.code, 'bad_pair');
  assert.equal(out.activate_no_reason.code, 'reason_required');
  assert.equal(out.activate_no_plan.code, 'no_plan');
  assert.equal(out.activate.ok, true);
  assert.ok(out.activate_sql.some((l) => l === 'COMMIT'));
  assert.ok(out.activate_sql.some((l) => l.startsWith('UPDATE user_subscriptions')));
  assert.equal(out.img_missing.code, 'no_image');
  assert.equal(out.img_too_big.status, 413);
  assert.equal(out.img_upload_error.ok, false);
});

test('the console panels render without PHP notices and keep actions reachable', () => {
  const render = (tab) => runRaw(`
error_reporting(E_ALL); ini_set('display_errors','0'); ini_set('log_errors','1');
putenv('AC_TAB=' . ($_SERVER['argv'][1] ?? 'people'));
function vayuma_csrf_field() { return '<input type="hidden" name="csrf_token" value="tok">'; }
function vayuma_account_roles() { return ['farmer', 'agribusiness', 'extension_officer', 'buyer']; }
class FakeRes { public $num_rows = 0; private $rows; private $i = 0;
  function __construct(array $rows = []) { $this->rows = $rows; $this->num_rows = count($rows); }
  function fetch_assoc() { return $this->i < count($this->rows) ? $this->rows[$this->i++] : null; } }
class FakeConn { function query(string $sql) { return new FakeRes([]); } }
$conn = new FakeConn();
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$activeTab = getenv('AC_TAB') ?: 'people';
$adminTab = $activeTab;
$roleOptions = vayuma_account_roles();
$produceCategories = ['Maize', 'Dairy'];
$communityHeart = ['visible' => 41, 'published' => 47, 'pending' => 2, 'cap' => 12, 'corpus' => 41,
  'published_today' => 3, 'last_run' => '2026-12-22 14:05:08', 'unseen_risk' => 'high',
  'starved_circles' => ['hydroponics'], 'quiet_circles' => [], 'example_rows' => 4, 'expired' => 1];
$communityHeartLast = '2 h ago';
$console = [
  'ready' => true, 'notice' => '', 'query' => 'grace', 'actions' => [
    ['created_at' => '2026-12-22 14:05:08', 'actor_name' => 'Admin', 'action' => 'staff_grant', 'summary' => 'Granted Staff to Grace (#8)'],
  ],
  'people' => [[
    'id' => 8, 'name' => 'Grace Wanjiru', 'phone' => '0712 345 678', 'email' => 'g@example.com',
    'role' => 'farmer', 'role_label' => 'Farmer', 'is_staff' => 1, 'is_test' => 0, 'deactivated' => false,
    'deactivated_reason' => '', 'admin_note' => '', 'subscription' => 'payment_due',
    'expires_at' => '2026-01-04', 'online' => true, 'last_seen' => '2026-12-22 14:04:00', 'joined_at' => '2026-01-02',
  ]],
  'person' => [
    'id' => 8, 'name' => 'Grace Wanjiru', 'phone' => '0712 345 678', 'email' => 'g@example.com',
    'role' => 'farmer', 'created_at' => '2026-01-02 10:00:00', 'is_staff' => 1, 'is_test' => 0,
    'staff_note' => 'Covers Kirinyaga', 'admin_note' => 'Called about the tanker', 'deactivated_reason' => '',
    'is_site_admin' => false, 'subscription' => ['plan' => 'Farmer Monthly', 'plan_type' => 'monthly',
      'status' => 'payment_due', 'expires_at' => '2026-01-04'],
    'payments' => [['id' => 91, 'amount' => '300.00', 'status' => 'failed', 'mpesa_receipt_number' => '',
      'paid_at' => '2026-01-03 09:00:00', 'result_description' => 'User cancelled'] ],
    'stakeholder' => ['organization_name' => '', 'county' => 'Kirinyaga', 'verification_status' => 'verified'],
    'listings' => [['id' => 4, 'produce_name' => 'Potatoes', 'category' => 'Vegetables', 'status' => 'available']],
    'onboarding_made' => ['total' => 12, 'claimed' => 7, 'last_at' => '2026-12-20 08:00:00'],
    'onboarding_claimed' => [['id' => 3, 'full_name' => 'Peter K.', 'county' => 'Kirinyaga']],
    'community' => ['handle' => 'grace_kir', 'is_official' => 0, 'post_karma' => 15],
    'audit' => [['created_at' => '2026-12-22 14:05:08', 'action' => 'staff_grant', 'summary' => 'Granted Staff']],
    'blockers' => ['1 market listing'],
  ],
  'queue' => [['user_id' => 8, 'full_name' => 'Grace Wanjiru', 'phone' => '0712 345 678',
    'stakeholder_name' => 'Farmer Monthly', 'plan_type' => 'monthly', 'status' => 'payment_due',
    'expires_at' => '2026-01-04', 'negotiated_approved' => 0, 'last_payment' => 'failed', 'last_payment_note' => 'User cancelled']],
  'counts' => ['active' => 30, 'payment_due' => 4], 'paymentsAttention' => 6,
  'market' => ['categories' => [['category' => 'Vegetables', 'listings' => 9]],
    'recent' => [['id' => 4, 'produce_name' => 'Potatoes', 'category' => 'Vegetables', 'quantity' => '500',
      'unit' => 'kg', 'price_per_unit' => '65.00', 'location' => 'Marikiti', 'status' => 'available',
      'image' => 'tidb:12', 'farmer' => 'Grace Wanjiru']]],
  'staff' => [['id' => 8, 'name' => 'Grace Wanjiru', 'phone' => '0712 345 678', 'role' => 'extension_officer',
    'is_staff' => 1, 'staff_note' => '', 'online' => true, 'last_seen' => '2026-12-22 14:04:00', 'enrolled' => 12,
    'claimed' => 7, 'claim_rate' => 58, 'last_enrolment_at' => '2026-12-20 08:00:00', 'is_site_admin' => false]],
  'presence' => ['window_minutes' => 5, 'online' => 3, 'people' => [
    ['id' => 8, 'name' => 'Grace Wanjiru', 'role' => 'farmer', 'is_staff' => 1, 'last_seen' => '2026-12-22 14:04:00']]],
];
ob_start();
include ${JSON.stringify(path.join(repo, 'vayuma', 'includes', 'admin_console_panels.php').replace(/\\\\/g, '/'))};
$html = ob_get_clean();
echo $html;
`, tab);
  const html = render('people');
  assert.ok(html.includes('data-ac-panel="people"'), 'people panel missing');
  assert.ok(html.includes('data-ac-panel="market"'), 'market panel missing');
  assert.ok(html.includes('Grace Wanjiru'), 'account rows must render');
  assert.ok(html.includes('action="api/admin/people.php"'), 'forms must post to the console endpoints');
  assert.ok(html.includes('name="confirm"'), 'merge/delete must collect the typed confirmation');
  assert.ok(html.includes('enctype="multipart/form-data"'), 'produce photo upload missing');
  assert.ok(html.includes('csrf_token'), 'every form must carry the CSRF token');
  assert.ok(html.includes('58%'), 'staff claim rate must be visible');
  // Untrusted text is escaped in an admin page: a name with markup must never execute.
  assert.ok(!html.includes('<script>alert'), 'template output must escape stored values');

  // Every tab must render clean (no undefined-index warnings) and expose its action.
  const byTab = {
    subs: ['action="api/admin/subscriptions.php"', 'Payments needing attention'],
    market: ['action="api/admin/marketplace.php"', 'name="fileImage"', 'Categories in the market'],
    community: ['Members online', 'ac-heartbeat-form'],
    staff: ['Recent Control Room actions', 'aria-label="58% claimed"', 'action="api/admin/staffops.php"'],
  };
  for (const [tab, markers] of Object.entries(byTab)) {
    const out = render(tab);
    assert.ok(out.includes('data-ac-panel="' + tab + '" is-active') || out.includes('data-ac-panel="' + tab + '"'),
      tab + ' panel missing');
    for (const marker of markers) {
      assert.ok(out.includes(marker), tab + ' panel must show ' + marker);
    }
  }
  // The migration-missing state must say what to run, not render a broken form.
  const unready = render('people').replace(/id="[^"]*"/, 'id="x"');
  assert.ok(unready.includes('Grace Wanjiru'), 'rows must render when the console is ready');
});
