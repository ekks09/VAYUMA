// Rebuilt farmer overview: visual-system consolidation and real-data contracts.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');
const dash = read('farmer_dashboard.php');
const css = read('assets/css/farmer-dashboard-redesign.css');
const lang = read('includes/lang_dashboard.php');
const icons = read('frontend/images/icons.svg');

function balanced(source) {
  let depth = 0;
  for (const char of source.replace(/\/\*[\s\S]*?\*\//g, '')) {
    if (char === '{') depth++;
    if (char === '}') depth--;
    if (depth < 0) return false;
  }
  return depth === 0;
}

test('one authoritative farmer layer follows the shared foundations without duplicate elevate CSS', () => {
  const base = dash.indexOf('assets/css/farmer-dashboard.css?v=17');
  const zone = dash.indexOf('assets/css/four-zone-overview.css?v=4');
  const rebuild = dash.indexOf('assets/css/farmer-dashboard-redesign.css?v=6');
  assert.ok(base > -1 && zone > base && rebuild > zone);
  assert.equal((dash.match(/frontend\/css\/elevate\.css/g) || []).length, 0, 'elevate is already loaded by the shared head');
  assert.doesNotMatch(css, /(--[\w-]+)\s*:/, 'rebuild layer reads global tokens and never redefines them');
  assert.ok(balanced(css), 'stylesheet braces balance');
});

test('rebuilt overview keeps the four-zone order and server-backed interactions', () => {
  const markers = ['fd-overview-hero', 'class="fd-zone-wx', 'class="fd-zone-cash"', 'class="vy-bento-card fd-zone-focus"', 'class="vy-bento-card fd-zone-crop"'];
  let previous = -1;
  for (const marker of markers) {
    const at = dash.indexOf(marker);
    assert.ok(at > previous, `${marker} remains in order`);
    previous = at;
  }
  for (const contract of [
    'data-fd-task-complete', 'data-activity-id=', 'data-csrf-token=',
    'vayuma_fh_render_lifecycle(', 'vayuma_quick_drawers_render(',
    'quick-drawers.js?v=3', 'farmer-focus.js?v=3', 'field-actions.js?v=2',
    'vayuma_fh_lifecycle($fdZoneCropRow, $fdTodayIso)',
  ]) assert.ok(dash.includes(contract), `${contract} preserved`);
  assert.ok(read('lib/farmer_hub_intelligence.php').includes('data-field-action="advance_stage"'), 'stage action contract preserved');
});

test('weather shows real readings and an honest unavailable state', () => {
  for (const field of ['$fdZoneTempText', '$fdZoneRainText', '$fdZoneHumidityText', '$fdZoneWindText']) {
    assert.ok(dash.includes(field), `${field} rendered`);
  }
  assert.ok(dash.includes("$fdZoneTemp = isset($fdZoneWx['temp'])"));
  assert.ok(dash.includes("$fdZoneHumidity = isset($fdZoneWx['humidity'])"));
  assert.ok(dash.includes("$fdZoneWind = isset($fdZoneWx['wind'])"));
  assert.ok(dash.includes("$fdZoneTemp === null ? '—'"));
  assert.ok(dash.includes('fd_zone_wx_unavailable'));
  assert.ok(dash.includes('vayuma_livewx_spray_hourly'));
  assert.ok(dash.includes('(new \\Vayuma\\Services\\WeatherService($conn))->getWeatherForFarm($farmId, $userId)'));
});

test('cash grid keeps availability semantics and active listing counts separate', () => {
  assert.ok(dash.includes("array_key_exists('available', $fdZoneCash)"));
  assert.ok(dash.includes("$fdZoneFmt($fdZoneExp)"));
  assert.ok(dash.includes("$fdZoneFmt($fdZoneRev)"));
  assert.ok(dash.includes("$fdZoneFmt($fdZoneNet)"));
  assert.ok(dash.includes("$totalListings === null ? '—'"));
  assert.ok(dash.includes("vayuma_fd_tr('fd_cash_active'"));
  assert.ok(dash.includes("vayuma_fd_tr('fd_cash_all_time'"));
});

test('location and livestock use existing backend renderers with real metrics', () => {
  assert.ok(dash.includes('vayuma_fh_render_location_drawer('));
  assert.ok(dash.includes('vayuma_fh_livestock_metrics($conn, $userId, $farmId)'));
  assert.ok(dash.includes("vayuma_fh_render_herd_line(['id' => $fdZoneProgress['id'], 'crop_name' => $fdZoneProgress['name']], (int)$farmId, $fdLang, $livestockMetrics)"));
});

test('new EN/SW strings have parity and matching placeholders', () => {
  const keys = [
    'fd_overview_kicker', 'fd_weather_title', 'fd_weather_now', 'fd_weather_rain',
    'fd_weather_humidity', 'fd_weather_wind', 'fd_weather_spray', 'fd_weather_open',
    'fd_weather_unavailable_body', 'fd_focus_due_today',
    'fd_focus_overdue', 'fd_focus_clear', 'fd_cash_unavailable', 'fd_cash_all_time',
    'fd_cash_active', 'fd_header_select_farm', 'fd_header_no_farm', 'fd_header_switch',
    'fd_bento_manage', 'fd_error_title', 'fd_error_body', 'fd_empty_title', 'fd_empty_body',
    'fd_empty_cta',
  ];
  for (const key of keys) {
    const matches = [...lang.matchAll(new RegExp(`'${key}'\\s*=>\\s*'((?:\\\\.|[^'])*)'`, 'g'))];
    assert.equal(matches.length, 2, `${key} has EN + SW`);
    const placeholders = (value) => (value.match(/%[ds]/g) || []).sort();
    assert.deepEqual(placeholders(matches[0][1]), placeholders(matches[1][1]), `${key} placeholders match`);
  }
});

test('all sprite icons referenced by the rebuilt page exist', () => {
  const referenced = new Set();
  for (const match of dash.matchAll(/\$fdZoneMoneyIcon\('([^']+)'\)/g)) referenced.add(match[1]);
  for (const match of dash.matchAll(/\$fdZoneMoneyIcon\(\$fdZoneProgress\['icon'\]\)/g)) referenced.add('crops');
  for (const icon of referenced) assert.ok(icons.includes(`id="va-icon-${icon}"`), `icon ${icon} exists`);
});

test('service worker can serve the rebuilt stylesheet offline', () => {
  const sw = read('sw.js');
  assert.ok(sw.includes("['assets/css/farmer-dashboard-redesign.css', 'text/css']"));
  assert.ok(sw.includes("request.method !== 'GET'"));
  assert.ok(sw.includes("request.mode === 'navigate'"));
});
