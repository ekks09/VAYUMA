const {test}=require('node:test'), assert=require('node:assert/strict'), fs=require('node:fs'), path=require('node:path');
const root=path.resolve(__dirname,'../vayuma');

test('claim flow matches National ID and phone without using SMS',()=>{
 const claim=fs.readFileSync(path.join(root,'claim_account.php'),'utf8');
 assert.match(claim,/hash_equals\(\$storedId, \$farmerId\)/);
 assert.match(claim,/name="action" value="claim_account"/);
 assert.match(claim,/name="phone"/);
 assert.match(claim,/name="farmer_id"/);
 assert.match(claim,/name="email"/);
 assert.match(claim,/name="password"/);
 assert.doesNotMatch(claim,/VayumaSms|account_claim_otp|one-time-code|name="code"/);
 assert.match(claim,/claim_attempts'\] < 5/);
 assert.ok(claim.indexOf('if (!$valid)') < claim.indexOf('INSERT INTO users'), 'account insert follows the phone and ID match');
 assert.match(claim,/claimed_by_user_id=\?, claimed_at=UTC_TIMESTAMP\(\), claim_attempts=0/);
 const sms=fs.readFileSync(path.join(root,'lib/VayumaSms.php'),'utf8');
 assert.match(sms,/Account claim verification code \[redacted\]\./);
 assert.match(sms,/account_claim_otp'\s*\? null/);
 const onboarding=fs.readFileSync(path.join(root,'onboarding.php'),'utf8');
 assert.match(onboarding,/claim_attempts=0, claim_code_hash=NULL, claim_expires_at=NULL/);
});

test('claim links transfer phone without placing it in the URL',()=>{
 const register=fs.readFileSync(path.join(root,'register.php'),'utf8');
 const login=fs.readFileSync(path.join(root,'login.php'),'utf8');
 const claim=fs.readFileSync(path.join(root,'claim_account.php'),'utf8');
 const js=fs.readFileSync(path.join(root,'assets/js/claim-phone.js'),'utf8');
 assert.match(register,/data-claim-source="phone" href="claim_account.php"/);
 assert.match(login,/data-claim-source="loginIdentifier" href="claim_account.php"/);
 assert.match(claim,/id="claim-phone"/);
 assert.doesNotMatch(claim,/name="code"|claim_pending_record_id\s*=/);
 assert.match(js,/sessionStorage\.setItem/);
 assert.match(js,/sessionStorage\.removeItem/);
 assert.match(js,/if \(!phone\.value/);
 assert.match(fs.readFileSync(path.join(root,'auth/register_process.php'),'utf8'),/\$_SESSION\['register_phone'\] = \$phone/);
});
