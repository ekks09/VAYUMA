const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

test('one write path: both endpoints use the shared stage service', () => {
  assert.match(read('api/field_action.php'), /vayuma_crop_stage_set\(/);
  assert.match(read('auth/update_farm_crops.php'), /vayuma_crop_stage_set\(/);
  assert.match(read('auth/update_farm_crops.php'), /vayuma_crop_stage_lock\(/);
});

test('root cause fixed: field_action no longer validates against the old 5-stage list', () => {
  assert.doesNotMatch(read('api/field_action.php'), /'planting', 'emergence', 'vegetative', 'flowering', 'harvest'\]/);
  assert.doesNotMatch(read('api/field_action.php'), /\$stageMap = \[/);
});

test('service: transactional, owner-scoped, row-locked, lock- and stale-checked', () => {
  const svc = read('lib/crop_stage_service.php');
  assert.match(svc, /begin_transaction\(\)/);
  assert.match(svc, /FOR UPDATE/);
  assert.match(svc, /f\.user_id = \?/);
  assert.match(svc, /status 423|423/);
  assert.match(svc, /409/);
  assert.match(svc, /vayuma_farm_activity_log\(/);
});

test('lock is explicit: no automatic lock, guarded by a confirmation dialog', () => {
  const page = read('crops_enterprises.php');
  assert.match(page, /Lock Current Growth Stage/);
  assert.match(page, /Confirm &amp; Lock/);
  assert.match(page, /name="action" value="lock_stage"/);
  assert.match(page, /data-lock-cancel/);
  assert.match(page, /VAYUMA Administrator/);
});

test('locked crops: manual stage controls are disabled server-side and client-side', () => {
  const page = read('crops_enterprises.php');
  assert.match(page, /<\?= \$cropLocked \? ' disabled' : '' \?>/);
  assert.match(page, /stage_locked_at/);
  const svc = read('lib/crop_stage_service.php');
  assert.match(svc, /stage_locked_at/);
  const handler = read('auth/update_farm_crops.php');
  assert.match(handler, /stage_locked_at/);
  assert.match(handler, /vayuma_crop_stage_set\(/);
  assert.match(handler, /vayuma_crop_stage_clear\(/);
});

test('client: card changes only after server confirmation; no optimistic update; in-flight guard', () => {
  const js = read('frontend/js/farm-workspace.js');
  assert.match(js, /expected_stage/);
  assert.match(js, /if \(card\.dataset\.pending === '1'\) return;/);
  const fn = js.slice(js.indexOf('function stageRequest'), js.indexOf("cropPage.querySelectorAll('[data-stage-form]')"));
  assert.doesNotMatch(fn.slice(0, fn.indexOf('.then(function (res)')), /updateCard\(card, targetIndex\)/);
  assert.match(fn, /data\.ok[\s\S]*updateCard\(card, targetIndex\)/);
  assert.match(fn, /res\.status === 409/);
});

test('Next button shows only the word "Next"', () => {
  assert.match(read('crops_enterprises.php'), /data-stage-next[^>]*>Next<\/button>/);
  assert.match(read('frontend/js/farm-workspace.js'), /next\.textContent = 'Next';/);
});

test('styles exist for the locked notice, dialog and error toast (dark theme, scoped)', () => {
  const css = read('frontend/css/crops-enterprises.css');
  assert.match(css, /\.fw-crops-page \.fw-lock-dialog\{/);
  assert.match(css, /\.fw-crops-page \.fw-stage__locked\{/);
  assert.match(css, /\[data-stage-toast\]\.is-error/);
});

test('versioned migration owns the lock columns; request path runs no DDL', () => {
  const mig = read('database/migrations/2026_12_crop_stage_lock.sql');
  assert.match(mig, /ADD COLUMN `?stage_locked_at`? DATETIME NULL/i);
  assert.match(mig, /ADD COLUMN `?stage_locked_by`? INT NULL/i);
  assert.doesNotMatch(mig, /DROP |DELETE FROM/i);
  assert.doesNotMatch(read('lib/crop_stage_service.php'), /ALTER TABLE|ADD COLUMN/i);
  assert.doesNotMatch(read('crops_enterprises.php'), /vayuma_crop_stage_ensure_columns/);
  assert.doesNotMatch(read('auth/update_farm_crops.php'), /vayuma_crop_stage_ensure_columns/);
});
