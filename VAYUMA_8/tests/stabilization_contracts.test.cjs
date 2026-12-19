// Focused regressions for persisted setup, mobile scrolling, and weather layout.
// These source contracts complement the existing pure PHP/DOM and UI suites;
// production DB/browser validation remains an environment-level test.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

test('legacy final submission validates persisted requirements and shares lifecycle completion', () => {
  const save = read('auth/save_farm_step.php');
  assert.ok(save.includes("require_once __DIR__ . '/../includes/setup_lifecycle.php'"));
  assert.match(save, /active_farm_id.*agronomic_consent_at[\s\S]*FOR UPDATE/);
  assert.match(save, /farm_locations fl WHERE fl\.farm_id=\?[^;]+has_location/);
  assert.match(save, /farm_crops fc WHERE fc\.farm_id=\? AND fc\.is_primary=1/);
  assert.match(save, /vayuma_complete_farmer_setup\(\$conn, \$userId, \$farmId\)/);
  assert.match(save, /\$conn->commit\(\);[\s\S]*\$_SESSION\['active_farm_id'\] = \$farmId/);
});

test('dashboard completion gate remains backed by the shared lifecycle profile', () => {
  const gate = read('includes/dashboard_sync.php');
  const lifecycle = read('includes/setup_lifecycle.php');
  const dashboard = read('farmer_dashboard.php');
  assert.match(lifecycle, /setup_completed_at=COALESCE\(setup_completed_at, \?\)/);
  assert.match(lifecycle, /primary_farm_id=\?/);
  assert.match(lifecycle, /WHERE id=\? AND user_id=\? AND status="active"/);
  assert.match(gate, /SELECT primary_farm_id, setup_current_step, setup_completed_at FROM farmer_intelligence_profiles/);
  assert.match(dashboard, /empty\(\$setupGate\['setup_completed_at'\]\)/);
  assert.match(read('includes/lang_dashboard.php'), /'fd_setup_title' => 'Farm Profile Checklist'/);
  assert.match(read('lib/farmer_dashboard.php'), /post-setup completeness nudges/);
});

test('Community pull refresh resets transient gesture state after cancellation and history restore', () => {
  const js = read('assets/js/community.js');
  const css = read('assets/css/community.css');
  // Refresh only arms when the document itself is at rest at the top: the
  // sticky header stack must never be treated as "the page scrolled", and a
  // mid-feed pull can never steal vertical gestures (scroll-fix contract).
  assert.match(js, /const atTop = \(\) => \(window\.scrollY \|\| 0\) <= 1/);
  assert.match(js, /distance >= 72 && atTop\(\)/);
  assert.match(js, /touchcancel', reset/);
  assert.match(js, /addEventListener\('pageshow', reset\)/);
  assert.match(js, /pageshow', \(event\) => \{[\s\S]*closeTopOverlay\(true\)/);
  assert.match(css, /body\.community-route > \.cm-header\s*\{[^}]*position:\s*sticky/s);
  assert.match(css, /\.cm-topstack \.cm-header,[\s\S]*\.cm-topstack \.cm-toolbar \{ position: static; top: auto; \}/);
});

test('Community sticky stack shares the document scroll owner on dock-sized viewports', () => {
  const css = read('assets/css/community.css');
  assert.match(css, /\.cm-topstack\s*\{[^}]*position:\s*sticky/s);
  const compactShell = read('frontend/css/brand-system.css');
  assert.match(compactShell, /html:has\(\.m-nav\)\s*\{[^}]*overflow-y:\s*auto\s*!important/);
  assert.match(compactShell, /html:has\(\.m-nav\) body\s*\{[^}]*overflow-y:\s*visible\s*!important/);
  assert.doesNotMatch(css, /html:has\(body\.community-route\):has\(\.m-nav\) body\.community-route\s*\{/);
  assert.doesNotMatch(css, /\.cm-topstack\s*\{[^}]*overflow(?:-y)?:\s*(?:auto|scroll)/s);
});

test('transient drawer locks are released on back-forward cache restoration', () => {
  const drawer = read('assets/js/quick-drawers.js');
  const sidebar = read('frontend/js/vayuma-ui.js');
  const chat = read('frontend/js/ai-chat.js');
  assert.match(drawer, /pageshow["'][\s\S]*event\.persisted[\s\S]*vy-drawer-open/);
  assert.match(sidebar, /pageshow["'][\s\S]*event\.persisted[\s\S]*vaCloseSidebar/);
  assert.match(chat, /pageshow["'][\s\S]*event\.persisted\) close\(\)/);
});

test('bfcache restoration closes the mobile sidebar and quick drawer and releases body locks', () => {
  const dom = new JSDOM(`<!doctype html><body>
    <button class="va-mobile-menu-btn" aria-controls="vaSidebar"></button>
    <div id="vaSidebar"><a class="va-nav-item" href="/home">Home</a></div>
    <div id="vaSidebarOverlay"></div>
    <button data-drawer="produce">Open drawer</button>
    <section class="vy-drawer" id="vy-drawer-produce" hidden><div class="vy-drawer__panel">Panel</div></section>
  </body>`, { runScripts: 'outside-only', pretendToBeVisual: true });
  const { window } = dom;
  window.matchMedia = () => ({ matches: true, addEventListener() {}, addListener() {} });
  window.eval(read('frontend/js/vayuma-ui.js'));
  window.document.dispatchEvent(new window.Event('DOMContentLoaded'));
  const opener = window.document.querySelector('.va-mobile-menu-btn');
  const sidebar = window.document.getElementById('vaSidebar');
  opener.click();
  assert.ok(window.document.body.classList.contains('va-sidebar-open'));
  const restored = new window.Event('pageshow');
  Object.defineProperty(restored, 'persisted', { value: true });
  window.dispatchEvent(restored);
  assert.ok(!window.document.body.classList.contains('va-sidebar-open'));
  assert.ok(!sidebar.classList.contains('va-sidebar--open'));

  window.eval(read('assets/js/quick-drawers.js'));
  window.document.querySelector('[data-drawer="produce"]').click();
  const drawer = window.document.getElementById('vy-drawer-produce');
  assert.ok(!drawer.hasAttribute('hidden'));
  assert.ok(window.document.body.classList.contains('vy-drawer-open'));
  const drawerRestore = new window.Event('pageshow');
  Object.defineProperty(drawerRestore, 'persisted', { value: true });
  window.dispatchEvent(drawerRestore);
  assert.ok(drawer.hasAttribute('hidden'));
  assert.ok(!window.document.body.classList.contains('vy-drawer-open'));
  window.close();
});

test('Weather Intelligence short landscape layout keeps chart and badge geometry responsive', () => {
  const weather = read('assets/css/components-weather.css');
  const install = read('frontend/css/pwa-install.css');
  assert.match(weather, /@media \(orientation: landscape\) and \(max-height: 560px\)/);
  assert.match(weather, /\.wx-chart-box \{ height: clamp\(/);
  assert.match(weather, /\.wx-advisory-badge \{ max-width: 100%; white-space: normal/);
  assert.match(install, /body:has\(\.m-nav\) \.va-install-notice \{ bottom:var\(--dock-content-clearance\); \}/);
  assert.match(install, /\.va-install-launcher \{ left:max\(12px,env\(safe-area-inset-left/);
});
