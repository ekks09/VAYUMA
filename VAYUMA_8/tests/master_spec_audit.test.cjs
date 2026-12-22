// Master build prompt audit: slim dismissable setup strip, Tier 0 header,
// collapsed upcoming, weather freshness, SW update toast, 5-slot dock,
// spec nav labels, pulse actions, offline field-action endpoint.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8').replace(/\r\n/g, '\n');

test('farm setup blueprint guides location and crop registration', () => {
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.includes('$fdShowSetupBlueprint'), 'shown when setup needs completion');
  assert.ok(dash.includes('$fdFarmHasDetails') && dash.includes('$fdFarmHasActiveCrops'), 'tracks location and crop progress');
  assert.ok(dash.includes('fd-setup-blueprint__step'), 'two-step setup UI');
  const lang = read('includes/lang_dashboard.php');
  assert.ok(lang.includes("'fd_setup_blueprint_location_title'"), 'localized location step');
  assert.ok(lang.includes("'fd_setup_blueprint_crop_title'"), 'localized crop step');
});

test('brand-new farmer (0 farms) gets the 0/4 setup state', () => {
  const lib = read('lib/farmer_dashboard.php');
  assert.ok(lib.includes('No farm yet'), 'no-farm branch');
  assert.ok(lib.includes("farm_setup.php?step=identity&intent=new"), 'registration funnel');
  assert.ok(lib.includes("$push('location', false"), 'location step open');
});

test('Tier 0 header: localized EAT date + Staff Access', () => {
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.includes('$fdEatDateLabel'), 'localized EAT date');
  assert.ok(dash.includes("$fdEatToday->format('N')"), 'weekday formatted in EAT');
  assert.ok(dash.includes('fd-eat-date'), 'date element');
  assert.doesNotMatch(read('assets/css/farmer-dashboard-redesign.css'), /\.fd-eat-date\s*\{[^}]*display:\s*none/, 'date stays visible');
  // 2026-12-19 master spec (Phase 3) removed the Staff Access entry from the TOP BAR
  // (it crowded the language selector). 2026-12-22 user order supersedes the second half
  // of that rule: the entry stays in the account dropdown for EVERY signed-in account,
  // because the staff passphrase inside onboarding.php is the actual protection.
  const headerMenu = read('includes/header_user_menu.php');
  assert.ok(!headerMenu.includes('vy-staff-entry'), 'no Staff Access entry in the top bar');
  assert.equal((headerMenu.match(/href="onboarding\.php">Staff Access<\/a>/g) || []).length, 1,
    'one unconditional Staff Access entry, in the account dropdown');
  assert.match(headerMenu, /vyIsStaffUnlocked[^>]*\)\s*:\s*\?><a class="vy-user-menu__link" href="staff_accounts\.php">Staff Accounts<\/a>/, 'single staff-unlock-gated Staff Accounts entry');
});

test('timeline upcoming sits collapsed under one toggle', () => {
  const lib = read('lib/farmer_dashboard.php');
  assert.ok(lib.includes('data-fd-upcoming'), 'details wrapper');
  assert.ok(lib.includes('fd-tl__upcoming-sum'), 'summary toggle');
  assert.ok(lib.includes('fd_tl_upcoming'), 'label key');
  const lang = read('includes/lang_dashboard.php');
  assert.ok(lang.includes("'fd_tl_upcoming' => 'Upcoming'"), 'EN upcoming');
  assert.ok(lang.includes("'fd_tl_upcoming' => 'Zijazo'"), 'SW upcoming');
});

