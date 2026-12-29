'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const app = path.resolve(__dirname, '../vayuma');
const php = process.env.VAYUMA_PHP || path.resolve(__dirname, '../bin/php');
const read = (p) => fs.readFileSync(path.join(app, p), 'utf8');

test('fixture-only feed artifacts are rejected and feed endpoint routes to the DB-backed feed', () => {
  const loader = path.join(app, 'lib/community/feed_artifact.php');
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'vayuma-community-fixture-'));
  const artifact = path.join(directory, 'fixture.json');
  fs.writeFileSync(artifact, JSON.stringify({
    pool_meta: {content_origin:'fixture_only',source_health:{run_mode:'fixture'}},
    posts: [{post_key:'0123456789abcdef'}],
  }));
  try {
    const code = `require ${JSON.stringify(loader)}; echo json_encode(vayuma_cm_load_feed_artifact(${JSON.stringify(artifact)}));`;
    const result = spawnSync(php, ['-r', code], { encoding: 'utf8', timeout: 30000 });
    assert.equal(result.status, 0, result.stderr);
    const loaded = JSON.parse(result.stdout);
    assert.equal(loaded.ok, false);
    assert.equal(loaded.code, 'server');
    assert.match(loaded.message, /no verified public content/);
  } finally {
    fs.rmSync(directory, {recursive:true,force:true});
  }

  const feed = read('api/community/feed.php');
  assert.match(feed, /if \(\$needsDatabaseFeed\)[\s\S]*?vayuma_cm_feed_database_response\(\$conn, \$profile\)/,
    'artifact dependency failure and social views use the established DB feed rather than returning an empty 503');
  assert.match(feed, /vayuma_cf_following\(/, 'Following keeps the existing interleaved recommendation algorithm');
  assert.match(feed, /vayuma_cf_foryou\(/, 'Best For You keeps the existing recommendation engine');
  assert.match(feed, /vayuma_cf_circle\(/, 'circle views retain the existing visibility-aware feed');
  assert.match(feed, /vayuma_cf_recent\(/, 'new/archive views retain keyset pagination and moderation filters');
});

test('database feed query failures throw rather than appearing as an empty successful feed', () => {
  const feedLib = path.join(app, 'lib/community/Feed.php');
  const code = `
    $vayumaDbReadinessProbe = true;
    require ${JSON.stringify(path.join(app, 'lib/community/core.php'))};
    class DisconnectedCommunityDb extends mysqli {
      public function __construct() {}
      public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool { return false; }
      public function prepare(string $query): mysqli_stmt|false { return false; }
      public function real_escape_string(string $string): string { return addslashes($string); }
    }
    $conn = new DisconnectedCommunityDb();
    require ${JSON.stringify(feedLib)};
    try {
      vayuma_cf_union_fetch($conn, 1, [['src'=>'P','select'=>'1 AS id','where'=>'WHERE 1=0','order'=>'id DESC','limit'=>1]]);
      echo 'EMPTY_SUCCESS';
    } catch (Throwable $e) { echo get_class($e); }
  `;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', code], { encoding: 'utf8', timeout: 30000 });
  assert.equal(result.status, 0, result.stderr);
  assert.match(result.stdout, /RuntimeException/);
  assert.doesNotMatch(result.stdout, /EMPTY_SUCCESS/);
  const source = fs.readFileSync(feedLib, 'utf8');
  assert.match(source, /if \(!\$res\) throw new RuntimeException\('Community feed query failed\.'\)/);
  assert.match(source, /Community visibility data is unavailable/);
});

test('missing optional membership and follow tables do not disable the personalized feed snapshot', () => {
  const feedLib = path.join(app, 'lib/community/Feed.php');
  const code = `
    $vayumaDbReadinessProbe = true;
    require ${JSON.stringify(path.join(app, 'lib/community/core.php'))};
    require ${JSON.stringify(feedLib)};
    class MissingOptionalTablesDb extends mysqli {
      public function __construct() {}
      public function prepare(string $query): mysqli_stmt|false { return false; }
    }
    $_SESSION = [];
    $snapshot = vayuma_cf_snapshot(new MissingOptionalTablesDb(), ['id'=>7,'county'=>'Nairobi']);
    echo json_encode(['joined'=>$snapshot['joined'],'muted'=>$snapshot['muted'],'following'=>$snapshot['following'],'blocked'=>$snapshot['blocked']]);
  `;
  const result = spawnSync(php, ['-d','display_errors=0','-r',code], {encoding:'utf8',timeout:30000});
  assert.equal(result.status,0,result.stderr);
  assert.deepEqual(JSON.parse(result.stdout),{joined:[],muted:[],following:[],blocked:[]});
  const source=fs.readFileSync(feedLib,'utf8');
  assert.match(source,/if \(vayuma_cm_table_exists\(\$conn, 'community_blocks'\)\)[\s\S]*?if \(!\$res\) throw new RuntimeException\('Community visibility data is unavailable\.'\)/,
    'an existing visibility table that cannot be read still fails closed');
});

test('feed client preserves stale boot content without borrowing its artifact cursor contract', () => {
  const js = read('assets/js/community.js');
  assert.match(js, /bootFeedHasArtifactCursor/,
    'server-rendered DB rows cannot bypass the artifact response cursor contract');
  assert.match(js, /if \(!append && state\.rendered\.size === 0 && state\.tab === 'foryou' && state\.sort === 'new'[\s\S]*?boot\.feed && Array\.isArray\(boot\.feed\.posts\)\)/,
    'failed unfiltered For You refresh may paint the server-rendered snapshot as visual-only cache');
  assert.match(js, /Do not adopt its cursor or advance[\s\S]*?only a successful feed response owns pagination metadata/);
  assert.match(js, /if \(!posts\.length && !append && state\.rendered\.size === 0\)/,
    'an empty retry cannot cover existing stale cards with an empty-state replacement');
  assert.match(js, /mount\.querySelectorAll\(append \? '\.cm-load-error' : '\.cm-errcard'\)/,
    'retry removes a prior notice before rendering another');
  assert.match(js, /state\.rendered\.size > 0 && state\.feedLoadedAt/,
    'failed refresh preserves rendered cards and reports the previous successful update time');
  assert.match(js, /if \(!append && !offline && state\.autoRetries < 3\)/,
    'automatic retries are bounded');
});

test('database fallback preserves For You routing, cursor contract, deduplication and failure envelopes', () => {
  const feed = read('api/community/feed.php');
  const start = feed.indexOf('function vayuma_cm_feed_database_response(');
  const endMarker = '\n}\n\n// Feed preferences and per-open session metadata';
  const end = feed.indexOf(endMarker, start);
  assert.ok(start >= 0 && end > start, 'extract the production fallback response function');
  const fallback = feed.slice(start, end + 2);
  const harness = `
    class TestFeedConnection extends mysqli { public function __construct() {} }
    const VAYUMA_CM_PAGE_DEFAULT = 15;
    // Pure research-merge rules (first page only, Not Interested filter) are loaded from the
    // real file. Only the database read is stubbed: this harness has no database.
    require_once ${JSON.stringify(path.join(__dirname, '..', 'vayuma', 'lib', 'community', 'mixed_feed.php'))};
    function vayuma_mf_hidden_research_keys($conn, $profileId) { return []; }
    function vayuma_cm_json($ok, $payload, $status = 200): never {
      echo json_encode(['ok'=>$ok,'status'=>$status,'payload'=>$payload,'probe'=>$GLOBALS['routeCall'] ?? null]); exit;
    }
    function vayuma_cm_fail($code, $message, $status): never { vayuma_cm_json(false,['code'=>$code,'message'=>$message],$status); }
    function vayuma_cm_log_failure($operation,$error,$status,$context=[]): void { $GLOBALS['loggedFailure']=$operation; }
    function capture_route($route, $profile, $cursor, $limit, $args=[]) { $GLOBALS['routeCall']=compact('route','profile','cursor','limit','args'); }
    function fixture_rows() { return [
      ['id'=>101,'created_at'=>'2026-12-18 10:00:00','title'=>'First'],
      ['id'=>102,'created_at'=>'2026-12-18 09:00:00','title'=>'Second'],
    ]; }
    function vayuma_cf_foryou($conn,$profile,$cursor,$limit,$sort='best',$screen='') {
      capture_route('foryou',$profile,$cursor,$limit,[$sort,$screen]);
      if (getenv('TEST_DB_FAIL')==='1') throw new RuntimeException('simulated disposable database failure');
      return ['posts'=>fixture_rows(),'next_cursor'=>'opaque-db-cursor','tab'=>'foryou'];
    }
    function vayuma_cf_following($conn,$profile,$cursor,$limit,$screen='') {
      capture_route('following',$profile,$cursor,$limit,[$screen]);
      return ['posts'=>fixture_rows(),'next_cursor'=>'following-cursor','tab'=>'following'];
    }
    function vayuma_cf_circle($conn,$profile,$circle,$sort,$range,$cursor,$limit,$screen='') {
      capture_route('circle',$profile,$cursor,$limit,[$circle,$sort,$range,$screen]);
      return ['posts'=>fixture_rows(),'next_cursor'=>'circle-cursor','tab'=>'circle'];
    }
    function vayuma_cf_recent($conn,$profile,$cursor,$limit,$circle=null,$type='',$query='',$sort='new',$range='all',$following=false,$excludeSeen=false) {
      capture_route('recent',$profile,$cursor,$limit,[$circle,$type,$query,$sort,$range,$following,$excludeSeen]);
      return ['posts'=>fixture_rows(),'next_cursor'=>'recent-cursor','tab'=>'foryou'];
    }
    function vayuma_cf_newer($conn,$profile,$since,$limit,$circle=null,$type='',$query='',$following=false,$before=0) {
      capture_route('newer',$profile,'',$limit,[$since,$circle,$type,$query,$following,$before]);
      return ['posts'=>[['id'=>103,'created_at'=>'2026-12-18 11:00:00']], 'new_count'=>1,'head_id'=>103];
    }
    // The fallback merges approved research-lane posts (2026-12-26). The
    // harness pins the routing/cursor contract, not the lane; stand in for it.
    function vayuma_cm_fetch_approved_research_posts($conn, $circle = null) { return []; }
    ${fallback}
    $_GET = json_decode(getenv('TEST_QUERY') ?: '{}', true) ?: [];
    vayuma_cm_feed_database_response(new TestFeedConnection(), ['id'=>42,'county'=>'Nairobi']);
  `;
  const invoke = (query, fail = false) => {
    const result = spawnSync(php, ['-d','display_errors=0','-r',harness], {
      encoding:'utf8', timeout:30000,
      env:{...process.env, TEST_QUERY:JSON.stringify(query), TEST_DB_FAIL:fail?'1':'0'},
    });
    assert.equal(result.status,0,result.stderr);
    return JSON.parse(result.stdout);
  };

  const firstPage = invoke({tab:'foryou',sort:'new',limit:'2',cursor:'prior-db-cursor',exclude_keys:'101'});
  assert.equal(firstPage.ok,true);
  assert.equal(firstPage.payload.posts.length,1);
  assert.equal(firstPage.payload.posts[0].id,102,'fallback dedup/exclusion uses the stable DB post id');
  assert.equal(firstPage.payload.next_cursor,'opaque-db-cursor');
  assert.equal(firstPage.payload.has_more,true);
  assert.equal(firstPage.payload.pool_version,'database-fallback');
  assert.equal(firstPage.probe.route,'foryou');
  assert.equal(firstPage.probe.cursor,'prior-db-cursor','opaque DB cursor survives the subsequent request');
  assert.deepEqual(firstPage.probe.args,['best','']);

  const following = invoke({tab:'following',sort:'new',cursor:'following-cursor',limit:'10'});
  assert.equal(following.probe.route,'following');
  assert.equal(following.payload.tab,undefined,'the public envelope remains the feed contract rather than leaking helper internals');
  assert.equal(following.payload.posts.length,2);

  const circle = invoke({tab:'circle',circle:'maize',sort:'top',range:'week',cursor:'circle-prev',limit:'7'});
  assert.equal(circle.probe.route,'circle');
  assert.deepEqual(circle.probe.args,['maize','top','week','']);

  const poll = invoke({tab:'foryou',poll:'1',since_ts:'2026-12-18 10:00:00',since_seq:'0000000000000064'});
  assert.equal(poll.probe.route,'newer');
  assert.equal(poll.payload.has_new,true);
  assert.equal(poll.payload.new_count,1);
  assert.equal(Object.hasOwn(poll.payload,'posts'),false,'metadata-only polling does not paint posts');

  const failed = invoke({tab:'foryou',sort:'new'},true);
  assert.equal(failed.ok,false);
  assert.equal(failed.status,503);
  assert.equal(failed.payload.code,'server');
  assert.notEqual(failed.payload.posts?.length,0,'a database error is never converted into an empty successful feed');
});

test('community comments require authentication, CSRF on writes, and preserve keyset pagination', () => {
  const comments = read('api/community/comments.php');
  assert.match(comments, /if \(\$method === 'GET'\) \{\s*vayuma_cm_require_user\(\)/);
  assert.match(comments, /vayuma_cm_method\('POST'\);\s*vayuma_cm_require_user\(\);\s*vayuma_cm_require_csrf\(\)/);
  assert.match(comments, /ORDER BY c\.id DESC LIMIT \?/);
  assert.match(comments, /c\.id < \?/);
  assert.match(comments, /status = \?/);
  assert.match(comments, /vayuma_cm_log_failure\('comments_read'/);
  assert.match(comments, /vayuma_cm_log_failure\('comments_create'/);
  assert.match(comments, /client_mutation_id/);
});
