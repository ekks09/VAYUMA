// Farmer dashboard spec: responsive 12-column layout, Kenyan farm setup,
// live weather, cashbook, daily plan, active farm progress, monthly calendar,
// contextual intelligence and icon-complete mobile dock.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');
const dash = () => read('farmer_dashboard.php');
const lang = () => read('includes/lang_dashboard.php');

test('order: header -> cash grid -> weather bar -> focus -> crop progress', () => {
  // 2026-12-12 user override (mobile PWA card order): header -> weather ->
  // focus -> active crops -> AI & digest deck -> one Cashflow card ->
  // reference & history at the bottom.
  const php = dash();
  const header = php.indexOf('vy-workspace-bar');
  const wx = php.indexOf('fd-zone-wx');
  const cash = php.indexOf('fd-zone-cash');
  const focus = php.indexOf('fd-zone-focus');
  const crop = php.indexOf('fd-zone-crop');
  // 2026-12-12 master-spec §7 override: money zone leads the field zones (money -> weather -> today -> crops).
  assert.ok(header !== -1 && cash > header && wx > cash && focus > wx && crop > focus,
    `zone order header=${header} cash=${cash} wx=${wx} focus=${focus} crop=${crop}`);
});

test('Weather and farm location use the scoped VAYUMA forest-glass skin', () => {
  const php = dash();
  const css = read('assets/css/farmer-dashboard-redesign.css');
  assert.ok(php.includes('fd-greet-2line'), 'two-line greeting');
  assert.ok(php.includes('fd-farm-badge'), 'farm badge');
  assert.ok(php.includes('fd_zone_verified'), 'verified badge key');
  assert.ok(php.includes('fd_zone_wx_hold') && php.includes('fd_zone_wx_go'), 'spray verdict keys');
  assert.ok(css.includes('.fd-zone-wx'), 'weather bar styles');
  assert.ok(css.includes('--fd-bg-deep: #09150E'), 'spec forest canvas');
  assert.ok(css.includes('--fd-emerald: #10B981'), 'spec emerald accent');
  assert.ok(css.includes('blur(18px) saturate(140%)'), 'glass surfaces');
  assert.ok(php.includes('fdZoneFeelsLikeText') && php.includes('fdZoneDewPointText'), 'feels-like and dew point');
  assert.ok(php.includes('fd_weather_soil_note'), 'soil estimate is qualified');
  assert.doesNotMatch(php, /No forecast/i, 'no contradictory forecast box');
});

test('Zone 2: three honest KES cards with real expense detail', () => {
  const php = dash();
  const lib = read('lib/farmer_dashboard.php');
  const css = read('assets/css/farmer-dashboard-redesign.css');
  for (const key of ['fd_zone_expenses', 'fd_zone_sales', 'fd_zone_net']) {
    assert.ok(php.includes(key), key);
  }
  assert.ok(css.includes('grid-template-columns: repeat(3, minmax(0, 1fr))'), 'three-card desktop ledger');
  assert.ok(css.includes('.fd-zone-cash__breakdown'), 'expense detail styles');
  assert.doesNotMatch(php, /fd_zone_listings|fd_zone_list|\$totalListings/, 'overview no longer carries listing metrics');
  assert.doesNotMatch(lib, /'KSh '/, 'no KSh mixing in dashboard lib');
});

test("Today's Focus includes an interactive daily plan and the new month calendar", () => {
  const php = dash();
  const css = read('assets/css/farmer-dashboard-redesign.css');
  const js = read('frontend/js/ai-chat.js');
  assert.ok(php.includes('fd-zone-today_focus') || php.includes('fd_zone_today_focus'), 'focus title key');
  assert.ok(!php.includes('fd-zone-week'), 'monthly calendar replaces the week strip');
  assert.ok(php.includes('fdCalendarCells') && php.includes('fd-calendar__grid'), 'real month grid');
  assert.ok(php.includes('data-fd-calendar-data'), 'calendar maps actual scheduled activities');
  assert.ok(php.includes('vayuma_daily_plan_render($dpState'), 'daily plan is rendered');
  assert.ok(php.includes('dashboard_expanded') && php.includes('fdFarmConfigured'), 'plan appears after setup is complete');
  assert.ok(php.includes('fd-zone-task'), 'task row');
  assert.ok(php.includes('data-ai-open'), 'Ask AI trigger');
  assert.ok(php.includes('data-ai-prompt'), 'Ask AI prompt prefill');
  assert.ok(css.includes('.fd-calendar__day'), 'calendar cells are styled and keyboard focusable');
  assert.ok(read('assets/js/farmer-focus.js').includes('ArrowDown'), 'calendar supports arrow-key navigation');
  assert.ok(read('assets/js/daily-plan.js').includes('data-plan-default-expanded'), 'daily checklist expands on first dashboard visit');
  assert.ok(js.includes('[data-ai-open]'), 'ai-chat opens on data-ai-open');
});

