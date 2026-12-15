'use strict';
// 2026-12-13 (user correction: "revert what you did ... reverting Admin back
// into Staff Access and adding those Admin privileges inside Staff Access
// Admin which I had the passphrase set to unlock"). Pins:
//  1. The Admin entry lives INSIDE Staff Access (staff_accounts.php Admin
//     Portal, passphrase-unlocked) — the top header keeps its exact previous
//     layout (Admin never expands into the topbar again).
//  2. Unlocked Staff Access admin = full admin access (unified gate on every
//     admin page: allow-list OR live passphrase unlock).
//  3. The Market page self-heals and can never die to the fatal-guard card.
//  4. The store theme scope is consistent (produce_details inside .vayuma-store).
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

test('Admin lives inside Staff Access; the top header stays untouched', () => {
  const staff = read('staff_accounts.php');
  assert.ok(staff.includes('id="admin-portal"'), 'Admin Portal section inside Staff Access');
  assert.ok(staff.includes('name="admin_passphrase"'), 'passphrase entry kept');
  const dashboard = read('admin_dashboard.php');
  for (const page of ['admin_dashboard.php', 'admin_verification.php', 'admin.php',
    'admin_subscriptions.php', 'admin_marketplace.php', 'admin_categories.php',
    'admin_ai_dashboard.php', 'admin_agro_knowledge.php', 'admin_agro_rules.php', 'admin_setup.php']) {
    assert.ok(dashboard.includes("'href' => '" + page + "'") || dashboard.includes('href="' + page + '"'), 'Control Room reaches ' + page);
  }
  const menu = read('includes/header_user_menu.php');
  assert.ok(menu.includes('$vyIsAdmin = function_exists(\'vayuma_account_is_site_admin\') && vayuma_account_is_site_admin($vyUserIdInt);'),
    'topbar Admin link is allow-list-only again (2026-12-13 revert: it crowded the language selector)');
  const admin = read('admin.php');
  assert.ok(!admin.includes('href="admin_setup.php">Database Setup'), 'admin top nav restored (no added links)');
  assert.ok(!admin.includes('href="staff_accounts.php">Staff accounts'), 'admin top nav restored');
});

test('passphrase unlock equals full admin access on every admin page', () => {
  const lib = read('includes/account_admin.php');
  assert.ok(lib.includes('function vayuma_admin_panel_access'), 'unified helper');
  for (const f of ADMIN_PAGES) {
    const s = read(f);
    assert.ok(s.includes('vayuma_admin_panel_access()'),
      f + ' uses the single allow-list or Staff Access admin-unlock gate');
    assert.ok(s.includes('account_admin.php'), f + ' loads the gate helper');
  }
});

test('admin mutation endpoints honor the same Staff Access unlock as their pages', () => {
  for (const f of ['auth/admin_update_verification.php', 'auth/admin_bank_verify.php', 'auth/admin_verify.php', 'auth/bank_proof.php']) {
    const s = read(f);
    assert.ok(s.includes('vayuma_admin_panel_access()'), f + ' uses the shared admin gate');
  }
  assert.ok(read('auth/admin_verify.php').includes('vayuma_csrf_valid()'), 'legacy verification mutation requires CSRF');
});

test('the Market page self-heals and never dies to the fatal-guard card', () => {
  const market = read('market_connect.php');
  assert.ok(market.includes('vayuma_setup_autoload($conn, 300)'), 'schema self-heal before queries');
  assert.ok(market.includes('catch (Throwable $mktListError)'), 'listing queries guarded');
  assert.ok(market.includes('while ($result && ($msRow = $result->fetch_assoc()))'), 'result loop guarded');
  const store = read('lib/market_store.php');
  assert.ok(store.includes('catch (Throwable $msListError)'), 'store list guarded');
  const setup = read('lib/setup_databases.php');
  assert.ok(setup.includes("'mp_listing_images', 'market_quotes'"), 'market pillars trigger the migration run');
});

test('store theme scope is consistent on product pages', () => {
  const pd = read('produce_details.php');
  assert.ok(pd.includes('<main class="va-page-main vayuma-store"'), 'produce details carries the store scope class');
});