test('weather meta shows relative freshness in EN/SW', () => {
  const wx = read('lib/farm_weather_live.php');
  assert.ok(wx.includes('td_live_updated_ago'), 'ago key used');
  assert.ok(wx.includes('td_live_updated_now'), 'now key used');
  assert.ok(wx.includes("new DateTimeZone('Africa/Nairobi')"), 'EAT anchored');
  const lang = read('includes/lang_today.php');
  assert.ok(lang.includes("'td_live_updated_ago' => 'Updated %d min ago'"), 'EN ago');
  assert.ok(lang.includes("'td_live_updated_ago' => 'Imesasishwa dakika %d zilizopita'"), 'SW ago');
  assert.ok(lang.includes("'td_live_updated_now' => 'Updated just now'"), 'EN now');
  assert.ok(lang.includes("'td_live_updated_now' => 'Imesasishwa sasa hivi'"), 'SW now');
});

test('PWA: update toast, v38 cache, new scripts precached', () => {
  const pwa = read('frontend/js/pwa.js');
  assert.ok(pwa.includes('controllerchange'), 'controllerchange listener');
  assert.ok(pwa.includes('New update ready — tap to refresh'), 'EN toast');
  assert.ok(pwa.includes('Sasisho jipya liko tayari'), 'SW toast');
  assert.ok(pwa.includes('beforeinstallprompt'), 'install prompt kept');
  const sw = read('sw.js');
// 2026-12-13 PWA finish (pin override): cache bumped to v54 with the new
// marketplace precache set — version pins track the current CACHE name.
  assert.ok(sw.includes("const CACHE = 'vayuma-public-v54'"), 'cache v54');
  assert.ok(sw.includes('fd-setup-strip.js'), 'strip script precached');
  assert.ok(sw.includes('field-actions.js'), 'field actions precached');
  const php = read('includes/pwa.php');
  // Cache-bust literals track the install-CTA fix shipped 2026-12-10 (vy-workspace-bar
  // entry + installed confirmation toast); bump pwa.js/pwa-install.css/sw together.
  assert.ok(php.includes('pwa.js?v=install-10'), 'pwa.js bumped'); // 2026-12-12 T26: welcome install CTAs never vanish (relabel-instead-of-hide)
  assert.ok(php.includes('pwa-install.css?v=install-8'), 'install css bumped'); // 2026-12-12 T26: visible installed-state CTAs
  assert.ok(read('frontend/css/pwa-install.css').includes('.va-update-toast'), 'toast styles');
});

test('dock: Overview / Crops & Livestock / +Log FAB / Market / Community / More', () => {
  const nav = read('includes/workspace_nav.php');
  assert.ok(nav.includes("'center' => ['+ Log', 'calendar.php#fc-add-h', 'activity']"), 'center def');
  assert.ok(nav.includes("'Community' => ['community.php', 'globe']"), 'community slot (new feed-first service 2026-12-12)');
  const dock = read('includes/components/floating_nav.php');
  assert.ok(dock.includes('vy-dock__center'), 'center rendered');
  assert.ok(dock.includes("data-drawer="), 'drawer hook');
  const css = read('frontend/css/mobile-app.css');
  assert.ok(css.includes('.vy-dock__center-fab'), 'FAB styles');
  assert.ok(dock.includes("$icon('plus-circle')"), 'plus-circle SVG in centre slot');
  assert.ok(read('frontend/images/icons.svg').includes('id="va-icon-plus-circle"'), 'plus-circle symbol');
  assert.ok(css.includes('.vy-dock__center-fab .va-icon'), 'centre svg sizing');
  const qd = read('assets/js/quick-drawers.js');
  assert.ok(qd.includes("getElementById('vy-drawer-'"), 'drawer-missing guard');
});

test('spec sidebar labels: Tasks & Spray / Cashbook / Local Pulse (EN+SW)', () => {
  for (const f of ['includes/workspace_nav.php', 'farmer_dashboard.php']) {
    const src = read(f);
    assert.ok(src.includes("'Tasks & Spray'"), f + ' tasks & spray');
    assert.ok(src.includes("'Cashbook'"), f + ' cashbook');
    assert.ok(src.includes("'Local Pulse'"), f + ' local pulse');
  }
  const lang = read('includes/language.php');
  for (const k of ["'nav:Tasks & Spray'=>'Kazi na Dawa'", "'nav:Cashbook'=>'Leja ya Fedha'", "'nav:Local Pulse'=>'Taarifa za Karibu'", "'nav:+ Log'=>'+ Rekodi'"]) {
    assert.ok(lang.includes(k), k);
  }
});

