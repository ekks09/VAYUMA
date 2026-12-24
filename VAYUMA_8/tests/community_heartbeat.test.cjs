'use strict';
/**
 * 2026-12-22 — the source-less community engine.
 *
 * Field report: "no sources can ever load to populate my Community feed ... not even one
 * post ... Admin Control panel functions dont do any meaning". Diagnosis: the feed was
 * built to consume an external ingestion pipeline that cannot run on this deployment
 * (Render Free has no cron, the CI workflow needs a secret that was never set, the
 * artifact directory ships empty, the filesystem is wiped on every spin-down) while a
 * fixed 30-day recycle window hid every post a member had already read.
 * lib/community/heartbeat.php replaces that dependency with an approved editorial bank
 * published by the official VAYUMA desk and ticked by ordinary feed traffic.
 *
 * Feed.php and heartbeat.php cannot simply be required (they pull config/db.php), so the
 * functions are brace-matched out of the files and executed under the repo's PHP runtime
 * against a scripted fake connection — the technique community_feed_algo.test.cjs uses.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const repo = path.resolve(__dirname, '..');
const phpBin = process.env.VAYUMA_PHP || path.join(repo, 'bin', 'php');
const read = (rel) => fs.readFileSync(path.join(repo, 'vayuma', rel), 'utf8');
const heartbeatSrc = read('lib/community/heartbeat.php');
const feedSrc = read('lib/community/Feed.php');
const imageSrc = read('community_image.php');
const dashboardSrc = read('admin_dashboard.php');
const feedApiSrc = read('api/community/feed.php');
const healthSrc = extractFn(heartbeatSrc, 'vayuma_cm_heartbeat_health');
const adminHeartbeatSrc = read('api/admin/community/heartbeat.php');
const phpAvailable = fs.existsSync(phpBin);

/** Extract `function NAME(...) { ... }` verbatim, string/comment aware. */
function extractFn(src, name) {
  const anchor = 'function ' + name + '(';
  const at = src.indexOf(anchor);
  assert.ok(at >= 0, 'function ' + name + ' exists');
  let i = src.indexOf('{', at);
  let depth = 0;
  let mode = 'code';
  for (; i < src.length; i++) {
    const ch = src[i];
    const nx = src[i + 1];
    if (mode === 'code') {
      if (ch === "'") mode = 'sq';
      else if (ch === '"') mode = 'dq';
      else if (ch === '/' && nx === '/') mode = 'line';
      else if (ch === '#') mode = 'line';
      else if (ch === '/' && nx === '*') { mode = 'block'; i++; }
      else if (ch === '{') depth++;
      else if (ch === '}') { depth--; if (depth === 0) return src.slice(at, i + 1); }
    } else if (mode === 'sq') { if (ch === '\\') i++; else if (ch === "'") mode = 'code'; }
    else if (mode === 'dq') { if (ch === '\\') i++; else if (ch === '"') mode = 'code'; }
    else if (mode === 'line') { if (ch === '\n') mode = 'code'; }
    else if (mode === 'block') { if (ch === '*' && nx === '/') { mode = 'code'; i++; } }
  }
  assert.fail('unterminated function ' + name);
}

