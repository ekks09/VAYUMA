'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const app = path.resolve(__dirname, '../vayuma');
const php = process.env.VAYUMA_PHP || path.resolve(__dirname, '../bin/php');

const coreStub = `<?php
const VAYUMA_CM_PAGE_DEFAULT=15;
const VAYUMA_CM_PAGE_MAX=20;
function vayuma_cm_json(bool $ok, $payload, int $status=200): never {
  http_response_code($status);
  echo json_encode(['ok'=>$ok, $ok ? 'data' : 'error'=>$payload], JSON_UNESCAPED_SLASHES);
  exit;
}
function vayuma_cm_fail(string $code,string $message,int $status,array $extra=[]): never {
  vayuma_cm_json(false,array_merge(['code'=>$code,'message'=>$message],$extra),$status);
}
function vayuma_cm_request_id(): string { return 'test-request-id'; }
function vayuma_cm_method(string $method): void { if(($_SERVER['REQUEST_METHOD']??'')!==$method) vayuma_cm_fail('validation','Method not allowed.',405); }
function vayuma_cm_log_failure(string $op,Throwable $e,int $status,array $context=[]): void {
  file_put_contents(getenv('TEST_TRACE'),json_encode(['log',$op,get_class($e)])."\\n",FILE_APPEND);
}
function vayuma_cm_require_user(): int {
  $id=(int)($_SESSION['user_id']??0);
  if($id<1 || ($_SESSION['logged_in']??false)!==true) vayuma_cm_fail('auth_required','Sign in first.',401);
  return $id;
}
function vayuma_cm_require_csrf(): void {
  $sent=(string)($_SERVER['HTTP_X_CSRF_TOKEN']??($_POST['csrf']??''));
  $saved=(string)($_SESSION['vayuma_csrf']??'');
  if($sent==='' || $saved==='' || !hash_equals($saved,$sent)) vayuma_cm_fail('auth_required','Invalid CSRF token.',401);
}
function vayuma_cm_profile($conn,bool $require=false): ?array {
  $profile=['id'=>42,'user_id'=>(int)($_SESSION['user_id']??0),'handle'=>'farmer_42','display_name'=>'Test Farmer','is_banned'=>0];
  if($require && $profile['user_id']<1) vayuma_cm_fail('handle_required','Choose your community name first.',403);
  return $profile;
}
function vayuma_cm_rate_or_fail($conn,int $profileId,string $action,int $max,int $window): void {}
function vayuma_cm_str(array $in,string $key,int $max): string {
  $v=trim(str_replace("\\0",'',(string)($in[$key]??'')));
  return strlen($v)>$max?substr($v,0,$max):$v;
}
function vayuma_cm_body_json(): array { return []; }
function vayuma_cm_display_time(string $type,string $created): string { return 'just now'; }
`;

const dbStub = `<?php
class TestRows {
  private array $rows;
  function __construct(array $rows){$this->rows=$rows;}
  function fetch_assoc(): array|null { return array_shift($this->rows) ?: null; }
}
function test_trace($row): void { file_put_contents(getenv('TEST_TRACE'),json_encode($row,JSON_UNESCAPED_SLASHES)."\\n",FILE_APPEND); }
class TestStatement {
  private string $sql; private array $params=[];
  function __construct(string $sql){$this->sql=$sql;}
  function bind_param(string $types,mixed &...$vars): bool { $this->params=array_map(static fn($v)=>$v,$vars); test_trace(['bind',$this->sql,$types,$this->params]); return true; }
  function execute(?array $params=null): bool {
    test_trace(['execute',$this->sql,$this->params]);
    $fail=(string)getenv('TEST_FAIL_EXECUTE');
    if($fail==='metric' && str_contains($this->sql,'INSERT INTO community_post_metrics')) return false;
    if($fail==='comment' && str_contains($this->sql,'INSERT INTO community_post_comments')) return false;
    return true;
  }
  function get_result(): TestRows {
    if(str_contains($this->sql,'SELECT c.id, c.post_key')) return new TestRows([
      ['id'=>9,'post_key'=>str_repeat('a',64),'parent_id'=>null,'user_id'=>2,'author_display'=>'A','body'=>'First','status'=>'published','depth'=>0,'created_at'=>'2026-12-18 10:00:00','author_profile_id'=>2,'author_handle'=>'farmer_a','profile_display_name'=>'Farmer A','is_official'=>0],
      ['id'=>8,'post_key'=>str_repeat('a',64),'parent_id'=>null,'user_id'=>3,'author_display'=>'B','body'=>'Second','status'=>'published','depth'=>0,'created_at'=>'2026-12-18 09:00:00','author_profile_id'=>3,'author_handle'=>'farmer_b','profile_display_name'=>'Farmer B','is_official'=>0],
      ['id'=>7,'post_key'=>str_repeat('a',64),'parent_id'=>null,'user_id'=>4,'author_display'=>'C','body'=>'Third','status'=>'published','depth'=>0,'created_at'=>'2026-12-18 08:00:00','author_profile_id'=>4,'author_handle'=>'farmer_c','profile_display_name'=>'Farmer C','is_official'=>0],
    ]);
    if(str_contains($this->sql,'COUNT(*) AS n')) return new TestRows([['n'=>3]]);
    if(str_contains($this->sql,'SELECT id, post_key, body')) {
      $mode=(string)getenv('TEST_DUP_MODE');
      if($mode==='same') return new TestRows([['id'=>77,'post_key'=>str_repeat('a',64),'body'=>'Already posted']]);
      if($mode==='other') return new TestRows([['id'=>77,'post_key'=>str_repeat('b',64),'body'=>'Already posted']]);
      return new TestRows([]);
    }
    if(str_contains($this->sql,'SELECT c.depth')) {
      $mode=(string)getenv('TEST_PARENT_MODE');
      if($mode==='other') return new TestRows([['depth'=>0,'user_id'=>9,'post_key'=>str_repeat('b',64),'status'=>'published','profile_id'=>90]]);
      if($mode==='hidden') return new TestRows([['depth'=>0,'user_id'=>9,'post_key'=>str_repeat('a',64),'status'=>'hidden','profile_id'=>90]]);
      return new TestRows([['depth'=>0,'user_id'=>9,'post_key'=>str_repeat('a',64),'status'=>'published','profile_id'=>90]]);
    }
    return new TestRows([]);
  }
  function close(): bool { return true; }
}
class TestConnection {
  public int $insert_id=901;
  function set_charset(string $charset): bool { return true; }
  function prepare(string $sql): TestStatement|false { test_trace(['prepare',$sql]); return new TestStatement($sql); }
  function begin_transaction(): bool { test_trace(['begin']); return getenv('TEST_FAIL_BEGIN')!=='1'; }
  function commit(): bool { test_trace(['commit']); return getenv('TEST_FAIL_COMMIT')!=='1'; }
  function rollback(): bool { test_trace(['rollback']); return true; }
}
$conn=new TestConnection();
`;

