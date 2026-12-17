const {test}=require('node:test'), assert=require('node:assert/strict'), fs=require('node:fs'), path=require('node:path');
const root=path.resolve(__dirname,'../vayuma'), read=f=>fs.readFileSync(path.join(root,f),'utf8');
const {spawnSync}=require('node:child_process'), php=process.env.VAYUMA_PHP||'php';

test('claim verification uses exact phone + National ID and reveals no profile data',()=>{
 const claim=read('claim_account.php');
 assert.match(claim,/name="national_id"/); assert.match(claim,/name="phone"/);
 assert.doesNotMatch(claim,/name="claim_code"|claim_code_hash|claim_expires_at/);
 assert.match(claim,/hash_equals\(\$storedId, \$nationalId\)/);
 assert.match(claim,/farmer_id_ciphertext/);
 assert.match(claim,/claim_attempts/);
 assert.match(claim,/vayuma_claim_pending_start\(\$recordId\)/);
 assert.match(claim,/header\('Location: register\.php\?flow=claim'\)/);
 assert.match(claim,/SELECT id, farmer_id, farmer_id_ciphertext, claim_attempts, claimed_by_user_id, stakeholder_role/);
 assert.match(claim,/\$genericFailure/);
 const helper=read('includes/claim_registration.php');
 assert.match(helper,/return strtolower\(trim\(\$role\)\) === 'farmer'/);
 assert.doesNotMatch(helper,/claim_code_hash|claim_expires_at|vayuma_claim_code_/);
 assert.match(helper,/claimed_by_user_id IS NULL/);
 assert.match(helper,/verified_at/);
 assert.doesNotMatch(helper,/consumer|buyer|strategic_partner/);
});

test('National ID normalization and staff UI require no unsupported code generation',()=>{
 const file=path.join(root,'includes/farmer_identity.php');
 const code=`require ${JSON.stringify(file)}; echo json_encode([vayuma_farmer_id_normalize('12-345 678'),vayuma_farmer_id_valid('12345678'),vayuma_farmer_id_valid('12')]);`;
 const result=spawnSync(php,['-r',code],{encoding:'utf8'});assert.equal(result.status,0,result.stderr);assert.deepEqual(JSON.parse(result.stdout),['12345678',true,false]);
 const staff=read('onboarding.php');
 assert.doesNotMatch(staff,/issue_claim_code|claim_code_hash|data-copy-claim/);
 assert.match(staff,/no claim code is generated/i);
 assert.match(staff,/Reset claim verification attempts/);
});

test('Create Account is standard self-service and has reciprocal login/claim routes',()=>{
 const register=read('register.php');
 for(const field of ['full_name','phone','password','confirm_password']) assert.match(register,new RegExp(`name="${field}"`));
 assert.match(register,/registration_mode" value="<\?= \$claimMode \? 'claim' : 'self'/);
 assert.match(register,/href="login\.php"/); assert.match(register,/href="claim_account\.php"/);
 assert.match(register,/viewport-fit=cover/);
 const process=read('auth/register_process.php');
 assert.match(process,/if \(!\$isClaimRegistration\)/);
 assert.match(process,/INSERT INTO users \(full_name, phone, email, password, role\) VALUES \(\?, \?, NULL, \?, ''\)/);
 assert.doesNotMatch(process,/vayuma_otp_(?:create|send)\([^)]*registration/);
 assert.match(process,/We could not continue with those details/);
 assert.match(read('login.php'),/href="register\.php"/); assert.match(read('login.php'),/href="claim_account\.php"/);
 assert.match(read('welcome.php'),/href="register\.php"/); assert.match(read('join.php'),/href="register\.php"/);
});

test('claim registration remains verified, farmer-only and links record transactionally',()=>{
 const helper=read('includes/claim_registration.php');
 assert.match(helper,/vayuma_claim_pending_record/);
 assert.match(helper,/stakeholder_role/);
 assert.match(helper,/SELECT id, full_name, phone_identity, stakeholder_role, claimed_by_user_id FROM onboarding_records/);
 assert.match(helper,/UPDATE onboarding_records SET claimed_by_user_id=\?, claimed_at=UTC_TIMESTAMP\(\)/);
 assert.match(helper,/FOR UPDATE/);
});
