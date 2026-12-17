const {test}=require('node:test'), assert=require('node:assert/strict'), fs=require('node:fs'), path=require('node:path');
const root=path.join(__dirname,'../vayuma'), read=f=>fs.readFileSync(path.join(root,f),'utf8');
test('claim verification is private, identity-gated, and followed by phone/password registration without email OTP',()=>{
 const registration=read('auth/register_process.php');
 assert.match(registration,/vayuma_claim_pending_record/);
 assert.match(registration,/\$isClaimRegistration/);
 assert.doesNotMatch(registration,/This phone has an onboarding record/);
 const claim=read('claim_account.php');
 assert.match(claim,/hash_equals\(\$storedId, \$nationalId\)/);
 assert.match(claim,/name="national_id"/); assert.match(claim,/name="phone"/);
 assert.doesNotMatch(claim,/name="claim_code"|claim_code_hash|claim_expires_at/);
 assert.match(claim,/\$genericFailure/);
 const helper=read('includes/claim_registration.php');
 assert.match(helper,/claimed_by_user_id IS NULL/); assert.doesNotMatch(helper,/claim_code_hash|claim_expires_at/);
 assert.match(helper,/return strtolower\(trim\(\$role\)\) === 'farmer'/);
 const register=read('register.php');
 assert.match(register,/href="claim_account\.php"/); assert.match(register,/href="login\.php"/);
 assert.match(register,/name="full_name"/); assert.match(register,/name="phone"/);
 assert.doesNotMatch(register,/name="email"|type="email"/);
 assert.match(registration,/vayuma_claim_registration_complete/);
 assert.doesNotMatch(registration,/vayuma_otp_(?:create|send)\([^)]*registration/);
});
test('staff account detail access remains authorized and masked',()=>{
 const staff=read('staff_accounts.php');
 assert.match(staff,/vayuma_schema_select\(\$conn, 'onboarding_records', 'r', 'farmer_id_ciphertext'/);
 assert.match(staff,/vayuma_farmer_id_decrypt\(\$detailRecord\['farmer_id_ciphertext'\]\)/);
 assert.match(staff,/class="onboard-id"/); assert.match(staff,/class="onboard-id-toggle"/);
 assert.match(staff,/assets\/js\/onboarding-workspace\.js/); assert.match(staff,/data-mask="••••/);
});
test('claimed profile prefill is authenticated and does not overwrite an existing profile',()=>{
 const profile=read('profile_setup.php'); assert.match(profile,/\!\$farmProfile && \!\$profileDuplicate/); assert.match(profile,/claimed_by_user_id=\?/); assert.match(profile,/\$claim->bind_param\('i', \$user_id\)/); assert.match(profile,/'main_crops'=>\$claimed\['activity'\]/);
 const login=read('auth/login.php'); assert.match(login,/password_verify/); assert.ok(login.indexOf('password_verify')<login.indexOf('claimed_by_user_id')); assert.match(login,/NOT EXISTS \(SELECT 1 FROM farmer_profiles/);
});
test('welcome, login, and join connect Create Account, Claim Account and Login',()=>{
 const login=read('login.php'); assert.match(login,/href="register\.php"/); assert.match(login,/href="claim_account\.php"/); assert.match(login,/data-claim-source="loginIdentifier"/);
 const welcome=read('welcome.php'); assert.match(welcome,/href="register\.php"/); assert.match(welcome,/href="claim_account\.php"/);
 const join=read('join.php'); assert.match(join,/href="claim_account\.php"/); assert.match(join,/href="register\.php"/);
});
test('sign-in sends accounts without working access to Subscriptions & Billing to activate the free plan',()=>{
 const login=read('auth/login.php');
 assert.match(login,/ensure_user_subscription/); assert.match(login,/subscription_is_accessible/);
 assert.match(login,/header\('Location: \.\.\/subscription\.php'\)/);
 assert.ok(login.indexOf('subscription_is_accessible') < login.indexOf('profile_setup'), 'activation routing runs before profile routing');
});
