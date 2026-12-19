// Farmer Dashboard Redesign & Persistence Fix + Live Open-Meteo Weather Spec.
// Static verification (a)-(f): persistence hydration, 56px header trim,
// strict-live weather, compact schedule, custom checklist format (2026-12-12
// user-order redo) + circle checks, balanced grids with zero overflow.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');
const balanced = s => { let d = 0; for (const c of s.replace(/\/\*[\s\S]*?\*\//g, '')) { if (c === '{') d++; if (c === '}') d--; if (d < 0) return false; } return d === 0; };

// ---------- (a) farm persistence hydrates DB records, no re-entry ----------
test('(a) farm list hydrates stored coordinates for load/reload/deploy', () => {
  const ws = read('includes/farm_workspace.php');
  assert.match(ws, /fl\.latitude, fl\.longitude,/);
  assert.match(ws, /WHERE f\.user_id = \? AND f\.status = "active"/);
});

test('(a) dashboard resolves GET, session, persisted active/primary, then first owned farm', () => {
  const php = read('farmer_dashboard.php');
  assert.ok(php.includes("$farmId = (int)($_GET['farm_id'] ?? 0);"));
  assert.match(php, /\$_SESSION\['active_farm_id'\] \?\? \$_SESSION\['fw_farm_id'\]/,
    'session selection is accepted only when still in the owned-farm list');
  assert.match(php, /SELECT active_farm_id FROM farmer_onboarding_progress WHERE user_id=\?/,
    'persisted onboarding selection is restored for the authenticated user');
  assert.match(php, /SELECT primary_farm_id FROM farmer_intelligence_profiles WHERE user_id=\?/,
    'persisted primary farm is the next authoritative fallback');
  assert.match(php, /if \(\$farmId < 1 \|\| !in_array\(\$farmId, \$ownedIds, true\)\) \$farmId = \$ownedIds\[0\] \?\? 0;/,
    'unowned or missing IDs fall back to an owned farm only');
  assert.ok(php.includes("$_SESSION['active_farm_id'] = $farmId; $_SESSION['fw_farm_id'] = $farmId;"),
    'the validated selection is synchronized back to the session');
});

test('(a) selected farm re-reads its saved location row for coords + names', () => {
  const php = read('farmer_dashboard.php');
  assert.match(php, /SELECT farm_id, county_id, county_name, sub_county_name, ward_name, village, latitude, longitude, location_source FROM farm_locations WHERE farm_id=\? LIMIT 1/);
  assert.doesNotMatch(php, /\$syncOpenCount,\s*\n\s*'live'/s);
  assert.ok(php.includes('$syncOpenCount = 0;'));
});

test('(a) coords chain is GPS -> geocoded town -> county centroid, then saved', () => {
  const live = read('lib/farm_weather_live.php');
  assert.ok(live.includes('function vayuma_livewx_ensure_farm_coords'));
  assert.ok(live.includes("'mode' => 'gps'") && live.includes("'mode' => 'geocoded'") && live.includes("'mode' => 'county'"));
  assert.ok(live.includes('vayuma_livewx_save_coords'));
  assert.match(live, /ON DUPLICATE KEY UPDATE latitude=VALUES\(latitude\), longitude=VALUES\(longitude\), location_source=VALUES\(location_source\)/);
  assert.ok(live.includes('vy_livewx_geo_tried'));
});

test('(a) place label falls back cleanly: town -> county -> farm name', () => {
  const live = read('lib/farm_weather_live.php');
  assert.ok(live.includes('function vayuma_livewx_place_label'));
  assert.match(live, /'village', 'ward_name', 'sub_county_name'/);
  assert.ok(live.includes("return $county . ' County';"));
});

// ---------- (b) single 56px flex header, right cluster only ----------
test('(b) header keeps EN|SW + bell+badge + profile chip, nothing else', () => {
  const php = read('farmer_dashboard.php');
  assert.ok(php.includes("$topbarLanguage = 'compact';"));
  assert.ok(php.includes('$showTopbarProfilePill = true;'));
  assert.ok(php.includes('$showNav = false;'));
  const menu = read('includes/header_user_menu.php');
  assert.ok(menu.includes("require __DIR__ . '/notification_bell.php';"));
  const bell = read('includes/notification_bell.php');
  assert.ok(bell.includes('vy-bell__badge') && bell.includes('data-vy-bell-badge'));
});

// ---------- (c) strict live Open-Meteo, zero fallback/dummy ----------
test('(c) live fetch requests the five-day dashboard weather fields', () => {
  const live = read('lib/farm_weather_live.php');
  assert.ok(live.includes("'current' => 'temperature_2m,apparent_temperature,relative_humidity_2m,dew_point_2m,precipitation,weather_code,wind_speed_10m,wind_direction_10m'"));
  assert.ok(live.includes("'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_probability_max'"));
  // 2026-12-12 master-spec D15 override: the fetch is pinned to Nairobi time.
  assert.ok(live.includes("'timezone' => 'Africa/Nairobi'") && live.includes('date_default_timezone_set'));
  assert.ok(live.includes("'forecast_days' => 5"));
  assert.ok(live.includes("'hourly' => 'temperature_2m,precipitation_probability,wind_speed_10m,relative_humidity_2m,soil_moisture_0_to_1cm'"), 'hourly fields for the dashboard and spray engine');
  assert.ok(live.includes('function vayuma_livewx_spray_hourly('));
  assert.match(live, /VAYUMA_LIVEWX_URL = 'https:\/\/api\.open-meteo\.com\/v1\/forecast'/);
});

test('(c) geocode path uses v1/search for town/county and saves lat/lon', () => {
  const live = read('lib/farm_weather_live.php');
  assert.ok(live.includes('geocoding-api.open-meteo.com/v1/search'));
  assert.ok(live.includes("'countryCode' => 'KE'"));
  assert.ok(live.includes('function vayuma_livewx_geocode'));
});

test('(c) compact card: temp+icon+label, Rain/Humidity/Wind tabular, spray only when relevant', () => {
  const live = read('lib/farm_weather_live.php');
  assert.ok(live.includes('vy-livewx__temp') && live.includes('vy-livewx__icon') && live.includes('vy-livewx__cond'));
  assert.ok(live.includes('vy-livewx__stats tnum'));
  assert.match(live, /td_wx_rain.*td_wx_humidity.*td_wx_wind/s);
  assert.ok(live.includes("if (($verdict['tone'] ?? 'info') === 'info') return null;"));
});

test('(c) failures render unavailable + retry with zero dummy figures', () => {
  const live = read('lib/farm_weather_live.php');
  assert.ok(live.includes('vy-livewx__unavailable') && live.includes('data-livewx-retry'));
  assert.ok(live.includes('td_live_unavailable_t') && live.includes('td_live_retry'));
  const codeOnly = live.replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/[^\n]*/g, '');
  assert.doesNotMatch(codeOnly, /seasonal|regional_fallback|dummy/i);
  const hub = read('lib/today_hub.php');
  assert.ok(hub.includes("$s['weather']['wx']['days'] = [];"));
  assert.ok(hub.includes("$options['live']"));
  const dashboard = read('farmer_dashboard.php');
  assert.ok(dashboard.includes("'wx' => $liveWx, 'coords' => $liveCoords"));
  assert.ok(dashboard.includes('vayuma_livewx_from_service_bundle($weatherBundle)'));
  const js = read('assets/js/today-hub.js');
  assert.ok(js.includes('[data-livewx-retry]') && js.includes('window.location.reload()'));
});

test('(c) strict mode hides the places toolbar but keeps hub JS null-safe', () => {
  const hub = read('lib/today_hub.php');
  assert.ok(hub.includes('td-wx--live'));
  assert.ok(hub.includes("isset($live['coords'])"));
  const js = read('assets/js/today-hub.js');
  assert.ok(js.includes('if (!locsBar) return;'));
  assert.ok(js.includes('var manageBtn = hub.querySelector'));
});

// ---------- (d) compact schedule: Calendar + strip + selected-day + quick-add ----------
test('(d) strip keeps Calendar action, pill highlight and min-width:0', () => {
  const hub = read('lib/today_hub.php');
  assert.ok(hub.includes('data-td-open-cal') && hub.includes("$tr('td_open_calendar')"));
  const css = read('assets/css/today-hub.css');
  assert.match(css, /\.td-date\.is-selected:not\(\.is-today\) \{[^}]*border-color: var\(--td-emerald/s);
  assert.ok(css.includes('.td-strip .td-date { min-width: 0; }'));
});

test('(d) selected-day preview ends with a quick-add link (PHP + JS)', () => {
  const hub = read('lib/today_hub.php');
  assert.ok(hub.includes('td-preview__quickadd') && hub.includes('td_pv_quickadd'));
  const js = read('assets/js/today-hub.js');
  assert.ok(js.includes('td-preview__quickadd') && js.includes("t('td_pv_quickadd')"));
  const lang = read('includes/lang_today.php');
  assert.ok(lang.includes("'+ Add task'") && lang.includes("'+ Ongeza kazi'"));
  const css = read('assets/css/today-hub.css');
  assert.ok(css.includes('.td-preview__quickadd {'));
});

// ---------- (e) custom checklist format (2026-12-12 user-order redo) ----------
// The old collapsible accordion clamped the title ("header name is cut off")
// and hid details behind a tap. The checklist is now always open: full
// wrapping titles, hints aligned under them, 22px circle one-tap check.
test('(e) checklist renders the open custom format with untruncated titles', () => {
  const plan = read('lib/farm_daily_plan.php');
  assert.ok(plan.includes('vy-plan__content') && plan.includes('vy-plan__title'));
  assert.ok(plan.includes('vy-plan__badges') && plan.includes('vy-plan__detail'));
  assert.doesNotMatch(plan, /vy-plan__toggle-title|data-plan-rowbody|vy-plan__rowhead/, 'no accordion/clamp markup');
  assert.ok(plan.includes('data-plan-toggle'), 'circle check completes a task');
  const css = read('assets/css/daily-plan.css');
  assert.match(css, /#vy-plan \.vy-plan__title \{[^}]*white-space: normal;/s, 'titles wrap in full');
  assert.doesNotMatch(css, /\.vy-plan__title[^}]*white-space:\s*nowrap/, 'no title truncation anywhere');
  assert.match(css, /#vy-plan \.vy-plan__detail \{[^}]*font-size: 12px;/s, 'hints lighter/smaller under the title');
});

test('(e) plan check is a 22px circle; row alignment kept', () => {
  const css = read('assets/css/daily-plan.css');
  assert.match(css, /#vy-plan \.vy-plan__item \{[^}]*align-items: flex-start; gap: 12px;/s);
  assert.match(css, /#vy-plan \.vy-plan__check svg \{[^}]*width: 22px; height: 22px;/s);
  assert.match(css, /#vy-plan \.vy-plan__check svg \{[^}]*border-radius: 50%/s, 'circle check ring');
  const dash = read('assets/css/farmer-dashboard.css');
  assert.match(dash, /#vy-intel \.vy-intel__item \{[^}]*align-items: flex-start; gap: 12px;/s);
  assert.match(dash, /#vy-intel \.vy-intel__check svg \{[^}]*width: 18px; height: 18px;/s);
});

// ---------- (f) balanced grids, zero overflow, versions, hygiene ----------
test('(f) single header row provably fits 360px viewports', () => {
  const dash = read('assets/css/farmer-dashboard.css');
  assert.match(dash, /@media \(max-width: 480px\) \{\s*\.fd-shell \.va-topbar \{[^}]*gap: 8px;/s);
  assert.match(dash, /\.fd-shell \.va-topbar--brand small \{ display: none; \}/);
  assert.match(dash, /@media \(max-width: 420px\) \{\s*\.fd-shell \.va-topbar--brand > span \{ display: none; \}/s);
});

test('(f) schedule/weather row is a balanced minmax(0,1fr) grid that stacks', () => {
  const css = read('assets/css/today-hub.css');
  assert.ok(css.includes('.td-hub__bento-row { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);'));
  assert.ok(css.includes('.td-hub__bento-row > * { min-width: 0; }'));
  const dash = read('assets/css/farmer-dashboard.css');
  assert.ok(dash.includes('.vy-bento-row--7-5 { grid-template-columns: minmax(0, 7fr) minmax(0, 5fr); }'));
});

test('(f) no break-all letter wrapping and no placeholder ellipses', () => {
  for (const f of ['assets/css/farmer-dashboard.css', 'assets/css/today-hub.css', 'assets/css/daily-plan.css']) {
    assert.doesNotMatch(read(f), /word-break:\s*break-all/, f);
  }
  for (const f of ['lib/farm_weather_live.php', 'lib/today_hub.php', 'lib/farm_daily_plan.php',
      'assets/js/today-hub.js', 'assets/js/daily-plan.js', 'farmer_dashboard.php']) {
    const code = read(f).replace(/\.\.\.[(\$A-Za-z_]/g, '').replace(/\[\.\.\.\]/g, '');
    assert.doesNotMatch(code, /\.\.\./, f);
  }
});

test('(f) cache-busting versions bumped for every touched asset', () => {
  const php = read('farmer_dashboard.php');
  assert.ok(php.includes('assets/css/farmer-dashboard.css?v=20'));
  // 2026-12-12 T21: v5→v6 — Season Summary alignment polish.
  // 2026-12-12 T21 r2: four-zone v7 + redesign v11 (widget collapse root-cause fix).
  assert.ok(php.includes('assets/css/four-zone-overview.css?v=7'));
  assert.ok(php.includes('assets/css/farmer-dashboard-redesign.css?v=11'));
  assert.ok(php.includes('assets/js/farmer-focus.js?v=5'));
  assert.ok(php.includes('assets/css/daily-plan.css?v=4'));/* 2026-12-12 user-ordered checklist redo */
  assert.ok(php.includes('assets/js/daily-plan.js?v=2'));
  assert.doesNotMatch(php, /assets\/css\/today-hub\.css|assets\/js\/(today-hub|farm-intelligence)\.js/,
    'removed dashboard panels do not load unused assets');
  assert.ok(php.includes('assets/js/quick-drawers.js?v=3'));
});

test('(f) every edited file stays brace-balanced', () => {
  for (const f of ['assets/css/farmer-dashboard.css', 'assets/css/today-hub.css', 'assets/css/daily-plan.css',
      'assets/js/today-hub.js', 'assets/js/daily-plan.js', 'assets/js/quick-drawers.js', 'lib/farm_weather_live.php',
      'lib/today_hub.php', 'lib/farm_daily_plan.php', 'lib/farmer_dashboard.php', 'lib/farm_objectives.php', 'farmer_dashboard.php',
      'includes/dashboard_topbar.php', 'includes/lang_today.php', 'includes/ui_simple.php', 'includes/quick_drawers.php',
      'includes/lang_dashboard.php', 'includes/lang_farm.php', 'calendar.php', 'crop_health.php', 'expenses.php',
      'auth/save_produce_listing.php']) {
    assert.ok(balanced(read(f)), f);
  }
});
