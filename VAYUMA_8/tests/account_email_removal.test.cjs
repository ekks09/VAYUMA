// Email is the active verification channel. Phone remains a profile/claim
// matching value, never a blocking SMS or password-recovery channel.
const fs = require('fs');
const path = require('path');
const assert = require('assert');
const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

const process = read('auth/register_process.php');
assert.ok(process.includes("vayuma_otp_create($conn, $email, 'registration'"), 'registration issues email OTP');
assert.ok(process.includes("vayuma_otp_send($otpConfig, $email, $otp, 'registration'"), 'registration sends OTP by email');
assert.ok(process.includes("header('Location: ../verify_otp.php')"), 'registration waits at email verification');
assert.ok(process.includes("'phone' => $phone"), 'phone is retained as account/profile matching data');
assert.ok(!process.includes('SMS'), 'no SMS verification dependency');

const verify = read('verify_otp.php');
assert.ok(verify.includes("isset($_SESSION['self_register'])"), 'self-service account is staged until OTP');
assert.ok(verify.includes('INSERT INTO users (full_name, phone, email, password, role)'), 'self-service account created only after OTP');
assert.ok(verify.includes('vayuma_claim_registration_complete($conn, $pendingRegistration)'), 'staff claim completed after OTP');
assert.ok(!verify.includes('vayuma_send_welcome_email'), 'verification does not send an unnecessary welcome email');

const recovery = read('forgot_password.php');
assert.ok(recovery.includes("WHERE email_identity=? LIMIT 2"), 'recovery lookup uses email only');
assert.ok(!recovery.includes('national_id') && !recovery.includes('recovery_show_verify'), 'phone/National ID recovery branch removed');
assert.ok(recovery.includes('If an account matches those details'), 'public status remains non-enumerating');

const otp = read('includes/otp.php');
assert.ok(otp.includes("'registration' => 'account registration'"), 'email code purpose is registration');
const claim = read('claim_account.php');
assert.ok(claim.includes('name=\"national_id\"') && claim.includes('name=\"phone\"'), 'exact phone and National ID prove the staff profile match');

const recoveryMail = read('includes/password_recovery.php');
assert.ok(recoveryMail.includes("$senderEmail = (string)($config['sender'] ?? '');"), 'inline mail sender fallback retained');
assert.ok(recoveryMail.includes("$senderEmail = 'no-reply@' . $host;"), 'derived sender fallback retained');
const admin = read('admin_setup.php');
assert.ok(admin.includes("$do === 'mail_test'"), 'Brevo diagnostic tool retained');
console.log('email_channel_policy: OK');
