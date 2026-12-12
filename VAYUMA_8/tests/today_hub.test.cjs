// Dashboard Today hub: static contract for the date strip, calendar drawer,
// weather places and forecast (no PHP, no DB, no network).
const { test } = require('node:test'), assert = require('node:assert/strict'), fs = require('node:fs'), path = require('node:path'), vm = require('node:vm');
const root = path.resolve(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');

test('hub script parses and needs no build step', () => {
  const js = read('assets/js/today-hub.js');
  assert.doesNotThrow(() => new vm.Script(js));
  assert.doesNotMatch(js, /\brequire\(|\bimport\s|export\s/);
});

test('writes go to the two endpoints with the CSRF token, POST only', () => {
  const js = read('assets/js/today-hub.js');
  assert.match(js, /'api\/calendar_events\.php'/);
  assert.match(js, /'api\/weather_locations\.php'/);
  assert.match(js, /body\.append\('csrf_token', csrf\)/);
  assert.match(js, /method: 'POST'/);
  for (const f of ['api/calendar_events.php', 'api/weather_locations.php']) {
    const src = read(f);
    assert.match(src, /vayuma_csrf_valid\(\)/, f);
    assert.match(src, /REQUEST_METHOD[^\n]+!== 'POST'/, f);
  }
});

test('no forced GPS: geolocation only behind the opt-in button', () => {
  const js = read('assets/js/today-hub.js');
  assert.equal((js.match(/getCurrentPosition/g) || []).length, 1);
  // One-tap "Use my current location": the only caller of getCurrentPosition
  // is useMyLocation(), reached from the opt-in button or the fallback link.
  assert.match(js, /function useMyLocation\(trigger\) \{[\s\S]*?if \(!navigator\.geolocation\)[\s\S]*?getCurrentPosition/);
  assert.match(js, /gpsBtn\.addEventListener\('click', function \(\) \{ useMyLocation\(null\); \}\);/);
  assert.equal((js.match(/useMyLocation\(/g) || []).length, 3, 'declaration + button + fallback link only');
  assert.match(js, /action: 'here'/, 'device location saves itself (no name, no Save)');
  const dashboard = read('farmer_dashboard.php');
  assert.doesNotMatch(dashboard, /navigator\.geolocation|today-hub\.js/,
    'the overview does not trigger geolocation or load the removed Today hub');
});

test('dashboard uses the compact cached weather bar instead of the old Today hub', () => {
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.indexOf('WeatherService.php') < dash.indexOf('class="fd-zone-wx'));
  // 2026-12-12 user override: the weather bar leads; the cash card sits
  // after Active Crops in the mobile PWA order.
  assert.ok(dash.indexOf('class="fd-zone-wx') > dash.indexOf('class="fd-zone-cash'), 'cash leads the zones (§7 override 2026-12-12)');
  assert.match(dash, /vayuma_livewx_from_service_bundle\(\$weatherBundle\)/);
  assert.doesNotMatch(dash, /vayuma_td_render_hub\(/, 'the crowded Today hub is not duplicated on Overview');
  assert.doesNotMatch(dash, /m-weather--v2|Rain outlook, next three days|Use farm weather instead|Weather for planning/);
  assert.doesNotMatch(dash, /vayuma_aic_render\(/, 'no second "Free weather — live + 7 days" card');
});

test('dark tokens, radii, tabular numbers and small-screen rules', () => {
  const css = read('assets/css/today-hub.css');
  for (const tok of ['#090D0B', '#111814', '#18221D', '#10B981', '#F59E0B', '22px', '14px', '10px', 'tabular-nums', '--safe-bottom', 'max-width: 399px', 'prefers-reduced-motion']) {
    assert.ok(css.includes(tok), tok);
  }
  // seven strip days fit 360px: (360 - page gutters) / 7 stays ≥ 40px per day
  assert.match(css, /grid-auto-columns: calc\(\(100% - 6 \* 6px\) \/ 7\)/);
});

test('migration has the exact name and both tables', () => {
  const sql = read('database/migrations/2026_12_weather_locations_and_events.sql');
  assert.match(sql, /CREATE TABLE IF NOT EXISTS user_weather_locations/);
  assert.match(sql, /CREATE TABLE IF NOT EXISTS user_calendar_events/);
});

test('glassmorphic day widget: frosted cards, pills and day preview', () => {
  const css = read('assets/css/today-hub.css');
  for (const tok of ['rgba(18, 26, 23, 0.65)', 'blur(14px) saturate(130%)', '-webkit-backdrop-filter', '.td-glass', '.td-preview', '.td-preview__spray', '.td-preview__rest']) {
    assert.ok(css.includes(tok), tok);
  }
  assert.match(css, /@supports \(backdrop-filter: blur\(14px\)\) or \(-webkit-backdrop-filter: blur\(14px\)\)/, 'blur only where supported, solid fallback otherwise');
  const glassFrom = css.lastIndexOf('/*', css.indexOf('Glassmorphic Weather'));
  const glass = css.slice(glassFrom).replace(/\/\*[\s\S]*?\*\//g, '');
  assert.doesNotMatch(glass, /position:\s*fixed/, 'widget stays in flow (AI launcher owns fixed layers)');
  assert.doesNotMatch(glass, /z-index\s*:/, 'no new stacking contexts');
  const lib = read('lib/today_hub.php');
  assert.match(lib, /function vayuma_td_spray_note\(/, 'pure spray verdict helper');
  assert.match(lib, /function vayuma_td_preview\(/, 'day preview renderer');
  assert.match(lib, /function vayuma_td_forecast_client\(/, 'slim client forecast');
  assert.match(lib, /td-schedule-card td-glass/, 'glass schedule card');
  assert.match(lib, /td-wx td-glass/, 'glass weather card');
  assert.match(lib, /'forecast' => vayuma_td_forecast_client/, 'boot carries the preview forecast');
  assert.match(lib, /'today_open' =>/, 'rest-day rule input read from options');
  const js = read('assets/js/today-hub.js');
  assert.match(js, /function selectPreview\(date\)/, 'strip tap selects a preview day');
  assert.match(js, /function renderPreview\(date\)/, 'preview re-renders per day');
  assert.match(js, /function sprayVerdict\(day\)/, 'client spray verdict mirrors the server');
  assert.match(js, /selectPreview\(a\.getAttribute\('data-td-date'\)\)/, 'strip days preview instead of opening the drawer');
  assert.match(js, /openCalendar\(b\.getAttribute\('data-td-open-cal'\)\)/, 'Calendar button still opens the drawer');
  const dash = read('farmer_dashboard.php');
  assert.match(dash, /\$fdTl\['overdue'\]/, 'Focus prioritizes overdue farm tasks');
  // DESIGN (2026-12-11): the month calendar replaced the Focus week strip —
  // four_zone_dashboard.test.cjs pins "monthly calendar replaces the week
  // strip" together with the month cells/grid contract. This stale pin is
  // updated to the month calendar (the stripped fd-zone-week class is retired).
  assert.match(dash, /fd-calendar__grid/, 'Focus keeps the month calendar');
});

test('day preview dictionary has full EN/SW parity and honest spray copy', () => {
  const src = read('includes/lang_today.php');
  const en = src.slice(src.indexOf("'en' => ["), src.indexOf("'sw' => ["));
  const sw = src.slice(src.indexOf("'sw' => ["));
  const keys = (block) => [...block.matchAll(/'(td_pv_[a-z0-9_]+)'\s*=>/g)].map((m) => m[1]).sort();
  assert.deepEqual(keys(en), keys(sw), 'every preview key needs EN + SW copy');
  assert.ok(keys(en).length >= 12, 'preview dictionary intact, found ' + keys(en).length);
  assert.doesNotMatch(src, /td_pv_[a-z_]+' => '[^']*\[[A-Z]/, 'no raw bracket placeholders in preview copy');
});
