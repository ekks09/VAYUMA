const {test}=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),os=require('node:os'),path=require('node:path'),{spawnSync}=require('node:child_process');
const root=path.resolve(__dirname,'../vayuma'),php=process.env.VAYUMA_PHP||'php';
function run(code,env={}){const r=spawnSync(php,['-d','display_errors=0','-r',code],{encoding:'utf8',env:{...process.env,...env}});assert.equal(r.status,0,r.stderr);return r.stdout;}
test('recovery configuration fails closed, and never trusts request Host',()=>{
 const helper=path.join(root,'includes/password_recovery.php'),base={VAYUMA_PASSWORD_RESET_ENABLED:'1',BREVO_API_KEY:'test-key-not-real',BREVO_SENDER_EMAIL:'sender@example.test',BREVO_SENDER_NAME:'Example Sender',BREVO_RESET_TEMPLATE_ID:'2',RENDER_EXTERNAL_URL:'https://instance.onrender.com'};
 const code=`require ${JSON.stringify(helper)}; $_SERVER['HTTP_HOST']='evil.invalid'; echo json_encode(vayuma_recovery_config());`;
 assert.equal(JSON.parse(run(code,base)),null,'must require auto-prepend guard');
 const guarded=`define('VAYUMA_SESSION_GUARD_ACTIVE',true); ${code}`;
 assert.equal(JSON.parse(run(guarded,{...base,VAYUMA_PASSWORD_RESET_ENABLED:'0'})),null);
 assert.equal(JSON.parse(run(guarded,{...base,BREVO_API_KEY:''})),null);
 assert.equal(JSON.parse(run(guarded,{...base,BREVO_RESET_TEMPLATE_ID:'0'})),null);
 assert.equal(JSON.parse(run(guarded,{...base,BREVO_RESET_TEMPLATE_ID:'2oops'})),null);
 assert.equal(JSON.parse(run(guarded,{...base,BREVO_RESET_TEMPLATE_ID:''})).template_id,2);
 assert.equal(JSON.parse(run(guarded,{...base,BREVO_RESET_TEMPLATE_ID:'7'})).template_id,7);
 assert.equal(JSON.parse(run(guarded,{...base,BREVO_SENDER_EMAIL:'',BREVO_FROM_EMAIL:''})).template_id,2);
 assert.equal(JSON.parse(run(guarded,base)).url,'https://instance.onrender.com');
 assert.equal(JSON.parse(run(guarded,{...base,RENDER_EXTERNAL_URL:'http://instance.onrender.com'})),null);
 assert.equal(JSON.parse(run(guarded,{...base,VAYUMA_PUBLIC_URL:'https://evil.invalid/?x=y'})),null);
});
test('Brevo payload uses the configured template and a token-bearing fragment',()=>{
 const d=fs.mkdtempSync(path.join(os.tmpdir(),'vayuma-recovery-send-'));try{
  let src=fs.readFileSync(path.join(root,'includes/password_recovery.php'),'utf8').replace(/\bcurl_init\(/g,'mock_init(').replace(/\bcurl_setopt_array\(/g,'mock_opts(').replace(/\bcurl_exec\(/g,'mock_exec(').replace(/\bcurl_getinfo\(/g,'mock_info(').replace(/\bcurl_close\(/g,'mock_close(');let file=path.join(d,'helper.php');fs.writeFileSync(file,src);
  const code=`function mock_init($url){$GLOBALS['url']=$url;return true;}function mock_opts($c,$opts){$GLOBALS['data']=json_decode($opts[CURLOPT_POSTFIELDS],true);return true;}function mock_exec($c){return '{}';}function mock_info($c,$i){return 201;}function mock_close($c){} require ${JSON.stringify(file)}; $token=str_repeat('a',64); $ok=vayuma_recovery_send(['url'=>'https://app.example.test','sender'=>'sender@example.test','sender_name'=>'VAYUMA TRIX','key'=>'fake-test-key','template_id'=>2],'user@example.test',$token);echo json_encode([$ok,$GLOBALS['url'],$GLOBALS['data']]);`;
  const [ok,url,body]=JSON.parse(run(code));assert.equal(ok,true);assert.equal(url,'https://api.brevo.com/v3/smtp/email');assert.equal(body.templateId,2);assert.equal(body.params.reset_url,'https://app.example.test/reset_password.php#token='+ 'a'.repeat(64));assert.deepEqual(body.to,[{email:'user@example.test'}]);assert.equal(body.htmlContent,undefined);assert.deepEqual(body.sender,{name:'VAYUMA TRIX',email:'sender@example.test'});
 }finally{fs.rmSync(d,{recursive:true,force:true});}
});
test('session guard checks password fingerprints and rejects missing or outdated sessions',()=>{
 const file=path.join(root,'includes/auth_session_guard.php');const code=`require ${JSON.stringify(file)}; class R {function fetch_assoc(){return ['password'=>'stored-hash'];}} class S {function bind_param($t,&...$v){} function execute(){return true;}function get_result(){return new R;} function close(){}} class C {function prepare($q){return new S;}} $c=new C; echo json_encode([vayuma_session_matches($c,3,vayuma_session_fingerprint('stored-hash')),vayuma_session_matches($c,3,vayuma_session_fingerprint('old-hash')),vayuma_session_matches($c,3,null)]);`;
 assert.deepEqual(JSON.parse(run(code)),[true,false,false]);assert.match(fs.readFileSync(path.join(root,'auth/login.php'),'utf8'),/vayuma_auth_fingerprint/);
});
test('reset tokens, limits, transactions and deployment have explicit safeguards',()=>{
 const read=f=>fs.readFileSync(path.join(root,f),'utf8'),reset=read('reset_password.php'),forgot=read('forgot_password.php'),sql=fs.readFileSync(path.join(root,'../staging/sql/14_password_recovery_REVIEW.sql'),'utf8');
 assert.match(forgot,/random_bytes\(32\)/);assert.match(forgot,/hash\('sha256',\$token\)/);assert.match(forgot,/LIMIT 2/);assert.match(forgot,/If an account matches those details/)/* 2026-12-12 user spec: generic confirmation wording */;assert.match(forgot,/vayuma_recovery_limit/);assert.match(forgot,/bin2hex\(random_bytes\(32\)\)/);assert.match(forgot,/UPDATE password_reset_tokens SET used_at=UTC_TIMESTAMP\(\) WHERE user_id=\? AND used_at IS NULL/);assert.match(forgot,/INSERT INTO password_reset_tokens \(user_id,email_snapshot,token_hash,expires_at,request_ip\)/);assert.match(forgot,/vayuma_recovery_account_deactivated\(/);assert.match(read('includes/password_recovery.php'),/VAYUMA_RESET_TTL_MINUTES = 45;/);assert.match(read('includes/password_recovery.php'),/deactivated_reason FROM user_account_flags/);
 assert.match(reset,/FOR UPDATE/);assert.match(reset,/expires_at>UTC_TIMESTAMP\(\)/);assert.match(reset,/u\.email_identity=t\.email_snapshot/);assert.match(reset,/t\.used_at IS NULL/);assert.match(reset,/NOT LIKE \\'!vayuma-disabled:%\\'/);assert.match(reset,/vayuma_recovery_account_deactivated\(/);assert.match(reset,/password_verify\(\$password/);assert.match(reset,/UPDATE password_reset_tokens SET used_at=UTC_TIMESTAMP\(\) WHERE id=\?/);assert.doesNotMatch(reset,/DELETE FROM password_reset_tokens/);assert.doesNotMatch(reset,/vayuma-disabled[^;]*SET password|deactivated_reason\s*=\s*(NULL|'')/);assert.match(reset,/\$conn->commit\(\)/);assert.match(reset,/session_destroy\(\)/);assert.match(sql,/USE vayuma_db;/);assert.match(sql,/ON DELETE CASCADE/);
 assert.match(fs.readFileSync(path.join(root,'../ops/php-production.ini'),'utf8'),/auto_prepend_file.*auth_session_guard\.php/);
});
test('password reset token migration has the agreed schema and only replaces the legacy token table',()=>{
 const m=fs.readFileSync(path.join(root,'database/migrations/2026_12_password_reset_tokens.sql'),'utf8');
 for(const re of [/id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY/,/user_id INT NOT NULL/,/email_snapshot VARCHAR\(255\) NOT NULL/,/token_hash CHAR\(64\) NOT NULL/,/expires_at DATETIME NOT NULL/,/used_at DATETIME NULL/,/request_ip VARCHAR\(45\) NULL/,/created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP/,/UNIQUE KEY uq_password_reset_token_hash \(token_hash\)/,/KEY idx_password_reset_user_active \(user_id, used_at, expires_at\)/,/KEY idx_password_reset_expires \(expires_at\)/,/CONSTRAINT fk_password_reset_user\s+FOREIGN KEY \(user_id\) REFERENCES users\(id\)\s+ON DELETE CASCADE/,/ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci/]) assert.match(m,re);
 // The only DROP is the guarded legacy-shape token table.
 assert.deepEqual(m.split('\n').filter(l=>!l.trim().startsWith('--')&&/\bDROP\b/.test(l)).length,1);assert.match(m,/IF\(@legacy > 0 AND @modern = 0, 'DROP TABLE password_reset_tokens'/);assert.doesNotMatch(m,/DELETE FROM|TRUNCATE|DROP TABLE users|ALTER TABLE users/i);
});
test('mocked recovery sends a one-use code, changes a password and rejects replay, changed email and deactivated accounts',()=>{
 const d=fs.mkdtempSync(path.join(os.tmpdir(),'vayuma-recovery-flow-'));try{
  fs.cpSync(root,d,{recursive:true});
  const file=path.join(d,'includes/password_recovery.php');let helper=fs.readFileSync(file,'utf8');for(const needle of ['return vayuma_recovery_brevo_send($config, $body);','function vayuma_recovery_notice(array $config, string $email): bool {'])assert.ok(helper.includes(needle),needle);
  helper=helper.replace('return vayuma_recovery_brevo_send($config, $body);',"file_put_contents(getenv('RECOVERY_SENT'), json_encode($body)); return true;").replace('function vayuma_recovery_notice(array $config, string $email): bool {','function vayuma_recovery_notice(array $config, string $email): bool { return true;');fs.writeFileSync(file,helper);
  const forgot=path.join(d,'forgot_password.php');const forgotSrc=fs.readFileSync(forgot,'utf8');assert.ok(forgotSrc.includes('if ($remaining > 0) usleep((int)($remaining * 1000000));'));fs.writeFileSync(forgot,forgotSrc.replace('if ($remaining > 0) usleep((int)($remaining * 1000000));',''));
  fs.writeFileSync(path.join(d,'config/db.php'),`<?php
function state(){return json_decode(file_get_contents(getenv('RECOVERY_STATE')),true);} function save($s){file_put_contents(getenv('RECOVERY_STATE'),json_encode($s));}
class R{private $rows;function __construct($rows){$this->rows=$rows;}function fetch_assoc(){return array_shift($this->rows)?:null;}}
class S{private $q,$v=[];public $affected_rows=0;function __construct($q){$this->q=$q;}function bind_param($t,&...$v){if(strlen($t)!==count($v))throw new Exception('bind mismatch');$this->v=&$v;}
 function execute(){ $s=state();$q=$this->q;$this->affected_rows=1;
  if(strpos($q,'INSERT INTO password_reset_limits')===0){$k=$this->v[0].$this->v[1];$s['limits'][$k]=($s['limits'][$k]??0)+1;}
  elseif(strpos($q,'INSERT INTO password_reset_tokens (user_id,email_snapshot,token_hash,expires_at,request_ip)')===0){$s['tokens'][]=['id'=>count($s['tokens'])+1,'user'=>$this->v[0],'email'=>$this->v[1],'hash'=>$this->v[2],'ip'=>$this->v[3],'used'=>false];}
  elseif(strpos($q,'UPDATE password_reset_tokens SET used_at=UTC_TIMESTAMP() WHERE id=? AND user_id=? AND used_at IS NULL')===0){$n=0;foreach($s['tokens'] as &$t){if($t['id']===$this->v[0]&&$t['user']===$this->v[1]&&!$t['used']){$t['used']=true;$n++;}}unset($t);$this->affected_rows=$n;}
  elseif(strpos($q,'UPDATE password_reset_tokens SET used_at=UTC_TIMESTAMP() WHERE user_id=? AND used_at IS NULL')===0){$n=0;foreach($s['tokens'] as &$t){if($t['user']===$this->v[0]&&!$t['used']){$t['used']=true;$n++;}}unset($t);$this->affected_rows=$n;}
  elseif(strpos($q,'UPDATE password_reset_tokens SET used_at=UTC_TIMESTAMP() WHERE user_id=? AND token_hash=?')===0){foreach($s['tokens'] as &$t){if($t['hash']===$this->v[1])$t['used']=true;}unset($t);}
  elseif(strpos($q,'UPDATE users SET password=')===0){$s['password']=$this->v[0];}
  elseif(strpos($q,'SELECT')!==0){$s['unexpected'][]=$q;}
  save($s);return true;}
 function get_result(){$s=state();$q=$this->q;
  if(strpos($q,'SELECT attempts FROM')===0)return new R([['attempts'=>$s['limits'][$this->v[0].$this->v[1]]??0]]);
  if(strpos($q,'SELECT id,email,password FROM users')===0)return new R($this->v[0]===$s['email']?[['id'=>7,'email'=>$s['email'],'password'=>$s['password']]]:[]);
  if(strpos($q,'SELECT deactivated_reason FROM user_account_flags')===0)return new R($s['flag']!==''?[['deactivated_reason'=>$s['flag']]]:[]);
  if(strpos($q,'SELECT t.id AS token_id')===0){if(strpos($q,'t.used_at IS NULL')===false||strpos($q,"NOT LIKE '!vayuma-disabled:%'")===false||strpos($q,'u.email_identity=t.email_snapshot')===false)return new R([]);
   foreach($s['tokens'] as $t){if($t['hash']===$this->v[0]&&!$t['used']&&!$s['expired']&&$t['email']===$s['email']&&strpos($s['password'],'!vayuma-disabled:')!==0)return new R([['token_id'=>$t['id'],'user_id'=>7,'email'=>$s['email'],'password'=>$s['password']]]);}return new R([]);}
  if(strpos($q,'SELECT password FROM users')===0)return new R([['password'=>$s['password']]]);return new R([]);}
 function close(){}}
class C{function prepare($q){return new S($q);}function query($q){return true;}function begin_transaction(){$GLOBALS['snapshot']=state();return true;}function commit(){return true;}function rollback(){save($GLOBALS['snapshot']);return true;}} $conn=new C;`);
  const state=path.join(d,'state.json'),sent=path.join(d,'mail.txt');
  const fresh=(extra={})=>{fs.writeFileSync(state,JSON.stringify({email:'farmer@example.test',password:'old-hash',flag:'',tokens:[],expired:false,limits:{},...extra}));if(fs.existsSync(sent))fs.rmSync(sent);};
  const load=()=>JSON.parse(fs.readFileSync(state,'utf8')),patch=f=>{const st=load();f(st);fs.writeFileSync(state,JSON.stringify(st));};
  const env={VAYUMA_PASSWORD_RESET_ENABLED:'1',BREVO_API_KEY:'fake-key-not-real',BREVO_SENDER_EMAIL:'sender@example.test',BREVO_SENDER_NAME:'Example Sender',BREVO_RESET_TEMPLATE_ID:'',RENDER_EXTERNAL_URL:'https://app.example.test',RECOVERY_STATE:state,RECOVERY_SENT:sent};
  function request(file,post){const code=`define('VAYUMA_SESSION_GUARD_ACTIVE',true);session_start();$_SESSION=['vayuma_csrf_token'=>'test-token'];$_SERVER['REQUEST_METHOD']='POST';$_SERVER['REMOTE_ADDR']='10.0.0.5';$_SERVER['HTTP_X_FORWARDED_FOR']='1.1.1.1, 203.0.113.9';$_POST=json_decode(${JSON.stringify(JSON.stringify(post))},true);require ${JSON.stringify(path.join(d,file))};`;return run(code,env);}
  const ask=email=>{request('forgot_password.php',{csrf_token:'test-token',email});if(!fs.existsSync(sent))return null;const payload=JSON.parse(fs.readFileSync(sent,'utf8'));fs.rmSync(sent);return payload;};
  const tokenOf=payload=>{const link=new URL(payload.params.reset_url);assert.equal(link.origin,'https://app.example.test');assert.equal(link.pathname,'/reset_password.php');const input={value:''};let cleaned='';require('node:vm').runInNewContext(fs.readFileSync(path.join(root,'frontend/js/password-reset.js'),'utf8'),{window:{location:{hash:link.hash,pathname:link.pathname,search:link.search}},document:{getElementById(){return input;}},history:{replaceState(a,b,url){cleaned=url;}}});assert.equal(cleaned,'/reset_password.php');assert.match(input.value,/^[a-f0-9]{64}$/);return input.value;};
  const reset=(token,pw,confirm=pw)=>request('reset_password.php',{csrf_token:'test-token',token,password:pw,confirm_password:confirm});
  const sha=t=>require('node:crypto').createHash('sha256').update(t).digest('hex');

  // Unknown email: same neutral flow, no mail, no token.
  fresh();assert.equal(ask('nobody@example.test'),null);assert.equal(load().tokens.length,0);
  // Known email: template 2 by default, only the hash is stored, with the email snapshot and real client IP.
  const first=ask('farmer@example.test');assert.equal(first.templateId,2);assert.deepEqual(Object.keys(first.params),['reset_url']);const t1=tokenOf(first);
  let st=load();assert.equal(st.tokens.length,1);assert.equal(st.tokens[0].hash,sha(t1));assert.notEqual(st.tokens[0].hash,t1);assert.equal(st.tokens[0].email,'farmer@example.test');assert.equal(st.tokens[0].ip,'203.0.113.9');assert.equal(st.unexpected,undefined);
  // A second request voids the first link.
  const t2=tokenOf(ask('farmer@example.test'));st=load();assert.equal(st.tokens.length,2);assert.equal(st.tokens[0].used,true);assert.equal(st.tokens[1].used,false);
  let out=reset(t1,'new-password-1');assert.match(out,/invalid or has expired/);assert.equal(load().password,'old-hash');
  // Validation, expiry and changed email all leave the password alone.
  out=reset(t2,'new-password-1','different');assert.match(out,/Passwords do not match/);assert.equal(load().password,'old-hash');
  patch(s=>s.expired=true);out=reset(t2,'new-password-1');assert.match(out,/invalid or has expired/);assert.equal(load().password,'old-hash');patch(s=>s.expired=false);
  patch(s=>s.email='changed@example.test');out=reset(t2,'new-password-1');assert.match(out,/invalid or has expired/);assert.equal(load().password,'old-hash');patch(s=>s.email='farmer@example.test');
  // Success: password changes and the link is marked used in the same transaction.
  reset(t2,'new-password-1');st=load();assert.notEqual(st.password,'old-hash');assert.ok(st.tokens.every(t=>t.used));
  assert.equal(run(`echo password_verify('new-password-1',base64_decode('${Buffer.from(st.password).toString('base64')}'))?'yes':'no';`),'yes');
  // Replay is refused.
  const changed=st.password;out=reset(t2,'new-password-2');assert.match(out,/invalid or has expired/);assert.equal(load().password,changed);

  // Deactivated by password prefix: no email is sent, and an existing link cannot be used. The lock stays.
  fresh();const t3=tokenOf(ask('farmer@example.test'));patch(s=>s.password='!vayuma-disabled:old-hash');
  out=reset(t3,'new-password-3');assert.match(out,/invalid or has expired/);assert.equal(load().password,'!vayuma-disabled:old-hash');
  assert.equal(ask('farmer@example.test'),null);assert.equal(load().tokens.length,1);
  // Deactivated through user_account_flags: same result, and the flag is never cleared.
  fresh();const t4=tokenOf(ask('farmer@example.test'));patch(s=>s.flag='Left the programme');
  out=reset(t4,'new-password-4');assert.match(out,/invalid or has expired/);st=load();assert.equal(st.password,'old-hash');assert.equal(st.flag,'Left the programme');
  assert.equal(ask('farmer@example.test'),null);assert.equal(load().tokens.length,1);
 }finally{fs.rmSync(d,{recursive:true,force:true});}
});

test('reset fragment is put in the form and removed from browser history',()=>{
 const vm=require('node:vm'),script=fs.readFileSync(path.join(root,'frontend/js/password-reset.js'),'utf8'),input={value:''};let clean='';
 const ctx={window:{location:{hash:'#token='+ 'a'.repeat(64),pathname:'/reset_password.php',search:''}},document:{getElementById(id){return id==='resetToken'?input:null;}},history:{replaceState(a,b,url){clean=url;}}};
 vm.runInNewContext(script,ctx);assert.equal(input.value,'a'.repeat(64));assert.equal(clean,'/reset_password.php');
 input.value='';clean='';ctx.window.location.hash='#token=bad';vm.runInNewContext(script,ctx);assert.equal(input.value,'');assert.equal(clean,'');
});
