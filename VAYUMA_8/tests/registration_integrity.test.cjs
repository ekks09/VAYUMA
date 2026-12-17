const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const root=path.resolve(__dirname,'../vayuma');
const read=f=>fs.readFileSync(path.join(root,f),'utf8');

test('self-registration creates a phone/password account with a NULL email in a transaction',()=>{
 const process=read('auth/register_process.php');
 const register=read('register.php');
 assert.match(process,/password_hash\(\$password, PASSWORD_DEFAULT\)/);
 assert.match(process,/begin_transaction\(\)/);
 assert.match(process,/INSERT INTO users \(full_name, phone, email, password, role\) VALUES \(\?, \?, NULL, \?, ''\)/);
 assert.match(process,/SELECT password FROM users WHERE id=\? LIMIT 1 FOR UPDATE/);
 assert.match(process,/hash_equals\(\$passwordHash, \$stored\['password'\]\)/);
 assert.match(process,/commit\(\)/);
 assert.doesNotMatch(process,/vayuma_otp_(?:create|send)\([^)]*registration/);
 assert.doesNotMatch(register,/name=\"email\"|type=\"email\"/);
 assert.match(process,/SELECT id FROM onboarding_records WHERE phone_identity=\? LIMIT 1 FOR UPDATE/);
});

test('phone-only self-registration inserts a hashed-password account with NULL email',()=>{
 const {spawnSync}=require('node:child_process');
 const os=require('node:os');
 const php=process.env.VAYUMA_PHP||'php';
 const dir=fs.mkdtempSync(path.join(os.tmpdir(),'vayuma-phone-register-'));
 try {
  for(const sub of ['auth','config','includes'])fs.mkdirSync(path.join(dir,sub));
  for(const file of ['auth/register_process.php','includes/login_identity.php','includes/onboarding_policy.php','includes/identity_errors.php'])fs.copyFileSync(path.join(root,file),path.join(dir,file));
  fs.writeFileSync(path.join(dir,'includes/csrf.php'),'<?php function vayuma_csrf_valid(): bool { return true; }');
  fs.writeFileSync(path.join(dir,'config/db.php'),`<?php
  class FakeResult { private $row; function __construct($r=null){$this->row=$r;} function fetch_assoc(){$r=$this->row;$this->row=null;return $r;} }
  class FakeStmt { private $query; private $vars=[]; function __construct($q){$this->query=$q;} function bind_param($types,&...$vars){$this->vars=&$vars;} function execute(){if(strpos($this->query,'INSERT INTO users')!==false){$GLOBALS['inserted']=['name'=>$this->vars[0],'phone'=>$this->vars[1],'email'=>null,'hash'=>$this->vars[2]];}return true;} function get_result(){if(strpos($this->query,'SELECT password FROM users')===0)return new FakeResult(['password'=>$GLOBALS['inserted']['hash']]);return new FakeResult();} function close(){} }
  class FakeConn { public $insert_id=41; function prepare($q){return new FakeStmt($q);} function begin_transaction(){return true;} function commit(){$GLOBALS['committed']=true;return true;} function rollback(){$GLOBALS['rolled_back']=true;return true;} } $conn=new FakeConn();`);
  const code=`$_SERVER['REQUEST_METHOD']='POST'; $_POST=['registration_mode'=>'self','full_name'=>'Example Farmer','phone'=>'0712345678','password'=>'correct-horse-battery','confirm_password'=>'correct-horse-battery','terms'=>'yes']; register_shutdown_function(function(){echo json_encode(['session'=>$_SESSION??[],'account'=>$GLOBALS['inserted']??null,'committed'=>$GLOBALS['committed']??false]);}); require ${JSON.stringify(path.join(dir,'auth/register_process.php'))};`;
  const r=spawnSync(php,['-d','display_errors=0','-r',code],{encoding:'utf8',env:{...process.env,VAYUMA_ONBOARDING_ENABLED:'0'}});
  assert.equal(r.status,0,r.stderr);
  const result=JSON.parse(r.stdout);
  assert.equal(result.session.registration_success,true);
  assert.equal(result.committed,true);
  assert.equal(result.account.email,null);
  assert.equal(result.account.phone,'0712345678');
  assert.equal(result.account.name,'Example Farmer');
  assert.ok(result.account.hash && result.account.hash!=='correct-horse-battery');
 } finally { fs.rmSync(dir,{recursive:true,force:true}); }
});
