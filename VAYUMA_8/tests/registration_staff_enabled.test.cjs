const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const root=path.resolve(__dirname,'../vayuma');
const read=f=>fs.readFileSync(path.join(root,f),'utf8');

test('staff-onboarded claims retain phone and National ID proof but do not require email OTP',()=>{
 const process=read('auth/register_process.php');
 const helper=read('includes/claim_registration.php');
 const claim=read('claim_account.php');
 assert.match(process,/vayuma_claim_pending_record\(\$conn\)/);
 assert.match(process,/vayuma_claim_registration_complete\(\$conn, \$pending\)/);
 assert.match(claim,/name=\"national_id\"/);
 assert.match(claim,/name=\"phone\"/);
 assert.match(helper,/INSERT INTO users \(full_name,phone,email,password,role\) VALUES \(\?,\?,NULL,\?,\?\)/);
 assert.doesNotMatch(process,/vayuma_otp_(?:create|send)\([^)]*registration/);
 assert.doesNotMatch(process,/SMS|send_sms|twilio/i);
});
