#!/usr/bin/env node
/**
 * VAYUMA — Staff Access must be findable from any account (2026-12-22 user report).
 *
 * "Make sure Staff Access is Visible On all User accounts — some complain they can't
 * see the Staff Access portal from the User Profile." Two orders now have to hold at
 * once, and this file is where that compromise is written down:
 *
 *   • The ENTRY is offered to every signed-in account, on every surface a member can
 *     reach their account from — because showing a locked door is not opening it.
 *     onboarding.php decides access: the VAYUMA_STAFF_ONBOARD_KEY passphrase (5 tries
 *     per account per 15 min) and, when set, VAYUMA_ONBOARDING_PHONES.
 *   • Staff/admin DESTINATIONS still never appear in shared role navigation
 *     (2026-12-14 order): the sidebar belongs to the farmer, not to the portal.
 *
 * Runs offline: it reads source. tests/user_menu.php renders the real menu and checks
 * the entries that file describes.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

test('the account menu offers Staff Access to any signed-in session', () => {
  const menu = read('includes/header_user_menu.php');
  // The only gate on the block is "is there a session at all".
  assert.match(menu, /if \(isset\(\$_SESSION\['user_id'\]\) && \(\$_SESSION\['logged_in'\] \?\? false\) === true\)/,
    'menu renders for every authenticated account, not a role subset');
  const staffLine = menu.slice(menu.indexOf('href="onboarding.php">Staff Access<') - 400, menu.indexOf('href="onboarding.php">Staff Access<') + 40);
  assert.doesNotMatch(staffLine, /\$vyIsAdmin|\$vyIsStaffUnlocked|role ===/, 'the Staff Access link itself is unconditional');
  assert.ok(menu.includes("href=\"staff_accounts.php\">Staff Accounts</a><?php endif; ?>")
    && menu.includes('!empty($vyIsStaffUnlocked)'), 'the roster stays unlock-gated');
});

test('the profile page names Staff Access outright — the page in the complaint', () => {
  const profile = read('profile.php');
  assert.ok(profile.includes('id="su-staff"'), 'profile.php carries a labelled Staff Access card');
  assert.ok(profile.includes("t('su_staff_link')"), 'localised action label, not a hardcoded string');
  assert.ok(profile.includes("href=\"onboarding.php\""), 'the card opens the portal');
  // and the reason it exists next to the account menu
  assert.match(profile, /2026-12-22 user order/, 'the decision is documented where it was made');
});

test('both languages ship the Staff Access copy', () => {
  const lang = read('includes/lang_setup.php');
  const en = lang.slice(lang.indexOf("'su_staff_title'"), lang.indexOf("'su_notif_link'", lang.indexOf("'su_staff_title'")));
  const sw = lang.slice(lang.lastIndexOf("'su_staff_title'"), lang.lastIndexOf("'su_notif_link'"));
  for (const key of ['su_staff_title', 'su_staff_note', 'su_staff_link']) {
    assert.ok(en.includes(`'${key}'`), `${key} missing from English`);
    assert.ok(sw.includes(`'${key}'`), `${key} missing from Kiswahili`);
  }
  assert.match(sw.slice(sw.indexOf("'su_staff_title'"), sw.indexOf("'su_staff_link'")), /Wafanyakazi/, 'Kiswahili label, not English');
});

test('the account-menu trigger is discoverable on phones', () => {
  const menu = read('includes/header_user_menu.php');
  assert.ok(menu.includes('<span class="vy-user-menu__label" aria-hidden="true">Menu</span>'),
    'the avatar trigger is labelled');
  assert.ok(menu.includes('title="Account menu — Profile, Staff Access, notifications, sign out"'),
    'and its purpose is stated before it is opened');
  const css = read('assets/css/farmer-dashboard.css');
  assert.ok(css.includes('.vy-user-menu__label { display: none;'), 'hidden on wide screens, where the pill already labels it');
  const small = css.slice(css.indexOf('@media (max-width: 720px)'), css.indexOf('@media (max-width: 720px)') + 400);
  assert.ok(small.includes('.vy-user-menu__label { display: inline; }'), 'shown where the name and role are hidden');
  assert.ok(small.includes('.vy-user-menu__meta { display: none; }'), 'the same breakpoint hides the pill text — that is why the label exists');
});

test('showing the door is not opening it — the portal still checks the passphrase', () => {
  const gate = read('onboarding.php');
  assert.ok(gate.includes('vayuma_onboarding_unlock_attempt($conn, $staffId, $passphrase)'),
    'server-side passphrase check, counted per account');
  assert.ok(gate.includes('vayuma_onboarding_staff_authorized($conn, $staffId)'),
    'and the staff allow-list is a second, separate decision');
  assert.ok(gate.includes("'Too many attempts. Try again after 15 minutes.'"), 'rate limit message, not a silent no');
  assert.ok(gate.includes('session_regenerate_id(true)'), 'unlock rotates the session id');
});

test('staff destinations still stay out of shared role navigation', () => {
  const shared = ['includes/dashboard_sidebar.php', 'includes/dashboard_generic_sidebar.php', 'includes/workspace_nav.php'];
  for (const file of shared) {
    const src = read(file);
    for (const href of ['onboarding.php', 'staff_accounts.php', 'admin_dashboard.php', 'admin.php']) {
      assert.ok(!src.includes(`href="<?= $h('$href') ?>"`) && !src.includes(`'href' => '$href'`),
        `${file} must not link ${href} (2026-12-14 order: portal-only)`);
    }
    assert.match(src, /Staff Access|staff\/admin destinations/i, `${file} records why the links are absent`);
  }
});

test('every page with an account header gets the menu through one shared path', () => {
  const topbar = read('includes/dashboard_topbar.php');
  assert.ok(topbar.includes("require __DIR__ . '/header_user_menu.php'"), 'topbar renders the shared menu');
  assert.ok(read('includes/ui_simple.php').includes("require __DIR__ . '/dashboard_topbar.php'"),
    'the simple shell goes through the same topbar');
  // Pages that hide the shared topbar are the exception and must say so.
  const hidden = ['market_connect.php', 'produce_details.php']
    .filter((f) => read(f).includes('$hideDashboardTopbar = true'));
  assert.deepEqual(hidden.sort(), ['market_connect.php', 'produce_details.php'],
    'the two storefront pages keep their own chrome — no account menu by design');
});

test('one name per destination — the redundancy the user reported cannot come back', () => {
  // staff_accounts.php was reachable under "Manage accounts" AND "Staff Accounts" AND
  // "Staff accounts" AND "Accounts & access", and admin_dashboard.php as "Admin dashboard"
  // next to "Admin Control Room". Two menu rows with three vocabularies is what made the
  // Account dropdown read as duplicate Admin links. The canonical helper now names each
  // destination once, and no single surface offers both at the same time.
  const nav = read('includes/staff_admin_nav.php');
  assert.ok(nav.includes("'Manage accounts' => ['staff_accounts.php'"), 'roster has one label');
  assert.ok(nav.includes("'Admin Control Room' => ['admin_dashboard.php'"), 'control room has one label');
  assert.doesNotMatch(nav, /'Admin dashboard'/, 'the old "Admin dashboard" wording is gone');
  assert.doesNotMatch(nav, /'Staff accounts'/, 'the old "Staff accounts" wording is gone');

  const menu = read('includes/header_user_menu.php');
  assert.equal((menu.match(/href="(admin_dashboard|admin)\.php"/g) || []).length, 0,
    'the shared account menu never carries an admin destination');
  assert.equal((menu.match(/href="staff_accounts\.php"/g) || []).length, 1, 'roster appears once');
});
