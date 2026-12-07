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
  const rebuild = dash.indexOf('assets/css/farmer-dashboard-redesign.css?v=7');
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
  assert.ok(dash.includes('fd-zone-wx__status'), 'live/saved/unavailable weather status is explicit');
  assert.ok(dash.includes('fd-zone-wx__outlook'), 'three-day outlook reuses the normalized service payload');
  assert.ok(dash.includes("array_slice((array)($fdZoneWx['daily'] ?? []), 0, 3)"));
});

test('cash grid has three honest all-time cells and no obsolete listing state', () => {
  assert.ok(dash.includes("array_key_exists('available', $fdZoneCash)"));
  assert.ok(dash.includes("$fdZoneFmt($fdZoneExp)"));
  assert.ok(dash.includes("$fdZoneFmt($fdZoneRev)"));
  assert.ok(dash.includes("$fdZoneFmt($fdZoneNet)"));
  assert.ok(dash.includes("vayuma_fd_tr('fd_cash_all_time'"));
  assert.ok(dash.includes('fd-zone-cash__breakdown'), 'real expense-category detail is rendered');
  assert.equal((dash.match(/class="fd-zone-cash__cell/g) || []).length, 3, 'expenses, sales and net only');
  assert.doesNotMatch(dash, /fd-zone-cash__cell--listings|fd-zone-listings/);
  assert.doesNotMatch(dash, /\$totalListings|\$categoryStats|\$marketSummary|\$recentNotifications/);
  assert.doesNotMatch(dash, /produce_listings/, 'removed overview sections no longer query marketplace listings');
});

test('recent activity renders only genuine server-backed farm log rows', () => {
  assert.ok(dash.includes('vayuma_recent_farm_activities($conn, $userId, 5)'));
  assert.ok(dash.includes('fd-activity__list'));
  assert.ok(dash.includes('vayuma_activity_detail('));
  assert.ok(dash.includes("vayuma_fd_tr('fd_log_empty', $fdLang)"), 'honest empty state remains');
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
    'fd_weather_unavailable_body', 'fd_weather_live', 'fd_weather_saved',
    'fd_weather_unavailable_short', 'fd_weather_outlook', 'fd_weather_today', 'fd_focus_due_today',
    'fd_focus_overdue', 'fd_focus_clear', 'fd_cash_unavailable', 'fd_cash_all_time',
    'fd_cash_breakdown', 'fd_cash_breakdown_empty', 'fd_cash_category_seed',
    'fd_cash_category_fertilizer', 'fd_cash_category_pesticide', 'fd_cash_category_labor',
    'fd_cash_category_fuel', 'fd_cash_category_equipment', 'fd_cash_category_irrigation',
    'fd_cash_category_other', 'fd_header_select_farm', 'fd_header_no_farm', 'fd_header_switch',
    'fd_bento_manage', 'fd_error_title', 'fd_error_body', 'fd_empty_title', 'fd_empty_body',
    'fd_empty_cta', 'fd_activity_log_now', 'fd_activity_farm_registered',
    'fd_activity_farm_updated', 'fd_activity_location_updated', 'fd_activity_enterprise_added',
    'fd_activity_enterprise_removed', 'fd_activity_primary_set', 'fd_activity_stage_advanced',
    'fd_activity_livestock_logged', 'fd_activity_scouting',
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

test('service worker can serve the rebuilt stylesheet and interactions offline', () => {
  const sw = read('sw.js');
  assert.ok(sw.includes("['assets/css/farmer-dashboard-redesign.css', 'text/css']"));
  assert.ok(sw.includes("['assets/js/farmer-focus.js', 'javascript']"));
  assert.ok(sw.includes("['assets/js/quick-drawers.js', 'javascript']"));
  assert.ok(sw.includes("request.method !== 'GET'"));
  assert.ok(sw.includes("request.mode === 'navigate'"));
});
