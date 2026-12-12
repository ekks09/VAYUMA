const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

test('farmer overview loads the dedicated redesign layer after 4-zone CSS', () => {
  const dash = read('farmer_dashboard.php');
  const zone = dash.indexOf('assets/css/four-zone-overview.css');
  const redesign = dash.indexOf('assets/css/farmer-dashboard-redesign.css');
  assert.ok(zone !== -1 && redesign > zone, 'redesign loads after the 4-zone layer');

  const css = read('assets/css/farmer-dashboard-redesign.css');
  const zoneCss = read('assets/css/four-zone-overview.css');
  assert.match(css, /100dvh|100vh/);
  assert.match(css, /env\(safe-area-inset-bottom/);
  assert.match(css, /padding:\s*14px 18px calc\(112px/);
  assert.match(css, /\.fd-zone-cash\s*\{[^}]*gap:/s);
  const brand = read('frontend/css/brand-system.css');
  assert.match(brand, /body\.fd-shell \.vy-user-menu--pill \.vy-user-menu__trigger\s*\{[^}]*width:\s*auto/s);
  assert.match(brand, /body\.fd-shell \.vy-user-menu__name\s*\{[^}]*text-overflow:\s*ellipsis/s);
  assert.match(zoneCss, /\.fd-farm-progress__grid\s*\{[^}]*grid-template-columns:[^;]+/s);
  assert.match(zoneCss, /grid-template-columns:\s*repeat\(2,/);
});

test('farmer overview removes duplicate header actions and keeps a compact setup strip', () => {
  const dash = read('farmer_dashboard.php');
  assert.doesNotMatch(dash, /fd-head-action/);
  assert.ok(dash.indexOf('fd-setup-blueprint') < dash.indexOf('fd-zone-wx'), 'setup blueprint precedes weather');
});

test('mobile weather card keeps its content in a single column', () => {
  const dash = read('farmer_dashboard.php');
  const css = read('assets/css/farmer-dashboard-redesign.css');
  assert.match(dash, /farmer-dashboard-redesign\.css\?v=11/); // 2026-12-12 T21 r2: overflow-wrap root-cause fix cache-bust
  const weatherGridRules = [...css.matchAll(/fd-zone-wx \{ grid-template-columns: ([^;]+); \}/g)];
  assert.ok(weatherGridRules.length >= 2, 'both tablet layers define the mobile weather grid');
  assert.ok(weatherGridRules.every((rule) => rule[1] === 'minmax(0, 1fr)'),
    'later tablet rules must not restore the collapsing side-by-side columns');
});

test('today focus saves completion through the secured calendar endpoint', () => {
  const dash = read('farmer_dashboard.php');
  const js = read('assets/js/farmer-focus.js');
  const endpoint = read('api/calendar_task.php');
  assert.match(dash, /data-fd-task-complete/);
  assert.match(dash, /data-activity-id=/);
  assert.match(dash, /aria-pressed="false"/);
  assert.match(js, /addEventListener\('click'/);
  assert.match(js, /api\/calendar_task\.php/);
  assert.match(js, /credentials: 'same-origin'/);
  assert.match(js, /setAttribute\('aria-pressed'/);
  assert.doesNotMatch(js, /localStorage/);
  assert.match(endpoint, /vayuma_csrf_valid\(\)/);
  assert.match(endpoint, /a\.user_id=\?/);
});

test('mobile sidebar drawer remains available above the bottom dock', () => {
  const css = read('assets/css/farmer-dashboard-redesign.css');
  assert.doesNotMatch(css, /\.fd-bento-page \.va-sidebar\s*\{[^}]*display:\s*none/);
  assert.match(css, /body\.va-sidebar-open \.m-nav\s*\{\s*visibility:\s*hidden;\s*pointer-events:\s*none;/);
});

test('redesign preserves EN/SW labels and mobile dock clearance', () => {
  const dash = read('farmer_dashboard.php');
  const lang = read('includes/lang_dashboard.php');
  assert.match(dash, /farmer-focus\.js/);
  assert.match(lang, /fd_zone_mark_done/);
  assert.match(lang, /Weka lengo la leo/);
  assert.match(dash, /includes\/mobile_bottom_nav\.php/);
});
