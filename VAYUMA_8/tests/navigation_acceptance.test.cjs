'use strict';
// 2026-12-19 Phase 3 (VAYUMA TRIX master stabilisation): navigation
// acceptance. Screenshot-authoritative rules — Staff Access is gone from the
// top bar and shared navigation and appears once in the account menu for every
// signed-in account (2026-12-22 user order; the staff passphrase is the gate);
// exactly one unlock-gated Staff Accounts entry remains; the destination keeps its server-side gate; the language
// selector is present, usable and guarded against narrow-screen squish; the
// shared dictionary covers the new surfaces (EN/SW).
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('Staff Access is out of the top bar and shared nav, present once in the account menu', () => {
  const menu = read('includes/header_user_menu.php');
  assert.ok(!menu.includes('vy-staff-entry'), 'no staff entry markup in the top bar');
  assert.ok(!menu.includes('$vyShowStaffTopbar'), 'dead visibility flag removed');
  // 2026-12-22 user order supersedes the 2026-12-19 "gone from the dropdown" rule:
  // every signed-in account gets the entry, because the passphrase is the protection.
  assert.equal((menu.match(/href="onboarding\.php">Staff Access<\/a>/g) || []).length, 1,
    'exactly one Staff Access entry, in the account menu');
  for (const f of ['includes/dashboard_topbar.php', 'includes/dashboard_sidebar.php',
    'includes/dashboard_generic_sidebar.php']) {
    assert.ok(!read(f).includes('onboarding.php'), f + ' carries no portal link');
  }
  const css = read('frontend/css/user-menu.css');
  assert.ok(!css.includes('.vy-staff-entry'), 'no orphaned staff-entry CSS left behind');
});

test('exactly one Staff Accounts entry, staff-unlock gated, destination server-gated', () => {
  const menu = read('includes/header_user_menu.php');
  const entries = menu.match(/href="staff_accounts\.php"/g) || [];
  assert.equal(entries.length, 1, 'exactly one Staff Accounts entry in the shared menu');
  assert.ok(menu.includes('>Staff Accounts</a>'), 'label is Staff Accounts');
  assert.ok(menu.includes('if (!empty($vyIsStaffUnlocked))'), 'entry only with the staff-management unlock');
  const dest = read('staff_accounts.php');
  assert.ok(dest.includes('vayuma_staff_unlocked'), 'destination enforces the staff gate server-side');
  assert.ok(dest.includes('onboarding.php'), 'blocked users are sent to the unlock screen');
});

test('shared header keeps menu, logo, language, notifications and profile in order', () => {
  const topbar = read('includes/dashboard_topbar.php');
  const menu = read('includes/header_user_menu.php');
  assert.ok(topbar.includes('va-topbar--brand'), 'logo/brand');
  assert.ok(topbar.includes("vayuma_language_selector"), 'language selector in the header');
  assert.ok(topbar.includes('header_user_menu.php'), 'profile menu included once');
  assert.ok(menu.includes("require __DIR__ . '/notification_bell.php'"), 'notifications preserved');
  assert.ok(menu.includes('vy-nav-trial-pill') && menu.includes('Free Trial:'), 'trial pill preserved');
  assert.ok(menu.includes('vy-user-menu__popover'), 'profile dropdown preserved');
  // Language selector never squishes into the avatar cluster on 320–430px.
  const lang = read('includes/language.php');
  assert.ok(/va-language-selector--compact \{[^}]*flex: 0 0 auto/.test(lang), 'selector cannot shrink/overlap');
});

test('language switching covers header, menus and the new surfaces', () => {
  const dict = read('assets/js/vayuma-language.js');
  for (const key of ['Staff Accounts', 'Verification Centre', 'Approve / Verify', 'Reject',
    'Return to pending (reconsideration)', 'Market', 'Community', 'Accounts',
    'Change account category', 'Manage subscription', 'Subscriptions']) {
    assert.ok(dict.includes(`'${key}':`), `SW dictionary entry: ${key}`);
  }
  const lang = read('includes/language.php');
  assert.ok(lang.includes('function t(string $key)'), 'server-side translation helper');
  assert.ok(lang.includes("vayuma_language_url('sw')") && lang.includes("vayuma_language_url('en')"),
    'EN/SW selector URLs');
  const js = read('assets/js/vayuma-language.js');
  assert.ok(js.includes("api/preference.php"), 'signed-in preference persisted');
  assert.ok(js.includes('MutationObserver'), 'dynamically injected content re-translated');
});

test('no duplicate Staff Access definitions remain in shared header sources', () => {
  const shared = ['includes/header_user_menu.php', 'includes/dashboard_topbar.php',
    'includes/ui_simple.php', 'includes/language.php'];
  for (const f of shared) {
    const s = read(f);
    assert.ok(!s.includes('vy-staff-entry'), f + ' has no staff entry');
    // The account menu owns the one legitimate label; the other shared header sources
    // (topbar, ui_simple, language) must never define a second one.
    if (f === 'includes/header_user_menu.php') {
      assert.equal((s.match(/>Staff Access</g) || []).length, 1, f + ' defines the label once');
      continue;
    }
    assert.ok(!/>Staff Access</.test(s), f + ' has no Staff Access label');
  }
  // The single shared dropdown source: no second menu implementation exists.
  const files = fs.readdirSync(path.join(root, 'includes')).filter((f) => f.endsWith('.php'));
  const withMenu = files.filter((f) => read('includes/' + f).includes('vy-user-menu__link'));
  assert.deepEqual(withMenu, ['header_user_menu.php'], 'one dropdown implementation only');
});
