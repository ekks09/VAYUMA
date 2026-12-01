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
  assert.doesNotMatch(read('farmer_dashboard.php').split('today_hub.php')[1].split('dash-farms')[0], /geolocation/);
});

test('dashboard has one Weather & Spray Advisory block, after the header', () => {
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.indexOf('vayuma_td_render_hub(') > dash.indexOf('</header>'));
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
