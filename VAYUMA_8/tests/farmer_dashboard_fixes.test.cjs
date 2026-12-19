// Farmer dashboard repair regressions (Dec 2026):
//  - expenses.php / schemes.php / crop_health.php required a non-existent
//    lib/farm_workspace.php (fatal on every visit / POST) — dead major routes.
//  - includes/quick_drawers.php used `fn(...) use (...)`, a PHP parse error
//    that silently killed the quick-log drawers.
//  - Weather transport failed silently whenever curl was missing or PHP had
//    no usable CA bundle; every Open-Meteo call now goes through the shared
//    includes/http_client.php (CA-aware curl + streams fallback).
//  - api/next_steps/* had no Apache allowlist, so the parent api/.htaccess
//    deny-all answered 403 for done/later/telemetry actions.
//  - "Farm To-Dos for today" rendered nothing at all when the list was empty
//    (new farmers without crops); the dashboard now forces the card with an
//    honest empty state.
//  - Today's checklist showed a gold "AI suggested" badge pill on AI tasks;
//    the badge is removed (AI items render like any other task).
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const app = path.join(__dirname, '../vayuma');
const read = (p) => fs.readFileSync(path.join(app, p), 'utf8');

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (['tests', 'node_modules', 'uploads', 'backups'].includes(e.name)) continue;
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p, out);
    else if (e.name.endsWith('.php')) out.push(p);
  }
  return out;
}

