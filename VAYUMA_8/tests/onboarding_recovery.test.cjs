const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {spawnSync} = require('node:child_process');
const php = process.env.VAYUMA_PHP || 'php';
const root = path.resolve(__dirname, '../vayuma');

function runPhp(code, env = {}) {
  const result = spawnSync(php, ['-r', code], {encoding:'utf8', env:{...process.env, ...env}});
  assert.equal(result.status, 0, result.stderr);
  result.stderrText = result.stderr;
  return result;
}

test('onboarding configuration has canonical aliases and validates the ID key shape', () => {
  const code = `require ${JSON.stringify(path.join(root, 'includes/onboarding_config.php'))}; echo json_encode([vayuma_onboarding_staff_phones(), vayuma_onboarding_staff_key_configured(), vayuma_onboarding_id_key_configured(), vayuma_onboarding_claim_enabled()]);`;
  let r = runPhp(code, {VAYUMA_ONBOARDING_PHONES:'0712345678', VAYUMA_STAFF_ONBOARD_PHONES:'0722222222', VAYUMA_STAFF_ONBOARD_KEY:'secret', VAYUMA_FARMER_ID_KEY:Buffer.alloc(32, 3).toString('base64'), VAYUMA_ONBOARDING_ENABLED:'1', VAYUMA_CLAIM_ENABLED:'1'});
  assert.deepEqual(JSON.parse(r.stdout), ['0712345678', true, true, true]);
  r = runPhp(code, {VAYUMA_ONBOARDING_PHONES:'', VAYUMA_ONBOARDING_ALLOWED_PHONES:'0733333333', VAYUMA_STAFF_ONBOARD_KEY:'', VAYUMA_FARMER_ID_KEY:'not-base64!', VAYUMA_ONBOARDING_ENABLED:'1', VAYUMA_CLAIM_ENABLED:'0'});
  assert.deepEqual(JSON.parse(r.stdout), ['0733333333', false, false, false]);
  const guard = fs.readFileSync(path.join(root, 'includes/schema_guard.php'), 'utf8');
  assert.match(guard, /identity_and_onboarding\.sql/);
  assert.match(guard, /2026_12_setup_wizard_sync\.sql/);
});

test('claimed-profile prefill failure leaves the authenticated farmer setup usable', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'vayuma-prefill-recovery-'));
  try {
    fs.cpSync(root, dir, {recursive:true});
    fs.writeFileSync(path.join(dir, 'config/db.php'), `<?php
class R { private $rows; function __construct($rows){$this->rows=$rows;} function fetch_assoc(){return array_shift($this->rows) ?: null;} }
class S { private $q; function __construct($q){$this->q=$q;} function bind_param($t,&...$v){} function execute(){if(strpos($this->q,'FROM onboarding_records')!==false)throw new RuntimeException('optional table missing');return true;} function get_result(){return new R([]);} function close(){} }
class C { function prepare($q){return new S($q);} }
$conn = new C();
`);
    const code = `ini_set('display_errors','0'); session_start(); $_SESSION=['user_id'=>7,'logged_in'=>true,'role'=>'farmer','full_name'=>'Sample Farmer']; $_SERVER['REQUEST_METHOD']='GET'; $_SERVER['SCRIPT_NAME']='/profile_setup.php'; register_shutdown_function(function(){echo "\\nSTATUS=".(http_response_code() ?: 200);}); require ${JSON.stringify(path.join(dir, 'profile_setup.php'))};`;
    const r = runPhp(code, {VAYUMA_ONBOARDING_ENABLED:'1', VAYUMA_CLAIM_ENABLED:'1'});
    assert.match(r.stdout, /Details from your staff record could not be loaded/);
    assert.match(r.stdout, /name="county"/);
    assert.match(r.stdout, /STATUS=200/);
  } finally { fs.rmSync(dir, {recursive:true, force:true}); }
});

