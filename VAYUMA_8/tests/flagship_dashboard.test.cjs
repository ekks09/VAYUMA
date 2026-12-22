// Flagship spec (VAYUMA-SPEC-2026-FLAGSHIP): layered over the existing CSS
// token system — grouped nav IA, 4-row dashboard, hourly spray engine,
// offline IndexedDB queue with idempotency keys, EN/SW persistence.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');
const balanced = s => { let d = 0; for (const c of s.replace(/\/\*[\s\S]*?\*\//g, '')) { if (c === '{') d++; if (c === '}') d--; if (d < 0) return false; } return d === 0; };

test('CSS tokens preserved; flagship layer adds rows, segments, tabular numerals', () => {
  const css = read('assets/css/farmer-dashboard.css');
  assert.ok(css.includes('--space-grid: 24px'), 'token system intact');
  assert.ok(css.includes('.vy-bento-row--65-35'), '65/35 row');
  assert.ok(css.includes('.vy-bento-row--50-50'), '50/50 row');
  assert.ok(css.includes('.fd-setup__segs'), 'segmented setup bar');
  assert.ok(css.includes('.fd-setup__seg.is-done'), 'segment done state');
  assert.ok(css.includes('font-variant-numeric: tabular-nums'), 'tabular numerals');
  assert.ok(css.includes('#dash-action-hub .td-hub__bento-row'), '60/40 hub row');
  assert.ok(css.includes('.vy-user-menu__name'), 'profile badge rules');
  assert.doesNotMatch(css, /\.vy-user-menu__name \{[^}]*text-overflow: ellipsis/, 'name never ellipsised');
  assert.ok(balanced(css), 'brace balanced');
});

test('grouped nav IA: farmer dock is Overview/Crops & Livestock/Market + grouped More', () => {
  const nav = read('includes/workspace_nav.php');
  const overview = nav.indexOf("'Overview' => ['farmer_dashboard.php'");
  const enterprises = nav.indexOf("'Crops & Livestock' => ['crops_enterprises.php'");
  const market = nav.indexOf("'Market' => ['market_connect.php'");
  assert.ok(overview !== -1 && enterprises > overview && market > enterprises, 'dock order');
  for (const g of ["'Farm' =>", "'Market & Finance' =>", "'Community & Advisory' =>"]) assert.ok(nav.includes(g), g);
  for (const link of ["'Tasks & Spray' => ['calendar.php'", "'Cashbook' => ['expenses.php'", "'Local Pulse' => ['community.php'", "'Gov Schemes' => ['schemes.php'"]) {
    assert.ok(nav.includes(link), link);
  }
  const dock = read('includes/components/floating_nav.php');
  assert.ok(dock.includes("!empty($nav['groups'])"), 'dock renders grouped sheet');
  assert.ok(dock.includes('m-more-group-title'), 'group headings in sheet');
});

test('dashboard sidebar carries the flagship groups in EN/SW', () => {
  const php = read('farmer_dashboard.php');
  for (const label of ["'Overview' => 'farmer_dashboard.php'", "'Crops & Livestock' => 'crops_enterprises.php'",
    "'Tasks & Spray' => 'calendar.php'", "'Marketplace' => 'market_connect.php'", "'Cashbook' => 'expenses.php'",
    "'Local Pulse' => 'community.php'", "'Gov Schemes' => 'schemes.php'"]) {
    assert.ok(php.includes(label), label);
  }
  for (const sw of ['Muhtasari', 'Mazao na Mifugo', 'Kazi na Dawa', 'Leja ya Fedha', 'Taarifa za Karibu', 'Miradi ya Serikali']) {
    assert.ok(php.includes(sw), sw);
  }
});

test('setup banner: 4-step priority order ending in payout, single next action', () => {
  const lib = read('lib/farmer_dashboard.php');
  assert.ok(lib.includes("$push('location'"), 'step 1 location');
  assert.ok(lib.includes("$push('crop'"), 'step 2 enterprise');
  assert.ok(lib.includes("$push('planting'"), 'step 3 planting/herd date');
  assert.ok(lib.includes("$push('payout'"), 'step 4 payout');
  const php = read('farmer_dashboard.php');
  // 2026-12-22: the strip reads the requirement model, which derives payout from
  // users.phone; the session copy is only the fallback. Both must stay wired.
  assert.ok(php.includes("'payout' => (bool)($fdRequirements['flags']['payout'] ?? (trim((string)($_SESSION['phone'] ?? '')) !== ''))"), 'dashboard passes payout state');
  assert.ok(lib.includes('fd-setup__segs'), 'segmented render');
  assert.doesNotMatch(lib, /fd-setup__steps/, 'no step list — single next action only');
});

test('hourly spray engine implements GO/CAUTION/HOLD thresholds', () => {
  const live = read('lib/farm_weather_live.php');
  assert.ok(live.includes('function vayuma_livewx_spray_hourly('));
  assert.ok(live.includes("'hourly' => 'temperature_2m,precipitation_probability,wind_speed_10m,relative_humidity_2m'"));
  assert.match(live, /\$rain >= 30/, 'HOLD rain >=30% within 3h');
  assert.match(live, /\$windMax6 > 22/, 'HOLD wind >22');
  assert.match(live, /\$firstWind < 2/, 'HOLD dead calm');
  assert.match(live, /\$windMax6 >= 16/, 'CAUTION wind 16-22');
  assert.match(live, /\$rain4 < 20/, 'GO rain <20% next 4h');
  const today = read('includes/lang_today.php');
  for (const key of ['td_spray_go', 'td_spray_caution', 'td_spray_hold_rain_at', 'td_spray_hold_wind', 'td_spray_hold_calm']) {
    assert.ok(today.includes("'" + key + "'"), key);
  }
  assert.ok(today.includes('SAWA · Muda Mzuri wa Kupiga Dawa'), 'SW GO string');
  assert.ok(today.includes('SUBIRI · Mvua Inatarajiwa'), 'SW HOLD string');
});

test('offline queue: IndexedDB store, UUID keys, flush, toggle integration', () => {
  const q = read('assets/js/vayuma-offline-queue.js');
  assert.ok(q.includes("'vayuma_sync_queue'"), 'store name');
  assert.ok(q.includes('idempotency_key'), 'idempotency keys');
  assert.ok(q.includes('randomUUID'), 'UUID generation');
  assert.ok(q.includes('Saved on this device · Will sync when connected'), 'pending changes are not mislabeled as server-saved');
  assert.ok(q.includes('Waiting to sync'), 'online retry backlog has a distinct pending state');
  assert.ok(q.includes("addEventListener('online'"), 'flush on reconnect');
  const dp = read('assets/js/daily-plan.js');
  assert.ok(dp.includes('VayumaQueue.enqueue'), 'checklist enqueues offline');
  assert.ok(dp.includes("queueToggle"), 'checklist offline path');
  const fi = read('assets/js/farm-intelligence.js');
  assert.ok(fi.includes('VayumaQueue.enqueue'), 'todos enqueue offline');
  const idem = read('includes/sync_idempotency.php');
  assert.ok(idem.includes('synced_mutations'), 'server ledger');
  assert.ok(read('api/daily_plan.php').includes('vayuma_sync_seen'), 'daily plan dedupe');
  assert.ok(read('api/farm_intelligence.php').includes('vayuma_sync_seen'), 'todos dedupe');
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.includes('vayuma-offline-queue.js'), 'dashboard loads the queue');
});

test('language persistence: cookie + localStorage + users.preferred_lang endpoint', () => {
  const lang = read('includes/language.php');
  assert.ok(lang.includes("setcookie('vayuma_lang'"), 'cookie on choice');
  assert.ok(lang.includes('preferred_lang'), 'DB preference read');
  const js = read('assets/js/vayuma-language.js');
  assert.ok(js.includes("localStorage.setItem('vayuma_lang'"), 'localStorage mirror');
  assert.ok(js.includes('api/preference.php'), 'DB write fired on toggle');
  assert.ok(js.includes("'Farm Expenses':'Gharama za Shamba'"), 'updated farm-expense label is translated');
  assert.ok(lang.includes('vayuma-language.js?v=language-5'), 'updated translation asset is cache-busted');
  const pref = read('api/preference.php');
  assert.ok(pref.includes('UPDATE users SET preferred_lang'), 'endpoint persists');
  assert.ok(pref.includes('vayuma_csrf_valid'), 'endpoint is CSRF-checked');
});

test('livestock daily logs: migration, drawer, handler, metrics', () => {
  const sql = read('database/migrations/2026_12_livestock_logs_and_language.sql');
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS livestock_daily_logs'));
  assert.ok(sql.includes('milk_litres DECIMAL(10,2)'), 'money-adjacent decimals, never FLOAT');
  assert.ok(sql.includes('preferred_lang'), 'preferred_lang column');
  assert.ok(sql.includes('synced_mutations'), 'idempotency ledger');
  const drawers = read('includes/quick_drawers.php');
  assert.ok(drawers.includes("$shell('livestock'"), 'livestock drawer');
  assert.ok(drawers.includes('name="fd_action" value="log_livestock"'), 'drawer posts to handler');
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.includes("fd_action'] ?? '') === 'log_livestock'"), 'handler present');
  assert.ok(dash.includes('hash_equals'), 'handler CSRF-checked');
  assert.match(dash, /function_exists\('vayuma_fh_livestock_metrics'\)/, 'livestock metrics load defensively');
  assert.match(dash, /vayuma_fh_render_herd_line\([^\n]*\$livestockMetrics\)/, 'herd metrics stay inside the enterprise card, not a fifth zone');
  assert.ok(dash.includes('vayuma_fh_lifecycle($fdZoneCropRow, $fdTodayIso)'), 'Zone 4 still covers registered enterprises');
  const fh = read('lib/farmer_hub_intelligence.php');
  assert.ok(fh.includes('function vayuma_fh_livestock_metrics('));
  assert.ok(fh.includes("Africa/Nairobi"), 'EAT day boundary');
});

test('flagship strings EN/SW parity for new keys', () => {
  const lang = read('includes/lang_dashboard.php');
  const enStart = lang.indexOf("'en' => [");
  const swStart = lang.indexOf("'sw' => [");
  assert.ok(enStart !== -1 && swStart > enStart, 'dictionaries located');
  const en = lang.slice(enStart, swStart);
  const sw = lang.slice(swStart);
  for (const key of ['fd_setup_step_payout', 'fd_lc_emergence', 'fd_lc_grain_fill', 'fd_lc_dap',
    'fd_loc_gps_pinned', 'fd_loc_field_verified', 'fd_loc_unverified', 'fd_herd_log_title',
    'fd_pulse_net', 'fd_herd_saved']) {
    assert.ok(en.includes("'" + key + "'"), 'EN ' + key);
    assert.ok(sw.includes("'" + key + "'"), 'SW ' + key);
  }
  assert.ok(lang.includes('Kazi za Leo Shambani'), 'SW Action Hub title');
  assert.ok(lang.includes('Tangaza Mazao Sokoni'), 'SW List Produce');
  assert.ok(lang.includes('Gharama za Shamba'), 'SW farm expense totals are labeled accurately');
  assert.ok(lang.includes('Mauzo Yaliyorekodiwa'), 'SW Recorded Sales');
});

test('dashboard has four direct zones and responsive farm progress', () => {
  const php = read('farmer_dashboard.php');
  assert.ok(php.includes('fd-zone-wx'));
  assert.ok(php.includes('fd-zone-cash'));
  assert.ok(php.includes('fd-zone-focus'));
  assert.ok(php.includes('fd-zone-crop'));
  assert.ok(php.includes('farmer-dashboard.css?v=20'));
  // 2026-12-12 T21: v5→v6 — Season Summary alignment polish.
  // 2026-12-12 T21 r2: v6→v7 — Season Summary row spec rework.
  assert.ok(php.includes('four-zone-overview.css?v=7'));
  assert.ok(php.includes('farmer-dashboard-redesign.css?v=11')); // 2026-12-12 T21 r2: root-cause css fix cache-bust
});
