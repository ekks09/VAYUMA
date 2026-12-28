// Crop stage → Intelligence Engine, stage picker, notification cadence and
// the recommendation-page follow-ups. Static asserts run everywhere; the
// PHP-backed mapping check runs where a php binary is on PATH.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const app = path.join(__dirname, '../vayuma');
const read = (p) => fs.readFileSync(path.join(app, p), 'utf8');

test('farm_crops rows carry the farmer-confirmed stage, with a missing-column fallback', () => {
  const ws = read('includes/farm_workspace.php');
  assert.match(ws, /current_stage, stage_updated_at/, 'current_stage selected');
  assert.match(ws, /vayuma_crop_stage_lock_select\(\$conn\)/, 'lock column read only once the migration has added it');
  assert.doesNotMatch(ws, /'created_at' \. \$tail/, 'no legacy fallback that drops the stage columns');
});

test('Intelligence Engine reads the manual stage before the date-derived stage', () => {
  const fi = read('lib/farm_intelligence.php');
  assert.match(fi, /function vayuma_intel_manual_stage_code\(/, 'mapping helper exists');
  const bucket = fi.slice(fi.indexOf('function vayuma_intel_stage_bucket('));
  const manualAt = bucket.indexOf('vayuma_intel_manual_stage_code(');
  const dateAt = bucket.indexOf('vayuma_agro_crop_stage(');
  assert.ok(manualAt > 0 && dateAt > manualAt, 'manual stage consulted before date fallback');
  for (const key of ['land_prep', 'planting', 'emergence', 'vegetative', 'flowering', 'grain_fill', 'harvest', 'post_harvest']) {
    assert.ok(fi.includes(`'${key}' =>`), `maps ${key}`);
  }
});

test('Crops offers a stage picker that saves through set_stage with ownership checks', () => {
  const crops = read('crops_enterprises.php');
  assert.match(crops, /name="action" value="set_stage"/, 'picker posts set_stage');
  assert.match(crops, /foreach \((vayuma_fh_stages\(\)|\$entCropStages) as \$stageOpt\)/, 'offers all 8 stages');
  const upd = read('auth/update_farm_crops.php');
  const at = upd.indexOf("if ($action === 'set_stage')");
  assert.ok(at > 0, 'set_stage handler exists');
  const handler = upd.slice(at, upd.indexOf("if ($action === 'update_season')", at));
  assert.match(handler, /vayuma_crop_stage_set\(/, 'handler delegates to the shared service');
  const svc = read('lib/crop_stage_service.php');
  assert.match(svc, /vayuma_crop_stage_allowed_keys\(/, 'service validates against the allowed keys');
  assert.match(svc, /in_array\(\$stage, vayuma_crop_stage_allowed_keys\(\$crop\), true\)|in_array\(\$stage, \$allowed, true\)/, 'stage must be an allowed key');
  assert.match(svc, /f\.user_id = \? AND f\.status = 'active'/, 'ownership and active farm enforced in the service');
  assert.match(svc, /UPDATE farm_crops SET current_stage = \?, stage_updated_at = NOW\(\)/, 'persists stage in the service');
});

test('notifications: cap always applies (default 4), Nairobi day, quiet hours in Nairobi time', () => {
  const nf = read('lib/farm_notifications.php');
  assert.match(nf, /function vayuma_notification_daily_cap\(\): int\s*\{\s*return 4;/, 'platform cap is 4');
  assert.match(nf, /if \(\$maxPerDay < 1\) \$maxPerDay = vayuma_notification_daily_cap\(\);/, 'default applies without a prefs row');
  assert.match(nf, /new DateTimeZone\('Africa\/Nairobi'\)/, 'Nairobi clock');
  assert.doesNotMatch(nf, /CURDATE\(\)/, 'no DB-clock day boundary');
});

test('nudges: never urgent, per-day dedupe, minimum of 2 when qualifying nudges exist', () => {
  const fi = read('lib/farm_intelligence.php');
  const fn = fi.slice(fi.indexOf('function vayuma_intel_push_nudge_notifications('));
  const body = fn.slice(0, fn.indexOf('\n}\n') + 3);
  assert.doesNotMatch(body, /'priority' => 'urgent'/, 'nudges cannot bypass quiet hours or the cap');
  assert.match(body, /'priority' => 'high'/, 'nudges are high priority');
  assert.match(body, /'intel_nudge:' \. \$userId \. ':' \. \$today \. ':' \. \$nudgeKey/, 'dedupe scoped to the day');
  assert.match(body, /\$minDaily = 2;/, 'minimum of 2');
  assert.match(body, /foreach \(\[30, 50\] as \$rankCeiling\)/, 'lower-ranked nudges fill up to the minimum');
  assert.match(body, /#vy-intel/, 'deep link lands on the follow-up list');
});

test('recommendation page shows live weather and Done-markable follow-ups, and loads their JS', () => {
  const page = read('intelligence.php');
  assert.match(page, /vayuma_livewx_farm_payload\(/, 'live weather resolved');
  assert.match(page, /vayuma_livewx_render_card\(/, 'live weather card rendered');
  assert.match(page, /vayuma_intel_render_todos\(\$intelTodos/, 'follow-up steps rendered');
  assert.match(page, /assets\/js\/farm-intelligence\.js/, 'Done/snooze JS loaded');
  const weather = read('lib/farm_weather_live.php');
  assert.match(weather, /function vayuma_livewx_farm_payload\(/, 'shared payload helper');
});

test('stage mapping behaves in PHP (manual stage wins over date)', (t) => {
  const probe = spawnSync('php', ['-r', 'echo "ok";'], { encoding: 'utf8' });
  if (probe.error || probe.status !== 0) { t.skip('no php binary on PATH'); return; }
  const file = path.join(app, 'lib/farm_intelligence.php');
  const code = `date_default_timezone_set('Africa/Nairobi'); require ${JSON.stringify(file)};
    $b = vayuma_intel_stage_bucket(['id'=>1,'crop_category'=>'crop','planting_date'=>'2026-06-01','current_stage'=>'flowering'], '2026-12-28');
    echo $b['code'], "|", var_export(vayuma_intel_manual_stage_code('bogus'), true);`;
  const r = spawnSync('php', ['-r', code], { encoding: 'utf8' });
  assert.equal(r.status, 0, r.stderr);
  assert.equal(r.stdout.trim(), 'flowering|NULL');
});

test('Crops page stage and Intelligence Engine agree for annual crops (PHP)', (t) => {
  const probe = spawnSync('php', ['-r', 'echo "ok";'], { encoding: 'utf8' });
  if (probe.error || probe.status !== 0) { t.skip('no php binary on PATH'); return; }
  const base = path.join(app, 'lib');
  const code = `date_default_timezone_set('Africa/Nairobi');
    require ${JSON.stringify(path.join(base, 'farm_agro.php'))};
    require ${JSON.stringify(path.join(base, 'farmer_hub_intelligence.php'))};
    require ${JSON.stringify(path.join(base, 'farm_intelligence.php'))};
    $today = '2026-12-28';
    $pairs = [['maize','2026-10-01','fruiting'],['maize','2026-09-01','maturity'],['maize','2026-06-01','harvest'],['kale','2026-11-20','flowering'],['maize',null,'planned']];
    $out = [];
    foreach ($pairs as [$name,$date,$want]) {
      $row = ['id'=>1,'crop_name'=>$name,'crop_category'=>'crop','planting_date'=>$date,'current_stage'=>null];
      $lc = vayuma_fh_lifecycle($row, $today);
      $eng = vayuma_intel_stage_bucket($row, $today);
      $out[] = $name.':'.($lc['key'] ?? '-').'/'.$eng['code'].'/'.$want.'/'.($eng['code']===$want ? 'ok' : 'bad');
    }
    echo implode(' ', $out);`;
  const r = spawnSync('php', ['-r', code], { encoding: 'utf8' });
  assert.equal(r.status, 0, r.stderr);
  assert.ok(!/bad/.test(r.stdout), r.stdout);
});

test('Crops stage panel is offered for crops only, never for livestock', () => {
  const crops = read('crops_enterprises.php');
  const panelAt = crops.indexOf('data-stage-panel');
  assert.ok(panelAt > 0, 'stage panel exists');
  const guardAt = crops.lastIndexOf("if (!$entIsLivestock):", panelAt);
  assert.ok(guardAt > 0 && panelAt - guardAt < 1500, 'panel wrapped in a livestock guard');
});

test('Stage panel lists all 8 stages and saves/locks through set_stage; unlock uses clear_stage', () => {
  const crops = read('crops_enterprises.php');
  assert.match(crops, /foreach \((vayuma_fh_stages\(\)|\$entCropStages) as \$stageOpt\)/, 'every stage rendered');
  assert.match(crops, /name="action" value="set_stage"/);
  assert.match(crops, /Lock Current Growth Stage/, 'approved button label');
  assert.match(crops, /name="action" value="clear_stage"/);
  const upd = read('auth/update_farm_crops.php');
  const at = upd.indexOf("if ($action === 'clear_stage')");
  assert.ok(at > 0, 'clear_stage handler exists');
  const handler = upd.slice(at, upd.indexOf("if ($action === 'update_season')", at));
  assert.match(handler, /vayuma_crop_stage_clear\(/, 'handler delegates to the shared service');
  const clearSvc = read('lib/crop_stage_service.php');
  assert.match(clearSvc, /function vayuma_crop_stage_clear[\s\S]*vayuma_crop_stage_load_owned\(/, 'ownership check in the service');
  assert.match(clearSvc, /current_stage = NULL, stage_updated_at = NULL/, 'clears the stage');
  assert.match(clearSvc, /stage_locked_at'\]\)\)[\s\S]{0,120}423/, 'locked crops are refused');
});

test('Stage grid is fluid (2/4/8 columns) with no fixed-width stage controls', () => {
  const css = read('frontend/css/crops-enterprises.css');
  const block = css.slice(css.indexOf('.fw-crops-page .fw-stage{'), css.indexOf('@media (min-width:900px){.fw-crops-page .fw-stage__opts'));
  assert.match(block, /repeat\(2,minmax\(0,1fr\)\)/);
  assert.match(css, /@media \(min-width:480px\)\{\.fw-crops-page \.fw-stage__opts\{grid-template-columns:repeat\(4,minmax\(0,1fr\)\)/);
  assert.match(css, /@media \(min-width:900px\)\{\.fw-crops-page \.fw-stage__opts\{grid-template-columns:repeat\(8,minmax\(0,1fr\)\)/);
  // The radio is visually hidden (1px) but keeps keyboard focus; ignore that one rule.
  const fixedWidth = (block.match(/(?<!min-)width:\s*\d+px/g) || []).filter((w) => w.replace(/\s/g, '') !== 'width:1px');
  assert.deepEqual(fixedWidth, [], 'no fixed pixel widths in the stage panel');
});

test('Redesigned Crops track uses the same 8 lifecycle stages as the engine', () => {
  const crops = read('crops_enterprises.php');
  assert.match(crops, /\$entCropStages = vayuma_fh_stages\(\);/, 'track stages from the shared list');
  assert.match(crops, /\$entLife\['index'\] \?\? null/, 'track index from the engine-shared lifecycle');
  assert.doesNotMatch(crops, /\$entStageIndexFor/, 'old 5-stage mapping removed');
  const css = read('frontend/css/crops-enterprises.css');
  assert.match(css, /\.fw-crops-page \.fw-growth__labels span\{white-space:normal/, 'labels wrap, no truncation');
  assert.match(css, /@media \(max-width:480px\)\{\s*\.fw-crops-page \.fw-growth__track,\.fw-crops-page \.fw-growth__labels\{grid-template-columns:repeat\(4/, 'four per row on phones');
});