test('conversational completion is owned, CSRF protected, atomic and degrades without optional sync schema', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'vayuma-conversational-completion-'));
  try {
    fs.cpSync(root, dir, {recursive:true});
    fs.writeFileSync(path.join(dir, 'includes/dashboard_sync.php'), `<?php
function vayuma_sync_tables_ready($conn): bool { return getenv('TEST_SYNC_READY') === '1'; }
function vayuma_sync_datetime_eat(): string { return '2026-12-07 12:00:00'; }
function syncFarmerDashboardState($conn, int $userId, int $farmId, bool $join): array {
    file_put_contents(getenv('TEST_LOG'), json_encode(['sync',$userId,$farmId,$join])."\\n", FILE_APPEND);
    return ['status'=>'synced'];
}
`);
    fs.writeFileSync(path.join(dir, 'config/db.php'), `<?php
function test_log($event, $sql = '', $vars = []) { file_put_contents(getenv('TEST_LOG'), json_encode([$event,$sql,$vars])."\\n", FILE_APPEND); }
class R extends mysqli_result { private $rows; function __construct($rows){$this->rows=$rows;} function fetch_assoc(): array|null {return array_shift($this->rows);} }
class S extends mysqli_stmt {
    private $q; private $vars=[];
    function __construct($q){$this->q=$q;}
    function bind_param(string $types, mixed &...$vars): bool {$this->vars=$vars; return true;}
    function execute(?array $params = null): bool {test_log('sql',$this->q,$this->vars); return true;}
    function get_result(): mysqli_result|false {
        if(strpos($this->q,'FROM farmer_onboarding_progress WHERE user_id=')!==false) return new R([json_decode(getenv('TEST_PROGRESS'),true)]);
        if(strpos($this->q,'FROM farms WHERE id=')!==false) return new R(getenv('TEST_OWNED')==='1'?[['id'=>42,'farm_name'=>'Sample Farm']]:[]);
        /* 2026-12-22: the completion gate no longer keeps its own half-requirements
           query. It reads the single setup projection (vayuma_setup_flags_sql in
           includes/setup_requirements.php) that every progress strip and reminder
           uses, so a completed conversational farmer looks like this. */
        if(strpos($this->q,'FROM farms f WHERE f.id=')!==false) return new R(getenv('TEST_OWNED')==='1'?[[
            'farm_id'=>42,'farm_name'=>'Sample Farm','farm_size'=>'2.5','farm_size_unit'=>'acres','has_location'=>1,
            'has_gps'=>0,'has_primary'=>1,'consent_at'=>'2026-12-07 10:00:00','ai_prefs'=>0,'user_phone'=>'0712345678',
            'setup_current_step'=>3,'setup_completed_at'=>null,'experience_level'=>'beginner','preferred_language'=>'en',
            'daily_reminder_time'=>'06:30:00','timezone'=>'Africa/Nairobi' ]]:[]);
        return new R([]);
    }
    function close(): true {return true;}
}
class C extends mysqli {
    function __construct(){}
    function prepare(string $query): mysqli_stmt|false {return new S($query);}
    function begin_transaction(int $flags=0, ?string $name=null): bool {test_log('begin');return true;}
    function commit(int $flags=0, ?string $name=null): bool {test_log('commit');return true;}
    function rollback(int $flags=0, ?string $name=null): bool {test_log('rollback');return true;}
}
$conn = new C();
`);
    const log = path.join(dir, 'events.log');
    const baseProgress = {active_farm_id:42, identity_done:1, baseline_done:1, location_done:1};
    function request({progress=baseProgress, owned='1', sync='1', csrf='token'}={}) {
      fs.rmSync(log, {force:true});
      const code = `ini_set('display_errors','0'); session_start(); $_SESSION=['user_id'=>7,'logged_in'=>true,'role'=>'farmer','vayuma_csrf_token'=>'token']; $_SERVER['REQUEST_METHOD']='POST'; $_POST=['csrf_token'=>${JSON.stringify(csrf)},'step'=>'complete','farm_id'=>'999']; register_shutdown_function(function(){echo "\\nRESULT=".json_encode(['status'=>http_response_code(),'session'=>$_SESSION]);}); require ${JSON.stringify(path.join(dir, 'onboarding/save_step.php'))};`;
      const r = runPhp(code, {TEST_LOG:log, TEST_PROGRESS:JSON.stringify(progress), TEST_OWNED:owned, TEST_SYNC_READY:sync});
      return {output:r.stdout, stderr:r.stderrText, result:JSON.parse(r.stdout.split('\nRESULT=')[1]), events:fs.existsSync(log)?fs.readFileSync(log,'utf8').trim().split('\n').map(JSON.parse):[]};
    }

    let r = request();
    assert.equal(r.result.session.fw_farm_id, 42, 'saved progress farm wins over a forged posted farm id: ' + JSON.stringify(r));
    const completion = r.events.find(e => e[0] === 'sql' && e[1].includes('UPDATE farmer_intelligence_profiles'));
    assert.ok(completion, 'persisted lifecycle is stamped');
    assert.equal(completion[2][0], 42);
    assert.ok(r.events.some(e => e[0] === 'sync' && e[2] === 42 && e[3] === true));
    assert.ok(r.events.some(e => e[0] === 'sql' && e[1].includes('review_done=?') && e[2].includes(1)));
    assert.equal(r.events.at(-1)[0], 'commit');

    r = request({progress:{...baseProgress, baseline_done:0}});
    assert.ok(r.result.session.onb_errors.location, 'incomplete progress cannot complete');
    assert.ok(!r.events.some(e => e[0] === 'sql' && e[1].includes('UPDATE farmer_intelligence_profiles')));
    assert.equal(r.events.at(-1)[0], 'rollback');

    r = request({owned:'0'});
    assert.ok(r.result.session.onb_errors.location, 'a farm outside the account cannot complete');
    assert.ok(!r.events.some(e => e[0] === 'sync'));

    r = request({sync:'0'});
    assert.equal(r.result.session.fw_farm_id, 42, 'conversational setup still completes without optional lifecycle schema');
    assert.ok(r.events.some(e => e[0] === 'sql' && e[1].includes('review_done=?')));
    assert.ok(!r.events.some(e => e[0] === 'sync' || e[1]?.includes('UPDATE farmer_intelligence_profiles')));
    assert.equal(r.events.at(-1)[0], 'commit');

    r = request({csrf:'wrong'});
    assert.equal(r.events.length, 0, 'CSRF failure touches no farm or lifecycle state');
    assert.match(r.result.session.onb_flash, /session expired/i);
  } finally { fs.rmSync(dir, {recursive:true, force:true}); }
});
