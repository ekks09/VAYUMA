// Registration/login are email-optional. Existing email-based recovery remains separate.
const fs = require('fs');
const path = require('path');
const assert = require('assert');
const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

const register = read('register.php');
const registration = read('auth/register_process.php');
const login = read('login.php');
const loginHandler = read('auth/login.php');
assert.doesNotMatch(register, /name=\"email\"|type=\"email\"/);
assert.match(register, /No email address or email verification is required/);
assert.match(registration, /VALUES \(\?, \?, NULL, \?, ''\)/);
assert.doesNotMatch(registration, /vayuma_otp_(?:create|send)\([^)]*registration/);
assert.match(login, /email_phone|enter_email_phone/);
assert.match(loginHandler, /WHERE phone_identity = \? LIMIT 2/);
assert.match(loginHandler, /WHERE email_identity = \? OR LOWER\(TRIM\(email\)\) = \?/);
assert.match(loginHandler, /vayuma_login_phone_normalise\(/);

const verify = read('verify_otp.php');
assert.match(verify, /Discard stale registration-OTP sessions/);
assert.match(verify, /Email verification is no longer part of account creation/);
assert.match(verify, /password_reset/);
assert.doesNotMatch(verify, /INSERT INTO users|vayuma_claim_registration_complete|vayuma_otp_verify\([^)]*registration/);

const claim = read('claim_account.php');
assert.match(claim, /name=\"national_id\"/);
assert.match(claim, /name=\"phone\"/);
const helper = read('includes/claim_registration.php');
assert.match(helper, /INSERT INTO users \(full_name,phone,email,password,role\) VALUES \(\?,\?,NULL,\?,\?\)/);
assert.match(helper, /claimed_by_user_id IS NULL/);

const schema = read('database/migrations/2026_12_optional_email_accounts.sql');
assert.match(schema, /MODIFY COLUMN email VARCHAR\(190\) NULL/);
const flow = read('includes/flow_steps.php');
assert.match(flow, /Phone \+ password/);
assert.doesNotMatch(flow, /Confirm email|verify_otp/);
const routes = read('includes/role_routes.php');
assert.match(routes, /'farmer' => \['dashboard' => 'farmer_dashboard\.php'/);
assert.match(routes, /'extension_officer' => \['dashboard' => 'extension_dashboard\.php'/);
console.log('email_optional_auth: OK');
