// UI Layout, Responsive Grid & PWA Viewport Repair — farmer_dashboard.php.
// Locks §1 app shell, §2 responsive grids, §3 PWA parity + dock clearance.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');
const balanced = s => { let d = 0; for (const c of s.replace(/\/\*[\s\S]*?\*\//g, '')) { if (c === '{') d++; if (c === '}') d--; if (d < 0) return false; } return d === 0; };

// ---------- §1: app shell ----------
// Redesign supersession: the farm pill is gone — the farmer shell is one 56px
// flex row (sidebar toggle + VAYUMA TRIX | EN/SW + bell + profile chip).
test('farmer topbar is one 56px flex row with no farm pill', () => {
  const shell = read('assets/css/dashboard-layout.css');
  assert.match(shell, /\.va-dash-topbar, \.va-topbar \{[^}]*flex-wrap:wrap[^}]*min-height:64px/s);
  assert.match(shell, /\.va-dash-topbar > \*, \.va-topbar > \* \{ min-width:0; \}/);
  const dash = read('assets/css/farmer-dashboard.css');
  assert.doesNotMatch(dash, /\.va-topbar--context/);
  assert.match(dash, /\.fd-shell \.va-topbar \{\s*height: 56px; min-height: 56px; max-height: 56px;/s);
  assert.match(dash, /\.fd-shell \.va-sidebar--nav a\.va-nav-item > span \{[^}]*white-space: normal;/s);
  const topbar = read('includes/dashboard_topbar.php');
  assert.doesNotMatch(topbar, /topbarContextLabel|va-topbar--context/);
  assert.ok(topbar.indexOf('va-mobile-menu-btn') < topbar.indexOf('va-topbar--brand'));
  const php = read('farmer_dashboard.php');
  assert.ok(php.includes('$fdShell = true;'));
  assert.ok(php.includes('$hideTopbarTrialPill = true;'));
  assert.doesNotMatch(php, /topbarContextLabel/);
});

test('topbar cluster carries unclipped compact EN/SW, trial pill, bell, avatar', () => {
  const topbar = read('includes/dashboard_topbar.php');
  assert.ok(topbar.includes("vayuma_language_selector($topbarLanguage === 'compact')"));
  assert.ok(topbar.includes("require __DIR__ . '/header_user_menu.php'"));
  const lang = read('includes/language.php');
  assert.match(lang, /\.va-language-selector--compact \{[^}]*display: inline-flex[^}]*margin-left: auto/s);
  const menu = read('includes/header_user_menu.php');
  assert.ok(menu.includes('vy-nav-trial-pill') && menu.includes('Free Trial:'));
  assert.ok(menu.includes("require __DIR__ . '/notification_bell.php'"));
  assert.ok(menu.includes('vy-user-menu__avatar') && menu.includes('vy-user-menu__popover'));
  const umenu = read('frontend/css/user-menu.css');
  assert.match(umenu, /\.vy-account-controls\{display:flex;align-items:center/);
  assert.match(umenu, /\.vy-user-menu__popover \{[^}]*max-width:calc\(100vw - 24px\)/s);
});

test('sidebar is 248px sticky on desktop, slide-over drawer below 1024px', () => {
  const dash = read('assets/css/farmer-dashboard.css');
  assert.match(dash, /@media \(min-width: 1024px\) \{\s*\.va-simple-dashboard-grid \{ grid-template-columns: 248px minmax\(0, 1fr\); \}/);
  assert.match(dash, /position: sticky; top: 64px; height: calc\(100dvh - 64px\)/);
  assert.match(dash, /@media \(max-width: 1023px\) \{[^@]*\.va-simple-dashboard-grid > \.va-sidebar \{[^}]*position: fixed[^}]*width: min\(280px, 86vw\)[^}]*transform: translateX\(-110%\)/s);
  assert.match(dash, /\.va-simple-dashboard-grid > \.va-sidebar--open \{ transform: translateX\(0\); \}/);
  assert.match(dash, /\.va-sidebar-overlay--active \{ display: block; position: fixed; inset: 0;/);
  assert.match(dash, /\.va-sidebar-open \{ overflow: hidden; \}/);
  assert.match(dash, /\.va-simple-dashboard-grid > \.va-sidebar \.va-sidebar-close \{\s*display: inline-flex; background: var\(--bg-surface-elevated\)/s);
});

test('drawer toggle JS follows the grid opt-in threshold with safe default', () => {
  const php = read('farmer_dashboard.php');
  assert.ok(php.includes('<div class="va-container va-simple-dashboard-grid" data-va-drawer-until="1023">'));
  const js = read('frontend/js/vayuma-ui.js');
  assert.ok(js.includes('grid.dataset.vaDrawerUntil'));
  assert.match(js, /raw >= 320 && raw <= 1400 \? raw : 767/);
  assert.match(js, /gridShell \? "\(max-width: " \+ drawerUntil \+ "px\)"/);
  assert.ok(js.includes("event.key === \"Escape\"") && js.includes('window.vaCloseSidebar'));
  assert.ok(js.includes('overlay.addEventListener("click", window.vaCloseSidebar)'));
  assert.ok(js.includes("event.key !== \"Tab\"") && js.includes('aria-expanded'));
  assert.ok(balanced(js));
});

test('main content pane keeps padded, shrink-safe gutters', () => {
  const shell = read('assets/css/dashboard-layout.css');
  assert.match(shell, /\.va-dash-layout > \.va-dash-main, \.va-simple-dashboard-grid > \.va-main--content \{\s*min-width:0; width:auto; margin:0; padding:var\(--va-space-6\);/s);
  assert.match(shell, /padding:16px max\(16px,env\(safe-area-inset-right\)\) max\(16px,env\(safe-area-inset-bottom\)\) max\(16px,env\(safe-area-inset-left\)\)/);
  const php = read('farmer_dashboard.php');
  assert.match(php, /<main class="va-page-main fd-bento-page(?: fd-overview-page)?" id="va-main-content">/);
  assert.match(php, /<div class="va-main--content fd-dash(?: fd-overview)?"/);
});

// ---------- §2: responsive grids ----------
test('bento grid always stacks its rows in one column', () => {
  const dash = read('assets/css/farmer-dashboard.css');
  assert.ok(dash.includes('.vy-bento-grid.fd-workspace { grid-template-columns: minmax(0, 1fr); }'));
  assert.match(dash, /\.fd-dash \{ container: fd-dash \/ inline-size; \}/);
});

test('7-5 ops rows split until ~1100px viewport, guardrail stacks all rows below 1024px', () => {
  const dash = read('assets/css/farmer-dashboard.css');
  assert.match(dash, /@container fd-dash \(max-width: 799px\) \{\s*\.vy-bento-row--7-5 \{ grid-template-columns: minmax\(0, 1fr\); \}/s);
  assert.ok(dash.includes('.vy-bento-row--4-4-4 { grid-template-columns: repeat(2, minmax(0, 1fr)); }'));
  assert.doesNotMatch(dash, /\.vy-bento-row--7-5, \.vy-bento-row--4-4-4/);
  assert.match(dash, /@supports not \(container-type: inline-size\) \{[^@]*@media \(max-width: 1100px\) \{\s*\.vy-bento-row--7-5 \{ grid-template-columns: minmax\(0, 1fr\); \}/s);
  assert.match(dash, /@media \(max-width: 1023px\) \{\s*\.vy-bento-grid \.vy-bento-row\[class\] \{ grid-template-columns: minmax\(0, 1fr\); \}/s);
  const hub = read('assets/css/today-hub.css');
  assert.match(hub, /@container fd-dash \(max-width: 899px\) \{\s*\.td-hub__bento-row \{ grid-template-columns: minmax\(0, 1fr\); \}/s);
});

test('summary, market and crops grids use auto-fit minimums', () => {
  const dash = read('assets/css/farmer-dashboard.css');
  assert.ok(dash.includes('.fd-dash .va-ws-cards { grid-template-columns: repeat(auto-fit, minmax(min(100%, 260px), 1fr)); }'));
  assert.match(dash, /\.fd-market \.va-ws-cards \{ grid-template-columns: repeat\(auto-fit, minmax\(min\(100%, 280px\), 1fr\)\); gap: 10px; margin: 0; \}/);
  assert.ok(dash.indexOf('.fd-dash .va-ws-cards') < dash.indexOf('.fd-market .va-ws-cards'));
  assert.ok(dash.includes('.vy-ent-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 280px), 1fr)); gap: 12px; }'));
  assert.ok(dash.includes('.fd-dash .va-ws-card--body > * { overflow-wrap: anywhere; word-break: normal; }'));
  assert.doesNotMatch(dash, /\.fd-market \.va-ws-cards \{ grid-template-columns: repeat\(2, minmax\(0, 1fr\)\)/);
});

test('objective fields stack vertically; objective rows wrap safely', () => {
  const dash = read('assets/css/farmer-dashboard.css');
  assert.ok(dash.includes('.vy-field-row { display: grid; grid-template-columns: minmax(0, 1fr); gap: 12px; }'));
  assert.doesNotMatch(dash, /\.vy-field-row \{[^}]*minmax\(0, 1fr\) minmax\(0, 1fr\)/);
  assert.ok(dash.includes('.va-objective-meta { overflow-wrap: anywhere; word-break: normal; }'));
  assert.match(dash, /\.vy-obj-head \{[^}]*flex-wrap: wrap; min-width: 0;/s);
  assert.match(dash, /\.va-objective__progress-form \{ display: flex; flex-wrap: wrap; align-items: center; gap: 8px; \}/);
  const input = read('assets/css/farmer-dashboard.css');
  assert.match(input, /\.vy-input \{[^}]*max-width: 100%/s);
});

test('quick tiles step 2-3-2 with no orphans; tools keep 2x2; labels wrap', () => {
  const dash = read('assets/css/farmer-dashboard.css');
  assert.ok(dash.includes('.vy-qa-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }'));
  assert.ok(dash.includes('.vy-qa-grid--2x2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }'));
  assert.match(dash, /@container fd-dash \(min-width: 560px\) and \(max-width: 899px\) \{\s*\.vy-qa-grid:not\(\.vy-qa-grid--2x2\) \{ grid-template-columns: repeat\(3, minmax\(0, 1fr\)\); \}/s);
  assert.match(dash, /@media \(min-width: 560px\) and \(max-width: 899px\) \{\s*\.vy-qa-grid:not\(\.vy-qa-grid--2x2\) \{ grid-template-columns: repeat\(3, minmax\(0, 1fr\)\); \}/s);
  assert.ok(dash.includes('.vy-qa-tile__label { overflow-wrap: anywhere; word-break: normal; }'));
});

test('card headers and farm spec rows wrap instead of colliding', () => {
  const dash = read('assets/css/farmer-dashboard.css');
  assert.match(dash, /\.fd-row \{[^}]*flex-wrap: wrap;/s);
  assert.ok(dash.includes('.fd-row__text { flex: 1 1 180px; min-width: 0; }'));
  assert.match(dash, /\.vy-card-header \{[^}]*flex-wrap: wrap;/s);
  assert.ok(dash.includes('.vy-card-header > div { flex: 1 1 180px; min-width: 0; }'));
  assert.match(dash, /\.vy-text-cta \{[^}]*white-space: normal;/s);
  assert.match(dash, /\.vy-ent-card__top \{[^}]*flex-wrap: wrap;/s);
  assert.match(dash, /\.vy-ent-card__title-wrap \{[^}]*flex: 1 1 140px;/s);
  assert.match(dash, /@container fd-dash \(min-width: 800px\) and \(max-width: 1279px\) \{ \.fd-spec \{ grid-template-columns: repeat\(2, minmax\(0, 1fr\)\); \} \}/);
  assert.ok(dash.includes('.fd-dash #vy-plan .vy-plan__cta { white-space: normal; }'));
  assert.match(dash, /#vy-intel-strip \.vy-intel-strip__body span \{[^}]*overflow-wrap: anywhere/s);
  assert.match(dash, /#vy-intel \.vy-intel__sub \{[^}]*overflow-wrap: anywhere/s);
});

test('no rigid fixed-count tracks remain in dashboard grids; CSS balances', () => {
  const dash = read('assets/css/farmer-dashboard.css');
  // 4-zone spec: the 2x2 cash grid (repeat(2, 1fr)) and the 7-day strip
  // (repeat(7, 1fr)) are intentional fixed tracks; the old blanket ban now
  // covers 3/4-column repeats only, and the cash value/list row uses a
  // shrinkable text cell beside a fixed pill.
  assert.doesNotMatch(dash, /grid-template-columns:\s*repeat\((3|4),\s*1fr\)/);
  assert.doesNotMatch(dash, /grid-template-columns:\s*1fr auto/);
  assert.ok(balanced(dash));
  assert.ok((dash.match(/Layout repair/g) || []).length >= 7);
});

// ---------- §3: PWA parity + floating clearance ----------
test('floating dock stays visible through tablet width and clears content with safe area', () => {
  const app = read('frontend/css/mobile-app.css');
  assert.match(app, /@media \(min-width: 1025px\) \{\s*\.m-nav \{ display: none; \}/s);
  assert.match(app, /\.m-has-nav \.va-main--content \{ padding-bottom: calc\(var\(--dock-content-clearance, 120px\) \+ 56px\) !important;/s);
  assert.match(app, /@media \(min-width: 1024px\) \{\s*\.m-has-nav \.va-main--content/s, 'tablet content also clears the dock');
  assert.match(app, /\.m-nav \{[^}]*bottom: max\(10px, env\(safe-area-inset-bottom\)\)/s);
  const dash = read('assets/css/farmer-dashboard.css');
  assert.ok(dash.includes('.fd-bento-page .va-main--content { padding-bottom: max(96px, env(safe-area-inset-bottom)); }'));
  const php = read('farmer_dashboard.php');
  assert.ok(php.includes("require __DIR__ . '/includes/mobile_bottom_nav.php'"));
  assert.ok(php.includes('$mobileNav = true'));
});

test('standalone PWA meta, hidden FABs and safe footer hold', () => {
  const shell = read('includes/ui_simple.php');
  assert.ok(shell.includes('viewport-fit=cover'));
  const pwa = read('includes/pwa.php');
  assert.ok(pwa.includes('theme-color" content="#090D0B'));
  assert.ok(pwa.includes('apple-mobile-web-app-capable" content="yes'));
  const php = read('farmer_dashboard.php');
  assert.ok(php.includes('$hideRecsFab = true;'));
  const recs = read('includes/recommendations_drawer.php');
  assert.ok(recs.includes('if (empty($hideRecsFab))'));
  const layout = read('assets/css/dashboard-layout.css');
  assert.ok(layout.includes('.va-simple-dashboard .va-ai-shortcut { display:none; }'));
  const fw = read('frontend/css/farm-workspace.css');
  assert.match(fw, /\.va-netstatus \{[^}]*padding: 10px 16px calc\(10px \+ env\(safe-area-inset-bottom\)\)/s);
  const dash = read('assets/css/farmer-dashboard.css');
  assert.match(dash, /\.vy-dash-footer \{[^}]*flex-wrap: wrap;/s);
  assert.match(dash, /\.vy-dash-footer__links \{ display: flex; flex-wrap: wrap;/s);
});

// ---------- versions + wiring ----------
test('cache-busting versions bump only what changed', () => {
  const php = read('farmer_dashboard.php');
  assert.ok(php.includes('assets/css/farmer-dashboard.css?v=20'));
  // 2026-12-12 T21: v5→v6 — Season Summary (fd-export-row) alignment polish.
  // 2026-12-12 T21 r2: four-zone v6→v7 (Season Summary row spec),
  // redesign v10→v11 (overflow-wrap:anywhere root-cause fix + stream full-span).
  assert.ok(php.includes('assets/css/four-zone-overview.css?v=7'));
  assert.ok(php.includes('assets/css/farmer-dashboard-redesign.css?v=11'));
  assert.ok(php.includes('assets/js/farmer-focus.js?v=5'));
  assert.ok(php.includes('assets/css/daily-plan.css?v=4'));
  assert.ok(php.includes('assets/js/daily-plan.js?v=2'));
  assert.doesNotMatch(php, /assets\/css\/today-hub\.css|assets\/js\/(today-hub|farm-intelligence)\.js/);
  assert.ok(php.includes('frontend/css/farm-workspace.css?v=5'));
  assert.ok(!php.includes('frontend/css/elevate.css'), 'legacy elevate layer stays off the rebuilt overview');
  assert.ok(!php.includes('farmer-dashboard.css?v=4'));
  const shell = read('includes/ui_simple.php');
  assert.ok(shell.includes('frontend/css/mobile-app.css?v=5'));
  const close = read('includes/ui_simple_close.php');
  assert.ok(close.includes('frontend/js/vayuma-ui.js?v=2'));
  let hits = 0;
  for (const f of ['admin_dashboard.php', 'cooperative_dashboard.php',
      'extension_dashboard.php', 'finance_dashboard.php', 'researcher_dashboard.php',
      'stakeholder_dashboard.php', 'stakeholder_dashboard_core.php', 'transport_dashboard.php',
      'includes/ui_simple_close.php', 'includes/assets.php']) {
    if (read(f).includes('vayuma-ui.js?v=2')) hits++;
  }
  assert.equal(hits, 10);
  assert.doesNotMatch(php, /farmer_dashboard\.css/);
  assert.ok(balanced(php));
});
