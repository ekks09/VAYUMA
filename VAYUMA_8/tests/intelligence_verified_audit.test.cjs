// Intelligence wiring + verified-only marketplace + notification bell audit.
//  - Regression: farmer_dashboard.php shipped with a missing `?>` after the
//    today-hub try/catch and a duplicated `<?php` before Zone 4 (production
//    500 on Render, 2026-12-07). Both patterns are locked out here; the
//    wasm TOKEN_PARSE lint over all 428 PHP files is the deeper proof.
//  - Guidance is wired exactly once per surface: subscription banner
//    (trial hidden), activation checklist (gone when done), next-steps
//    (capped, snoozable, skips checklist/setup keys), Zone 3 today-hub
//    with intel/daily-plan fallback. The dead $dashRecs query is gone.
//  - Notification bell now renders in the shared dashboard sidebar (guarded
//    against double-render) and the flagship header carries a badge driven
//    by the already-computed unread count.
//  - Marketplace listing is verified-only: page notice + endpoint gate both
//    read stakeholder_profiles.verification_status via one fail-closed
//    helper; copy exists in EN + SW.
//  - Floating AI launcher ships via pwa.php on ui_simple pages (dashboard
//    included); storefront price is prominent (three card actions kept).
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

test('dashboard source is balanced and four zones render in the intended order', () => {
  const dash = read('farmer_dashboard.php');
  assert.doesNotMatch(dash, /<\?php\s*<\?php/, 'no duplicated <?php open tag');
  // 2026-12-12 user override (mobile PWA card order).
  // 2026-12-12 master-spec §7 override: money zone leads the field zones: money -> weather -> today -> crops.
  const zones = ['class="fd-zone-cash', 'class="fd-zone-wx', 'class="vy-bento-card fd-zone-focus',
    'class="vy-bento-card fd-zone-crop'].map(token => dash.indexOf(token));
  assert.ok(zones.every(position => position >= 0), 'all four zone sections are present');
  assert.ok(zones.every((position, index) => index === 0 || position > zones[index - 1]),
    'cash, weather, Focus, then crop progress are ordered');
  assert.ok(dash.includes('WeatherService.php'), 'weather service is wired before the weather bar');
  assert.doesNotMatch(dash, /wx_verdict|fdVerdictHtml/, 'legacy duplicate weather verdict removed');
});

test('dead dashboard recommendations query removed', () => {
  const dash = read('farmer_dashboard.php');
  assert.ok(!dash.includes('$dashRecs'), 'no unused $dashRecs variable');
  assert.ok(!dash.includes('dashboard recommendations card skipped'), 'dead query block gone');
});