test('quick-add Tier 4 actions: List Produce + Record Expense/Sale', () => {
  // 2026-12-11 user override: the duplicate pulse money card was removed.
  // 2026-12-12 master-spec §8.4: the dock sheet is the quick-add sheet.
  const dock = read('includes/components/floating_nav.php');
  assert.ok(dock.includes("'List Produce'") && dock.includes('add_produce.php'), 'list action reachable');
  // 2026-12-12 master-spec §8.4 override: quick-add rows renamed.
  assert.ok(dock.includes("'Record expense'") && dock.includes("'expenses.php'"), 'record money action goes to the main ledger');
  const lang = read('includes/lang_dashboard.php');
  assert.ok(lang.includes("'fd_pulse_list' => 'List Produce'"), 'EN list');
  assert.ok(lang.includes("'fd_pulse_record' => 'Rekodi Gharama / Mauzo'"), 'SW record');
});

test('offline field-action endpoint covers stage, livestock, follow, comment, inquiry', () => {
  const api = read('api/field_action.php');
  for (const a of ['advance_stage', 'log_livestock', 'community_follow', 'community_comment', 'community_inquiry']) {
    assert.ok(api.includes("'" + a + "'"), a);
  }
  assert.ok(api.includes('vayuma_csrf_valid()'), 'CSRF');
  assert.ok(api.includes('vayuma_sync_seen('), 'idempotency check');
  assert.ok(api.includes('vayuma_sync_record('), 'idempotency record');
  assert.ok(api.includes('vayuma_vc_setup_complete('), 'community setup gate');
  assert.ok(api.includes('vayuma_vc_toggle_follow('), 'follow write');
  assert.ok(api.includes('vayuma_vc_add_comment('), 'comment write');
  assert.ok(api.includes('vayuma_vc_send_inquiry('), 'inquiry write');
  assert.ok(api.includes('vayuma_fh_lifecycle('), 'stage lifecycle');
  assert.ok(read('api/.htaccess').includes('field_action'), 'allowlisted');
  const js = read('assets/js/field-actions.js');
  assert.ok(js.includes('VayumaQueue.enqueue('), 'queue enqueue');
  assert.ok(js.includes('api/field_action.php'), 'endpoint');
  assert.ok(js.includes('data-field-action'), 'form marker');
  // Forms opt in across dashboard + community surfaces.
  assert.ok(read('lib/farmer_hub_intelligence.php').includes('data-field-action="advance_stage"'), 'stage form');
  assert.ok(read('includes/quick_drawers.php').includes('data-field-action="log_livestock"'), 'livestock form');
  assert.ok(read('lib/value_chain_community.php').includes('data-field-action="community_follow"'), 'follow form');
  assert.ok(read('lib/value_chain_community.php').includes('data-vc-follow-toggle'), 'follow flip');
  // 2026-12-12 community rebuild: the page is dropped; the new feed service
  // owns comments (api/community/comment_create.php, nested via parent_id) and
  // carries its own offline outbox in community.js.
  const page = read('community.php');
  assert.ok(page.includes('assets/js/community.js'), 'feed actions loaded');
  const cj = read('assets/js/community.js');
  assert.ok(cj.includes('outbox'), 'offline outbox');
  assert.ok(cj.includes("'parent_id'") || cj.includes('parent_id'), 'nested replies');
  assert.ok(read('api/community/comment_create.php').includes('parent_id'), 'comment endpoint nested');
});

