const {test} = require('node:test');
const assert = require('node:assert/strict');
const {spawnSync} = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const php = process.env.VAYUMA_PHP || 'php';
const root = path.resolve(__dirname, '../vayuma');
test('phone variants cover Kenyan local and international formats without matching empty phones', () => {
  const file = path.join(root, 'includes/login_identity.php');
  const code = `require ${JSON.stringify(file)}; echo json_encode([vayuma_login_phone_variants('+254 712 345 678'),vayuma_login_phone_variants('0712-345-678'),vayuma_login_phone_variants('user@example.com')]);`;
  const r = spawnSync(php, ['-r', code], {encoding:'utf8'});
  assert.equal(r.status, 0, r.stderr);
  assert.deepEqual(JSON.parse(r.stdout), [['0712345678','254712345678','+254712345678'], ['0712345678','254712345678','+254712345678'], [null,null,null]]);
});
test('login authenticates valid accounts and permits unfinished onboarding, but rejects bad credentials and unknown roles', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'vayuma-login-test-'));
  try {
    for (const sub of ['auth','config','includes']) fs.mkdirSync(path.join(dir,sub));
    fs.copyFileSync(path.join(root,'auth/login.php'), path.join(dir,'auth/login.php'));
    fs.copyFileSync(path.join(root,'includes/login_identity.php'), path.join(dir,'includes/login_identity.php'));
    fs.writeFileSync(path.join(dir,'config/db.php'), `<?php
// Reproduce the old included-config collision without using real credentials.
$password = 'mock-db-password'; $user = 'mock-db-user';
class FakeResult { private $done=false; function fetch_assoc() { if($this->done)return null;$this->done=true; return ['id'=>17,'full_name'=>'Example','phone'=>'0712345678','email'=>getenv('TEST_EMAIL') ? 'member@example.com' : null,'password'=>password_hash('correct-password', PASSWORD_DEFAULT),'role'=>getenv('TEST_ROLE')]; } }
class FakeStmt { function bind_param($types, &...$vars) {} function execute() { return true; } function get_result() { return new FakeResult(); } function close() {} }
class FakeConn { function prepare($query) { return new FakeStmt(); } }
$conn = new FakeConn();
`);
    for (const [role, password, expected, identifier, emailExpected] of [
      ['farmer','correct-password',true,'0712345678',null],
      ['', 'correct-password', true,'0712345678',null],
      ['bogus','correct-password',false,'0712345678',null],
      ['farmer','wrong-password',false,'0712345678',null],
      ['farmer','correct-password',true,'MEMBER@example.com','member@example.com'],
    ]) {
      const code = `$_SERVER['REQUEST_METHOD']='POST'; $_POST=['identifier'=>${JSON.stringify(identifier)},'password'=>${JSON.stringify(password)}]; register_shutdown_function(function(){echo json_encode($_SESSION ?? []);}); require ${JSON.stringify(path.join(dir,'auth/login.php'))};`;
      const r = spawnSync(php,['-r',code],{encoding:'utf8',env:{...process.env,TEST_ROLE:role,TEST_EMAIL:emailExpected ? '1' : ''}});
      assert.equal(r.status,0,r.stderr);
      const session = JSON.parse(r.stdout);
      assert.equal(session.logged_in === true, expected, `role=${role}, identifier=${identifier}`);
      if (expected) { assert.equal(session.user_id,17); assert.equal(session.role,role); assert.equal(session.email,emailExpected); }
    }
  } finally { fs.rmSync(dir,{recursive:true,force:true}); }
});

test('registration is phone/password without email verification; sign-in accepts email or phone', () => {
  const process = fs.readFileSync(path.join(root, 'auth/register_process.php'), 'utf8');
  const register = fs.readFileSync(path.join(root, 'register.php'), 'utf8');
  const login = fs.readFileSync(path.join(root, 'auth/login.php'), 'utf8');
  assert.match(process, /INSERT INTO users \(full_name, phone, email, password, role\) VALUES \(\?, \?, NULL, \?, ''\)/);
  assert.doesNotMatch(process, /vayuma_otp_(?:create|send)\([^)]*registration/);
  assert.doesNotMatch(register, /name=\"email\"|type=\"email\"/);
  // 2026-12-25 sign-in fix: one canonical phone_identity lookup (0712… and
  // +254712… normalise to the same value) instead of probing three variants.
  assert.match(login, /WHERE phone_identity = \? LIMIT 2/);
  assert.match(login, /vayuma_login_phone_normalise\(/);
  assert.match(login, /WHERE email_identity = \? OR LOWER\(TRIM\(email\)\) = \?/);
  const page = fs.readFileSync(path.join(root, 'login.php'), 'utf8');
  assert.match(page, /t\('email_phone'\)/);
  assert.match(page, /t\('enter_email_phone'\)/);
  assert.match(page, /type="text"[\s\S]{0,100}id="loginIdentifier"/);
});
