// Bottom-nav bug fix audit: icon-only dock (no mid-word wraps at 360px),
// full dock-footprint clearance on page containers/drawers/sheets so
// Save/Submit is never hidden, shield FAB parked clear of the dock top.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');

test('dock labels visible (D02), every slot has aria-label + title', () => {
  const dock = read('includes/components/floating_nav.php');
  // Primary links, centre action and More summary all carry translated
  // aria-label AND title; visible text spans carry the hide-me class.
  assert.ok(dock.includes('aria-label="\' . $a11y . \'" title="\' . $a11y . \'"'), 'primary aria+title');
  assert.ok(dock.includes('aria-label="\' . $cA11y . \'" title="\' . $cA11y . \'"'), 'centre aria+title');
  assert.ok(dock.includes('\'" title="\' . $h($tr(\'dock_more\', \'More\'))'), 'more title');
  assert.strictEqual((dock.match(/class="m-nav__label"/g) || []).length, 3, 'label spans: primary, centre, more');
  const brand = read('frontend/css/brand-system.css');
  // 2026-12-12 master-spec D02 override: nav labels are shown (11px), not hidden.
  assert.ok(brand.includes('html body .m-nav .m-nav__label { display: block;'), 'brand shows nav labels');
  const mob = read('frontend/css/mobile-app.css');
  assert.ok(mob.includes('.m-nav .m-nav__label { display: block;'), 'mobile-app shows nav labels');
  // Dock tap targets stay >= 44px and the active pill survives icon-only.
  assert.ok(brand.includes('html body .m-nav > a.is-active'), 'active pill kept');
  assert.ok(brand.includes('html body .m-nav > .m-sheet.is-active > summary'), 'overflow destination keeps an active indicator');
  assert.ok(dock.includes('$moreCurrent'), 'current overflow route is computed server-side');
  // 2026-12-11 user override: the log sheet now opens the smart farm-log
  // flows (money logging is a first-class action).
  // 2026-12-12 master-spec §8.4 override: quick-add rows.
  assert.ok(dock.includes("['Record expense', 'expenses.php', 'money', 'money']"), 'log sheet actions carry scannable icons and route money to the ledger');
  assert.ok(read('assets/css/farmer-dashboard.css').includes('.m-nav > a, html body .m-nav > .m-sheet > summary { min-height: 48px; }'), '48px targets');
  // More-sheet list labels stay visible (only direct dock slots hide text).
  assert.ok(dock.includes("'<li><a href="), 'more list still renders text links');
});

test('centre + Log slot uses the plus-circle SVG, not CSS-drawn bars', () => {
  const dock = read('includes/components/floating_nav.php');
  assert.ok(dock.includes("$icon('plus-circle')"), 'plus-circle icon rendered');
  assert.ok(read('frontend/images/icons.svg').includes('id="va-icon-plus-circle"'), 'symbol exists');
  const mob = read('frontend/css/mobile-app.css');
  assert.ok(!mob.includes('.vy-dock__center-fab::before'), 'CSS plus bars removed');
  assert.ok(mob.includes('.vy-dock__center-fab .va-icon { width: 26px; height: 26px; color: #fff; }'), 'centre icon sized');
});

test('home uses a house glyph and the centre action is compact', () => {
  const nav = read('includes/workspace_nav.php');
  assert.ok(nav.includes("'Overview' => ['farmer_dashboard.php', 'home']"), 'farmer Overview uses home icon');
  assert.ok(nav.includes("'Home' => ['buyer_dashboard.php', 'home']"), 'buyer Home uses home icon');
  const dock = read('includes/components/floating_nav.php');
  assert.ok(dock.includes("'home' => '<path d=\"m3 10 9-7 9 7\"/>"), 'house SVG shape');
  const brand = read('frontend/css/brand-system.css');
  // 2026-12-11 user override: the floating/elevated + is now a flat third
  // dock button sized to fit the panel.
  assert.ok(brand.includes('.vy-dock__center-fab { position: relative; flex: none; width: 34px; height: 34px; margin-top: 0;'), 'flat centre action fits the panel');
  assert.ok(brand.includes('.vy-dock__center-fab .va-icon { width: 20px; height: 20px;'), 'compact centre icon');
  const overview = read('assets/css/farmer-dashboard-redesign.css');
  assert.ok(overview.includes('vy-dock__center-fab { display: grid; place-items: center; width: 34px; height: 34px;'), 'farmer dock override matches');
  assert.ok(overview.includes('vy-dock__center-fab { width: 34px; height: 34px; min-height: 34px; }'), 'small-screen action stays compact');
});

test('page containers reserve the full dock footprint (>=88px + safe area)', () => {
  const tokens = read('assets/css/vayuma-tokens.css');
  for (const sel of ['html body .ch-page', 'html body main.container', 'html body main.va-form-page', 'html body main.va-generic-main']) {
    assert.ok(tokens.includes(sel), 'clearance covers ' + sel);
  }
  assert.ok(tokens.includes('padding-bottom: calc(var(--dock-height) + var(--dock-gap) * 2 + 24px + var(--safe-bottom));'), '118px+safe clearance');
  // Generic fallback for any other <main> on a dock page.
  const brand = read('frontend/css/brand-system.css');
  assert.ok(brand.includes('html body:has(.m-nav) main { padding-bottom: var(--dock-content-clearance); }'), 'generic main fallback uses shared responsive clearance');
  // Expenses page (the reported Log/Expense form) rides on .ch-page.
  assert.ok(read('expenses.php').includes('<div class="ch-page">'), 'expenses uses ch-page');
});