test('community pill bar: feed tabs + circle strip (2026-12-12 rebuild)', () => {
  // Pin rewrite 2026-12-12: the old sub-topic pill screen was dropped with the
  // community redesign; the new feed-first service strips For You / Following /
  // the 15 circles (spec §4.2 .cm-strip/.cm-pill, never wraps or stacks — D1).
  const page = read('community.php');
  assert.ok(page.includes('class="cm-strip"'), 'circle strip');
  assert.ok(page.includes('id="cmStrip"'), 'strip mount');
  const js = read('assets/js/community.js');
  // Pin override 2026-12-14 (user: "category pills purely as optional filters
  // (All, Following, Crops, Livestock)"): the 15-circle pill bar of the
  // 2026-12-12 rebuild is superseded by four group filters + a circles browser.
  assert.ok(js.includes("t('all')") && js.includes("t('following')"), 'feed filter tabs');
  assert.ok(js.includes("t('crops')") && js.includes("t('livestock')"), 'optional category filters');
  assert.ok(!js.includes('addPill(c.name'), 'no wall of circle pills');
  const css = read('assets/css/community.css');
  assert.ok(css.includes('flex-wrap:nowrap'), 'pills never wrap (D1)');
  assert.ok(css.includes('overflow-x:auto'), 'strip scrolls horizontally');
});

test('PWA scroll clearance: dvh shells, dock clearance, containment, 44px Logout', () => {
  const layout = read('frontend/css/layout.css');
  assert.ok(layout.includes('height: 100vh;\n  height: 100dvh;'), 'sidebar dvh with vh fallback');
  assert.ok(layout.includes('overscroll-behavior: contain'), 'nav containment');
  assert.ok(layout.includes('scroll-padding-bottom: calc(var(--dock-height, 66px) + var(--dock-gap, 14px) * 2 + var(--safe-bottom'), 'nav scroll padding clears dock');
  assert.ok(layout.includes('padding-bottom: calc(var(--va-space-3) + var(--safe-bottom'), 'sidebar bottom safe-area');
  assert.ok(layout.includes('min-height: 44px'), 'logout 44px in layout');
  const fd = read('assets/css/farmer-dashboard.css');
  assert.ok(fd.includes('.va-sidebar--bottom .va-logout-item { min-height: 44px'), 'farmer logout 44px (was 36px)');
  assert.ok(fd.includes('.vy-drawer { position: fixed; inset: 0; z-index: 120; height: 100vh; height: 100dvh; }'), 'drawer dvh');
  assert.ok(fd.includes('scroll-padding-bottom: calc(24px + var(--safe-bottom'), 'drawer body scroll padding');
  assert.ok(fd.includes('.vy-drawer__body { overflow-y: auto; padding: 18px 20px calc(24px + var(--safe-bottom'), 'drawer body safe padding');
  const sheet = read('frontend/css/mobile-app.css');
  assert.ok(sheet.includes('overscroll-behavior: contain; scroll-padding-bottom: calc(16px + env(safe-area-inset-bottom, 0px))'), 'bottom sheet containment');
  const menu = read('frontend/css/user-menu.css');
  assert.ok(menu.includes('max-height:calc(100dvh - 72px)'), 'popover dvh');
  assert.ok(menu.includes('overscroll-behavior:contain'), 'popover containment');
  const tokens = read('assets/css/vayuma-tokens.css');
  assert.ok(tokens.includes('@media (max-width: 1024px) {\n  html { scroll-padding-bottom:'), 'page scroll padding above dock');
  const nc = read('assets/css/notification-center.css');
  assert.ok(nc.includes('overscroll-behavior: contain'), 'notification list containment');
  const sub = read('assets/css/components-subscribe.css');
  assert.ok(sub.includes('min-height: calc(100dvh - 64px)'), 'subscribe shell dvh');
// 2026-12-13 PWA finish (pin override): cache bumped to v54 with the new
// marketplace precache set — version pins track the current CACHE name.
  assert.ok(read('sw.js').includes("const CACHE = 'vayuma-public-v54'"), 'sw v54 for responsive shell assets');
  assert.ok(read('farmer_dashboard.php').includes('farmer-dashboard.css?v=20'), 'dashboard css v14');
});
