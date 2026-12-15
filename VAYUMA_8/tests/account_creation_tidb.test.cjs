const {test}=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const root=path.resolve(__dirname,'../vayuma'), read=f=>fs.readFileSync(path.join(root,f),'utf8');

test('TiDB account support migration provisions identities, registration throttles and reset-link tables without replacing users',()=>{
 const sql=read('database/migrations/2026_12_account_creation_support.sql');
 assert.match(sql,/USE vayuma_db;/);
 assert.match(sql,/ADD COLUMN IF NOT EXISTS phone_identity/);assert.match(sql,/ADD COLUMN IF NOT EXISTS email_identity/);
 assert.match(sql,/\) VIRTUAL;/);assert.match(sql,/CREATE UNIQUE INDEX IF NOT EXISTS uq_users_phone_identity/);assert.match(sql,/CREATE UNIQUE INDEX IF NOT EXISTS uq_users_email_identity/);
 for(const table of ['auth_rate_limits','password_reset_tokens','password_reset_limits']) assert.match(sql,new RegExp(`CREATE TABLE IF NOT EXISTS ${table}`));
 assert.match(sql,/ON DELETE CASCADE/);assert.doesNotMatch(sql,/CREATE TABLE IF NOT EXISTS users|DROP TABLE users|TRUNCATE|DELETE FROM users/i);
 const setup=read('lib/setup_databases.php');assert.ok(setup.indexOf('2026_12_account_creation_support.sql')<setup.indexOf('password_recovery.sql'),'account identity support runs before reset migrations');
});

test('password recovery looks up a verified registered email only',()=>{
 const forgot=read('forgot_password.php');
 assert.match(forgot,/WHERE email_identity=\? LIMIT 2/);
 assert.doesNotMatch(forgot,/national_id|verify_email|recovery_show_verify/);
 assert.match(forgot,/If this address matches a registered account/);
 assert.match(forgot,/email provider accepts the message/);
});
