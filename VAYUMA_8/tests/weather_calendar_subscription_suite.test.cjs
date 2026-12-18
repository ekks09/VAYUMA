// Comprehensive structural, security, schema, offline & regression verification
// suite for VAYUMA's Weather Intelligence, Smart Farm Calendar, and Subscription
// & 1-Month Free Trial Onboarding suite.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '../vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');
const exists = (rel) => fs.existsSync(path.join(root, rel));

test('1. Migration & rollback scripts exist, are idempotent, and align FK INT types with TiDB/MySQL 8.0+', () => {
  const mig = read('database/migrations/2026_12_weather_calendar_subscription_suite.sql');
  const roll = read('database/migrations/2026_12_weather_calendar_subscription_suite_rollback.sql');

  for (const tbl of ['farm_weather_cache', 'farm_calendar_events', 'farm_event_reminders', 'farm_activity_recommendations']) {
    assert.match(mig, new RegExp(`CREATE TABLE IF NOT EXISTS ${tbl}\\b`), `Missing ${tbl}`);
    assert.match(roll, new RegExp(`DROP TABLE IF EXISTS ${tbl}\\b`), `Rollback missing ${tbl}`);
  }
  assert.match(mig, /user_id\s+INT\s+NOT NULL/);
  assert.match(mig, /farm_id\s+INT\s+NOT NULL/);
  assert.match(mig, /crop_id\s+INT\s+DEFAULT\s+NULL/);
  assert.match(mig, /client_mutation_id\s+VARCHAR\(64\)/);
  assert.match(mig, /ALTER TABLE user_subscriptions/);
});

