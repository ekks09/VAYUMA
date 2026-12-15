const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const root=path.resolve(__dirname,'../vayuma');
const read=f=>fs.readFileSync(path.join(root,f),'utf8');

test('self-registration stages a password hash and creates no account before email OTP',()=>{
 const process=read('auth/register_process.php');
 const verify=read('verify_otp.php');
 assert.match(process,/vayuma_otp_create\(\$conn, \$email, 'registration'/);
 assert.match(process,/vayuma_otp_send\(\$otpConfig, \$email, \$otp, 'registration'/);
 assert.match(process,/\$_SESSION\['self_register'\]/);
 assert.match(process,/password_hash\(\$password, PASSWORD_DEFAULT\)/);
 assert.doesNotMatch(process,/INSERT INTO users/);
 assert.match(verify,/vayuma_otp_verify\(\$conn, \$email, \$code, 'registration'/);
 assert.match(verify,/INSERT INTO users \(full_name, phone, email, password, role\)/);
 assert.match(verify,/SELECT id FROM users WHERE phone_identity=\? OR email_identity=\? LIMIT 1 FOR UPDATE/);
 assert.match(verify,/SELECT id FROM onboarding_records WHERE phone_identity=\? LIMIT 1 FOR UPDATE/);
});
