'use strict';
/*
 * Setup progress must be TRUE (Phase D, 2026-12-22).
 *
 * Four different numbers used to answer "how far along is this farmer?":
 *   - setup_wizard.php            3 steps (and it is what the gate redirects to)
 *   - farm_setup.php              5 steps, writing its own ledger
 *   - lib/farmer_dashboard.php    4 steps: location / any crop / planting date / M-Pesa
 *   - lib/notification_center.php 5 steps again, with yet other names
 * Only one of them decided anything: the six-condition gate in
 * includes/setup_lifecycle.php. The visible strip counted two things the gate
 * ignores (planting date, payout phone) and never mentioned four things it
 * requires (farm size, unit, land tenure, agronomic consent) — so the dashboard
 * could print "4/4 · 100%" for a farmer it was about to redirect to setup.
 *
 * includes/setup_requirements.php now defines the requirements once. The gate,
 * the strip, the wizard rail and the reminders all read it, and these tests run
 * the real PHP (bin/php) against fake mysqli rows rather than comparing source
 * text, so a future edit that re-forks the logic fails here.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const repo = path.resolve(__dirname, '..');
const read = (rel) => fs.readFileSync(path.join(repo, 'vayuma', rel), 'utf8');
const phpBin = path.join(repo, 'bin', process.platform === 'win32' ? 'php.exe' : 'php');

const appDir = path.join(repo, 'vayuma');

/** Run a PHP script with a JSON payload on stdin; parse JSON back out. */
function runPhp(script, payload) {
  const res = spawnSync(phpBin, ['-d', 'auto_prepend_file=', '-r', script], {
    input: payload === undefined ? '' : JSON.stringify(payload),
    encoding: 'utf8',
    maxBuffer: 32 * 1024 * 1024,
    env: { ...process.env, VAYUMA_APP: appDir },
  });
  if (res.status !== 0) {
    assert.fail(`php exited ${res.status}\n${res.stderr || ''}\n${res.stdout || ''}`);
  }
  if (res.stderr && /Warning|Fatal|Deprecated|Parse error/.test(res.stderr)) {
    assert.fail(`php emitted a diagnostic:\n${res.stderr}`);
  }
  return JSON.parse(res.stdout);
}

/* The bootstrap shared by every probe here. */
const BOOT = `
error_reporting(E_ALL); ini_set('display_errors','1');
$V = getenv('VAYUMA_APP') . '/';
require_once $V . 'includes/setup_requirements.php';
require_once $V . 'includes/setup_lifecycle.php';   // also loads the gate
require_once $V . 'lib/farmer_dashboard.php';
function j($d) { echo json_encode($d); exit; }
class FR { public function __construct(private array $r) {}
  public function fetch_assoc(){ return $this->r ? array_shift($this->r) : null; }
  public function fetch_all(int $m=0){ return $this->r; } }
class FS { public int $affected_rows = 1; public string $sql=''; public array $map=[]; private array $rows=[];
  public function bind_param(string $t, mixed &...$v): bool { return true; }
  public function execute(): bool { $this->rows=[];
    foreach ($this->map as $needle => $rows) { if (str_contains($this->sql,$needle)) { $this->rows=$rows; break; } }
    return true; }
  public function get_result(){ return new FR($this->rows); }
  public function close(): bool { return true; } }
class FC { public array $map=[]; public array $log=[]; public bool $die=false;
  public function __construct(array $map=[], bool $die=false){ $this->map=$map; $this->die=$die; }
  public function prepare(string $sql){ $this->log[]=preg_replace('/\\s+/',' ',substr($sql,0,70));
    if ($this->die) throw new RuntimeException('db down');
    $s=new FS(); $s->sql=$sql; $s->map=$this->map; return $s; } }
function fixtures($over = []) {
  return [
    'FROM farmer_intelligence_profiles' => $over['profile'] ?? [],
    // needle order matters: FStmt::execute() takes the FIRST match, so specific
    // queries must precede the broad 'FROM farms f' projection below.
    'SELECT farm_name FROM farms' => $over['farmname'] ?? [['farm_name' => 'Kamiti']],
    'SELECT id FROM farms' => $over['farmids'] ?? [['id' => 7]],
    'FROM farms f' => $over['flags'] ?? [array_merge([
      'farm_id'=>7,'farm_name'=>'Kamiti','farm_size'=>'2','farm_size_unit'=>'acres','land_tenure'=>'Owned',
      'has_location'=>1,'has_gps'=>0,'has_primary'=>1,'consent_at'=>'2026-12-20 08:00:00','ai_prefs'=>0,
      'user_phone'=>'','setup_current_step'=>2,'setup_completed_at'=>null,'experience_level'=>'beginner',
      'preferred_language'=>'sw','daily_reminder_time'=>'06:00:00','timezone'=>'Africa/Nairobi'],
      $over['row'] ?? [])],
  ];
}
`;

