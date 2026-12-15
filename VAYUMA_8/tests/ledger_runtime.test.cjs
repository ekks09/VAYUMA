/**
 * T68 ledger runtime smoke — the user hit "This page can't be reached" on
 * expenses.php while every static test passed: the page fataled at RUNTIME
 * (vayuma_ledger_gauge_markup got an array where a string was expected).
 * Static asserts cannot see that class of bug, so this test actually renders
 * the page through PHP with a mock database and fails on any fatal.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const php = process.env.VAYUMA_PHP || 'php';
const root = path.resolve(__dirname, '../vayuma');

const FAKE_DB = `<?php
class VayumaFakeResult {
  public $num_rows = 0;
  private $rows;
  public function __construct($rows = []) { $this->rows = $rows; $this->num_rows = count($rows); }
  public function fetch_assoc() { return array_shift($this->rows) ?: null; }
  public function fetch_all($mode = null) { $r = $this->rows; $this->rows = []; $this->num_rows = 0; return $r; }
  public function fetch_row() { $r = $this->fetch_assoc(); return $r === null ? null : array_values($r); }
  public function free() {}
  public function close() {}
}
class VayumaFakeStmt {
  public $num_rows = 0;
  public function bind_param(...$args) { return true; }
  public function bind_result(...$refs) { return true; }
  public function execute() { return true; }
  public function store_result() { return true; }
  public function get_result() { return new VayumaFakeResult([]); }
  public function fetch_assoc() { return null; }
  public function fetch() { return null; }
  public function fetch_all($mode = null) { return []; }
  public function free_result() {}
  public function close() { return true; }
}
class VayumaFakeConn {
  public $errno = 0;
  public $error = '';
  public function query($sql) { return new VayumaFakeResult([]); }
  public function prepare($sql) { return new VayumaFakeStmt(); }
  public function multi_query($sql) { return true; }
  public function real_escape_string($s) { return addslashes((string)$s); }
  public function begin_transaction() { return true; }
  public function commit() { return true; }
  public function rollback() { return true; }
  public function close() { return true; }
}
$conn = new VayumaFakeConn();
`;

function phpArray(obj) {
  return '[' + Object.entries(obj).map(([k, v]) => JSON.stringify(k) + ' => ' + JSON.stringify(v)).join(', ') + ']';
}

function render(dir, session) {
  const code = 'session_start(); error_reporting(E_ERROR); $_SESSION = ' + phpArray(session) +
    '; $_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["PHP_SELF"] = "/expenses.php"; $_GET = ["farm" => "1"];' +
    ' register_shutdown_function(function(){ $e = error_get_last(); if ($e && in_array($e["type"], [E_ERROR, E_PARSE], true)) { fwrite(STDERR, "\\nFATAL=" . $e["message"]); } });' +
    ' require ' + JSON.stringify(path.join(dir, 'expenses.php')) + ';';
  return spawnSync(php, ['-d', 'display_errors=0', '-r', code], { encoding: 'utf8', timeout: 120000, env: process.env });
}

test('expenses.php (the money ledger) renders end-to-end without a fatal', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'vayuma-ledger-test-'));
  try {
    fs.cpSync(root, dir, { recursive: true });
    fs.writeFileSync(path.join(dir, 'config/db.php'), FAKE_DB);
    const session = {
      user_id: 7, logged_in: true, role: 'farmer', full_name: 'Test Farmer',
      vayuma_csrf_token: 'tok', fw_farm_id: 1, vayuma_language: 'en',
    };
    const r = render(dir, session);
    assert.equal(r.status, 0, 'php exited cleanly\n' + r.stderr);
    assert.ok(!/FATAL=/.test(r.stderr), 'no runtime fatal: ' + r.stderr);
    assert.ok(r.stdout.includes('ledger-hero'), 'account-balance hero rendered');
    assert.ok(r.stdout.includes('Money Ledger'), 'page header rendered');
    assert.ok(r.stdout.includes('ledger.css?v=3'), 'renovated stylesheet linked');
    // Swahili session renders Swahili labels (T68 $tr fix — was always Swahili).
    const rSw = render(dir, { ...session, vayuma_language: 'sw' });
    assert.equal(rSw.status, 0, rSw.stderr);
    assert.ok(rSw.stdout.includes('Leja ya Fedha'), 'Swahili label rendered');
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test('gauge contract: vayuma_ledger_gauge_markup renders with a lang string', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'vayuma-gauge-test-'));
  try {
    fs.cpSync(path.join(root, 'lib'), path.join(dir, 'lib'), { recursive: true });
    fs.cpSync(path.join(root, 'includes'), path.join(dir, 'includes'), { recursive: true });
    const code = 'require ' + JSON.stringify(path.join(dir, 'lib/ledger.php')) +
      '; echo vayuma_ledger_gauge_markup(["sales" => ["cents" => 12000], "expenses" => ["cents" => 5000], "net_cents" => 7000], 168, true, "en");';
    const r = spawnSync(php, ['-d', 'display_errors=0', '-r', code], { encoding: 'utf8', timeout: 60000, env: process.env });
    assert.equal(r.status, 0, r.stderr);
    assert.ok(r.stdout.includes('gauge'), 'gauge markup rendered');
    assert.ok(r.stdout.includes('Profit'), 'state label rendered in English');
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});
