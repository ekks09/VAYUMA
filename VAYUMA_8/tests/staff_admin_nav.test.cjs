// Staff Access portal + Admin reintegration audit:
//  - One session-gated helper (includes/staff_admin_nav.php) feeds the
//    mobile dock, both desktop sidebars and the account menu, so portal
//    entry points survive shell redesigns.
//  - Staff group requires the passphrase unlock; Admin group requires the
//    site-admin allow-list. Every destination re-checks server-side.
//  - Every admin/staff page is linked from the canonical set, every href
//    resolves to a real file, and dock icons exist in icons.svg.
//  - Standalone admin pages that lost their document head/nav in earlier
//    redesigns are whole documents again with section nav.
//  - Dark-on-dark text fixes: staff portal light-surface reset lives in
//    premium-craft.css; admin pages no longer paint #087d42 on the dark
//    canvas (the one remaining use sits on a white button).
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');
const exists = (rel) => fs.existsSync(path.join(root, rel));

const ADMIN_PAGES = ['admin_dashboard.php', 'admin.php', 'admin_verification.php',
  'admin_subscriptions.php', 'admin_marketplace.php', 'admin_categories.php',
  'admin_ai_dashboard.php', 'admin_agro_knowledge.php', 'admin_agro_rules.php'];
const STAFF_PAGES = ['onboarding.php', 'staff_accounts.php'];

test('helper gates on staff unlock + site-admin allow-list, fail-closed', () => {
  const helper = read('includes/staff_admin_nav.php');
  assert.ok(helper.includes('vayuma_staff_unlocked'), 'staff gate uses passphrase unlock state');
  assert.ok(helper.includes('vayuma_account_is_site_admin'), 'admin gate uses allow-list');
  assert.ok(helper.includes("($_SESSION['logged_in'] ?? false) !== true"), 'logged-out users get no portal links');
  assert.ok(helper.includes("'staff' => false, 'admin' => false"), 'defaults are closed');
});

test('canonical set links every staff/admin page and every href resolves', () => {
  const helper = read('includes/staff_admin_nav.php');
  for (const page of [...STAFF_PAGES, ...ADMIN_PAGES]) {
    assert.ok(helper.includes(`'${page}'`), page + ' in canonical set');
    assert.ok(exists(page), page + ' exists on disk');
  }
  // The tick endpoint is a POST processor, never a nav destination.
  assert.ok(!helper.includes('admin_subscription_tick.php'), 'tick endpoint not linked');
});

test('dock icons referenced by the helper exist in icons.svg', () => {
  const helper = read('includes/staff_admin_nav.php');
  const svg = read('frontend/images/icons.svg');
  const icons = [...helper.matchAll(/=> \['[a-z_]+\.php', '([a-z0-9-]+)'\]/g)].map((m) => m[1]);
  assert.ok(icons.length >= 11, 'icon per destination');
  for (const icon of icons) {
    assert.ok(svg.includes(`id="va-icon-${icon}"`), 'icon exists: ' + icon);
  }
});

test('shared navigation carries NO staff/admin destinations (2026-12-14 user order)', () => {
  // Pin rewrite 2026-12-14 (user: "Admin options have been added to the
  // sidebar ... also staff access on the sidebar ... i want those options
  // hidden behind Staff Access portal only"; PR #81 standing rejection of
  // admin entries in shared headers): the dock/sidebar/menus must never
  // render portal destinations — only the Staff Access portal itself does.
  const nav = read('includes/workspace_nav.php');
  assert.ok(!nav.includes('vayuma_staff_admin_groups()'), 'dock merges no portal groups');
  assert.ok(!nav.includes('$saGroups,'), 'farmer sheet carries no portal group');
  assert.strictEqual(nav.match(/\+ \$saFlat/g)?.length ?? 0, 0, 'overflows carry no portal links');
  // Portal-internal helper stays for admin_crumb.php.
  const crumb = read('includes/admin_crumb.php');
  assert.ok(crumb.includes('vayuma_staff_admin_links()'), 'portal crumb keeps its links');
});

test('desktop sidebars render NO portal group (2026-12-14 user order)', () => {
  const side = read('includes/dashboard_sidebar.php');
  assert.ok(!side.includes('vayuma_staff_admin_groups()'), 'dashboard_sidebar carries no portal group');
  const generic = read('includes/dashboard_generic_sidebar.php');
  assert.ok(!generic.includes('vayuma_staff_admin_links()'), 'generic sidebar carries no portal links');
});