const boot = (body) => BOOT + body;

/* ------------------------------------------------------------------ model */

test('the requirement model is the gate: 6 essentials, 3 optional, counted honestly', () => {
  const out = runPhp(boot(`
    $defs = vayuma_setup_requirement_defs();
    // The farmer from the bug report: everything saved except agronomic consent.
    $conn = new FC(fixtures(['row' => ['consent_at' => null]]));
    $r = vayuma_setup_requirements($conn, 42, 0, 'en');
    j([
      'tiers' => array_count_values(array_column($defs, 'tier')),
      // $defs is keyed BY requirement key; the def rows themselves carry no 'key' field.
      'required_keys' => array_values(array_keys(array_filter($defs, fn($d) => $d['tier'] === 'required'))),
      'tenure_in_defs' => array_key_exists('tenure', $defs),
      'done' => $r['done'], 'total' => $r['total'], 'pct' => $r['pct'], 'open' => $r['open'],
      'next' => $r['next'] ? $r['next']['key'] : null,
      'step' => $r['wizard_step'], 'completed' => $r['completed_at'],
      'person' => [$r['experience'], $r['language'], $r['reminder_time'], $r['timezone']],
    ]);
  `));
  assert.equal(out.tiers.required, 6, 'six required requirements — land tenure was dropped on 2026-12-22');
  assert.equal(out.tiers.recommended, 3, 'payout/gps/ai_prefs stay optional');
  assert.deepEqual(out.required_keys, ['name', 'size', 'unit', 'location', 'enterprise', 'consent']);
  assert.equal(out.total, 6, 'the strip counts the gate, not a guess');
  assert.equal(out.done, 5, 'consent missing here');
  assert.equal(out.pct, 83);
  assert.equal(out.tenure_in_defs, false, 'land tenure is no longer asked (2026-12-22)');
  assert.equal(out.next, 'consent', 'the real blocker is named');
  assert.equal(out.step, 3, 'and it maps to wizard step 3');
  assert.deepEqual(out.person, ['beginner', 'sw', '06:00:00', 'Africa/Nairobi'],
    'the engine signals ride along with progress');
});

test('gate and progress can never disagree (every requirement combination)', () => {
  const out = runPhp(boot(`
    $keys = vayuma_setup_required_keys();
    $rows = [];
    // 2^6 = every possible combination of the six essentials
    for ($m = 0; $m < 64; $m++) {
      $flags = [];
      foreach ($keys as $i => $k) $flags[$k] = (bool)(($m >> $i) & 1);
      $conn = new FC(fixtures(['row' => [
        'farm_name' => $flags['name'] ? 'Kamiti' : '',
        'farm_size' => $flags['size'] ? '2' : '0',
        'farm_size_unit' => $flags['unit'] ? 'acres' : '',
        // land_tenure is fixed 'Owned' here on purpose: the 2^6 sweep proves the gate
        // ignores it, and an empty value must not change any outcome either.
        'land_tenure' => 'Owned',
        'has_location' => $flags['location'] ? 1 : 0,
        'has_primary' => $flags['enterprise'] ? 1 : 0,
        'consent_at' => $flags['consent'] ? '2026-12-20 08:00:00' : null,
      ]]));
      $r = vayuma_setup_requirements($conn, 42, 7, 'en');
      $state = vayuma_fd_setup_state(['requirements' => $r, 'crops' => [], 'farm_id' => 7], 'en');
      $gate = vayuma_setup_gate_satisfied(vayuma_setup_eval_flags($r['flags'] + [
        'farm_name' => $flags['name'] ? 'Kamiti' : '', 'farm_size' => $flags['size'] ? '2' : '0',
        'farm_size_unit' => $flags['unit'] ? 'acres' : '', 'land_tenure' => 'Owned',
        'has_location' => $flags['location'] ? 1 : 0, 'has_primary' => $flags['enterprise'] ? 1 : 0,
        'consent_at' => $flags['consent'] ? 'x' : null]));
      // The strip must be "closed" (open=false) exactly when the gate is satisfied.
      if ($state['open'] === $gate) $rows[] = "mask $m: strip says open=" . var_export($state['open'], true)
        . ' but gate=' . var_export($gate, true);
      if ($state['done'] !== array_sum(array_map(fn($f) => $f ? 1 : 0, $flags))) $rows[] = "mask $m: count drift";
    }
    j(['bad' => $rows]);
  `));
  assert.deepEqual(out.bad, [], 'progress and the completion gate agree on all 64 states');
});

