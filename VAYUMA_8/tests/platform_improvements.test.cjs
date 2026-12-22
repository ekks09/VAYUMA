const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const app = path.join(__dirname, '../vayuma');
const read = (file) => fs.readFileSync(path.join(app, file), 'utf8');

test('the account menu offers Staff Access to everyone and keeps the roster gated', () => {
  const dashboard = read('farmer_dashboard.php');
  const menu = read('includes/header_user_menu.php');
  const staffGate = read('includes/staff_admin_nav.php');
  assert.ok(!dashboard.includes('hideNonStaffTopbarEntry'), 'dead topbar staff flag removed with the entry');
  /* 2026-12-22 (user: "make Sure Staff Access is Visible On all User accounts, some
     complain they Cant see Staff Access portal from the User Profile") reversed the
     earlier "remove Staff Access from the dropdown" order: the ENTRY is unconditional,
     access is still decided by onboarding.php's passphrase. Asserting the old rule here
     would have let a future edit delete the entry again. */
  assert.ok(menu.includes('href="onboarding.php">Staff Access</a>'), 'portal entry offered to every signed-in account');
  assert.ok(!menu.includes('vy-staff-entry'), 'no separate staff pill in the top bar');
  assert.ok(!menu.includes('href="admin_dashboard.php"') && !menu.includes('href="admin.php"'),
    'admin destinations stay inside the portal (2026-12-14 order)');
  assert.ok((menu.match(/href="staff_accounts\.php"/g) || []).length === 1, 'exactly one roster entry');
  assert.match(menu, /!empty\(\$vyIsStaffUnlocked\)[\s\S]{0,80}staff_accounts\.php/, 'roster stays unlock-gated');
  assert.match(staffGate, /vayuma_staff_unlocked|staff.*passphrase|staff.*session/i);
});

test('farmer date and weather always have useful EAT-aware states', () => {
  const dashboard = read('farmer_dashboard.php');
  const css = read('assets/css/farmer-dashboard-redesign.css');
  const language = read('includes/lang_dashboard.php');
  assert.match(dashboard, /\$fdEatDateLabel/);
  assert.match(dashboard, /new DateTimeZone\('Africa\/Nairobi'\)/);
  assert.match(dashboard, /fd_zone_wx_unavailable/);
  assert.match(dashboard, /fd_zone_wx_retry/);
  assert.match(dashboard, /fd_zone_wx_setup/);
  assert.doesNotMatch(css, /\.fd-eat-date\s*\{[^}]*display:\s*none/);
  for (const key of ['fd_zone_wx_unavailable', 'fd_zone_wx_setup', 'fd_zone_wx_retry', 'fd_zone_wx_updated_now', 'fd_zone_wx_updated_ago']) {
    assert.equal(language.match(new RegExp("'" + key + "'\\s*=>", 'g'))?.length, 2, key + ' has EN/SW copy');
  }
});

test('intelligence uses only the requested forecast date and measured weather for weather actions', () => {
  const intelligence = read('lib/farm_intelligence.php');
  assert.match(intelligence, /\$day = \$days\[\$date\] \?\? null/);
  assert.match(intelligence, /\(string\)\(\$candidate\['date'\] \?\? ''\) === \$date/);
  assert.doesNotMatch(intelligence, /reset\(\$days\)/);
  assert.match(intelligence, /if \(empty\(\$wx\['measured'\]\)\)/);
  assert.match(intelligence, /empty\(\$wx\['measured'\]\) \|\| !vayuma_intel_gates_met/);
});

test('notification bursts render one toast with a route to the notification centre', () => {
  const script = read('assets/js/notification-center.js');
  assert.match(script, /var MAX_VISIBLE = 1/);
  assert.match(script, /fresh\.slice\(1\)\.forEach\(function \(it\) \{ markSeen\(it\.id\); \}\)/);
  assert.match(script, /var urgency = \{ red: 0, amber: 1, neutral: 2 \}/);
  assert.match(script, /more\.href = cfg\.centre/);
  assert.match(script, /toast\(fresh\[0\], 0, fresh\.length - 1\)/);
});

test('market listings use keyboard-accessible detail links, not clickable articles', () => {
  const market = read('market_connect.php');
  // 2026-12-11 user override: product cards render from lib/market_store.php
  // (shared by the page and the endless AJAX feed).
  const lib = read('lib/market_store.php');
  const css = read('assets/css/storefront.css');
  assert.match(lib, /aria-labelledby="mkt-product-title-/);
  assert.match(lib, /class="mkt-product-card__title" href="produce_details\.php\?id=/);
  assert.doesNotMatch(market, /onclick="window\.location\.href/);
  assert.match(css, /\.mkt-product-card__title:focus-visible/);
  assert.match(css, /prefers-reduced-motion:\s*reduce/);
});
