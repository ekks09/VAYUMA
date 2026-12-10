const {test}=require('node:test'), assert=require('node:assert/strict'), fs=require('node:fs'), path=require('node:path');
const root=path.join(__dirname,'../vayuma'), read=f=>fs.readFileSync(path.join(root,f),'utf8');
test('claiming is gated and normal signup is removed; everyone is pointed to phone and National ID matching',()=>{
 const registration=read('auth/register_process.php');
 assert.match(registration,/vayuma_claim_pending_record/);
 assert.doesNotMatch(registration,/This phone has an onboarding record/);
 // Self-service account creation is gone: only the verified staff record path
 // can create a user, and only after the email OTP.
 assert.match(registration,/vayuma_onboarding_claim_enabled/);
 assert.doesNotMatch(registration,/name="full_name"|full_name = is_string/);
 const claim=read('claim_account.php'); assert.match(claim,/hash_equals/); assert.match(claim,/farmer_id_ciphertext/); assert.match(claim,/name="action" value="claim_account"/); assert.match(claim,/name="phone"/); assert.match(claim,/name="farmer_id"/); assert.doesNotMatch(claim,/VayumaSms|account_claim_otp|name="code"/); assert.match(claim,/claim_attempts'\] < 5/);
 const helper=read('includes/claim_registration.php');
 assert.match(helper,/claimed_by_user_id IS NULL/);
 assert.match(helper,/claim_code_hash=NULL/);
 const register=read('register.php'); assert.match(register,/href="claim_account\.php"/); assert.match(register,/name="email"/); assert.match(register,/name="password"/);
});
test('staff account details restore masked National ID access for enrolled records',()=>{
 const staff=read('staff_accounts.php');
 assert.match(staff,/vayuma_schema_select\(\$conn, 'onboarding_records', 'r', 'farmer_id_ciphertext'/);
 assert.match(staff,/vayuma_farmer_id_decrypt\(\$detailRecord\['farmer_id_ciphertext'\]\)/);
 assert.match(staff,/class="onboard-id"/);
 assert.match(staff,/class="onboard-id-toggle"/);
 assert.match(staff,/assets\/js\/onboarding-workspace\.js/);
 assert.match(staff,/data-mask="••••/);
 const claim=read('claim_account.php');
 assert.match(claim,/National ID and phone number recorded by staff|phone number and National ID recorded by staff/);
 assert.match(claim,/No SMS code is sent/);
 assert.match(claim,/name="farmer_id"/);
});
test('claimed profile prefill is authenticated and does not overwrite an existing profile',()=>{
 const profile=read('profile_setup.php'); assert.match(profile,/\!\$farmProfile && \!\$profileDuplicate/); assert.match(profile,/claimed_by_user_id=\?/); assert.match(profile,/\$claim->bind_param\('i', \$user_id\)/); assert.match(profile,/'main_crops'=>\$claimed\['activity'\]/);
 const login=read('auth/login.php'); assert.match(login,/password_verify/); assert.ok(login.indexOf('password_verify')<login.indexOf('claimed_by_user_id')); assert.match(login,/NOT EXISTS \(SELECT 1 FROM farmer_profiles/);
});
test('welcome and sign-in surfaces route new members to claiming, never to self-registration',()=>{
 const login=read('login.php');
 assert.doesNotMatch(login,/href="register\.php"/);
 assert.match(login,/href="claim_account\.php"/);
 assert.match(login,/data-claim-source="loginIdentifier"/);
 const welcome=read('welcome.php');
 assert.doesNotMatch(welcome,/href="register\.php"/);
 assert.match(welcome,/href="claim_account\.php"/);
 assert.match(welcome,/>Get Started</);
 const join=read('join.php'); assert.match(join,/href="claim_account\.php"/);
 assert.doesNotMatch(join,/href="register\.php"/);
});
test('sign-in sends accounts without working access to Subscriptions & Billing to activate the free plan',()=>{
 const login=read('auth/login.php');
 assert.match(login,/ensure_user_subscription/);
 assert.match(login,/subscription_is_accessible/);
 assert.match(login,/header\('Location: \.\.\/subscription\.php'\)/);
 assert.ok(login.indexOf('subscription_is_accessible') < login.indexOf('profile_setup'), 'activation routing runs before profile routing');
});