test('the old strip lied: size, unit and consent are now visible', () => {
  const out = runPhp(boot(`
    // Exactly the farmer the old 4-step strip reported as 4/4 · 100%.
    $conn = new FC(fixtures(['row' => [
      'farm_size' => null, 'farm_size_unit' => '', 'land_tenure' => '', 'consent_at' => null,
      'user_phone' => '0712345678',
    ]]));
    $r = vayuma_setup_requirements($conn, 42, 7, 'en');
    $now = vayuma_fd_setup_state(['requirements' => $r, 'farm_id' => 7, 'location' => true,
      'crops' => [['id'=>11,'crop_name'=>'Maize','crop_category'=>'crop','is_primary'=>1,'planting_date'=>'2026-10-01']],
      'payout' => true], 'en');
    $old = vayuma_fd_setup_state(['location' => true,
      'crops' => [['id'=>11,'crop_name'=>'Maize','crop_category'=>'crop','is_primary'=>1,'planting_date'=>'2026-10-01']],
      'farm_id' => 7, 'payout' => true], 'en');
    j(['now' => [$now['done'], $now['total']], 'old' => [$old['done'], $old['total']],
        'open' => $now['open'], 'next' => $now['active']['key'] ?? null,
        'gate' => vayuma_setup_gate_satisfied($r['flags'])]);
  `));
  assert.deepEqual(out.old, [4, 4], 'the legacy derivation still reports 4/4 for this farmer');
  assert.deepEqual(out.now, [3, 6], 'the accurate model reports 3/6 — the gate would refuse them');
  assert.equal(out.gate, false, 'and the gate does refuse');
  assert.equal(out.open, true);
  assert.equal(out.next, 'size', 'the next step offered is a real blocker');
});

test('payout and GPS are no longer counted as setup completion', () => {
  const out = runPhp(boot(`
    $conn = new FC(fixtures(['row' => ['user_phone' => '0712345678', 'has_gps' => 1, 'ai_prefs' => 2, 'consent_at' => null]]));
    $r = vayuma_setup_requirements($conn, 42, 7, 'en');
    $s = vayuma_fd_setup_state(['requirements' => $r, 'farm_id' => 7], 'en');
    j(['keys' => array_column($s['steps'], 'key'),
       'done' => $s['done'], 'total' => $s['total'],
       'recommended' => array_map(fn($i) => $i['key'] . ':' . ($i['done'] ? 1 : 0), $r['recommended']),
       'secondary' => $s['secondary']]);
  `));
  assert.ok(!out.keys.includes('payout'), 'payout is not a setup step any more');
  assert.ok(!out.keys.includes('gps'));
  assert.deepEqual(out.recommended, ['gps:1', 'payout:1', 'ai_prefs:1']);
  assert.equal(out.done, 5, 'consent is the only thing missing; optionals add nothing');
});

test('a brand-new farmer is pointed at the single journey, not at two wizards', () => {
  const out = runPhp(boot(`
    $conn = new FC(fixtures(['profile' => [], 'farmids' => [], 'flags' => []]));
    $r = vayuma_setup_requirements($conn, 42, 0, 'en');
    $s = vayuma_fd_setup_state(['requirements' => $r, 'farm_id' => 0, 'location' => false, 'crops' => [], 'payout' => false], 'en');
    $html = vayuma_fd_render_setup($s, 'en');
    j(['step' => $s['active']['href'] ?? null, 'done' => $s['done'], 'total' => $s['total'],
       'count' => preg_match('/(\\d+\\/\\d+ · \\d+%)/', $html, $m) ? $m[1] : null,
       'primary' => $s['primary']['href'] ?? null]);
  `));
  assert.equal(out.done, 0);
  assert.equal(out.total, 6);
  assert.equal(out.count, '0/6 · 0%');
  for (const href of [out.step, out.primary]) {
    assert.ok(String(href).startsWith('setup_wizard.php?step='), `funnel goes to the wizard: ${href}`);
    assert.ok(!String(href).includes('farm_setup.php'), 'no second wizard in the funnel');
  }
});

