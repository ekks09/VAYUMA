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

test('scoped farmer glass skin follows the shared foundations without replacing global tokens', () => {
  const base = dash.indexOf('assets/css/farmer-dashboard.css?v=19');
  const zone = dash.indexOf('assets/css/four-zone-overview.css?v=7'); // 2026-12-12 T21 r2 v6→v7 cache-bust
  const rebuild = dash.indexOf('assets/css/farmer-dashboard-redesign.css?v=11');
  assert.ok(base > -1 && zone > base && rebuild > zone);
  assert.equal((dash.match(/frontend\/css\/elevate\.css/g) || []).length, 0, 'elevate is already loaded by the shared head');
  assert.match(css, /--fd-bg-deep:\s*#09150E/, 'farmer-only palette is scoped to the page');
  assert.doesNotMatch(css, /:root\s*\{/, 'global design tokens are not changed');
  assert.match(css, /backdrop-filter:\s*blur\(18px\)\s+saturate\(140%\)/, 'dashboard cards use the specified glass treatment');
  assert.ok(balanced(css), 'stylesheet braces balance');
});

test('Farmer Dashboard topbar uses the document scroll owner and stays sticky on dock viewports', () => {
  const shell = read('includes/ui_simple.php');
  const layout = read('frontend/css/layout.css');
  const compactShell = read('frontend/css/brand-system.css');
  const dashboardLayout = read('assets/css/dashboard-layout.css');
  const farmerCss = read('assets/css/farmer-dashboard.css');
  assert.match(dash, /\$fdShell\s*=\s*true/);
  assert.match(shell, /class="va-page[^\n]*fd-shell/);
  assert.match(layout, /\.va-topbar\s*\{[^}]*position:\s*sticky;[^}]*top:\s*0/s);
  assert.match(dashboardLayout, /\.va-simple-dashboard-grid\s*>\s*\.va-sidebar/);
  assert.match(farmerCss, /@media\s*\(max-width:\s*1023px\)[\s\S]*?\.va-simple-dashboard-grid\s*>\s*\.va-sidebar[^}]*position:\s*fixed/s);
  assert.match(compactShell, /html:has\(\.m-nav\)\s*\{[^}]*overflow-y:\s*auto\s*!important/);
  assert.match(compactShell, /html:has\(\.m-nav\) body\s*\{[^}]*overflow-y:\s*visible\s*!important/);
  assert.doesNotMatch(farmerCss, /html:has\(body\.fd-shell\):has\(\.m-nav\) body\.fd-shell\s*\{/);
  assert.match(farmerCss, /\.fd-bento-page \.va-main--content\s*\{[^}]*padding-bottom:\s*max\(96px,\s*env\(safe-area-inset-bottom\)\)/s);
  assert.match(dash, /<main class="va-page-main fd-bento-page fd-overview-page"/);
});

test('rebuilt overview keeps the four-zone order and server-backed interactions', () => {
  // 2026-12-12 master-spec §7 override: hero -> money -> weather ->
  // today -> crops -> calendar -> tip -> activity -> reports.
  const markers = ['fd-overview-hero', 'class="fd-zone-cash', 'class="fd-zone-wx', 'class="vy-bento-card fd-zone-focus"', 'class="vy-bento-card fd-zone-crop"', 'fd-calendar__grid', 'fd-activity__head'];
  let previous = -1;
  for (const marker of markers) {
    const at = dash.indexOf(marker);
    assert.ok(at > previous, `${marker} remains in order`);
    previous = at;
  }
  for (const contract of [
    'data-fd-task-complete', 'data-activity-id=', 'data-csrf-token=',
    'vayuma_fh_render_lifecycle(', 'vayuma_quick_drawers_render(',
    'quick-drawers.js?v=3', 'farmer-focus.js?v=4', 'field-actions.js?v=2',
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
  assert.ok(dash.includes('fd-zone-wx__outlook'), 'outlook reuses the normalized service payload');
  // 2026-12-12 master-spec D15 override: date-keyed 3-day outlook, past days dropped.
  assert.ok(dash.includes('count($fdZoneOutlook) >= 3') && dash.includes('$fdZoneDayDate < $fdZoneTodayIso'));
  assert.ok(dash.includes('$fdZoneFeelsLikeText') && dash.includes('$fdZoneDewPointText'));
  assert.ok(dash.includes('$fdZoneSoilMoistureText') && dash.includes('fd_weather_soil_note'));
});

test('setup blueprint gates farm tasks and the month calendar uses real scheduled rows', () => {
  assert.match(dash, /\$fdFarmConfigured = \$fdFarmHasDetails && \$fdFarmHasActiveCrops/);
  assert.match(dash, /fd-setup-blueprint__step/);
  assert.match(dash, /vayuma_daily_plan_render\(\$dpState/);
  assert.match(read('lib/farm_daily_plan.php'), /data-plan-default-expanded/);
  assert.match(dash, /fd-calendar__grid/);
  assert.match(dash, /vayuma_calendar_activities\(\$conn, \$userId, \$farmId/);
  assert.match(dash, /data-fd-calendar-data/);
  assert.match(read('assets/js/farmer-focus.js'), /ArrowDown/);
  assert.match(read('lib/farm_weather_live.php'), /'forecast_days' => 5/);
  assert.match(read('lib/farm_weather_live.php'), /'soil_moisture_0_to_1cm'/);
});

test('bottom dock actions and sheet close controls use inline SVG icons', () => {
  const nav = read('includes/components/floating_nav.php');
  for (const icon of ['activity', 'money', 'produce', 'scout', 'bank', 'close']) {
    assert.match(nav, new RegExp(`'${icon}'\\s*=>`), `inline ${icon} icon`);
  }
  assert.match(nav, /data-sheet-close aria-label=/);
  assert.match(nav, /vy-dock__center-fab/);
});

test('cash grid has three honest all-time cells and no obsolete listing state', () => {
  assert.ok(dash.includes("array_key_exists('available', $fdZoneCash)"));
  // 2026-12-12 money UI spec override: figures render through kes(cents).
  assert.ok(dash.includes('vayuma_ledger_kes('));
  assert.ok(dash.includes("vayuma_fd_tr('fd_cash_all_time'"));
  assert.ok(!dash.includes('fd-zone-cash__breakdown'), 'compact cash row only — category detail lives in the full ledger (2026-12-10 user mandate)');
  // 2026-12-12 money UI spec override: the rows card became the live gauge card — one gauge + legend, every figure from vayuma_ledger_summary().
  assert.ok(dash.includes('vayuma_ledger_gauge_markup('), 'gauge is the one money component');
  assert.ok(dash.includes('vayuma_ledger_gauge_markup($fdLedgerSum, 132, true'), 'gauge opens the breakdown sheet');
  assert.ok(read('lib/ledger.php').includes('data-money-gauge'), 'renderer wires the sheet opener');
  assert.equal((dash.match(/data-ledger-filter=/g) || []).length, 2, 'sales and expenses legend rows');
  assert.ok(!dash.includes('class="fd-cash-row'), 'no leftover cash rows');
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
    'fd_weather_feels_like', 'fd_weather_dew_point', 'fd_weather_soil', 'fd_weather_soil_note',
    'fd_weather_unavailable_body', 'fd_weather_live', 'fd_weather_saved',
    'fd_weather_unavailable_short', 'fd_weather_outlook', 'fd_weather_today',
    'fd_setup_blueprint_kicker', 'fd_setup_blueprint_title', 'fd_setup_blueprint_body',
    'fd_setup_blueprint_location_title', 'fd_setup_blueprint_location_body',
    'fd_setup_blueprint_crop_title', 'fd_setup_blueprint_crop_body',
    'fd_setup_blueprint_start', 'fd_setup_blueprint_review', 'fd_plan_title',
    'fd_plan_unavailable', 'fd_plan_insight_title', 'fd_plan_insight_kicker',
    'fd_plan_insight_empty', 'fd_plan_insight_reason', 'fd_plan_insight_more',
    'fd_calendar_title', 'fd_calendar_full', 'fd_calendar_weekdays',
    'fd_calendar_task_count', 'fd_calendar_empty', 'fd_calendar_select_day',
    'fd_calendar_day_label', 'fd_calendar_error', 'fd_header_quick_actions',
    'fd_header_record_activity', 'fd_header_ai_prompt', 'fd_focus_due_today',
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
  assert.ok(sw.includes("['assets/css/daily-plan.css', 'text/css']"));
  assert.ok(sw.includes("['assets/js/farmer-focus.js', 'javascript']"));
  assert.ok(sw.includes("['assets/js/daily-plan.js', 'javascript']"));
  assert.ok(sw.includes("['assets/js/quick-drawers.js', 'javascript']"));
  assert.ok(sw.includes("request.method !== 'GET'"));
  assert.ok(sw.includes("request.mode === 'navigate'"));
});
