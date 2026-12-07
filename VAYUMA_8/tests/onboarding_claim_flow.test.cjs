const {test}=require('node:test'), assert=require('node:assert/strict'), fs=require('node:fs'), path=require('node:path');
const root=path.join(__dirname,'../vayuma'), read=f=>fs.readFileSync(path.join(root,f),'utf8');
test('claiming is gated and normal signup points farmers to phone and National ID matching',()=>{
 const registration=read('auth/register_process.php');
 assert.match(registration,/vayuma_onboarding_lock_phone/); assert.match(registration,/onboarding_records WHERE phone_identity=\?/); assert.doesNotMatch(registration,/This phone has an onboarding record/);
 assert.match(read('register.php'),/href="claim_account\.php"/);
 const claim=read('claim_account.php'); assert.match(claim,/hash_equals/); assert.match(claim,/farmer_id_ciphertext/); assert.match(claim,/name="action" value="claim_account"/); assert.match(claim,/name="phone"/); assert.match(claim,/name="farmer_id"/); assert.doesNotMatch(claim,/VayumaSms|account_claim_otp|name="code"/); assert.match(claim,/claim_attempts.*< 5/); assert.match(claim,/claimed_by_user_id IS NULL/); assert.match(claim,/claim_code_hash=NULL/);
});
test('staff account details restore masked National ID access for enrolled records',()=>{
 const staff=read('staff_accounts.php');
 assert.match(staff,/vayuma_schema_select\(\$conn, 'onboarding_records', 'r', 'farmer_id_ciphertext'/);
 assert.match(staff,/vayuma_farmer_id_decrypt\(\$detailRecord\['farmer_id_ciphertext'\]\)/);
 assert.match(staff,/class="onboard-id"/);
 assert.match(staff,/class="onboard-id-toggle"/);
 assert.match(staff,/assets\/js\/onboarding-workspace\.js/);
 assert.match(staff,/data-mask="••••<\?= \$h\(substr\(\$detailNationalId, -4\)\) \?>"/);
 const claim=read('claim_account.php');
 assert.match(claim,/phone number and National ID recorded by staff/);
 assert.match(claim,/No SMS code is sent/);
 assert.match(claim,/name="farmer_id"/);
});
test('claimed profile prefill is authenticated and does not overwrite an existing profile',()=>{
 const profile=read('profile_setup.php'); assert.match(profile,/\!\$farmProfile && \!\$profileDuplicate/); assert.match(profile,/claimed_by_user_id=\?/); assert.match(profile,/\$claim->bind_param\('i', \$user_id\)/); assert.match(profile,/'main_crops'=>\$claimed\['activity'\]/);
 const login=read('auth/login.php'); assert.match(login,/password_verify/); assert.ok(login.indexOf('password_verify')<login.indexOf('claimed_by_user_id')); assert.match(login,/NOT EXISTS \(SELECT 1 FROM farmer_profiles/);
});