test('a database fault is never shown as "start your setup from zero"', () => {
  const out = runPhp(boot(`
    $conn = new FC([], true);            // every prepare() throws
    j(['model' => vayuma_setup_requirements($conn, 42, 0, 'en')]);
  `));
  assert.equal(out.model, null, 'unreadable state returns null; callers render nothing');
  const strip = read('includes/setup_progress.php');
  assert.ok(strip.includes('vayuma_setup_requirements('), 'the shared strip reads the model');
  assert.ok(/catch \(Throwable \$e\)[\s\S]*return '';/.test(strip), 'and fails silently, not loudly');
});

/* ----------------------------------------------------------- legacy flow */

test('farm_setup.php hands the journey to the wizard — and knows when not to', () => {
  const out = runPhp(boot(`
    $gate = ['setup_completed_at' => null, 'setup_current_step' => 2, 'primary_farm_id' => 7];
    $done = ['setup_completed_at' => '2026-12-22 10:00:00', 'setup_current_step' => 3, 'primary_farm_id' => 7];
    $cases = [
      ['name'=>'identity',      'get'=>['step'=>'identity'], 'method'=>'GET', 'gate'=>$gate, 'ready'=>true, 'farm'=>7],
      ['name'=>'location',      'get'=>['step'=>'location'], 'method'=>'GET', 'gate'=>$gate, 'ready'=>true, 'farm'=>7],
      ['name'=>'baseline',      'get'=>['step'=>'baseline'], 'method'=>'GET', 'gate'=>$gate, 'ready'=>true, 'farm'=>7],
      ['name'=>'review',        'get'=>['step'=>'review'],   'method'=>'GET', 'gate'=>$gate, 'ready'=>true, 'farm'=>7],
      ['name'=>'crop',          'get'=>['step'=>'crop'],     'method'=>'GET', 'gate'=>$gate, 'ready'=>true, 'farm'=>7],
      ['name'=>'bare',          'get'=>[],                   'method'=>'GET', 'gate'=>$gate, 'ready'=>true, 'farm'=>7],
      ['name'=>'add_farm',      'get'=>['step'=>'identity','intent'=>'new'], 'method'=>'GET', 'gate'=>$gate, 'ready'=>true, 'farm'=>7],
      ['name'=>'post_save',     'get'=>['step'=>'baseline'], 'method'=>'POST', 'gate'=>$gate, 'ready'=>true, 'farm'=>7],
      ['name'=>'no_sync_tables','get'=>['step'=>'identity'], 'method'=>'GET', 'gate'=>$gate, 'ready'=>false, 'farm'=>7],
      ['name'=>'done_identity', 'get'=>['step'=>'identity'], 'method'=>'GET', 'gate'=>$done, 'ready'=>true, 'farm'=>7],
      ['name'=>'done_review',   'get'=>['step'=>'review'],   'method'=>'GET', 'gate'=>$done, 'ready'=>true, 'farm'=>7],
      ['name'=>'done_no_farm',  'get'=>['step'=>'review'],   'method'=>'GET', 'gate'=>$done, 'ready'=>true, 'farm'=>0],
      ['name'=>'nofarm',        'get'=>['step'=>'baseline'], 'method'=>'GET', 'gate'=>$gate, 'ready'=>true, 'farm'=>0],
    ];
    j(array_map(static fn($c) => [
      'name' => $c['name'],
      'q' => $c['method'] . ' ' . http_build_query($c['get']),
      'to' => ($r = vayuma_setup_legacy_route($c['get'], $c['method'], $c['gate'], $c['ready'], $c['farm'])) ? $r['href'] : null,
      'reason' => $r ? $r['reason'] : null,
    ], $cases));
  `));
  const byName = Object.fromEntries(out.map((c) => [c.name, c]));
  const to = (n) => byName[n] ? byName[n].to : '<<missing case ' + n + '>>';
  assert.equal(to('identity'), 'setup_wizard.php?step=1');
  assert.equal(to('location'), 'setup_wizard.php?step=1');
  assert.equal(to('baseline'), 'setup_wizard.php?step=2');
  assert.equal(to('crop'), 'setup_wizard.php?step=2', 'next-step deep link still resolves');
  assert.equal(to('review'), 'setup_wizard.php?step=3', 'the abandoned "done" value never escapes as a URL');
  assert.equal(to('bare'), null, 'bare farm_setup.php keeps its welcome page (farm list)');
  assert.equal(to('nofarm'), 'setup_wizard.php?step=1', 'no farm yet -> the wizard creates it');

  // The three traps that would break the product if "one journey" were naive:
  assert.equal(to('add_farm'), null,
    'adding a SECOND farm must not enter the wizard, which edits the primary farm');
  assert.equal(to('post_save'), null, 'POST bodies are not moved by a GET redirect');
  // Un-migrated host: the wizard bounces back to farm_setup.php, so we must not bounce there.
  assert.equal(to('no_sync_tables'), null, 'rendered, not redirected');
  assert.equal(byName.no_sync_tables.to, null);
  assert.equal(byName.no_sync_tables.reason, null, 'no bounce: the wizard would bounce straight back');
  assert.equal(byName.identity.reason, 'single_journey', 'the funnel is explicit about itself');
});

