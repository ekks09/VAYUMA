const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const root=path.resolve(__dirname,'../vayuma');
const read=f=>fs.readFileSync(path.join(root,f),'utf8');

test('self-registration creates the account directly with duplicate and staff-reservation checks under lock',()=>{
 const process=read('auth/register_process.php');
 const verify=read('verify_otp.php');
 assert.doesNotMatch(process,/vayuma_otp_(create|send)\(/);
 assert.match(process,/password_hash\(\$password, PASSWORD_DEFAULT\)/);
 assert.match(process,/SELECT id FROM users WHERE phone_identity=\? OR email_identity=\? LIMIT 1 FOR UPDATE/);
 assert.match(process,/SELECT id FROM onboarding_records WHERE phone_identity=\? LIMIT 1 FOR UPDATE/);
 assert.match(process,/INSERT INTO users \(full_name, phone, email, password, role\)/);
 assert.doesNotMatch(verify,/vayuma_otp_verify\(\$conn, \$email, \$code, 'registration'/);
});