test('account menu exposes Staff Access and preserves separate Staff Accounts', () => {
  const menu = read('includes/header_user_menu.php');
  assert.ok(!menu.includes('href="admin_dashboard.php">Admin</a>'), 'no topbar Admin pill');
  assert.ok(!menu.includes('admin_dashboard.php'), 'no admin links in the shared menu');
  // 2026-12-22 user order: the entry is visible to every signed-in account; the
  // passphrase (and optional phone allowlist) enforced inside onboarding.php is the gate.
  assert.ok(menu.includes('href="onboarding.php">Staff Access</a>'), 'Staff Access is in account menu');
  assert.ok(!/if \(!empty\(\$vyIsStaff\}\)\)/.test(menu) && !menu.includes('if (!empty($vyIsStaff)): ?>'),
    'no eligibility conditional left on the entry');
  assert.ok(!menu.includes('$vyStaffPhones'), 'the menu no longer reads the staff phone list');
  assert.ok(!menu.includes("require_once __DIR__ . '/onboarding_config.php'"),
    'menu dropped its onboarding includes (they existed only for that query)');
  assert.ok(!menu.includes('vy-staff-entry'), 'no Staff Access in the main navigation');
  assert.ok(menu.includes("if (!empty($vyIsStaffUnlocked)): ?>"), 'Staff Accounts remains unlock-gated');
  assert.ok(menu.includes('href="staff_accounts.php">Staff Accounts</a>'), 'Staff Accounts stays separate');
  assert.equal((menu.match(/href="onboarding\.php">Staff Access/g) || []).length, 1, 'exactly one Staff Access entry');
  assert.equal((menu.match(/href="staff_accounts\.php">Staff Accounts/g) || []).length, 1, 'exactly one Staff Accounts entry');
});

test('Staff Access menu offers ONE admin destination, chosen by permission', () => {
  // 2026-12-22 user: "inside Staff Access I see two Admin links, one is Manage Accounts
  // the other is Admin Control Room — reduce these redundancies." The dropdown now emits
  // a single row; each destination stays reachable because the page it opens carries the
  // other for the people allowed to use it.
  const onb = read('onboarding.php');
  assert.ok(onb.includes('vayuma_account_is_site_admin'), 'menu checks site-admin');
  assert.ok(onb.includes('$vayMenuCanAdmin'), 'and the staff-admin unlock');
  const menuStart = onb.indexOf('onboard-account-menu');
  // onboarding.php renders a second, pre-unlock document earlier in the file, so bound
  // the slice forward from the menu rather than by the first logout.php match anywhere.
  const menuBlock = onb.slice(menuStart, onb.indexOf('auth/logout.php', menuStart));
  assert.ok(menuStart !== -1 && menuBlock.length > 100, 'the Account menu block was located');
  assert.equal((menuBlock.match(/class="onboard-accounts-link"/g) || []).length, 1,
    'exactly one admin-style row in the Account menu, not two');
  assert.ok(menuBlock.includes("$vayMenuCanAdmin ? 'admin_dashboard.php' : 'staff_accounts.php'"),
    'admins land in the Control Room, staff-only members in the roster');
  assert.ok(read('admin_dashboard.php').includes("'href' => 'staff_accounts.php'"),
    'Control Room sidebar carries "Accounts & access" so the roster is one click inside it');
  assert.ok(read('staff_accounts.php').includes('admin_dashboard.php'),
    'the roster carries the Control Room card for whoever is admin-active');
});

test('standalone admin pages are whole documents with section nav', () => {
  const ai = read('admin_ai_dashboard.php');
  assert.ok(ai.includes('<!doctype html>'), 'ai dashboard has a document head');
  assert.ok(ai.includes("require __DIR__ . '/includes/pwa.php'"), 'ai dashboard loads the app shell CSS');
  assert.ok(ai.trimEnd().endsWith('</html>'), 'ai dashboard closes the document');
  for (const page of ADMIN_PAGES) {
    assert.ok(ai.includes(`'${page}'`), 'ai dashboard navLinks include ' + page);
  }
  const mkt = read('admin_marketplace.php');
  assert.ok(mkt.includes('fw-subnav'), 'marketplace renders its section nav (was a dead $navLinks)');
  for (const page of ADMIN_PAGES) {
    assert.ok(mkt.includes(`'${page}'`), 'marketplace navLinks include ' + page);
  }
  assert.ok(read('admin_categories.php').includes('admin_crumb.php'), 'categories includes crumb nav');
  assert.ok(read('admin_verification.php').includes('admin_crumb.php'), 'verification includes crumb nav');
  const adminPhp = read('admin.php');
  for (const page of ['admin_ai_dashboard.php', 'admin_categories.php', 'admin_marketplace.php', 'onboarding.php']) {
    assert.ok(adminPhp.includes(`href="${page}"`), 'admin.php header links ' + page);
  }
});

test('no dark-green text on the dark canvas in admin headers', () => {
  assert.ok(!read('admin_verification.php').includes('#087d42'), 'verification: no #087d42 left');
  const adminPhp = read('admin.php');
  assert.ok(!adminPhp.includes('style="color:#087d42;font-size:24px"'), 'admin.php title fixed');
  assert.ok(!adminPhp.includes('style="color:#087d42;font-weight:700"'), 'admin.php review link fixed');
  assert.ok(adminPhp.includes('background:#fff;color:#087d42'), 'white-button label keeps readable green');
});

test('staff portal contrast reset ships in premium-craft.css', () => {
  const css = read('assets/css/premium-craft.css');
  assert.ok(css.includes('html body:has(.onboard)'), 'light surface scoped to .onboard pages');
  assert.ok(css.includes('background-color: #f5f9f5'), 'staff light canvas restored');
  assert.ok(css.includes('color-scheme: light'), 'native controls follow the light theme');
});
