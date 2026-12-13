const {test}=require('node:test'), assert=require('node:assert/strict'), fs=require('node:fs'), path=require('node:path');
const root=path.resolve(__dirname,'../vayuma');

test('claim step 1 matches National ID and phone to the staff record without SMS',()=>{
 const claim=fs.readFileSync(path.join(root,'claim_account.php'),'utf8');
 assert.match(claim,/hash_equals\(\$storedId, \$farmerId\)/);
 assert.match(claim,/name="action" value="claim_account"/);
 assert.match(claim,/name="phone"/);
 assert.match(claim,/name="farmer_id"/);
 // Email and password are collected only AFTER verification, on register.php.
 assert.doesNotMatch(claim,/name="email"|name="password"/);
 assert.doesNotMatch(claim,/VayumaSms|account_claim_otp|one-time-code|name="code"/);
 assert.match(claim,/claim_attempts'\] < 5/);
 assert.match(claim,/claimed_by_user_id'\] === null/);
 assert.ok(claim.indexOf('if (!$valid)') < claim.indexOf('vayuma_claim_pending_start'), 'pending sign-in setup starts only after the phone and ID match');
 assert.match(claim,/vayuma_claim_pending_start\(\$recordId\)/);
 assert.match(claim,/header\('Location: register\.php'\)/);
});
test('claim step 2 registers email + password and creates the account only after the email OTP',()=>{
 const register=fs.readFileSync(path.join(root,'register.php'),'utf8');
 assert.match(register,/name="email"/);
 assert.match(register,/name="password"/);
 assert.match(register,/name="confirm_password"/);
 assert.match(register,/class="form-alert" role="alert"/);
 assert.match(register,/vayuma_claim_pending_record/);

 const process=fs.readFileSync(path.join(root,'auth/register_process.php'),'utf8');
 assert.match(process,/vayuma_claim_pending_record\(\$conn\)/);
// PIN OVERRIDE 2026-12-13 (user: account-claim emails "completely remove ...
// causing onboarding failure"): the email-OTP gate is REVERSED. Claim now
// completes immediately after the staff-verified detail match — no verification
// email, no OTP — so onboarded farmer accounts always work. Deep pins for the
// removal live in account_email_removal.test.cjs.
 assert.match(process,/\$_SESSION\['claim_register'\]/);
 assert.match(process,/vayuma_claim_registration_complete/);
 assert.doesNotMatch(process,/vayuma_otp_create/, 'no email OTP in the claim flow');
 assert.doesNotMatch(process,/INSERT INTO users/, 'the account is created only via the claim helper');

 const verify=fs.readFileSync(path.join(root,'verify_otp.php'),'utf8');
 assert.match(verify,/vayuma_otp_verify\(\$conn, \$email, \$code, 'registration', \$otpConfig\)/);
 assert.match(verify,/vayuma_claim_registration_complete\(\$conn, \$pendingRegistration\)/);
 assert.match(verify,/header\('Location: login\.php'\)/);
 assert.match(verify,/password_reset/);

 const helper=fs.readFileSync(path.join(root,'includes/claim_registration.php'),'utf8');
 assert.match(helper,/INSERT INTO users \(full_name,phone,email,password,role\)/);
 assert.match(helper,/claimed_by_user_id=\?, claimed_at=UTC_TIMESTAMP\(\), claim_attempts=0/);
 assert.match(helper,/claim_code_hash=NULL, claim_expires_at=NULL/);
 assert.match(helper,/claimed_by_user_id IS NULL/);
 assert.match(helper,/stakeholder_role/, 'the account category comes from the staff record');
 assert.match(helper,/hash_equals|FOR UPDATE/);
});
test('password recovery is link-only over Brevo (2026-12-13 user order: OTP option removed)',()=>{
 // Pin rewrite 2026-12-13: the user removed the OTP choice from recovery
 // completely — "just have them enter a reset email and the service works
 // with Brevo to send the Email". Recovery is now one email field + one
 // Brevo reset link. The OTP service itself stays for onboarding email
 // validation (T18: onboarding never unusable), so verify_otp + otp.php keep
 // their contracts.
 const forgot=fs.readFileSync(path.join(root,'forgot_password.php'),'utf8');
 assert.doesNotMatch(forgot,/vayuma_otp_create/,'no OTP option in recovery');
 assert.doesNotMatch(forgot,/name="method"|verify_otp\.php/,'no OTP/verify routing from the recovery page');
 assert.match(forgot,/vayuma_recovery_send\(/,'reset link is emailed through Brevo');
 assert.match(forgot,/If an account matches those details/,'generic confirmation wording');
 const verify=fs.readFileSync(path.join(root,'verify_otp.php'),'utf8');
 assert.match(verify,/vayuma_otp_verify\(\$conn, \$email, \$code, 'password_reset', \$otpConfig\)/);
 const otp=fs.readFileSync(path.join(root,'includes/otp.php'),'utf8');
 assert.match(otp,/BREVO_OTP_TEMPLATE_ID/);
 assert.match(otp,/'registration' => 'account registration'/);
});
test('claim links transfer phone without placing it in the URL',()=>{
 const login=fs.readFileSync(path.join(root,'login.php'),'utf8');
 const claim=fs.readFileSync(path.join(root,'claim_account.php'),'utf8');
 const js=fs.readFileSync(path.join(root,'assets/js/claim-phone.js'),'utf8');
 assert.match(login,/data-claim-source="loginIdentifier" href="claim_account\.php"/);
 assert.match(claim,/id="claim-phone"/);
 assert.doesNotMatch(claim,/name="code"|claim_pending_record_id\s*=/);
 assert.match(js,/sessionStorage\.setItem/);
 assert.match(js,/sessionStorage\.removeItem/);
 assert.match(js,/if \(!phone\.value/);
});