test('the completed farmer who returns to farm_setup.php gets an editor, not a wall', () => {
  const out = runPhp(boot(`
    $done = ['setup_completed_at' => '2026-12-22 10:00:00', 'setup_current_step' => 3, 'primary_farm_id' => 7];
    j([
      'identity' => vayuma_setup_legacy_route(['step'=>'identity'], 'GET', $done, true, 7)['href'],
      'location' => vayuma_setup_legacy_route(['step'=>'location'], 'GET', $done, true, 7)['href'],
      'baseline' => vayuma_setup_legacy_route(['step'=>'baseline'], 'GET', $done, true, 7)['href'],
      'review_nofarm' => vayuma_setup_legacy_route(['step'=>'review'], 'GET', $done, true, 0)['href'],
    ]);
  `));
  assert.equal(out.identity, 'farm_edit.php?id=7');
  assert.equal(out.location, 'farm_edit.php?id=7');
  assert.equal(out.baseline, 'crops_enterprises.php?farm_id=7');
  assert.equal(out.review_nofarm, 'my_farms.php');
});

test('intent=new survives every legacy save redirect', () => {
  // farm_setup.php refuses to redirect when intent=new, but the flag is only
  // useful if the POST handler still sends the farmer back to the legacy flow.
  const save = read('auth/save_farm_step.php');
  assert.ok(save.includes("function farm_setup_return(string $step, int $farmId = 0, string $suffix = '')"),
    'one redirect builder for the legacy flow');
  assert.ok(save.includes("if ($intent === 'new' || $intent === 'new_farm') $href .= '&intent=new';"),
    'intent survives POST -> redirect under BOTH spellings (links say new, the form posts new_farm)');
  const builder = save.slice(save.indexOf('function farm_setup_return'), save.indexOf('function farm_setup_fail'));
  assert.equal((builder.match(/farm_setup\.php\?step=/g) || []).length, 1, 'the URL is built in exactly one place');
  // Every journey redirect must go through it; a stray literal would lose intent.
  const strays = (save.match(/header\('Location: \.\.\/farm_setup\.php\?step=/g) || []).length;
  assert.equal(strays, 0, `no hand-built farm_setup redirects remain (found ${strays})`);
  assert.ok(read('farm_setup.php').includes('<input type="hidden" name="intent" value="new_farm"'),
    'the add-a-farm form carries the flag into the POST');
});

/* ------------------------------------------------------- wizard + engine */

test('the wizard persists the three engine signals in the completion transaction', () => {
  const w = read('setup_wizard.php');
  const step2 = w.slice(w.indexOf("/* ---- Step 2:"), w.indexOf("/* ---- Step 3:"));
  for (const col of ['experience_level', 'preferred_language', 'daily_reminder_time', 'timezone']) {
    assert.ok(step2.includes(col), `step 2 writes ${col}`);
  }
  assert.ok(step2.includes('ON DUPLICATE KEY UPDATE'), 'upsert, so a retry cannot orphan the row');
  assert.ok(step2.includes("if (!$conn->commit())"), 'inside the same transaction as the enterprise');
  assert.ok(step2.includes('([01]\\d|2[0-3]):[0-5]\\d') || step2.includes('[0-5]\\d'),
    'reminder time is validated as a clock time, not free text');
  assert.ok(step2.includes("in_array($language, ['en', 'sw'], true)"), 'advice language is a closed set');
  const rail = w.slice(w.indexOf('<nav class="sw-steps"'), w.indexOf('</nav>', w.indexOf('<nav class="sw-steps"')));
  assert.ok(rail.includes('$stepDone($i)'), 'the rail is driven by saved data, not by URL position');
});

test('the completion notice is personalised and deduped', () => {
  const out = runPhp(boot(`
    $map = fixtures(['row' => ['consent_at' => '2026-12-20 08:00:00', 'user_phone' => '']]);
    $en = vayuma_setup_completion_copy(new FC($map), 42, 7, 'en');
    $sw = vayuma_setup_completion_copy(new FC($map), 42, 7, 'sw');
    // fully-complete farmer: no optional detail left, so the copy must change
    $all = vayuma_setup_completion_copy(new FC(fixtures(['row' => ['consent_at' => 'x', 'user_phone' => '0712',
      'has_gps' => 1, 'ai_prefs' => 1]])), 42, 7, 'en');
    j(['en' => $en, 'sw' => $sw, 'all' => $all]);
  `));
  assert.match(out.en.title, /Farm setup complete/);
  assert.match(out.en.body, /Kamiti/, 'names their farm');
  assert.match(out.sw.body, /Kamiti/);
  assert.notEqual(out.en.body, out.sw.body, 'localised, not one hardcoded string');
  assert.notEqual(out.all.body, out.en.body, 'a farmer with nothing left to add gets different copy');
  assert.match(out.en.body, /To sharpen|now active|advice/, 'says what happens next, not just thanks');
  const lifecycle = read('includes/setup_lifecycle.php');
  assert.ok(lifecycle.includes("'nc_setup_complete:' . $userId . ':' . $farmId"),
    'deduped per farm, so re-running completion cannot spam the inbox');
  assert.ok(lifecycle.includes('catch (Throwable $notifyFailed)'),
    'a notification failure never rolls back a valid setup');
});

test('reminder labels exist in both languages for every requirement', () => {
  const out = runPhp(boot(`
    $translations = []; include $V . 'includes/lang_notifications.php';
    $notif = $translations;
    $translations = []; include $V . 'includes/lang_setup.php';
    $setup = $translations;
    $missing = [];
    foreach (array_keys(vayuma_setup_requirement_defs()) as $k) {
      foreach (['en','sw'] as $L) {
        if (empty($notif[$L]['nc_setup_' . $k . '_title'])) $missing[] = 'nc_setup_' . $k . '_title/' . $L;
        if (empty($notif[$L]['nc_setup_' . $k . '_body']))  $missing[] = 'nc_setup_' . $k . '_body/' . $L;
      }
    }
    j(['missing' => $missing, 'defs' => array_keys(vayuma_setup_requirement_defs())]);
  `));
  assert.deepEqual(out.missing, [], 'every step the tick can push has copy in EN and SW');
});

/* ------------------------------------------------------ one journey links */

test('no page sends a farmer to two different setup wizards', () => {
  const journeyLinks = {
    'farmer_dashboard.php': ['setup_wizard.php?step=1'],
    'my_farms.php': ['setup_wizard.php?step=1'],
    'crops_enterprises.php': ['setup_wizard.php?step=1'],
    'profile.php': ['setup_wizard.php?step=1'],
    'lib/next_steps.php': ['setup_wizard.php?step=1'],
    'lib/next_steps_rules.php': ['setup_wizard.php?step=1', 'setup_wizard.php?step=2'],
    // the consent CTA builds its step from the farm id, so assert the prefix
    'includes/farm_workspace.php': ["setup_wizard.php?step=' . ($farmId ? '3' : '1')"],
  };
  for (const [file, needles] of Object.entries(journeyLinks)) {
    const src = read(file);
    for (const needle of needles) {
      assert.ok(src.includes(needle), `${file} links to ${needle}`);
    }
  }
  // What must remain on the legacy page, and why.
  for (const file of ['my_farms.php', 'profile.php', 'lib/next_steps_rules.php', 'lib/farmer_dashboard.php']) {
    assert.ok(read(file).includes('farm_setup.php?step=identity&intent=new'),
      `${file} keeps add-another-farm on the flow that can create a farm`);
  }
  const gate = read('farmer_dashboard.php');
  assert.ok(gate.includes("header('Location: setup_wizard.php?step='"), 'the gate itself routes to the wizard');
});