function runPhp(body) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'vy-hb-'));
  const file = path.join(dir, 'probe.php');
  fs.writeFileSync(file, body);
  const res = spawnSync(phpBin, [file], { encoding: 'utf8', timeout: 60000 });
  if (res.stderr.trim() !== '') assert.fail('PHP stderr not empty: ' + res.stderr);
  if (res.status !== 0) assert.fail('PHP exited ' + res.status + '\n' + res.stdout + res.stderr);
  if (!/^\s*[[{]/.test(res.stdout)) {
    assert.fail('PHP emitted a notice instead of JSON: ' + res.stdout.slice(0, 400));
  }
  return res.stdout;
}

const tableStubs = `
function vayuma_cm_table_exists($conn, string $name): bool { return !in_array($name, $GLOBALS['MISSING_TABLES'] ?? [], true); }
function vayuma_cm_vc_profile_id($conn): int { return $GLOBALS['VC_ID'] ?? 0; }
`;

/** Constants + every heartbeat function, without the config/db.php require chain. */
function heartbeatProgram(extra = []) {
  const names = [...heartbeatSrc.matchAll(/^function (\w+)\(/gm)].map((m) => m[1]);
  const consts = [...heartbeatSrc.matchAll(/^const (\w+) = ([^;]+);/gm)]
    .map((m) => `const ${m[1]} = ${m[2]};`).join('\n');
  return `<?php\nerror_reporting(E_ALL);\n${consts}\n${extra.join('\n')}\n`
    + names.map((n) => extractFn(heartbeatSrc, n)).join('\n') + '\n';
}

const fakeConn = `
function array_any_value(array $items, callable $fn): bool { foreach ($items as $i) { if ($fn($i)) return true; } return false; }
class FakeResult { private array $rows; private int $i = 0;
  function __construct(array $rows = []) { $this->rows = $rows; }
  function fetch_assoc() { return $this->rows[$this->i++] ?? null; } }
class FakeStmt {
  public array $log = []; public int $affected_rows = 1;
  function bind_param(...$a) { $this->log[] = ['bind', $a[0], count($a) - 1]; return true; }
  function execute() { $GLOBALS['INSERTED'][] = $this->log; return true; }
  function close() {} }
/** Scripted coordinator: keeps the lease row and the corpus so the tick logic is real. */
class FakeConn {
  public array $queries = []; public int $affected_rows = 1; public int $insert_id = 7;
  public array $state = []; public array $seen = []; public array $circleTotals = [];
  function __construct() {
    // maize: 40 posts, newest 2h ago (active). general: empty. dairy: not in the table at all.
    $this->circleTotals = ['maize' => ['last' => time() - 7200, 'total' => 40],
                           'general' => ['last' => 0, 'total' => 0]];
  }
  function query(string $sql) {
    $this->queries[] = $sql;
    if (str_contains($sql, 'SELECT last_run_at')) return new FakeResult($this->state ? [$this->state] : []);
    if (preg_match("/UPDATE community_heartbeat_state SET last_run_at = '([^']+)'/", $sql, $m)) {
      $stamp = $m[1];
      preg_match('/INTERVAL (\\d+) SECOND/', $sql, $w);
      $min = (int)($w[1] ?? 900);
      $last = $this->state['last_run_at'] ?? null;
      $eligible = $last === null || (strtotime($stamp . ' UTC') - strtotime((string)$last . ' UTC')) >= $min;
      $this->affected_rows = $eligible ? 1 : 0;
      if ($eligible) $this->state['last_run_at'] = $stamp;
      return new FakeResult([]);
    }
    // One statement sets both the day and the counter, exactly like the real UPDATE.
    if (preg_match("/SET day_key = '([^']+)',\\s*published_today = published_today \\+ (\\d+)/", $sql, $m)) {
      $this->state['day_key'] = $m[1];
      $this->state['published_today'] = (int)($this->state['published_today'] ?? 0) + (int)$m[2];
      return new FakeResult([]);
    }
    if (str_contains($sql, 'circle_slug, UNIX_TIMESTAMP')) {
      $rows = [];
      foreach ($this->circleTotals as $slug => $row) {
        $rows[] = ['circle_slug' => $slug, 'last_ts' => $row['last'] ? (string)$row['last'] : null, 'total' => (string)$row['total']];
      }
      return new FakeResult($rows);
    }
    if (str_contains($sql, 'SELECT slug FROM community_circles')) {
      return new FakeResult([['slug' => 'maize'], ['slug' => 'dairy'], ['slug' => 'general']]);
    }
    if (str_contains($sql, 'SELECT seed_key')) {
      return new FakeResult(array_map(static fn($k) => ['seed_key' => $k], $this->seen));
    }
    return new FakeResult([]);
  }
  function prepare(string $sql) { $this->queries[] = 'PREPARE ' . $sql; return new FakeStmt(); }
  function real_escape_string(string $s) { return addslashes($s); }
}
`;

// ── the editorial bank: the part a human must be able to trust ────────────────
test('the editorial bank is real, labelled and free of invented facts', () => {
  const items = (heartbeatSrc.match(/'k' => '/g) || []).length;
  assert.ok(items >= 25, `expected at least 25 prompts, found ${items}`);
  const allowed = ['maize', 'legumes', 'dairy', 'poultry', 'livestock', 'potatoes', 'vegetables',
    'fruits', 'cash-crops', 'pests', 'soil', 'irrigation', 'weather', 'market', 'fish-bees', 'general'];
  for (const slug of [...heartbeatSrc.matchAll(/'circle' => '([a-z0-9-]+)'/g)].map((m) => m[1])) {
    assert.ok(allowed.includes(slug), `circle ${slug} must be one the app actually ships`);
  }
  for (const f of [...heartbeatSrc.matchAll(/'flair' => '([a-z]+)'/g)].map((m) => m[1])) {
    assert.ok(['question', 'guide', 'alert', 'success', 'market', 'tip'].includes(f), `flair ${f} exists in the schema ENUM`);
  }
  assert.equal((heartbeatSrc.match(/'risk' => '(?!A')/g) || []).length, 0,
    'risk tier A only — an automated writer never ships dosage or health-claim copy');
});

test('the bank never fabricates numbers, prices, studies or quotes', () => {
  const lines = heartbeatSrc.split('\n').filter((l) => /'title'|'body'|^\s*"[^"]*",?$/.test(l));
  const text = lines.join('\n');
  assert.ok(!/KSh|KES\s?\d|sh\.?\s?\d{3,}/i.test(text), 'no invented prices');
  assert.ok(!/\d+(\.\d+)?\s?%/.test(text), 'no invented percentages or yields');
  assert.ok(!/studies (show|say)|research(ers)? (found|say)|according to a|a 20\d\d report/i.test(text),
    'no invented research claims — the starter doc bans statements from imaginary farmers');
  assert.ok(!/07\d{8}|tel:|[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/i.test(text), 'no contact details in copy');
});

test('prompts ask the member for local facts instead of asserting them', () => {
  const questions = (heartbeatSrc.match(/'flair' => 'question'/g) || []).length;
  assert.ok(questions >= 12, `at least a third should be questions, got ${questions}`);
  assert.match(heartbeatSrc, /extension officer|certified agro-vet|livestock adviser/,
    'advice-bearing prompts route to a qualified local human');
  assert.match(heartbeatSrc, /do not post private phone numbers|no personal details/i,
    'the market prompt explicitly keeps the circle from becoming a phone book');
});

// ── pure logic, executed under the real PHP runtime ───────────────────────────
test('the tick gate and the cycle-scoped seed key behave as specified', { skip: phpAvailable ? false : 'no PHP runtime' }, () => {
  const out = runPhp(heartbeatProgram([tableStubs]) + `
    echo json_encode([
      'due0' => vayuma_cm_heartbeat_due(0, 1000, 900),
      'recent' => vayuma_cm_heartbeat_due(1000, 1600, 900),
      'later' => vayuma_cm_heartbeat_due(1000, 2000, 900),
      'key' => vayuma_cm_heartbeat_seed_key('maize-planting-window', '2026-12'),
      'next' => vayuma_cm_heartbeat_seed_key('maize-planting-window', '2027-01'),
      'dirty' => vayuma_cm_heartbeat_seed_key('bad/../key!', '2026-12')]);
  `);
  const r = JSON.parse(out);
  assert.equal(r.due0, true, 'a host that has never ticked is due');
  assert.equal(r.recent, false, 'two reads inside the interval collapse into one tick');
  assert.equal(r.later, true, 'after the interval it is due again');
  assert.equal(r.key, 'hb:maize-planting-window:2026-12');
  assert.notEqual(r.key, r.next, 'next month rotates the same prompt instead of running dry');
  assert.equal(r.dirty, 'hb:badkey:2026-12', 'the key is sanitised before it can reach SQL');
});

test('the planner fills empty and quiet circles, one prompt each, capped', { skip: phpAvailable ? false : 'no PHP runtime' }, () => {
  const body = heartbeatProgram([tableStubs]) + `
    $catalogue = [
      ['k' => 'a1', 'circle' => 'maize', 'flair' => 'question', 'risk' => 'A', 'title' => 'A1', 'body' => 'x'],
      ['k' => 'a2', 'circle' => 'maize', 'flair' => 'tip', 'risk' => 'A', 'title' => 'A2', 'body' => 'y'],
      ['k' => 'b1', 'circle' => 'dairy', 'flair' => 'question', 'risk' => 'A', 'title' => 'B1', 'body' => 'z'],
      ['k' => 'c1', 'circle' => 'weather', 'flair' => 'tip', 'risk' => 'A', 'title' => 'C1', 'body' => 'w'],
    ];
    $now = 1770000000;
    $latest = ['maize' => 0, 'dairy' => $now - 172800, 'weather' => $now - 3600];
    $plan = vayuma_cm_heartbeat_plan($catalogue, $latest, [], [], '2026-12', 6, $now, 1);
    $published = ['hb:a1:2026-12' => true, 'hb:b1:2026-12' => true];
    $plan2 = vayuma_cm_heartbeat_plan($catalogue, $latest, $published, ['a1' => 1, 'b1' => 1], '2026-12', 6, $now, 40);
    $plan3 = vayuma_cm_heartbeat_plan($catalogue, $latest, $published, ['a1' => 1, 'b1' => 1], '2027-01', 6, $now + 2678400, 40);
    $fresh = ['maize' => $now - 60, 'dairy' => $now - 60, 'weather' => $now - 60];
    $plan4 = vayuma_cm_heartbeat_plan($catalogue, $fresh, [], [], '2026-12', 6, $now, 400);
    $plan5 = vayuma_cm_heartbeat_plan($catalogue, $fresh, [], [], '2026-12', 6, $now, 3);
    $plan6 = vayuma_cm_heartbeat_plan($catalogue, $latest, [], [], '2026-12', 1, $now, 1);
    echo json_encode([
      'keys' => array_column($plan, 'seed_key'), 'circles' => array_column($plan, 'circle'),
      'keys2' => array_column($plan2, 'seed_key'), 'keys3' => array_column($plan3, 'seed_key'),
      'n4' => count($plan4), 'n5' => count($plan5), 'n6' => count($plan6)]);
  `;
  const r = JSON.parse(runPhp(body));
  assert.ok(r.keys.includes('hb:a1:2026-12'), 'the empty maize circle is filled');
  assert.ok(r.keys.includes('hb:b1:2026-12'), 'the 48-hour-quiet dairy circle is filled');
  assert.ok(!r.keys.includes('hb:c1:2026-12'), 'a circle posted to an hour ago is left alone');
  assert.deepEqual(r.circles.slice().sort(), ['dairy', 'maize']);
  assert.equal(r.keys.filter((k) => k.startsWith('hb:a')).length, 1, 'never two prompts in one circle per tick');
  assert.ok(!r.keys2.includes('hb:a1:2026-12'), 'an already-published cycle key is never re-inserted');
  assert.ok(!r.keys2.includes('hb:c1:2026-12'), 'the active circle still gets nothing even during rotation');
  assert.ok(r.keys3.length >= 1, 'a new cycle makes the bank available again');
  assert.equal(r.n4, 0, 'a large, active corpus is left untouched — the engine never adds noise');
  assert.ok(r.n5 >= 1, 'a near-empty corpus is topped up even when nothing looks quiet');
  assert.equal(r.n6, 1, 'the daily cap is honoured');
});

// ── the writer, against the scripted connection ───────────────────────────────
test('a thin circle counts as needing a prompt even when it just posted', { skip: phpAvailable ? false : 'no PHP runtime' }, () => {
  const body = heartbeatProgram([tableStubs]) + `
    $catalogue = [
      ['k' => 'c1', 'circle' => 'weather', 'flair' => 'question', 'risk' => 'A', 'title' => 'C1', 'body' => 'w'],
      ['k' => 'd1', 'circle' => 'livestock', 'flair' => 'tip', 'risk' => 'A', 'title' => 'D1', 'body' => 'v'],
    ];
    $now = 1770000000;
    $fresh = ['weather' => $now - 60, 'livestock' => $now - 60];
    // Same timestamps; only the per-circle totals differ.
    $thin = vayuma_cm_heartbeat_plan($catalogue, $fresh, [], [], '2026-12', 6, $now, 400,
      ['weather' => 1, 'livestock' => 9]);
    $stocked = vayuma_cm_heartbeat_plan($catalogue, $fresh, [], [], '2026-12', 6, $now, 400,
      ['weather' => 4, 'livestock' => 9]);
    echo json_encode(['thin' => array_column($thin, 'circle'), 'stocked' => array_column($stocked, 'circle')]);
  `;
  const r = JSON.parse(runPhp(body));
  assert.deepEqual(r.thin, ['weather'], 'a circle with one post is topped up to the minimum');
  assert.deepEqual(r.stocked, [], 'a fresh, well-stocked circle is still left alone');
  // The rule is only real if the writer actually supplies the totals.
  const runBody = extractFn(heartbeatSrc, 'vayuma_cm_heartbeat_run');
  assert.match(runBody, /\$corpusTotal, \$circleTotals\)/, 'run() passes per-circle totals to the planner');
});

test('run() publishes due prompts once, as official guides, and reports it', { skip: phpAvailable ? false : 'no PHP runtime' }, () => {
  const out = runPhp(heartbeatProgram([tableStubs, fakeConn]) + `
    $GLOBALS['INSERTED'] = [];
    $GLOBALS['MISSING_TABLES'] = ['community_heartbeat_state'];   // fresh database: self-heal must fire
    $conn = new FakeConn();
    $report = vayuma_cm_heartbeat_run($conn, ['force' => true, 'daily_cap' => 4]);
    $inserts = array_values(array_filter($conn->queries, fn($q) => str_starts_with($q, 'PREPARE INSERT IGNORE')));
    echo json_encode([
      'ran' => $report['ran'], 'reason' => $report['reason'], 'published' => count($report['published']),
      'circles' => $report['circles'], 'corpus' => $report['corpus'], 'keys' => $report['published'],
      'insert_sql' => $inserts[0] ?? '', 'inserts' => count($inserts),
      'bind' => ($GLOBALS['INSERTED'][0][0][1] ?? '') . ':' . ($GLOBALS['INSERTED'][0][0][2] ?? 0),
      'creates_state' => array_any_value($conn->queries, fn($q) => str_contains($q, 'CREATE TABLE IF NOT EXISTS community_heartbeat_state')),
      'creates_desk' => array_any_value($conn->queries, fn($q) => str_contains($q, 'INSERT INTO community_profiles'))]);
  `);
  const r = JSON.parse(out);
  assert.equal(r.ran, true, 'a forced run executes');
  assert.ok(r.inserts >= 1, 'the empty circles got INSERTs');
  assert.match(r.insert_sql, /INSERT IGNORE INTO community_posts/, 'idempotent write (seed_key is UNIQUE)');
  assert.match(r.insert_sql, /'vc_guide'/, 'desk copy is typed as a guide, never as a farmer post');
  assert.match(r.insert_sql, /'published'/, 'pre-approved editorial copy ships published');
  assert.equal(r.bind, 'issssssssis:11', 'eleven bound parameters, correctly typed');
  assert.ok(r.keys.every((k) => /^hb:[a-z0-9-]+:\d{4}-\d{2}$/.test(k)), 'every key is namespaced and cycle-scoped');
  assert.equal(r.circles, 3, 'circles counted from the live table');
  assert.equal(r.corpus, 40, 'the corpus total is reported for the emergency rule');
  assert.equal(r.creates_state, true, 'the state table self-heals before it is used');
  assert.equal(r.creates_desk, true, 'the official desk author is created when the host has none');
});

test('the lease and the daily cap stop the tick from writing twice', { skip: phpAvailable ? false : 'no PHP runtime' }, () => {
  const out = runPhp(heartbeatProgram([tableStubs, fakeConn]) + `
    $GLOBALS['INSERTED'] = [];
    $conn = new FakeConn();
    $first = vayuma_cm_heartbeat_run($conn, ['daily_cap' => 6]);
    $GLOBALS['INSERTED'] = [];
    $second = vayuma_cm_heartbeat_run($conn, ['daily_cap' => 6]);
    $third = vayuma_cm_heartbeat_run($conn, ['force' => true, 'daily_cap' => 1]);
    echo json_encode(['r1' => $first['reason'], 'p1' => count($first['published']),
      'today' => (int)($conn->state['published_today'] ?? -1), 'day' => (string)($conn->state['day_key'] ?? ''),
      'r2' => $second['reason'], 'p2' => count($second['published']), 'writes2' => count($GLOBALS['INSERTED']),
      'r3' => $third['reason']]);
  `);
  const r = JSON.parse(out);
  assert.equal(r.r1, 'ok', 'the first tick publishes');
  assert.ok(r.p1 >= 1 && r.p1 <= 6, 'prompts go to the circles with no content, within the cap');
  assert.equal(r.today, r.p1, 'the daily counter records exactly what was written');
  assert.match(r.day, /^\d{4}-\d{2}-\d{2}$/, 'the counter is stamped with the UTC day');
  assert.equal(r.r2, 'not_due', 'a second read inside the lease window does nothing');
  assert.equal(r.p2, 0);
  assert.equal(r.writes2, 0, 'no INSERT is even prepared on a skipped tick');
  assert.equal(r.r3, 'daily_cap', 'a forced run cannot exceed the cap already spent today');
});

test('the daily cap fills an empty community faster, and an explicit cap still wins', { skip: phpAvailable ? false : 'no PHP runtime' }, () => {
  const body = heartbeatProgram([tableStubs]) + `
    echo json_encode([
      'empty'    => vayuma_cm_heartbeat_cap(10, VAYUMA_HEARTBEAT_DAILY_CAP),
      'growing'  => vayuma_cm_heartbeat_cap(40, VAYUMA_HEARTBEAT_DAILY_CAP),
      'stocked'  => vayuma_cm_heartbeat_cap(300, VAYUMA_HEARTBEAT_DAILY_CAP),
      'operator' => vayuma_cm_heartbeat_cap(10, 24),
      'never_lower' => vayuma_cm_heartbeat_cap(300, 8)
    ]);
  `;
  const r = JSON.parse(runPhp(body));
  assert.equal(r.empty, 12, 'a corpus under 24 posts publishes up to 12 prompts a day');
  assert.equal(r.growing, 9, 'a corpus under 60 gets 9');
  assert.equal(r.stocked, 6, 'a stocked corpus keeps the configured cap — the engine stays quiet');
  assert.equal(r.operator, 24, 'the helper never reduces a number the caller asked for');
  assert.equal(r.never_lower, 8, 'a larger configured cap is respected');
  assert.match(heartbeatSrc, /\$cap = \$capOverride > 0 \? max\(1, min\(24, \$capOverride\)\) : vayuma_cm_heartbeat_cap\(\$corpusTotal, VAYUMA_HEARTBEAT_DAILY_CAP\)/,
    'run() only auto-scales when the caller did not set a cap');
  assert.match(heartbeatSrc, /\$report\['cap_source'\]/, 'the report says which cap applied');
});

test('re-running with the engine rows visible publishes nothing twice', { skip: phpAvailable ? false : 'no PHP runtime' }, () => {
  const out = runPhp(heartbeatProgram([tableStubs, fakeConn]) + `
    $GLOBALS['INSERTED'] = [];
    $conn = new FakeConn();
    $first = vayuma_cm_heartbeat_run($conn, ['daily_cap' => 6]);
    $conn->seen = $first['published'];
    $conn->circleTotals = [];
    $second = vayuma_cm_heartbeat_run($conn, ['force' => true, 'daily_cap' => 6]);
    echo json_encode(['one' => count($first['published']),
      'overlap' => array_values(array_intersect($first['published'], $second['published']))]);
  `);
  const r = JSON.parse(out);
  assert.ok(r.one >= 1);
  assert.deepEqual(r.overlap, [], 'already-live seed keys are never re-inserted');
});

test('a missing table degrades instead of throwing', { skip: phpAvailable ? false : 'no PHP runtime' }, () => {
  const out = runPhp(heartbeatProgram([tableStubs]) + `
    $GLOBALS['MISSING_TABLES'] = ['community_posts'];
    $conn = new class { function query(string $s) { throw new RuntimeException('no db'); } };
    echo json_encode(vayuma_cm_heartbeat_run($conn));
  `);
  assert.equal(JSON.parse(out).reason, 'migrate', 'reports the real problem: the schema is not there yet');
});

// ── media: the other half of "the image never loads" ──────────────────────────
test('a lost legacy photo renders a placeholder instead of a broken card', () => {
  assert.match(imageSrc, /if \(!is_file\(\$cmImgAbs\) \|\| !is_readable\(\$cmImgAbs\)\)/);
  assert.match(imageSrc, /vayuma_cm_media_ghost\(\(string\)\(\$_GET\['f'\] \?\? ''\)\)/);
  assert.match(imageSrc, /Content-Type: image\/svg\+xml/);
  assert.match(imageSrc, /Photo no longer available/);
  assert.match(imageSrc, /Cache-Control: public, max-age=86400/, 'the stand-in is cacheable so retries are cheap');
  assert.match(imageSrc, /EPHEMERAL filesystem/, 'the root cause is written where the fix lives');
});

test('the ghost only answers recognised legacy paths', { skip: phpAvailable ? false : 'no PHP runtime' }, () => {
  const out = runPhp('<?php\n' + extractFn(imageSrc, 'vayuma_cm_media_ghost') + `
    $a = vayuma_cm_media_ghost('/uploads/u/2026/12/' . str_repeat('a', 40) . '.webp');
    echo json_encode(['svg' => str_starts_with((string)$a, '<svg'), 'len' => strlen((string)$a),
      'label' => str_contains((string)$a, 'Photo no longer available'),
      'traversal' => vayuma_cm_media_ghost('/uploads/../../../etc/passwd'),
      'external' => vayuma_cm_media_ghost('https://evil.example/x.png'),
      'same' => vayuma_cm_media_ghost('uploads/u/2026/12/' . str_repeat('a', 40) . '.webp') === $a,
      'diff' => vayuma_cm_media_ghost('uploads/u/2026/12/' . str_repeat('b', 40) . '.webp') !== $a]);
  `);
  const r = JSON.parse(out);
  assert.equal(r.svg, true);
  assert.ok(r.len > 400);
  assert.equal(r.label, true);
  assert.equal(r.traversal, null, 'path traversal is still a 404');
  assert.equal(r.external, null, 'a remote URL is never turned into a placeholder');
  assert.equal(r.same, true, 'deterministic per file — no flicker between loads');
  assert.equal(r.diff, true, 'different posts get different tints');
});

// ── the two feed fixes that make existing content visible again ───────────────
test('the recycle cool-down scales with the unseen pool instead of a fixed month', () => {
  assert.match(feedSrc, /function vayuma_cf_recycle_hours\(int \$seenCount, int \$corpusCount\): int/);
  assert.match(feedSrc, /rv\.viewed_at < NOW\(\) - INTERVAL \{\$hours\} HOUR/, 'no fixed 30 DAY left in the recycle query');
  assert.match(feedSrc, /function vayuma_cf_refill\([^,]*\$conn, int \$pid, array \$haveIds, int \$need\): array/,
    'a refill path that ignores the view history entirely');
  assert.match(feedSrc, /\$posts = vayuma_cf_topup\(\$conn, \$pid, \$posts, \$take, \$circle\);/,
    'the archive/"new" lane tops up too — it used to return an empty list');
  assert.match(feedSrc, /VAYUMA_COMMUNITY_RECAP_HOURS/, 'ops can widen the floor without a code change');
  assert.match(feedSrc, /as long as\s*\n?\s*\* anything is published, the feed renders something/, 'the guarantee is stated in the file');
});

test('recycle_hours is bounded and never worse than the old behaviour', { skip: phpAvailable ? false : 'no PHP runtime' }, () => {
  const out = runPhp(heartbeatProgram([tableStubs]) + extractFn(feedSrc, 'vayuma_cf_recycle_hours') + `
    putenv('VAYUMA_COMMUNITY_RECAP_HOURS');
    $a = json_encode([
      'read_everything' => vayuma_cf_recycle_hours(40, 40),
      'nothing_read' => vayuma_cf_recycle_hours(0, 40),
      'half' => vayuma_cf_recycle_hours(20, 40),
      'empty_corpus' => vayuma_cf_recycle_hours(0, 0),
      'over_seen' => vayuma_cf_recycle_hours(9999, 40)]);
    putenv('VAYUMA_COMMUNITY_RECAP_HOURS=168');
    echo $a, "\\n", json_encode(['floor_override' => vayuma_cf_recycle_hours(40, 40)]);
  `);
  const [a, b] = out.trim().split('\n').map((l) => JSON.parse(l));
  assert.equal(a.read_everything, 24, 'a member who read everything sees it again tomorrow, not next month');
  assert.equal(a.nothing_read, 720, 'a member with a full unseen pool keeps the quiet month horizon');
  assert.equal(a.half, 360);
  assert.equal(a.over_seen, 24);
  assert.ok(a.empty_corpus >= 24 && a.empty_corpus <= 720, 'clamped to [24,720]');
  assert.equal(b.floor_override, 168, 'an operator-raised floor is honoured');
});

// ── wiring ────────────────────────────────────────────────────────────────────
test('ordinary feed traffic ticks the engine, and never 500s because of it', () => {
  const requireAt = feedApiSrc.indexOf("lib/community/heartbeat.php';");
  const fnAt = feedApiSrc.indexOf('function vayuma_cm_feed_heartbeat_tick(');
  assert.ok(requireAt > fnAt,
    'the DB-backed require lives inside the tick function, not at file scope — the CLI artifact harness runs before a database exists');
  assert.match(feedApiSrc, /require_once __DIR__ \. '\/\.\.\/\.\.\/lib\/community\/heartbeat\.php';/,
    'loaded inside the tick, after config/db.php exists — never at file scope');
  assert.match(feedApiSrc, /function vayuma_cm_feed_heartbeat_tick\(\$conn\): void/);
  assert.match(feedApiSrc, /if \(!empty\(\$GLOBALS\['VAYUMA_CM_SKIP_HEARTBEAT'\]\)\) return;/, 'tests and polls can opt out');
  assert.match(feedApiSrc, /if \(\$cursor === '' && \$queryFilter === '' && \$sinceTs === ''\n?\s*&& \(string\)\(\$_GET\['poll'\] \?\? ''\) !== '1' && \(string\)\(\$_GET\['include_posts'\] \?\? ''\) !== '1'\) \{/,
    'only a first-page feed read ticks — poll, search and pagination stay read-only');
  assert.match(feedApiSrc, /catch \(Throwable \$tickError\)/, 'a heartbeat failure cannot take the feed down');
});

test('the Admin Control Room shows liveness, not just source plumbing', () => {
  assert.match(dashboardSrc, /require_once __DIR__ \. '\/lib\/community\/heartbeat\.php';/);
  assert.match(dashboardSrc, /\$communityHeart = vayuma_cm_heartbeat_health\(\$conn\);/);
  assert.match(dashboardSrc, /class="ac-engine"/);
  assert.match(dashboardSrc, /Circles with no posts/);
  assert.match(dashboardSrc, /Publish due prompts now/);
  assert.match(dashboardSrc, /api\/admin\/community\/heartbeat\.php/);
  assert.match(dashboardSrc, /Optional enrichment only\. Community stays live from the feed engine above/,
    'the external sync button is reframed as optional instead of the lifeline');
  assert.match(dashboardSrc, /status\.textContent = 'Publishing the due community prompts…'/);
});

test('the operator path survives a TiDB-rejected statement and a long bio', () => {
  const deskSrc = extractFn(heartbeatSrc, 'vayuma_cm_heartbeat_desk_profile');
  assert.match(heartbeatSrc, /const VAYUMA_HEARTBEAT_DESK_BIO = '(?:(?!')[^])*';/,
    'the desk bio is a constant');
  const bioLen = (heartbeatSrc.match(/const VAYUMA_HEARTBEAT_DESK_BIO = '([^']*)'/) || ['', ''])[1].length;
  assert.ok(bioLen > 40 && bioLen <= 160, 'community_profiles.bio is VARCHAR(160): got ' + bioLen);
  assert.match(deskSrc, /mb_substr\(\$bio, 0, 157\)/, 'a longer bio is truncated rather than throwing Data Too Long');
  const runBody = extractFn(heartbeatSrc, 'vayuma_cm_heartbeat_run');
  assert.match(runBody, /INSERT IGNORE INTO community_heartbeat_state/,
    'the force path uses INSERT IGNORE — TiDB rejected the old ON DUPLICATE KEY UPDATE on the primary key');
  assert.ok(!runBody.includes('ON DUPLICATE KEY UPDATE lease_key = lease_key"'),
    'the statement that broke the admin button is gone (only the comment about it remains)');
  assert.ok(!heartbeatSrc.includes('ON DUPLICATE KEY UPDATE lease_key = lease_key"'),
    'no lease-row insert in the engine still writes to its own primary key');
  assert.match(runBody, /} catch \(Throwable \$stateError\) \{/, 'a state-row failure is recorded, not fatal');
  assert.match(runBody, /\$report\['errors'\]\[\$item\['seed_key'\]\] = \$rowError->getMessage\(\)/,
    'one rejected row cannot strand the rest of the page');
  const endpoint = adminHeartbeatSrc;
  assert.match(endpoint, /'detail' => \$error->getMessage\(\)/, 'the real database error reaches the operator');
  assert.match(endpoint, /'where' => basename\(\$error->getFile\(\)\)/, 'with the file and line');
});

test('health() reports a corpus number the operator can act on', () => {
  assert.match(healthSrc, /\$out\['corpus'\] = \(int\)\$out\['visible'\]/,
    'the corpus figure is what a member can actually be shown, not the raw row count');
  assert.match(healthSrc, /p\.seed_key NOT LIKE 'vf-%'/,
    'example field notes are excluded from the visible count');
  assert.match(healthSrc, /\$out\['example_rows'\]/,
    'hidden example rows are reported separately instead of inflating the KPI');
  assert.match(healthSrc, /\$out\['unseen_risk'\] = \$out\['corpus'\] < 15 \? 'critical'/,
    'repeat risk is derived from corpus vs one page of results, not left null');
  assert.match(dashboardSrc, /<dt>Repeat risk<\/dt>/, 'the Control Room actually shows it');
});

test('every Community admin endpoint is actually reachable from the browser', () => {
  // The defect that produced "the heartbeat could not run": api/.htaccess denies the whole
  // api/ tree, and api/admin/community/.htaccess re-grants only the names it lists. A new
  // endpoint missing from that list answers 403 HTML before PHP runs, so the JSON never
  // arrives and the operator is told the engine failed. This test keeps them in step.
  const dir = path.join(repo, 'vayuma', 'api/admin/community');
  const ht = fs.readFileSync(path.join(dir, '.htaccess'), 'utf8');
  const grant = (ht.match(/<FilesMatch "\^\(([^)]+)\)/) || [null, ''])[1].split('|');
  const files = fs.readdirSync(dir).filter((f) => f.endsWith('.php')).map((f) => f.replace(/\.php$/, ''));
  for (const name of files) {
    assert.ok(grant.includes(name), `api/admin/community/${name}.php is not in the .htaccess FilesMatch allowlist`);
  }
  assert.deepEqual(files.sort(), ['health', 'heartbeat', 'review_source', 'trigger_ingest']);
});

test('both new admin endpoints gate correctly and never blame the session for a server fault', () => {
  for (const file of ['heartbeat', 'health']) {
    const src = read(`api/admin/community/${file}.php`);
    assert.match(src, /require_once __DIR__ \. '\/\.\.\/\.\.\/\.\.\/includes\/account_admin\.php';/,
      file + ' loads the gate predicate it calls (the trigger_ingest bug, never again)');
    assert.match(src, /if \(!function_exists\('vayuma_admin_panel_access'\)\)/);
    assert.match(src, /http_response_code\(500\)/);
    assert.match(src, /vayuma_community_ingest_notice\(/, 'operator text comes from the shared dictionary');
  }
  const hb = read('api/admin/community/heartbeat.php');
  assert.match(hb, /REQUEST_METHOD.*!== 'POST'/, 'writes are POST-only');
  assert.match(hb, /vayuma_csrf_valid\(\)/, 'CSRF enforced');
});

test('the state table ships as a migration as well as being self-created', () => {
  const sql = fs.readFileSync(path.join(repo, 'staging/sql/22_community_heartbeat.sql'), 'utf8');
  assert.match(sql, /CREATE TABLE IF NOT EXISTS community_heartbeat_state/);
  assert.match(sql, /INSERT INTO community_heartbeat_state/);
  assert.match(sql, /hb:<prompt-key>:<YYYY-MM>/, 'the key format is documented where an operator reads it');
  assert.match(sql, /DELETE FROM community_posts WHERE seed_key LIKE 'hb:%'/, 'a documented way to remove engine output');
});

// ── small-corpus feed mode (Feed.php) ─────────────────────────────────────────
const feedWiringSrc = extractFn(feedSrc, 'vayuma_cf_foryou');

test('a young community is not run through the 50k-post shuffle engine', () => {
  assert.match(feedSrc, /const VAYUMA_CF_SMALL_CORPUS = 200;/, 'the threshold is a named constant');
  assert.match(feedWiringSrc, /if \(vayuma_cf_visible_corpus\(\$conn, \$pid\) < VAYUMA_CF_SMALL_CORPUS\) \{/,
    'For You checks the feed-visible corpus before any bucket/quota work');
  assert.match(feedWiringSrc, /\$small = vayuma_cf_small_page\(\$conn, \$pid, \$limit, \$page, array_keys\(\$snap\['muted'\]\), \$screen\);/,
    'the fast path still respects muted circles and the screen key');
  assert.match(feedWiringSrc, /catch \(Throwable \$smallError\) \{/,
    'the fast path can never take the feed down — it falls back to the lanes');
  const smallSrc = extractFn(feedSrc, 'vayuma_cf_small_page');
  // "OFFSET" may appear in prose comments; what matters is that no query uses it.
  assert.ok(!/LIMIT[^\n]*\bOFFSET\b/i.test(smallSrc) && !/\bOFFSET\s+\$/i.test(smallSrc),
    'no SQL OFFSET: pages are sliced in PHP from a bounded scan, per the archive rules');
  assert.match(smallSrc, /vayuma_cf_seed_unique_filter\('p'\)/, 'example field notes stay hidden');
  assert.match(smallSrc, /p\.valid_until IS NULL OR p\.valid_until >= CURDATE\(\)/, 'expired alerts are not resurrected');
  assert.match(smallSrc, /community_hidden_posts/, 'a post the viewer hid stays hidden');
  assert.match(smallSrc, /community_blocks WHERE blocker_id = \{\$p\}/, 'a blocked author stays blocked');
});

test('small-corpus paging returns the whole visible corpus, seen content demoted', { skip: phpAvailable ? false : 'no PHP runtime' }, () => {
  const body = `<?php
error_reporting(E_ALL);
const VAYUMA_CF_SMALL_CORPUS = 200; // mirrors Feed.php
${extractFn(feedSrc, 'vayuma_cf_small_page')}
$GLOBALS['SQL'] = [];
function vayuma_cm_table_exists($conn, string $name): bool { return $name === 'community_post_views'; }
function vayuma_cf_seed_unique_filter(string $alias = 'p'): string { return " AND $alias.demo_filter = 1"; }
function vayuma_cf_hydrate_cols($conn, int $pid): string { return 'p.id, p.created_at'; }
function vayuma_cm_circle_maps($conn): array { return [['maize' => 'Maize'], ['maize' => '#fff']]; }
function vayuma_cm_post_object(array $row, array $n, array $a): array {
  return ['id' => $row['id'], 'recap' => !empty($row['is_recap'])];
}
function vayuma_cf_cursor_encode(array $c): string { return 'cur:' . $c['n']; }
class FakeRes { private array $rows; private int $i = 0;
  function __construct(array $r) { $this->rows = $r; }
  function fetch_assoc() { return $this->rows[$this->i++] ?? null; } }
class FakeConn {
  public array $rows = [];
  function query($sql) { $GLOBALS['SQL'][] = $sql; return new FakeRes($this->rows); } }
function page_of(int $limit, int $page): array {
  $conn = new FakeConn();
  // Scripted in the order a database answering
  // "ORDER BY seen_n ASC, p.created_at DESC, p.id DESC" would return: ids 1..10
  // unseen and newest, ids 11..20 already read, so the demotion is visible in the page.
  for ($i = 1; $i <= 20; $i++) {
    $conn->rows[] = ['id' => $i,
      'created_at' => '2026-12-' . str_pad((string)(28 - $i), 2, '0', STR_PAD_LEFT) . ' 00:00:00',
      'seen_n' => $i > 10 ? 1 : 0];
  }
  return vayuma_cf_small_page($conn, 7, $limit, $page, ['pests'], 'foryou');
}
$p0 = page_of(12, 0); $p1 = page_of(12, 1); $p9 = page_of(12, 9);
echo json_encode([
  'n0' => count($p0['posts']), 'ids0' => array_column($p0['posts'], 'id'),
  'recap0' => array_column($p0['posts'], 'recap'),
  'next0' => $p0['next_cursor'], 'n1' => count($p1['posts']), 'first1' => $p1['posts'][0]['id'] ?? null,
  'n9' => count($p9['posts']), 'next9' => $p9['next_cursor'],
  'muted' => strpos($GLOBALS['SQL'][0], "p.circle_slug NOT IN ('pests')") !== false,
  'seenJoin' => strpos($GLOBALS['SQL'][0], 'community_post_views sv') !== false,
  'order' => strpos($GLOBALS['SQL'][0], 'ORDER BY seen_n ASC, p.created_at DESC, p.id DESC') !== false,
]);
`;
  const r = JSON.parse(runPhp(body));
  assert.equal(r.n0, 12, 'a full page is returned, not a bucket remainder');
  assert.deepEqual(r.ids0, [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12], 'the page is filled from the corpus, not from one shuffle bucket');
  assert.deepEqual(r.ids0.slice(0, 10), [1, 2, 3, 4, 5, 6, 7, 8, 9, 10], 'unseen content leads the page');
  assert.deepEqual(r.recap0.slice(0, 2), [false, false], 'unseen rows are not labelled');
  assert.equal(r.recap0[r.n0 - 1], true, 'a demoted already-read row is labelled honestly');
  assert.equal(r.next0, 'cur:1', 'the cursor advances the page counter');
  assert.equal(r.n1, 8, 'the tail of the corpus is reachable on page two');
  assert.equal(r.n9, 0, 'past the end the page is empty');
  assert.equal(r.next9, '', 'and no cursor is offered');
  assert.equal(r.muted, true, 'muted circles are excluded in SQL');
  assert.equal(r.seenJoin, true, 'view history demotes rather than deletes');
  assert.equal(r.order, true, 'ordering is unseen-first, then newest');
});
