'use strict';
// 2026-12-13 (user: "inside Staff Access I have Admin link — sync that and
// enable those admin features inside the admin; some UI have White on White
// text"). Pins:
//  1. ONE admin gate everywhere: site-admin allow-list OR a live Staff Access
//     admin unlock (VAYUMA_STAFF_ADMIN_KEY) — the two systems stay in sync.
//  2. The admin panel surfaces reach EVERY admin feature (Database Setup,
//     Staff Access, Staff accounts included).
//  3. Admin consoles render on a LIGHT surface (premium-craft reset) — no
//     white-on-white from the brand-system dark canvas.
//  4. The verification audit trail is ENABLED (decision history section).
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

const ADMIN_PAGES = ['admin.php', 'admin_dashboard.php', 'admin_setup.php', 'admin_verification.php',
  'admin_subscriptions.php', 'admin_categories.php', 'admin_ai_dashboard.php',
  'admin_agro_knowledge.php', 'admin_agro_rules.php', 'admin_marketplace.php',
  'admin_subscription_tick.php'];

test('one admin gate: allow-list OR live Staff Access admin unlock', () => {
  const lib = read('includes/account_admin.php');
  assert.ok(lib.includes('function vayuma_admin_panel_access'), 'unified helper');
  assert.ok(lib.includes('vayuma_staff_admin_active($uid)'), 'unlock grants access');
  for (const f of ADMIN_PAGES) {
    const s = read(f);
    assert.ok(s.includes("is_vayuma_admin((int)$_SESSION['user_id']) || vayuma_staff_admin_active((int)$_SESSION['user_id'])"),
      f + ' accepts the Staff Access admin unlock');
    assert.ok(s.includes("account_admin.php"), f + ' loads the gate helper');
  }
});

test('portal links and admin panel stay in sync', () => {
  const nav = read('includes/staff_admin_nav.php');
  assert.ok(nav.includes('vayuma_staff_admin_active($uid)'), 'nav state follows the unlock');
  assert.ok(nav.includes("'Database Setup' => ['admin_setup.php', 'flask-conical']"), 'admin group reaches Database Setup');
  const menu = read('includes/header_user_menu.php');
  assert.ok(menu.includes('vayuma_staff_admin_active($vyUserIdInt)'), 'Admin link shows for unlocked staff admin');
  const dash = read('admin_dashboard.php');
  assert.ok(dash.includes("'Database Setup' => ['admin_setup.php', 'flask-conical']"), 'dock reaches Database Setup');
  assert.ok(dash.includes("'Staff Access' => ['onboarding.php', 'users']"), 'dock reaches Staff Access');
  assert.ok(dash.includes("'Staff accounts' => ['staff_accounts.php', 'profile']"), 'dock reaches Staff accounts');
  const admin = read('admin.php');
  assert.ok(admin.includes('href="admin_setup.php">Database Setup'), 'admin nav reaches Database Setup');
  assert.ok(admin.includes('href="staff_accounts.php">Staff accounts'), 'admin nav reaches Staff accounts');
});

test('admin consoles use the light surface — no white-on-white', () => {
  const css = read('assets/css/premium-craft.css');
  assert.ok(css.includes('html body.va-admin-surface'), 'light-surface reset');
  assert.ok(css.includes('--bg-surface: #ffffff'), 'cards stay white');
  assert.ok(css.includes('--text-primary: #1A2E25'), 'text is dark');
  assert.ok(css.includes('color-scheme: light'), 'native controls readable');
  for (const f of ['admin.php', 'admin_dashboard.php', 'admin_verification.php',
    'admin_ai_dashboard.php', 'admin_categories.php']) {
    assert.ok(read(f).includes('<body class="va-admin-surface">'), f + ' marked');
  }
});

test('the verification audit trail is enabled, not "Phase 7 pending"', () => {
  const dash = read('admin_dashboard.php');
  assert.ok(!dash.includes('Available after Phase 7 migration is installed'), 'dead copy removed');
  assert.ok(dash.includes('admin_verification.php#decision-history'), 'card links to the history');
  const page = read('admin_verification.php');
  assert.ok(page.includes('id="decision-history"'), 'history section anchor');
  assert.ok(page.includes('stakeholder_verification_logs'), 'history reads the audit table');
  assert.ok(page.includes('admin_setup.php'), 'honest fallback when the table is missing');
});
