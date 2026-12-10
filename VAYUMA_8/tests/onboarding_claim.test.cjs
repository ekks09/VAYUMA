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
 assert.match(process,/vayuma_otp_create\(\$conn, \$email, 'registration', \$otpConfig\)/);
 assert.match(process,/vayuma_otp_send\(\$otpConfig, \$email, \$code, 'registration'/);
 assert.match(process,/\$_SESSION\['otp_purpose'\] = 'registration'/);
 assert.match(process,/\$_SESSION\['claim_register'\]/);
 assert.ok(process.indexOf('vayuma_claim_pending_record') < process.indexOf("vayuma_otp_create"), 'the verified staff record gates the OTP send');
 assert.doesNotMatch(process,/INSERT INTO users/, 'the account is created only after OTP verification');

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
test('password recovery keeps working over the same Brevo OTP service',()=>{
 const forgot=fs.readFileSync(path.join(root,'forgot_password.php'),'utf8');
 assert.match(forgot,/vayuma_otp_create\(\$conn, \$email, 'password_reset', \$otpConfig\)/);
 assert.match(forgot,/\$_SESSION\['otp_purpose'\] = 'password_reset'/);
 assert.match(forgot,/stays in the session: verify_otp\.php consumes it/);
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
