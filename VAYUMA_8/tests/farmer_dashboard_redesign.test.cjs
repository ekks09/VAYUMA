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
  assert.match(zoneCss, /\.fd-farm-progress__grid\s*\{[^}]*grid-template-columns:[^;]+/s);
  assert.match(zoneCss, /grid-template-columns:\s*repeat\(2,/);
});

test('farmer overview removes duplicate header actions and keeps a compact setup strip', () => {
  const dash = read('farmer_dashboard.php');
  assert.doesNotMatch(dash, /fd-head-action/);
  assert.ok(dash.indexOf('fd-setup-pin') < dash.indexOf('fd-zone-wx'), 'setup strip precedes weather');
});

test('today focus exposes a real pressed checkbox state and local persistence', () => {
  const dash = read('farmer_dashboard.php');
  const js = read('assets/js/farmer-focus.js');
  assert.match(dash, /data-fd-focus-check/);
  assert.match(dash, /aria-pressed="false"/);
  assert.match(js, /addEventListener\('click'/);
  assert.match(js, /setAttribute\('aria-pressed'/);
  assert.match(js, /localStorage\.setItem/);
});

test('redesign preserves EN/SW labels and mobile dock clearance', () => {
  const dash = read('farmer_dashboard.php');
  const lang = read('includes/lang_dashboard.php');
  assert.match(dash, /farmer-focus\.js/);
  assert.match(lang, /fd_zone_mark_done/);
  assert.match(lang, /Weka lengo la leo/);
  assert.match(dash, /includes\/mobile_bottom_nav\.php/);
});