test('Zone 4: Active Farm Progress covers every crop with lifecycle and engagement actions', () => {
  const php = dash();
  const css = read('assets/css/four-zone-overview.css');
  const lifecycle = read('lib/farmer_hub_intelligence.php');
  assert.ok(php.includes('fd_zone_crop_progress'), 'card title key');
  assert.ok(php.includes('foreach ((array)$crops as $fdZoneCropRow)'), 'iterate all registered enterprises');
  assert.ok(php.includes('vayuma_fh_lifecycle($fdZoneCropRow, $fdTodayIso)'), 'use crop lifecycle helper per enterprise');
  assert.ok(php.includes('vayuma_fh_render_lifecycle('), 'render lifecycle stage and secure update action');
  assert.ok(lifecycle.includes('data-field-action="advance_stage"'), 'existing stage-update handler remains wired');
  assert.ok(php.includes('fd-farm-progress__grid'), 'responsive enterprise progress cards');
  assert.ok(php.includes('fd_zone_progress_ai_prompt'), 'crop and stage-specific guidance prompt');
  assert.ok(php.includes('data-drawer="activity" data-crop-id='), 'plan activity for a selected crop');
  assert.ok(php.includes('data-drawer="money" data-money-mode="expense" data-crop-id='), 'expense action preselects crop');
  assert.ok(php.includes('data-drawer="money" data-money-mode="sale" data-crop-id='), 'sale action preselects crop');
  assert.ok(css.includes('.fd-farm-progress__grid'), 'responsive farm progress styles');
});

test('Zone 2: finance actions expose record counts, cashflow formula and ledger fallbacks', () => {
  const php = dash();
  const ledger = read('expenses.php');
  const summary = read('lib/farm_expenses.php');
  const pulse = read('lib/farmer_dashboard.php');
  const lang = read('includes/lang_dashboard.php');
  assert.ok(php.includes('fd_zone_expense_records'), 'expense record count');
  assert.ok(php.includes('fd_zone_sale_records'), 'sales record count');
  assert.ok(php.includes('fd_zone_cashflow_formula'), 'cashflow formula');
  // 2026-12-10 user mandate: column label is the compact row's "Expenses"
  // (still totals, never "seasonal" — the guarded intent of this pin).
  assert.ok(lang.includes("'fd_zone_expenses' => 'Expenses'"), 'totals are not mislabeled as seasonal');
  assert.ok(lang.includes('All-time · %d expense records'), 'ledger period is explicit');
  assert.ok(php.includes("'—'"), 'missing summary displays unavailable rather than zero');
  assert.ok(php.includes('expenses.php?farm='), 'cashflow links to farm-scoped full ledger');
  // 2026-12-12 money UI spec override: the ledger page filters by crop_id.
  assert.ok(ledger.includes("$_GET['crop_id']"), 'full ledger accepts a crop preselection');
  assert.ok(ledger.includes("$filter['crop_id'] === (int)($crop['crop_id'] ?? 0) ? ' selected' : ''"), 'filter preselects the requested crop');
  assert.ok(summary.includes("'available' => false") && summary.includes("$summary['available'] = true"), 'summary distinguishes a query failure from real zero totals');
  // 2026-12-11 user override: the duplicate secondary cashflow card was
  // removed; the availability guard lives on the consolidated money report.
  assert.ok(read('lib/farm_season_engine.php').includes("array_key_exists('available', $summary)"), 'secondary cashflow view respects summary availability');
});

test('direct-access overview removes accordions and duplicate action bars', () => {
  const php = dash();
  const comm = read('farmer_community.php');
  assert.doesNotMatch(php, /vayuma_fd_render_quick_bar\(\$farmId/, 'quick bar gone from Overview');
  assert.doesNotMatch(php, /fd-zone-more|fd-zone-schedule|fd-zone-objectives/, 'accordion sections removed');
  assert.ok(php.includes('fd-zone-focus') && php.includes('fd-zone-crop'), 'four primary zones remain');
  // 2026-12-10 user override: "Selected for your farm" cards were removed
  // from the Community tab by the Reddit-style feed rebuild.
  assert.doesNotMatch(comm, /vayuma_fh_render_focus/, 'no tailored cards on Community tab');
  assert.doesNotMatch(php, /fd_fh_focus_title/, 'no tailored strip on Overview');
});

test('dock centre + opens the quick-add sheet', () => {
  // 2026-12-11 user override: the floating/elevated + is now the flat third
  // dock button and its actions open the smart farm-log flows.
  const dock = read('includes/components/floating_nav.php');
  // 2026-12-12 master-spec §8.4 override: quick-add rows.
  for (const act of ['Log activity', 'Record expense', 'Record sale', 'Add task', 'List Produce']) {
    assert.ok(dock.includes(`'${act}'`), act);
  }
  assert.ok(dock.includes("'expenses.php'"), 'money logging stays in the main ledger');
  assert.ok(dock.includes('vy-dock__logsheet'), 'log sheet class');
  assert.ok(dock.includes('m-sheet--panel'), 'sheet panel');
});

test('EN/SW zone keys present and natural', () => {
  const src = lang();
  for (const key of ['fd_zone_expenses', 'fd_zone_sales', 'fd_zone_net', 'fd_zone_listings',
    'fd_zone_today_focus', 'fd_zone_ask_ai', 'fd_zone_crop_progress',
    'fd_zone_progress_count', 'fd_zone_progress_ai_prompt', 'fd_zone_cashflow_formula',
    'fd_greet_morning_l1', 'fd_zone_verified']) {
    assert.ok(src.includes(`'${key}'`), key);
  }
  assert.ok(src.includes('Habari ya asubuhi,'), 'SW two-line morning greeting');
  assert.ok(src.includes('Usinyunyize dawa leo'), 'SW hold-spraying line');
  assert.ok(src.includes('Lengo la Leo'), 'SW focus title');
  assert.ok(src.includes('Maendeleo ya Shamba'), 'SW farm progress title');
});
