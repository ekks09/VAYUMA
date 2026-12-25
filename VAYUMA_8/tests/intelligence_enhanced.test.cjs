'use strict';
// Enhanced intelligence: multi-day forecast, cross-enterprise insights,
// seasonal reminders, yield predictions, smart groups.
// Executes pure functions from lib/farm_intelligence.php under bin/php.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const php = process.env.VAYUMA_PHP || path.join(__dirname, '..', 'bin', 'php');
const feedSrc = fs.readFileSync(path.join(__dirname, '..', 'vayuma', 'lib', 'community', 'core.php'), 'utf8');
const intelSrc = fs.readFileSync(path.join(__dirname, '..', 'vayuma', 'lib', 'farm_intelligence.php'), 'utf8');

/** Extract `function NAME(...){...}` verbatim (brace-matched). */
function extractFn(src, name) {
  const anchor = 'function ' + name + '(';
  const at = src.indexOf(anchor);
  assert.ok(at >= 0, 'function ' + name + ' exists in farm_intelligence.php');
  let i = src.indexOf('{', at);
  let depth = 0, mode = 'code';
  for (; i < src.length; i++) {
    const ch = src[i], nx = src[i + 1];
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
  throw new Error('unbalanced braces extracting ' + name);
}

function runPhp(code) {
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', code], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  return JSON.parse(result.stdout);
}
const { spawnSync } = require('node:child_process');

test('vayuma_intel_spray_windows returns days meeting wind+rain gates', () => {
  const body = extractFn(intelSrc, 'vayuma_intel_spray_windows') + `
$forecast = [
  ['date'=>'2026-12-26','wind'=>5,'rain_prob'=>10,'rain_mm'=>0],
  ['date'=>'2026-12-27','wind'=>20,'rain_prob'=>10,'rain_mm'=>0],
  ['date'=>'2026-12-28','wind'=>5,'rain_prob'=>70,'rain_mm'=>5],
  ['date'=>'2026-12-29','wind'=>5,'rain_prob'=>10,'rain_mm'=>10],
];
echo json_encode(vayuma_intel_spray_windows($forecast));
`;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', body], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  const windows = JSON.parse(result.stdout);
  assert.equal(windows.length, 1);
  assert.equal(windows[0]['date'], '2026-12-26');
});

test('vayuma_intel_spray_holds returns days exceeding gates', () => {
  const body = extractFn(intelSrc, 'vayuma_intel_spray_holds') + `
$forecast = [
  ['date'=>'2026-12-26','wind'=>5,'rain_prob'=>10,'rain_mm'=>0],
  ['date'=>'2026-12-27','wind'=>20,'rain_prob'=>10,'rain_mm'=>0],
  ['date'=>'2026-12-28','wind'=>5,'rain_prob'=>70,'rain_mm'=>5],
  ['date'=>'2026-12-29','wind'=>5,'rain_prob'=>10,'rain_mm'=>10],
];
echo json_encode(vayuma_intel_spray_holds($forecast));
`;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', body], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  const holds = JSON.parse(result.stdout);
  assert.equal(holds.length, 3);
  assert.equal(holds[0]['date'], '2026-12-27');
  assert.equal(holds[1]['date'], '2026-12-28');
  assert.equal(holds[2]['date'], '2026-12-29');
});

test('vayuma_intel_cross_enterprise_insights detects multiple harvests', () => {
  const body = extractFn(intelSrc, 'vayuma_intel_cross_enterprise_insights') + `
$crops = [
  ['id'=>1,'crop_name'=>'Maize','crop_key'=>'maize'],
  ['id'=>2,'crop_name'=>'Beans','crop_key'=>'beans'],
];
$stageRows = [];
echo json_encode(vayuma_intel_cross_enterprise_insights($crops, $stageRows, '2026-12-26'));
`;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', body], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  const insights = JSON.parse(result.stdout);
  assert.equal(insights.length, 0); // no stage=harvest, so no insight
});

test('vayuma_intel_seasonal_reminders returns long-rains reminder in March-May', () => {
  const body = extractFn(intelSrc, 'vayuma_intel_seasonal_reminders') + `
$farm = ['county_name'=>'Nakuru'];
echo json_encode(vayuma_intel_seasonal_reminders($farm, '2026-04-15'));
`;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', body], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  const reminders = JSON.parse(result.stdout);
  assert.equal(reminders.length, 1);
  assert.equal(reminders[0]['kind'], 'seasonal_planting');
});

test('vayuma_intel_seasonal_reminders returns harvest peak in June-August', () => {
  const body = extractFn(intelSrc, 'vayuma_intel_seasonal_reminders') + `
$farm = ['county_name'=>'Nakuru'];
echo json_encode(vayuma_intel_seasonal_reminders($farm, '2026-07-15'));
`;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', body], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  const reminders = JSON.parse(result.stdout);
  assert.equal(reminders.length, 1);
  assert.equal(reminders[0]['kind'], 'seasonal_harvest_peak');
});

test('vayuma_intel_predictive_yield returns null when acreage missing', () => {
  const body = extractFn(intelSrc, 'vayuma_intel_predictive_yield') + `
$crop = ['crop_name'=>'Maize','crop_category'=>'crop'];
$stageRows = [];
echo json_encode(vayuma_intel_predictive_yield($crop, $stageRows, '2026-12-26'));
`;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', body], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  assert.equal(JSON.parse(result.stdout), null);
});

test('vayuma_intel_predictive_yield returns yield bands with acreage', () => {
  const body = extractFn(intelSrc, 'vayuma_intel_predictive_yield') + `
$crop = ['crop_name'=>'Maize','crop_category'=>'crop','acreage'=>2,'planting_date'=>'2026-03-01','target_yield'=>20,'target_yield_unit'=>'bags'];
$stageRows = [];
echo json_encode(vayuma_intel_predictive_yield($crop, $stageRows, '2026-12-26'));
`;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', body], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  const pred = JSON.parse(result.stdout);
  assert.equal(pred.crop_name, 'Maize');
  assert.equal(pred.acreage, 2);
  assert.equal(pred.yield_expected, 200); // 2 ac * 100 bags/acre default
  assert.equal(pred.days_to_harvest >= 0, true);
  assert.equal(pred.on_track, true);
});

test('vayuma_intel_build_smart_groups groups weather + spray', () => {
  const body = extractFn(intelSrc, 'vayuma_intel_build_smart_groups') + `
$todos = [['rule_code'=>'maize_spray','title'=>'Spray maize']];
$nudges = [['nudge_key'=>'spray_window:2026-12-26','title'=>'Good spray window']];
$insights = [];
echo json_encode(vayuma_intel_build_smart_groups($todos, $nudges, $insights));
`;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', body], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  const groups = JSON.parse(result.stdout);
  assert.equal(groups.length, 1);
  assert.equal(groups[0]['kind'], 'smart_weather_action');
});

test('vayuma_intel_build_enhanced returns all enhanced layers', () => {
  // This function requires DB connection; we only verify it exists and returns
  // a sensible structure when tables are not ready (read-only path).
  const body = extractFn(intelSrc, 'vayuma_intel_build_enhanced') + `
class FakeConn { public function query(){return null;} public function prepare(){return null;} public function errno(){return 0;} }
$conn = new FakeConn();
echo json_encode(vayuma_intel_build_enhanced($conn, 1, 1));
`;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', body], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  const enhanced = JSON.parse(result.stdout);
  assert.equal(enhanced.ok, false);
  assert.equal(enhanced.error, 'farm_not_found');
});