test('guidance stays concise and the dashboard Focus uses real task sources', () => {
  const dash = read('farmer_dashboard.php');
  // Pin override 2026-12-14 (user: "Welcome farmer UI barner never dismisses"):
  // the dashboard now passes dismissFree=true so the info strip is dismissable.
  assert.ok(dash.includes("render_subscription_banner($conn, $userId, true, ['hide_active_trial' => true])"), 'banner hides active trial and is dismissable');
  assert.ok(dash.includes("!$vayumaActivation['all_done']"), 'checklist only while incomplete');
  assert.ok(dash.includes('vayuma_ns_render(vayuma_ns_steps('), 'next-steps engine rendered');
  assert.ok(dash.includes('VAYUMA_NS_CHECKLIST_KEYS'), 'next-steps skips checklist keys (no double guidance)');
  assert.ok(dash.includes('vayuma_intel_ensure_todos('), 'intelligence supplies Focus tasks');
  assert.ok(dash.includes('$dpState') && dash.includes('$intelTodos'), 'daily plan and intelligence are fallbacks');
  assert.ok(dash.includes('fd-zone-focus') && dash.includes('data-ai-open'), 'Focus includes the contextual AI action');
  assert.doesNotMatch(dash, /vayuma_td_render_hub\(|vayuma_intel_render_strip\(|vayuma_intel_render_todos\(/,
    'removed dashboard panels do not return');
  const ns = read('lib/next_steps.php');
  assert.ok(ns.includes('VAYUMA_NS_MAX'), 'next-steps capped by design');
  assert.ok(ns.includes('never writes notifications'), 'engine is pull-only (no notification spam)');
});

test('notification bell mounted in shared sidebar, render-once guarded', () => {
  const bell = read('includes/notification_bell.php');
  assert.ok(bell.includes("$GLOBALS['vyBellRendered']"), 'bell guards double-render');
  assert.ok(bell.includes("define('VAYUMA_NC_ASSETS', true)"), 'assets emitted once');
  const side = read('includes/dashboard_sidebar.php');
  assert.ok(side.includes("require __DIR__ . '/notification_bell.php'"), 'sidebar includes bell');
  assert.ok(read('includes/header_user_menu.php').includes('notification_bell.php'), 'topbar pages keep their bell');
});

test('flagship header carries unread badge from the computed count', () => {
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.includes('dashboard_sidebar.php'), 'shared sidebar is mounted');
  assert.ok(read('includes/dashboard_sidebar.php').includes("require __DIR__ . '/notification_bell.php'"),
    'sidebar bell provides the notification entry point');
  assert.ok(read('includes/notification_bell.php').includes('notifications.php'), 'bell links to notification centre');
  assert.ok(read('includes/notification_bell.php').includes('vy-bell__badge'), 'shared header badge rendered when unread');
  assert.ok(read('includes/notification_bell.php').includes('vayuma_nc_bell_label'), 'accessible label from nc lib');
  assert.ok(read('assets/css/premium-craft.css').includes('.fd-nc-badge'), 'badge styled in craft layer');
  assert.ok(read('assets/js/notification-center.js').includes("credentials: 'same-origin'"), 'feed poll sends session cookie');
  assert.ok(read('api/notification_center.php').includes('vayuma_csrf_valid()'), 'endpoint CSRF-checked');
});

test('verified-only listing: one fail-closed helper', () => {
  const helper = read('lib/farmer_verification.php');
  assert.ok(helper.includes("=== 'verified'"), 'requires fully verified status');
  assert.ok(helper.includes('stakeholder_profiles WHERE user_id = ?'), 'prepared statement on profiles');
  assert.strictEqual(helper.match(/return false/g)?.length >= 3, true, 'every failure path returns false');
});

test('add-produce never blocks listing on verification (2026-12-13 user order)', () => {
  // 2026-12-13 user override: the identity-verification wall made the whole
  // marketplace unusable (profile saves failed, no one could reach the form).
  // Pins updated: the advisory notice stays, the form ALWAYS renders, and the
  // save endpoint requires login + CSRF only — no verification gate.
  const page = read('add_produce.php');
  assert.ok(page.includes('vayuma_farmer_is_verified($conn'), 'page computes verification');
  // Pin override 2026-12-15 user (market header collisions — farmer-first mobile redesign): the pre-listing advisory CARD is removed
  // (it pushed the name field below the fold); the language copy stays and
  // verification still never gates listing.
  assert.ok(!page.includes("t('mkt_verified_required_title')"), 'advisory card removed from the form page');
  // PIN OVERRIDE (2026-12-26 listing redesign): the rebuilt form keeps the rule at the endpoint it protects.
  const saveRule = read('auth/save_produce_listing.php');
  assert.match(saveRule, /verification must never block listing/i, 'unblock documented at the save endpoint');
  const save = read('auth/save_produce_listing.php');
  assert.ok(!save.includes('vayuma_farmer_is_verified($conn'), 'save endpoint does not gate on verification');
  assert.ok(save.includes('vayuma_csrf_valid()'), 'CSRF still enforced');
  assert.ok(save.includes('vayuma_fail_produce_listing'), 'shared failure path kept');
});

test('verified-gate copy exists in EN and SW', () => {
  const lang = read('includes/language.php');
  for (const key of ['mkt_verified_required_title', 'mkt_verified_required_body', 'mkt_verified_required_cta']) {
    assert.strictEqual(lang.match(new RegExp(`'${key}'\\s*=>`, 'g'))?.length, 2, key + ' defined in both dictionaries');
  }
});

test('storefront: prominent KES price, three card actions intact', () => {
  // 2026-12-11 user override: cards render from lib/market_store.php (compact
  // store card — bold tabular price + three small actions), KES formatting
  // delegates to the storefront helper.
  const market = read('market_connect.php');
  const storeLib = read('lib/market_store.php');
  assert.ok(storeLib.includes('mkt-product-card__price tnum'), 'price is bold/tabular (compact store card)');
  assert.ok(storeLib.includes('vayuma_ms_kes($price)') && storeLib.includes('vayuma_market_kes('), 'price uses the KES helper');
  assert.ok(storeLib.includes("t('mkt_view_details')"), 'explicit details action kept for keyboard users');
  assert.ok(storeLib.includes("t('mkt_order_reserve')") && storeLib.includes("t('mkt_message_seller')"), 'order + message actions remain');
  assert.ok(market.includes("verification_status = 'verified'"), 'verified-sellers filter intact');
});

test('floating AI launcher ships on the dashboard shell', () => {
  const pwa = read('includes/pwa.php');
  // 2026-12-12 scroll-fix cache bust (user order: the fix must reach every phone)
  // 2026-12-12 T21 r2: v20→v21 — scroll pin fix + launcher restore cache-bust.
  // 2026-12-12 T23: v21→v22 — stream tag + wrapper-rule scroll root-cause fix.
  assert.ok(pwa.includes('frontend/css/ai-chat.css?v=23'), 'ai-chat CSS loaded for signed-in members');
  assert.ok(pwa.includes('frontend/js/ai-chat.js?v=22'), 'ai-chat JS loaded for signed-in members');
  assert.ok(read('farmer_dashboard.php').includes("require_once __DIR__ . '/includes/ui_simple.php'"), 'dashboard rides ui_simple -> pwa.php');
  assert.ok(read('frontend/js/ai-chat.js').includes('vayuma-ai-fab'), 'launcher element created by ai-chat.js');
});
