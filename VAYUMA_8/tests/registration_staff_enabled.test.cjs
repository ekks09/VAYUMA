const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const root=path.resolve(__dirname,'../vayuma');
const read=f=>fs.readFileSync(path.join(root,f),'utf8');

test('registration remains email-verified and staff onboarding records cannot be bypassed',()=>{
 const process=read('auth/register_process.php');
 const verify=read('verify_otp.php');
 assert.match(process,/vayuma_otp_send\(\$otpConfig, \$email, \$otp, 'registration'/);
 assert.match(process,/If you have a claim code, use Claim Account/);
 assert.match(verify,/onboarding_records WHERE phone_identity=\? LIMIT 1 FOR UPDATE/);
 assert.match(verify,/vayuma_claim_registration_complete\(\$conn, \$pendingRegistration\)/);
 assert.doesNotMatch(process,/SMS|send_sms|twilio/i);
});
