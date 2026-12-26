'use strict';
// Enhanced notification center: setup milestones, contextual reminders,
// first-week onboarding.
// Executes pure functions from lib/notification_center.php under bin/php.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const php = process.env.VAYUMA_PHP || path.join(__dirname, '..', 'bin', 'php');
const ncSrc = fs.readFileSync(path.join(__dirname, '..', 'vayuma', 'lib', 'notification_center.php'), 'utf8');

/** Extract `function NAME(...){...}` verbatim (brace-matched). */
function extractFn(src, name) {
  const anchor = 'function ' + name + '(';
  const at = src.indexOf(anchor);
  assert.ok(at >= 0, 'function ' + name + ' exists in notification_center.php');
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
  const { spawnSync } = require('node:child_process');
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', code], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  return JSON.parse(result.stdout);
}

test('vayuma_nc_setup_milestones returns milestone definitions', () => {
  const body = extractFn(ncSrc, 'vayuma_nc_setup_milestones') + `
echo json_encode(vayuma_nc_setup_milestones());
`;
  const result = runPhp(body);
  assert.equal(result.length >= 7, true);
  assert.equal(result[0].key, 'profile');
  assert.equal(result[0].title_key, 'nc_ms_profile_t');
  assert.equal(result[0].route, 'profile_setup.php');
});

test('vayuma_nc_setup_milestone_state returns completed/current/percent', () => {
  const body = extractFn(ncSrc, 'vayuma_nc_count') + extractFn(ncSrc, 'vayuma_nc_select') + extractFn(ncSrc, 'vayuma_nc_tr') + extractFn(ncSrc, 'vayuma_nc_setup_steps') + extractFn(ncSrc, 'vayuma_nc_setup_milestones') + extractFn(ncSrc, 'vayuma_nc_setup_milestone_state') + `
class FakeConn { public function query(){return null;} public function prepare(){return null;} public function errno(){return 0;} }
$conn = new FakeConn();
echo json_encode(vayuma_nc_setup_milestone_state($conn, 1, 'farmer'));
`;
  const result = runPhp(body);
  // Fail-open degradation contract: when the profile table cannot be read the
  // profile step counts as done ($done(null) === true) so reminders never nag
  // a member because of a database hiccup. With 7 milestones that is 14%.
  assert.deepEqual(result.completed, ['profile']);
  assert.equal(result.current, null);
  assert.equal(result.percent, 14);
});

test('vayuma_nc_contextual_setup_reminders returns empty for no farm', () => {
  const body = extractFn(ncSrc, 'vayuma_nc_count') + extractFn(ncSrc, 'vayuma_nc_select') + extractFn(ncSrc, 'vayuma_nc_tr') + extractFn(ncSrc, 'vayuma_nc_contextual_setup_reminders') + `
if (!function_exists('vayuma_intel_today')) { function vayuma_intel_today(): string { return '2026-12-26'; } }
class FakeConn { public function query(){return null;} public function prepare(){return null;} public function errno(){return 0;} }
$conn = new FakeConn();
echo json_encode(vayuma_nc_contextual_setup_reminders($conn, 1, [], [], null));
`;
  const result = runPhp(body);
  assert.equal(result.length, 0);
});

test('vayuma_nc_first_week_onboarding returns empty outside 7-day window', () => {
  const body = extractFn(ncSrc, 'vayuma_nc_first_week_onboarding') + `
class FakeConn { public function query(){return null;} public function prepare(){return null;} public function errno(){return 0;} }
$conn = new FakeConn();
echo json_encode(vayuma_nc_first_week_onboarding($conn, 1, '2025-01-01'));
`;
  const result = runPhp(body);
  assert.equal(result.length, 0);
});

test('vayuma_nc_push_contextual_reminders returns 0 for empty reminders', () => {
  const body = extractFn(ncSrc, 'vayuma_nc_push_contextual_reminders') + `
class FakeConn { public function query(){return null;} public function prepare(){return null;} public function errno(){return 0;} }
$conn = new FakeConn();
echo json_encode(vayuma_nc_push_contextual_reminders($conn, 1, []));
`;
  const result = runPhp(body);
  assert.equal(result, 0);
});
