const {test} = require('node:test');
const assert = require('node:assert/strict');
const {spawnSync} = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const php = process.env.VAYUMA_PHP || 'php';
const root = path.resolve(__dirname, '../vayuma');

function makeFixture() {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'vayuma-registration-identity-'));
  for (const sub of ['auth', 'config', 'includes']) fs.mkdirSync(path.join(dir, sub));
  for (const file of ['auth/register_process.php', 'includes/login_identity.php',
    'includes/onboarding_policy.php', 'includes/identity_errors.php']) {
    fs.copyFileSync(path.join(root, file), path.join(dir, file));
  }
  fs.writeFileSync(path.join(dir, 'includes/csrf.php'), '<?php function vayuma_csrf_valid(): bool { return true; }');
  fs.writeFileSync(path.join(dir, 'config/db.php'), `<?php
class ResultFake {
  public $num_rows;
  private $row;
  function __construct($row = null) { $this->row = $row; $this->num_rows = $row ? 1 : 0; }
  function fetch_assoc() { $row = $this->row; $this->row = null; return $row; }
}
class StatementFake {
  public $insert_id = 17;
  private $query;
  private $vars = [];
  function __construct($query) { $this->query = $query; }
  function bind_param($types, &...$vars) { $this->vars = &$vars; }
  function execute() {
    if (strpos($this->query, 'INSERT INTO users') !== false) {
      if (getenv('MODE') === 'duplicate_key') throw new mysqli_sql_exception('duplicate', 1062);
      $GLOBALS['inserted'] = true;
      $GLOBALS['stored_phone'] = $this->vars[1];
      $GLOBALS['stored_email'] = strpos($this->query, 'NULL, ?, NULL') !== false ? null : $this->vars[2];
      $GLOBALS['hash'] = end($this->vars);
    }
    return true;
  }
  function get_result() {
    if (strpos($this->query, 'SELECT id, password FROM users') === 0) {
      return new ResultFake(['id' => 17, 'password' => $GLOBALS['hash'] ?? '']);
    }
    if (strpos($this->query, 'SELECT id FROM users WHERE phone_identity') === 0) {
      return new ResultFake(getenv('MODE') === 'phone_duplicate' ? ['id' => 3] : null);
    }
    if (strpos($this->query, 'SELECT id FROM users WHERE email_identity') === 0) {
      return new ResultFake(getenv('MODE') === 'email_duplicate' ? ['id' => 4] : null);
    }
    return new ResultFake();
  }
  function close() {}
}
class ConnFake {
  function prepare($query) {
    if (getenv('MODE') === 'schema_missing') throw new mysqli_sql_exception('unknown column', 1054);
    return new StatementFake($query);
  }
  function begin_transaction() { $GLOBALS['begun'] = true; return true; }
  function commit() { $GLOBALS['committed'] = true; return true; }
  function rollback() { $GLOBALS['rolled_back'] = true; return true; }
}
$conn = new ConnFake();
`);
  const source = fs.readFileSync(path.join(dir, 'auth/register_process.php'), 'utf8');
  fs.writeFileSync(path.join(dir, 'auth/register_process.php'), source.replace(/\berror_log\(/g, 'test_error_log('));
  return dir;
}

function register(dir, {mode, email = 'person@example.com', phone = '+254 (712) 345.678'}) {
  const code = `function test_error_log($message) { $GLOBALS['logs'][] = $message; }
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['full_name' => 'Example User', 'phone' => getenv('TEST_PHONE'), 'email' => getenv('TEST_EMAIL'),
  'password' => 'private-test-password', 'confirm_password' => 'private-test-password', 'terms' => 'accepted'];
register_shutdown_function(function () {
  echo json_encode([
    'success' => $_SESSION['registration_success'] ?? false,
    'error' => $_SESSION['register_error'] ?? '',
    'begun' => $GLOBALS['begun'] ?? false,
    'committed' => $GLOBALS['committed'] ?? false,
    'rolled_back' => $GLOBALS['rolled_back'] ?? false,
    'inserted' => $GLOBALS['inserted'] ?? false,
    'stored_phone' => $GLOBALS['stored_phone'] ?? null,
    'stored_email' => $GLOBALS['stored_email'] ?? null,
    'logs' => $GLOBALS['logs'] ?? [],
  ]);
});
require ${JSON.stringify(path.join(dir, 'auth/register_process.php'))};`;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', code], {
    encoding: 'utf8',
    env: {...process.env, MODE: mode, TEST_EMAIL: email, TEST_PHONE: phone,
      VAYUMA_ONBOARDING_ENABLED: '0', VAYUMA_STAFF_ONBOARD_KEY: ''},
  });
  assert.equal(result.status, 0, result.stderr);
  return JSON.parse(result.stdout);
}

test('registration normalizes phone and email and stores no plaintext password', () => {
  const dir = makeFixture();
  try {
    const result = register(dir, {mode: 'ok'});
    assert.equal(result.success, true);
    assert.equal(result.committed, true);
    assert.equal(result.stored_phone, '0712345678');
    assert.equal(result.stored_email, 'person@example.com');
    assert.doesNotMatch(JSON.stringify(result), /private-test-password|person@example\.com\?/);
  } finally { fs.rmSync(dir, {recursive: true, force: true}); }
});

test('empty optional email is stored as SQL NULL and does not block signup', () => {
  const dir = makeFixture();
  try {
    const result = register(dir, {mode: 'ok', email: ''});
    assert.equal(result.success, true);
    assert.equal(result.committed, true);
    assert.equal(result.stored_email, null);
  } finally { fs.rmSync(dir, {recursive: true, force: true}); }
});

test('duplicate normalized phone or email is rejected without revealing which identity matched', () => {
  for (const mode of ['phone_duplicate', 'email_duplicate']) {
    const dir = makeFixture();
    try {
      const result = register(dir, {mode});
      assert.equal(result.success, false, mode);
      assert.equal(result.inserted, false, mode);
      assert.match(result.error, /Unable to create your account/i, mode);
      assert.deepEqual(result.logs, ['VAYUMA registration rejected: identity_in_use'], mode);
      assert.doesNotMatch(JSON.stringify(result.logs), /person@example|071234|private-test-password/, mode);
    } finally { fs.rmSync(dir, {recursive: true, force: true}); }
  }
});

test('a duplicate-key race rolls back and returns the same generic message', () => {
  const dir = makeFixture();
  try {
    const result = register(dir, {mode: 'duplicate_key'});
    assert.equal(result.success, false);
    assert.equal(result.rolled_back, true);
    assert.equal(result.committed, false);
    assert.match(result.error, /Unable to create your account/i);
    assert.deepEqual(result.logs, ['VAYUMA registration rejected: identity_in_use']);
    assert.doesNotMatch(JSON.stringify(result.logs), /person@example|071234|private-test-password/);
  } finally { fs.rmSync(dir, {recursive: true, force: true}); }
});

test('missing identity schema fails closed with a categorical server-side stage', () => {
  const dir = makeFixture();
  try {
    const result = register(dir, {mode: 'schema_missing'});
    assert.equal(result.success, false);
    assert.equal(result.begun, false);
    assert.equal(result.rolled_back, false);
    assert.equal(result.committed, false);
    assert.equal(result.inserted, false);
    assert.match(result.error, /temporarily unavailable/i);
    assert.deepEqual(result.logs, ['VAYUMA registration failed: identity_schema_missing']);
    assert.doesNotMatch(JSON.stringify(result.logs), /person@example|071234|private-test-password|unknown column/);
  } finally { fs.rmSync(dir, {recursive: true, force: true}); }
});