test('drawers and sheets clear the dock so submit buttons stay reachable', () => {
  const fd = read('assets/css/farmer-dashboard.css');
  assert.ok(fd.includes('body:has(.m-nav) .vy-drawer__body { padding-bottom: calc(var(--dock-height, 66px)'), 'drawer body dock clearance');
  assert.ok(fd.includes('scroll-padding-bottom: calc(var(--dock-height, 66px) + var(--dock-gap, 14px) * 2 + 24px'), 'drawer scroll padding');
  const th = read('assets/css/today-hub.css');
  assert.ok(th.includes('body:has(.m-nav) .td-sheet__body { padding-bottom: calc(var(--dock-height, 66px)'), 'sheet body dock clearance');
  assert.ok(th.includes('.td-sheet__body { overflow-y: auto; overscroll-behavior: contain;'), 'sheet containment');
});

test('floating shield FAB parks clear of the dock top edge (no collision)', () => {
  const brand = read('frontend/css/brand-system.css');
  // 2026-12-12 user spec: the AI FAB is flat bottom 84px / right 16px.
  assert.ok(brand.includes('html body:has(.m-nav) .vayuma-ai-fab { bottom: var(--dock-float-bottom);'), 'brand FAB uses the shared dock clearance token');
  const chat = read('frontend/css/ai-chat.css');
  assert.ok(chat.includes('.vayuma-ai-fab { right: max(16px, env(safe-area-inset-right)); bottom: var(--dock-float-bottom, 84px); }'), 'chat FAB shares dock and safe-area offset');
  const mob = read('frontend/css/mobile-app.css');
  assert.ok(mob.includes('.m-fab-slot { position: fixed; right: max(14px, env(safe-area-inset-right)); bottom: var(--dock-float-bottom, 84px);'), 'farm action slot shares dock clearance');
  const install = read('frontend/css/pwa-install.css');
  assert.ok(install.includes('.va-install-launcher { left:max(12px,env(safe-area-inset-left)); right:auto; bottom:var(--dock-float-bottom); }'), 'install pill moves opposite the shield above the dock');
  assert.ok(install.includes('body:has(.m-nav) .va-install-notice { bottom:var(--dock-content-clearance); }'), 'install reminder clears dock');
});

test('responsive tokens define canonical layout tiers and constrain real page containers', () => {
  const tokens = read('assets/css/vayuma-tokens.css');
  for (const declaration of ['--vy-bp-sm: 480px;', '--vy-bp-md: 768px;', '--vy-bp-lg: 1024px;', '--vy-bp-xl: 1280px;', '--vy-container-reading: 680px;', '--vy-container-content: 1120px;', '--vy-container-wide: 1280px;']) {
    assert.ok(tokens.includes(declaration), declaration);
  }
  assert.ok(tokens.includes('html body .va-container {') && tokens.includes('max-width: var(--vy-container-wide);'), 'real app container uses the wide tier');
  assert.ok(tokens.includes('html body .va-container--reading { max-width: var(--vy-container-reading); }'), 'reading container uses the reading tier');
});

test('tablet dock stays visible at 1024px and desktop breakpoint matches shared brand CSS', () => {
  const mobile = read('frontend/css/mobile-app.css');
  const brand = read('frontend/css/brand-system.css');
  assert.match(mobile, /@media \(min-width: 1025px\)\s*\{\s*\.m-nav\s*\{\s*display:\s*none;/, 'mobile-app hides the dock only above tablet widths');
  assert.match(brand, /@media \(min-width: 1025px\)\s*\{\s*html body \.m-nav\s*\{\s*display:\s*none;/, 'shared brand dock uses the same desktop threshold');
  assert.doesNotMatch(mobile, /@media \(min-width: 1024px\)\s*\{\s*\.m-nav\s*\{\s*display:\s*none;/, '1024px is not a hide threshold');
});

test('asset versions and SW cache bumped so phones fetch the fix', () => {
// Responsive shell and SVG assets changed: use a fresh public cache plus versioned URLs.
  assert.ok(read('sw.js').includes("const CACHE = 'vayuma-public-v54'"), 'sw v54');
  const pwa = read('includes/pwa.php');
  assert.ok(pwa.includes('brand-system.css?v=17'), 'brand v15');
  assert.ok(pwa.includes('vayuma-tokens.css?v=6'), 'tokens v6');
  assert.ok(pwa.includes('pwa-install.css?v=install-8'), 'install v8');
  assert.ok(pwa.includes('ai-chat.css?v=23'), 'ai-chat v23');
  assert.ok(read('farmer_dashboard.php').includes('farmer-dashboard.css?v=20'), 'farmer css v15');
  assert.ok(read('farmer_dashboard.php').includes('farmer-dashboard-redesign.css?v=11'), 'overview css v11 (T21 r2)');
  assert.ok(read('includes/components/floating_nav.php').includes('icons.svg?v=20261218'), 'sprite v20261203');
});