function makeHarness(dir) {
  const endpoint = path.join(dir, 'vayuma/api/community/comments.php');
  return `
    ini_set('display_errors','0');
    session_save_path(getenv('TEST_SESSION_DIR'));
    session_id('community-comment-runtime');
    session_start();
    $_SESSION=json_decode(getenv('TEST_SESSION') ?: '{}',true) ?: [];
    session_write_close();
    $_SERVER['REQUEST_METHOD']=getenv('TEST_METHOD') ?: 'GET';
    $_SERVER['SCRIPT_NAME']='api/community/comments.php';
    $_SERVER['HTTP_X_CSRF_TOKEN']=getenv('TEST_CSRF') ?: '';
    $_GET=json_decode(getenv('TEST_GET') ?: '{}',true) ?: [];
    $_POST=json_decode(getenv('TEST_POST') ?: '{}',true) ?: [];
    require ${JSON.stringify(endpoint)};
  `;
}

test('comments endpoint authenticated reads, keyset paging, validation and write permissions', () => {
  const dir=fs.mkdtempSync(path.join(os.tmpdir(),'vayuma-comments-runtime-'));
  const tree=path.join(dir,'vayuma');
  const trace=path.join(dir,'trace.jsonl');
  const sessions=path.join(dir,'sessions');
  fs.mkdirSync(sessions,{recursive:true});
  for(const rel of ['api/community/comments.php']) {
    const target=path.join(tree,rel); fs.mkdirSync(path.dirname(target),{recursive:true}); fs.copyFileSync(path.join(app,rel),target);
  }
  fs.mkdirSync(path.join(tree,'config'),{recursive:true}); fs.writeFileSync(path.join(tree,'config/db.php'),dbStub);
  fs.mkdirSync(path.join(tree,'lib/community'),{recursive:true}); fs.writeFileSync(path.join(tree,'lib/community/core.php'),coreStub);

  const session=(user=true)=>user?{user_id:7,logged_in:true,vayuma_csrf:'token'}:{};
  const invoke=(options={})=>{
    fs.rmSync(trace,{force:true});
    const env={...process.env,TEST_TRACE:trace,TEST_SESSION_DIR:sessions,TEST_METHOD:options.method||'GET',TEST_SESSION:JSON.stringify(options.session??session()),TEST_GET:JSON.stringify(options.query||{}),TEST_POST:JSON.stringify(options.body||{}),TEST_CSRF:options.csrf??(options.method==='POST'?'token':''),TEST_DUP_MODE:options.dup||'',TEST_PARENT_MODE:options.parent||'',TEST_FAIL_EXECUTE:options.failExecute||'',TEST_FAIL_BEGIN:options.failBegin?'1':'0',TEST_FAIL_COMMIT:options.failCommit?'1':'0'};
    const result=spawnSync(php,['-d','display_errors=0','-r',makeHarness(dir)],{encoding:'utf8',timeout:30000,env});
    assert.equal(result.status,0,result.stderr||result.stdout);
    let response;
    try { response=JSON.parse(result.stdout); } catch { assert.fail(`non-JSON endpoint response (status=${result.status}, signal=${result.signal}): ${result.stdout} ${result.stderr} TRACE=${fs.existsSync(trace)?fs.readFileSync(trace,'utf8'):''}`); }
    const events=fs.existsSync(trace)?fs.readFileSync(trace,'utf8').trim().split('\n').filter(Boolean).map(JSON.parse):[];
    return {response,events};
  };
  try {
    let r=invoke({session:session(false),query:{post_key:'a'.repeat(64)}});
    assert.equal(r.response.ok,false); assert.equal(r.response.error.code,'auth_required');
    assert.equal(r.events.filter(e=>e[0]==='prepare').length,0,'unauthenticated reads stop before querying comments');

    r=invoke({query:{post_key:'invalid'}});
    assert.equal(r.response.error.code,'validation');
    assert.equal(r.response.error.message,'Invalid post_key.');

    r=invoke({query:{post_key:'a'.repeat(64),cursor:'10',limit:'2'}});
    assert.equal(r.response.ok,true);
    assert.deepEqual(r.response.data.comments.map(c=>c.id),[9,8]);
    assert.equal(r.response.data.next_cursor,'8');
    assert.equal(r.response.data.total,3);
    const readBind=r.events.find(e=>e[0]==='bind'&&e[1].includes('SELECT c.id, c.post_key'));
    assert.deepEqual(readBind[3],['a'.repeat(64),'published',10,3]);
    assert.match(readBind[1],/c\.id < \?/);

    const postKey='a'.repeat(64);
    r=invoke({method:'POST',session:session(false),body:{post_key:postKey,body:'hello'}});
    assert.equal(r.response.error.code,'auth_required');
    r=invoke({method:'POST',csrf:'bad',body:{post_key:postKey,body:'hello'}});
    assert.equal(r.response.error.message,'Invalid CSRF token.');
    r=invoke({method:'POST',body:{post_key:postKey,body:'   '}});
    assert.equal(r.response.error.code,'validation');
    assert.equal(r.response.error.message,'Empty comment.');

    r=invoke({method:'POST',body:{post_key:postKey,body:'Reply',parent_id:'22'},parent:'other'});
    assert.equal(r.response.error.code,'validation');
    assert.ok(!r.events.some(e=>e[0]==='begin'),'cross-post reply is denied before transaction');
    r=invoke({method:'POST',body:{post_key:postKey,body:'Reply',parent_id:'22'},parent:'hidden'});
    assert.equal(r.response.error.code,'not_found');

    r=invoke({method:'POST',body:{post_key:postKey,body:'A valid comment',client_mutation_id:'mutation-1'}});
    assert.equal(r.response.ok,true);
    assert.equal(r.response.data.comment.id,901);
    assert.equal(r.response.data.comment.status,'published');
    assert.ok(r.events.some(e=>e[0]==='begin'));
    assert.ok(r.events.some(e=>e[0]==='execute'&&e[1].includes('INSERT INTO community_post_metrics')));
    assert.ok(r.events.some(e=>e[0]==='commit'));

    r=invoke({method:'POST',body:{post_key:postKey,body:'Metrics failure'},failExecute:'metric'});
    assert.equal(r.response.ok,false); assert.equal(r.response.error.code,'server');
    assert.ok(r.events.some(e=>e[0]==='rollback'),'failed metric update rolls back the comment transaction');
    assert.ok(!r.events.some(e=>e[0]==='commit'));
    r=invoke({method:'POST',body:{post_key:postKey,body:'Begin failure'},failBegin:true});
    assert.equal(r.response.ok,false); assert.equal(r.response.error.code,'server');
    assert.ok(!r.events.some(e=>e[0]==='execute'&&e[1].includes('INSERT INTO community_post_comments')));
    r=invoke({method:'POST',body:{post_key:postKey,body:'Commit failure'},failCommit:true});
    assert.equal(r.response.ok,false); assert.equal(r.response.error.code,'server');
    assert.ok(r.events.some(e=>e[0]==='rollback'),'failed commit attempts rollback before reporting failure');

    r=invoke({method:'POST',body:{post_key:postKey,body:'A valid comment',client_mutation_id:'mutation-1'},dup:'same'});
    assert.equal(r.response.ok,true); assert.equal(r.response.data.deduplicated,true);
    assert.ok(!r.events.some(e=>e[0]==='begin'),'dedup does not repeat writes');
    r=invoke({method:'POST',body:{post_key:postKey,body:'A valid comment',client_mutation_id:'mutation-1'},dup:'other'});
    assert.equal(r.response.error.code,'conflict');
  } finally { fs.rmSync(dir,{recursive:true,force:true}); }
});
