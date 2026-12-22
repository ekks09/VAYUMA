'use strict';
/*
 * Admin API access gates must actually load the functions they gate on.
 *
 * 2026-12-22 (user: "Sync external Feeds is not working, displays error that I should
 * sign in again from Staff Access with an account that has admin tools unlocked —
 * despite actually doing that"): `api/admin/community/trigger_ingest.php` and
 * `review_source.php` required `config/admin.php` and then did
 *
 *     if (!function_exists('vayuma_admin_panel_access') || !vayuma_admin_panel_access())
 *         → 403 admin_required
 *
 * but `vayuma_admin_panel_access()` is defined in `includes/account_admin.php`
 * (config/admin.php only defines `is_vayuma_admin()`). The function was therefore
 * *never* defined, `function_exists()` was always false, and both endpoints denied
 * EVERY request — including a correctly signed-in, admin-unlocked account. The UI
 * dutifully rendered the honest-looking sentence "sign in again from Staff Access",
 * which sent the operator chasing their own session instead of the code.
 *
 * This suite pins the fix and then generalises: any endpoint that turns a missing
 * function into a denial must load the file that defines it, and a missing gate must
 * report a server fault rather than blame the user.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const APP = path.join(__dirname, '..', 'vayuma');

function walk(dir, out = []) {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    if (['node_modules', 'uploads', 'backups', 'tests'].includes(entry.name)) continue;
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) walk(full, out);
    else if (entry.name.endsWith('.php')) out.push(full);
  }
  return out;
}

const files = walk(path.join(APP, 'api'));

/** Every .php path a file requires, expressed app-root-relative. */
function requiredTargets(file) {
  const src = fs.readFileSync(file, 'utf8');
  const found = new Set();
  for (const m of src.matchAll(/require_once\s+[^;]*?['"]([^'"]+\.php)['"]/g)) {
    const literal = m[1].replace(/^\//, '');
    const candidates = [
      path.join(APP, literal),
      path.join(path.dirname(file), literal),
      path.resolve(path.dirname(file), m[1]),
    ];
    for (const candidate of candidates) {
      if (fs.existsSync(candidate) && fs.statSync(candidate).isFile()) {
        found.add(candidate);
        break;
      }
    }
  }
  return [...found];
}

/** Transitive require closure (bounded depth — cycles and huge trees are avoided). */
function closure(file, seen = new Set(), depth = 0) {
  if (depth > 4 || seen.has(file)) return seen;
  seen.add(file);
  for (const next of requiredTargets(file)) closure(next, seen, depth + 1);
  return seen;
}

function definesFunction(files, name) {
  const needle = new RegExp(`function\\s+${name}\\s*\\(`);
  return files.some((file) => needle.test(fs.readFileSync(file, 'utf8')));
}

test('no api endpoint denies a request because it forgot to load the gate', () => {
  const offenders = [];
  for (const file of files) {
    const src = fs.readFileSync(file, 'utf8');
    // `!function_exists('x') || !x()` — a missing function silently becomes a denial.
    const gated = [...src.matchAll(/!function_exists\(['"](vayuma_[a-z_]+|is_vayuma_admin)['"]\)\s*\|\|\s*!\s*\1\s*\(/g)]
      .map((m) => m[1]);
    if (!gated.length) continue;
    const loaded = [...closure(file)];
    for (const fn of gated) {
      if (!definesFunction(loaded, fn)) {
        offenders.push(`${path.relative(APP, file)} gates on ${fn}() but never loads its definition`);
      }
    }
  }
  assert.deepEqual(offenders, [], 'deny-on-missing-function without the matching require');
});

test('both admin community endpoints load the admin gate from account_admin.php', () => {
  for (const name of ['trigger_ingest', 'review_source']) {
    const src = fs.readFileSync(path.join(APP, `api/admin/community/${name}.php`), 'utf8');
    assert.ok(src.includes("'/includes/account_admin.php'"), `${name} requires the file that defines the gate`);
    assert.ok(/if \(!vayuma_admin_panel_access\(\)\)/.test(src), `${name} evaluates the gate itself`);
    assert.ok(src.includes("'admin_gate_unavailable'"), `${name} reports a missing gate as a server fault, not as the user's session`);
  }
});

test('the gate sentence no longer blames the operator for a code fault', () => {
  const messages = fs.readFileSync(path.join(APP, 'includes/community_ingest_messages.php'), 'utf8');
  assert.match(messages, /case 'admin_gate_unavailable':/);
  assert.match(messages, /not your account/);
  assert.match(messages, /case 'admin_required':/, 'the genuine session case keeps its own sentence');
});

test('the same gate is used by the pages, so page and endpoint cannot disagree', () => {
  const page = fs.readFileSync(path.join(APP, 'admin_dashboard.php'), 'utf8');
  assert.ok(page.includes("require_once __DIR__ . '/includes/account_admin.php';"), 'dashboard loads it');
  const endpoint = fs.readFileSync(path.join(APP, 'api/admin/community/trigger_ingest.php'), 'utf8');
  assert.ok(endpoint.includes('vayuma_admin_panel_access()'), 'endpoint uses the same predicate as the page');
});

// Functional: the gate really admits an allow-list admin once loaded.
test('account_admin.php provides a working gate for an allow-list admin', { skip: (() => {
  const { spawnSync } = require('node:child_process');
  for (const bin of [process.env.VAYUMA_PHP, 'php', path.join(__dirname, '..', 'bin', 'php')].filter(Boolean)) {
    if (spawnSync(bin, ['-v'], { encoding: 'utf8' }).status === 0) return false;
  }
  return 'no PHP runtime';
})() }, () => {
  const { spawnSync } = require('node:child_process');
  const php = [process.env.VAYUMA_PHP, 'php', path.join(__dirname, '..', 'bin', 'php')].filter(Boolean)
    .find((bin) => spawnSync(bin, ['-v'], { encoding: 'utf8' }).status === 0);
  const script = path.join(__dirname, '..', '..', 'tmp-gate-probe.php');
  fs.writeFileSync(script, `<?php
session_start();
$GLOBALS['ADMIN_USER_IDS'] = [7];
$app = '${APP}';
require_once "$app/includes/auth_session_guard.php";
require_once "$app/config/admin.php";
$before = function_exists('vayuma_admin_panel_access');
require_once "$app/includes/account_admin.php";
$_SESSION['user_id'] = 7; $_SESSION['logged_in'] = true;
$admin = vayuma_admin_panel_access();
$_SESSION['user_id'] = 99;
$stranger = vayuma_admin_panel_access();
echo json_encode(['before' => $before, 'after' => function_exists('vayuma_admin_panel_access'), 'admin' => $admin, 'stranger' => $stranger]);
`);
  try {
    const run = spawnSync(php, [script], { encoding: 'utf8', env: { ...process.env, VAYUMA_ADMIN_USER_IDS: '7' } });
    assert.equal(run.status, 0, run.stderr);
    const out = JSON.parse(run.stdout);
    assert.equal(out.before, false, 'config/admin.php alone does not provide the gate (that was the bug)');
    assert.equal(out.after, true, 'account_admin.php provides it');
    assert.equal(out.admin, true, 'an allow-list admin passes');
    assert.equal(out.stranger, false, 'a non-admin is still refused');
  } finally {
    fs.rmSync(script, { force: true });
  }
});
