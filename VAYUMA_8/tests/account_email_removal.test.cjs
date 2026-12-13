// 2026-12-13 user order: "the sent email for account claim you will need to
// completely remove it until im comfortable ... causing onboarding failure" and
// "Brevo never sends Email" for password reset. Pins: ZERO verification/claim
// emails anywhere in the claim flow (claim completes the moment details match),
// and the Brevo delivery fixes + admin diagnostics that make reset mail real.
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

// 1. Claim registration: completes immediately — no OTP email, no welcome/claim
//    email. (Reverses the T39 email-OTP gate: it could never deliver, so
//    staff-onboarded farmers were stuck forever.)
const process = read('auth/register_process.php');
assert.ok(/vayuma_claim_registration_complete\(\$conn, \$pending\w*\);/.test(process), 'claim completes on detail match');
assert.ok(process.includes("session_regenerate_id(true)"), 'session regenerated for the fresh login');
assert.ok(process.includes("header('Location: ../login.php')"), 'farmer lands at login with no email step');
assert.ok(process.includes("$_SESSION['claim_success'] = true;"), 'success state set');
assert.ok(!process.includes('vayuma_otp_create'), 'no email OTP is created for claims');
assert.ok(!process.includes('vayuma_otp_send'), 'no OTP email is sent on claims');
assert.ok(!process.includes('vayuma_send_welcome_email'), 'no welcome email after claim');
assert.ok(!process.includes('vayuma_send_claim_email'), 'no claim email after claim');
assert.ok(process.includes("unset($_SESSION['claim_pending'], $_SESSION['claim_register'], $_SESSION['register_email']);"), 'claim session state cleared');
assert.doesNotMatch(process, /INSERT INTO users/, 'the account is created only via the claim helper');

// 2. verify_otp: no welcome/claim email ever leaves the OTP page either.
const verify = read('verify_otp.php');
assert.ok(!verify.includes('vayuma_send_welcome_email'), 'no welcome email from the OTP page');
assert.ok(!verify.includes('vayuma_send_claim_email'), 'no claim email from the OTP page');
assert.ok(verify.includes("$backHref = $isRegistration ? 'register.php' : 'forgot_password.php';"), 'back link preserved');

// 3. Claim page copy: never promises a verification email/code again.
const claim = read('claim_account.php');
assert.ok(claim.includes('no email code is required'), 'EN copy says sign-in is immediate');
assert.ok(claim.includes('hakuna msimbo wa barua pepe'), 'SW copy says no email code');
assert.doesNotMatch(claim, /verification code is sent/i, 'no verification-code promise');
assert.doesNotMatch(claim, /msimbo wa kuthibitisha/i, 'no SW verification-code promise');

// 4. Brevo delivery fix: when no sender is configured, mail derives
//    no-reply@<host> instead of posting an empty sender email (which Brevo
//    silently rejects — the root cause of "Brevo never sends Email").
const recovery = read('includes/password_recovery.php');
assert.ok(recovery.includes("$senderEmail = (string)($config['sender'] ?? '');"), 'inline mail derives a sender when BREVO_SENDER_EMAIL is empty');
assert.ok(recovery.includes("$senderEmail = 'no-reply@' . $host;"), 'derived sender uses no-reply@host');
assert.ok(recovery.includes("'email' => $senderEmail]"), 'derived sender reaches the Brevo payload');
assert.ok(recovery.includes('function vayuma_recovery_brevo_post_debug('), 'debug variant exists for live diagnostics');
assert.ok(recovery.includes('return vayuma_recovery_brevo_send($config, $body);'), 'template-first send preserved');
assert.ok(recovery.includes("\$body['sender']=['name'=>\$config['sender_name'],'email'=>\$config['sender']];"), 'pinned sender literal preserved');

// 5. Admin setup: a real "Send test email" tool that surfaces Brevo's HTTP
//    status + response, so delivery problems are debuggable instead of silent.
const admin = read('admin_setup.php');
assert.ok(admin.includes("\$do === 'mail_test'"), 'mail_test action exists');
assert.ok(admin.includes('vayuma_recovery_brevo_post_debug'), 'admin tool uses the debug sender');
assert.ok(admin.includes('Email delivery (Brevo)'), 'delivery section rendered');
assert.ok(admin.includes('name="mail_to"'), 'recipient input present');

console.log('account_email_removal: OK');