test('2. Weather Intelligence backend: Open-Meteo provider, DB cache TTL, stale fallback, and zero fake data', () => {
  const iface = read('app/Services/WeatherProviderInterface.php');
  const provider = read('app/Services/OpenMeteoProvider.php');
  const repo = read('app/Repositories/WeatherRepository.php');
  const service = read('app/Services/WeatherService.php');
  const advisory = read('app/Services/WeatherAdvisoryService.php');

  assert.match(iface, /interface WeatherProviderInterface/);
  assert.match(provider, /https:\/\/api\.open-meteo\.com\/v1\/forecast/);
  assert.match(provider, /et0_fao_evapotranspiration/);
  assert.match(provider, /soil_moisture_0_to_1cm/);
  assert.match(provider, /CC BY 4\.0/);

  // Strict farm ownership check via prepared statements
  assert.match(repo, /WHERE f\.id = \? AND f\.user_id = \?/);
  assert.match(repo, /prepare\(/);

  // Stale fallback when upstream fails + explicit unavailable error when uncached
  assert.match(service, /isStale:\s*true/);
  assert.match(service, /'code'\s*=>\s*'unavailable'/);
  assert.doesNotMatch(service, /rand\(|mt_rand\(/);

  // Task-linked agronomic advisories (Spray Drift, Leaching, Frost/Heat, Irrigation Skip)
  assert.match(advisory, /spray_weather_conflict/);
  assert.match(advisory, /fertilizer_leaching_risk/);
  assert.match(advisory, /irrigation_rain_offset/);
  assert.match(advisory, /High evapotranspiration/);
});

test('3. Weather UI (`weather.php`): Pixel/Apple atmospheric hero, 24h strip, radar bar, 7d range, 6 bento tiles, lowercase Lucide sprout', () => {
  const wx = read('weather.php');
  const wxCss = read('assets/css/components-weather.css');
  const wxJs = read('assets/js/weather-intelligence.js');

  assert.match(wx, /id="wxFarmSelect"/);
  assert.match(wx, /data-wx-refresh/);
  assert.match(wx, /wx-briefing/);
  assert.match(wx, /wx-hourly-track/);
  assert.match(wx, /id="wxRadarPlay"/);
  assert.match(wx, /wx-daily-list/);
  assert.match(wx, /data-lucide="sprout"/, 'Lucide icon must use lowercase sprout');
  assert.doesNotMatch(wx, /data-lucide="[A-Z]/, 'No uppercase Lucide icon names allowed');
  assert.match(wx, /CC BY 4\.0/);
  assert.match(wxCss, /font-variant-numeric:\s*tabular-nums/);
  assert.match(wxJs, /new window\.Chart\(/);
  assert.match(wx, /components-weather\.css\?v=weather-4/);
  assert.match(read('includes/pwa.php'), /components-weather\.css\?v=weather-4/);
  assert.match(wxCss, /\.wx-refresh-btn\s*\{[^}]*min-height:\s*44px/s);
  assert.match(wxCss, /\.wx-farm-pill\s*\{[^}]*min-height:\s*44px/s);
});

test('4. Smart Calendar (`calendar.php`, repository & JSON APIs): FullCalendar v6, custom modal, zero window.prompt, recurrence & offline sync', () => {
  const cal = read('calendar.php');
  const calJs = read('assets/js/smart-calendar.js');
  const repo = read('app/Repositories/CalendarEventRepository.php');

  // Zero window.prompt() calls anywhere in smart calendar
  assert.doesNotMatch(cal, /window\.prompt\s*\(|(?<![a-zA-Z0-9_])prompt\s*\(/);
  assert.doesNotMatch(calJs, /window\.prompt\s*\(|(?<![a-zA-Z0-9_])prompt\s*\(/);

  // FullCalendar views + responsive <=640px default
  assert.match(calJs, /dayGridMonth,timeGridWeek,timeGridDay,listWeek/);
  assert.match(calJs, /window\.innerWidth <= 640/);
  assert.match(calJs, /eventDrop:/);
  assert.match(calJs, /eventResize:/);

  // Recurring single-occurrence vs entire-series support
  assert.match(cal, /name="edit_scope" value="single"/);
  assert.match(cal, /name="edit_scope" value="series"/);
  assert.match(repo, /recurrence_parent_id/);
  assert.match(repo, /recurrence_exception_date/);
  assert.match(repo, /parseCustomRrule/);

  // Preserved calendar.php contracts from step5_tests.php & next_steps_tests.php
  assert.match(cal, /frontend\/css\/elevate\.css\?v=3/);
  assert.match(cal, /mobile_bottom_nav\.php/);
  assert.match(cal, /id="fc-add-h"/);
  assert.match(cal, /id="fc-enterprises-h"/);
  assert.match(cal, /id="fc-weather-h"/);
  assert.match(cal, /id="fc-overdue-h"/);
  assert.match(cal, /id="fc-day"/);
  assert.match(cal, /'schedule_blueprint_draft'/);
  assert.match(cal, /vayuma_schedule_blueprint\(\$conn/);
  assert.doesNotMatch(cal, /vayuma_schedule_generate\(/);
  assert.doesNotMatch(cal, /vayuma_ai_complete/);
  assert.match(cal, /vayuma_ns_steps\(\$conn, \$userId, 'farmer', \['current_page' => 'calendar\.php'/);
  assert.equal((cal.match(/\$focusClass\(/g) || []).length, 4);
  assert.ok((cal.match(/catch \(Throwable \$recsPrepareError\)/g) || []).length >= 2);
});

test('5. All Weather, Calendar & Subscription JSON APIs enforce session auth, CSRF on writes, and Apache allowlists', () => {
  const endpoints = [
    ['api/weather/current.php', false],
    ['api/weather/forecast.php', false],
    ['api/weather/refresh.php', true],
    ['api/calendar/events.php', false],
    ['api/calendar/create.php', true],
    ['api/calendar/update.php', true],
    ['api/calendar/delete.php', true],
    ['api/calendar/complete.php', true],
    ['api/calendar/recommendations.php', false],
    ['api/subscription/claim_trial.php', true]
  ];

  for (const [ep, requiresCsrfAtTop] of endpoints) {
    assert.ok(exists(ep), `Missing endpoint ${ep}`);
    const src = read(ep);
    assert.match(src, /_json_bootstrap\.php/);
    assert.match(src, /vayuma_api_require_auth\(\)/);
    if (requiresCsrfAtTop) {
      assert.match(src, /vayuma_api_require_csrf\(/, `${ep} must require CSRF`);
    }
  }
  assert.match(read('api/calendar/recommendations.php'), /vayuma_api_require_csrf\(/);
  assert.ok(exists('api/weather/.htaccess'));
  assert.ok(exists('api/calendar/.htaccess'));
  assert.ok(exists('api/subscription/.htaccess'));
  assert.match(read('.htaccess'), /app\|backups\|config\|lib\|includes\|database\|scripts/);
});

test('6. Subscription & 1-Month Free Trial Onboarding (`subscribe.php`) + CLI Reminder Worker (`scripts/process_reminders.php`)', () => {
  const sub = read('subscribe.php');
  const headerMenu = read('includes/header_user_menu.php');
  const worker = read('scripts/process_reminders.php');

  assert.match(sub, /vayuma_trial_claimable\(\$subscription\)/);
  assert.match(sub, /KES 0 due today/);
  assert.match(sub, /Claim 1-Month Free Plan/);
  assert.match(sub, /action="claim_trial\.php"/);
  assert.match(sub, /vayuma_csrf_field\(\)/);
  assert.match(sub, /Subscribe Now — KES/);
  assert.match(sub, /M-Pesa · Temporarily unavailable/);
  assert.match(sub, /Other methods · Planned/);
  assert.match(sub, /Institutional invoices · Planned/);
  assert.match(sub, /\$plan\['monthly_price'\] \?\? \$subscription\['monthly_price'\]/);
  assert.doesNotMatch(sub, /299\.00|Airtel Money|Visa \/ Mastercard|data-vs-cycle="seasonal"/);

  // Subtle topbar pill during active trial
  assert.match(headerMenu, /vy-nav-trial-pill/);
  assert.match(headerMenu, /Free Trial:/);

  // CLI-only reminder worker
  assert.match(worker, /PHP_SAPI !== 'cli'/);
  assert.match(worker, /FROM farm_event_reminders/);
  assert.match(worker, /trial_advance_7d_/);
});

test('7. Offline IndexedDB store & Service Worker privacy boundaries', () => {
  const storeSrc = read('assets/js/vayuma-offline-store.js');
  const swSrc = read('sw.js');

  assert.match(storeSrc, /DB_NAME = 'vayuma_agro_offline_v1'/);
  assert.match(storeSrc, /indexedDB\.open\(DB_NAME/);
  assert.match(storeSrc, /client_mutation_id/);
  assert.match(storeSrc, /flushQueue/);

  // Service worker cache version advances with the farmer dashboard assets,
  // while keeping authenticated PHP endpoints out of PUBLIC_FILES.
  // 2026-12-13 PWA finish (pin override): cache bumped to v54 with the new
// marketplace precache set — version pins track the current CACHE name.
assert.match(swSrc, /const CACHE = 'vayuma-public-v54'/);
  assert.doesNotMatch(swSrc, /\.php',/);
  assert.match(swSrc, /assets\/vendor\/fullcalendar\.global\.min\.js/);
  assert.match(swSrc, /assets\/vendor\/chart\.umd\.min\.js/);
  assert.match(swSrc, /assets\/vendor\/lucide\.min\.js/);

  // Execute sw.js in VM to verify API calls are never intercepted
  const listeners = {};
  const ctx = {
    URL, Request, Response, Headers,
    self: { registration: { scope: 'https://vayuma.test/' }, clients: { claim: async () => {} }, skipWaiting: async () => {}, addEventListener: (t, fn) => { listeners[t] = fn; } },
    caches: { open: async () => ({ put: async () => {}, match: async () => undefined }), keys: async () => [], delete: async () => {} },
    fetch: async () => ({ ok: true, redirected: false, type: 'basic', headers: new Headers({ 'content-type': 'text/javascript' }), clone() { return this; } })
  };
  vm.runInNewContext(swSrc, ctx);
  for (const privateApi of ['api/weather/current.php?farm_id=1', 'api/calendar/events.php', 'api/subscription/claim_trial.php', 'weather.php', 'calendar.php', 'subscribe.php']) {
    let intercepted;
    listeners.fetch({
      request: { url: 'https://vayuma.test/' + privateApi, method: 'GET', mode: 'cors', headers: new Headers() },
      respondWith: (p) => { intercepted = p; }
    });
    assert.equal(intercepted, undefined, `SW must not cache/intercept authenticated endpoint ${privateApi}`);
  }
});