test('no page requires the non-existent lib/farm_workspace.php', () => {
  assert.ok(fs.existsSync(path.join(app, 'includes/farm_workspace.php')));
  assert.ok(!fs.existsSync(path.join(app, 'lib/farm_workspace.php')));
  for (const file of walk(app)) {
    const src = fs.readFileSync(file, 'utf8');
    assert.doesNotMatch(src, /['"]\/lib\/farm_workspace\.php['"]/, path.relative(app, file));
  }
  for (const page of ['expenses.php', 'schemes.php', 'crop_health.php']) {
    assert.match(read(page), /\/includes\/farm_workspace\.php/, page + ' loads the real workspace include');
  }
});

test('quick drawers have no arrow-function use() parse error', () => {
  const src = read('includes/quick_drawers.php');
  assert.doesNotMatch(src, /\bfn\s*\([^)]*\)\s+use\s*\(/, 'arrow functions cannot take use()');
  assert.match(src, /\$t = static fn\(string \$en, string \$swText\): string => \$sw \? \$swText : \$en;/);
});

test('api/next_steps endpoints are allowlisted for Apache', () => {
  const htaccess = read('api/next_steps/.htaccess');
  assert.match(htaccess, /<FilesMatch "\^\(action\|feed\|telemetry\)\\\.php\$">/);
  for (const name of ['action', 'feed', 'telemetry']) {
    assert.ok(fs.existsSync(path.join(app, 'api/next_steps', name + '.php')), name + '.php exists');
  }
});

test('every Open-Meteo call goes through the shared CA-aware transport', () => {
  const http = read('includes/http_client.php');
  assert.match(http, /function vayuma_http_get\(/);
  assert.match(http, /CURLOPT_CAINFO/, 'explicit CA bundle support');
  assert.match(http, /openssl_get_cert_locations/, 'OpenSSL default bundle lookup');
  assert.match(http, /stream_context_create/, 'streams fallback when curl is missing');
  assert.doesNotMatch(http, /CURLOPT_SSL_VERIFYPEER\s*=>\s*false/, 'peer verification is never disabled');
  assert.doesNotMatch(http, /'verify_peer'\s*=>\s*false/, 'stream peer verification stays on');

  for (const [file, marker] of [
    ['lib/farm_weather_live.php', 'vayuma_livewx_fetch'],
    ['lib/free_weather_service.php', 'vayuma_fws_fetch_live'],
    ['lib/today_hub.php', 'vayuma_td_geocode'],
    ['app/Services/OpenMeteoProvider.php', 'performRequest'],
    ['get_climate.php', 'climate_fetch'],
  ]) {
    const src = read(file);
    assert.ok(src.includes(marker), file + ' still defines ' + marker);
    assert.match(src, /vayuma_http_get\(/, file + ' uses the shared transport');
    assert.doesNotMatch(src, /curl_init\(/, file + ' no longer hand-rolls curl');
  }
});

test('dashboard geocode retry is hourly, not once-per-session', () => {
  const live = read('lib/farm_weather_live.php');
  assert.match(live, /time\(\) - \$lastTry\) >= 3600/);
  assert.doesNotMatch(live, /\$tried\[\$farmId\] = 1;/);
});

test('weather bar uses cached WeatherService data and gives a location fallback', () => {
  const lang = read('includes/lang_today.php');
  assert.equal((lang.match(/'td_live_add_location'/g) || []).length, 2, 'en + sw labels');
  const live = read('lib/farm_weather_live.php');
  assert.match(live, /function vayuma_livewx_from_service_bundle\(/);
  assert.match(live, /is_stale/);
  const dash = read('farmer_dashboard.php');
  assert.match(dash, /new \\Vayuma\\Services\\WeatherService\(\$conn\)\)->getWeatherForFarm\(\$farmId, \$userId\)/);
  assert.match(dash, /vayuma_livewx_from_service_bundle\(\$weatherBundle\)/);
  assert.match(dash, /vayuma_livewx_ensure_farm_coords\(/);
  assert.match(dash, /fd-zone-wx__action/);
  assert.match(dash, /farm_setup\.php\?step=location/);
});

test('upstream weather failures keep the resolved farm point for an accurate retry state', () => {
  const service = read('app/Services/WeatherService.php');
  const unavailable = service.slice(service.indexOf("'code' => 'unavailable'"));
  assert.match(unavailable, /'latitude' => round\(\$coords\['lat'\], 4\)/);
  assert.match(unavailable, /'longitude' => round\(\$coords\['lon'\], 4\)/);
  assert.match(unavailable, /'mode' => \$coords\['mode'\]/);
});

test('farm location writes are single-flight, session-bound, ownership-checked and optimistic', () => {
  const setup = read('farm_setup.php');
  const edit = read('farm_edit.php');
  const save = read('auth/save_farm_step.php');
  const update = read('auth/update_farm.php');
  const workspace = read('includes/farm_workspace.php');
  const js = read('frontend/js/farm-setup.js');
  for (const [page, src] of [['setup', setup], ['edit', edit]]) {
    assert.match(src, /location_updated_at/ , page + ' sends the loaded location version');
    assert.match(src, /location_signature/, page + ' sends the signed snapshot');
    assert.match(src, /submission_token/, page + ' sends a session-bound submit token');
    assert.match(src, /Cache-Control: private, no-store/, page + ' is never served from stale page cache');
  }
  for (const [handler, src] of [['setup', save], ['edit', update]]) {
    assert.match(src, /hash_equals\(/, handler + ' verifies tokens/snapshots in constant time');
    assert.match(src, /FOR UPDATE/, handler + ' locks the farm/location in a transaction');
    assert.match(src, /vayuma_farm_location_signature\(/, handler + ' rejects stale location snapshots');
    assert.match(src, /vayuma_owned_farm|farm_setup_owned_farm/, handler + ' checks farm ownership');
  }
  assert.match(workspace, /function vayuma_farm_location_signature\(/);
  assert.match(js, /form\.dataset\.vayumaSubmitLock/);
  assert.match(js, /form\.setAttribute\('aria-busy', 'true'\)/);
  assert.match(js, /button\.disabled = true/);
  assert.match(update, /expireCacheForRefresh\(\$farmId, \$userId\)/, 'saved farm weather cache is invalidated');
  assert.match(update, /UPDATE farmer_onboarding_progress SET active_farm_id/);
  assert.match(read('farmer_dashboard.php'), /Cache-Control: private, no-store/);
  const weather = read('weather.php');
  assert.match(weather, /Cache-Control: private, no-store/);
  assert.match(weather, /\$_GET\['farm_id'\]/, 'weather accepts the explicit farm_id route');
  assert.match(weather, /foreach \(\$ownedFarms as \$f\)/, 'requested weather farm is resolved only from owned farms');
  const profile = read('profile.php');
  assert.match(profile, /\$_SESSION\['active_farm_id'\] = \$suFarmId/, 'profile return flow keeps the selected farm active');
  assert.match(read('sw.js'), /private\\|no-store\\|no-cache/, 'service worker will not cache personalized farm pages');
});
test('checklist renders AI tasks without the AI suggested badge', () => {
  const plan = read('lib/farm_daily_plan.php');
  assert.match(plan, /\$badgeHtml = \(string\)\$item\['source'\] === 'ai'\s*\?\s*''/s);
  assert.doesNotMatch(read('assets/css/daily-plan.css'), /\.vy-plan__badge\.is-ai\s*\{/);
});

test("Today's Focus falls back to daily-plan and intelligence tasks with an empty state", () => {
  const dash = read('farmer_dashboard.php');
  assert.match(dash, /\$dpState\['items'\]/, 'daily-plan fallback remains');
  assert.match(dash, /\$intelTodos/, 'intelligence fallback remains');
  assert.match(dash, /fd_zone_focus_empty/, 'empty state has translated copy');
  assert.match(dash, /data-fd-task-complete/, 'real scheduled activities can be completed');
  assert.doesNotMatch(dash, /vayuma_intel_render_todos/, 'no second checklist on the overview');
});
