// 2026-12-11 — Smart Farm Log model contract (user spec).
//
// The old long-form logging method is replaced by a farmer-aware model:
// flat third dock button +, a compact four-type quick log above optional
// season details, and a direct link to the canonical Money/Expenses ledger.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');

test('schema: KALRO catalog + unified journal (migration)', () => {
  const sql = read('database/migrations/2026_12_farm_log_model.sql');
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS crop_catalog_kalro'), 'KALRO catalog');
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS farm_log_entries'), 'journal');
  for (const col of ['entry_type', 'amount_kes', 'quantity', 'unit', 'category', 'happened_on']) {
    assert.ok(sql.includes(col), col);
  }
  assert.ok(sql.includes("'KALRO'"), 'catalog provenance');
  for (const crop of ['Maize', 'Beans', 'Wheat', 'Sorghum', 'Rice', 'Potato', 'Coffee', 'Tea']) {
    assert.ok(sql.includes("'" + crop + "'"), crop);
  }
  assert.ok(sql.includes('INSERT INTO farm_log_entries'), 'history backfill');
});

test('data analysis model: the documented primitives exist', () => {
  const da = read('lib/farm_data_analysis.php');
  for (const fn of ['vayuma_da_mean', 'vayuma_da_median', 'vayuma_da_stddev', 'vayuma_da_trend_slope',
    'vayuma_da_breakdown', 'vayuma_da_monthly_series', 'vayuma_da_anomaly_flags',
    'vayuma_da_window_fit', 'vayuma_da_per_acre', 'vayuma_da_progress']) {
    assert.ok(da.includes('function ' + fn + '('), fn);
  }
  assert.ok(da.includes('ordinary least squares') || da.includes('Least squares') || da.includes('least squares'), 'OLS trend');
  assert.ok(da.includes('z-score') || da.includes('z ='), 'z-score anomalies');
});

test('season engine: Kenyan zones, KALRO windows, season path, prompts, profile', () => {
  const se = read('lib/farm_season_engine.php');
  for (const fn of ['vayuma_se_aez_for_county', 'vayuma_se_catalog', 'vayuma_se_crop_options',
    'vayuma_se_window_fit', 'vayuma_se_season_path', 'vayuma_se_next_actions',
    'vayuma_se_personal_profile', 'vayuma_se_spending_insights']) {
    assert.ok(se.includes('function ' + fn + '('), fn);
  }
  assert.ok(se.includes('highland') && se.includes('semi-arid') && se.includes('coastal'), 'AEZ set');
  assert.ok(se.includes('fast-maturing variety'), 'late-planting advice');
  assert.ok(se.includes('top-dress'), 'stage prompts');
  assert.ok(se.includes('farm_data_analysis.php'), 'uses the analysis model');
});

test('smart log hub: four quick types lead, season details collapse, and money routes to ledger', () => {
  const page = read('farm_log.php');
  assert.ok(page.includes('name="log_action"'), 'log handler');
  assert.ok(page.includes('name="entry_type"'), 'typed entries');
  assert.doesNotMatch(page, /name="amount_kes"|name="category"/, 'money form is not duplicated in quick log');
  assert.ok(page.includes('expenses.php'), 'main ledger remains the money destination');
  assert.ok(page.includes("in_array($logType, ['money', 'expense', 'income'], true)"), 'legacy money Quick Log URLs redirect to the ledger');
  assert.ok(page.includes('farm_log_entries'), 'journal writes');
  assert.ok(page.includes("['activity' => 'Activity', 'harvest' => 'Harvest', 'livestock' => 'Livestock', 'note' => 'Note']"), 'four core log types');
  assert.ok(page.indexOf('id="fl-log"') < page.indexOf('class="fl-season fl-card"'), 'Quick Log precedes season details');
  assert.ok(page.includes('<details class="fl-season fl-card">'), 'season path is collapsed by default');
  assert.ok(page.includes('7-stage timeline'), 'compact summary discloses timeline length');
  assert.doesNotMatch(page, /Crops by KALRO Calendar|fl-strip__line|vayuma_se_personal_profile\(/, 'redundant calendar and AI profile intro removed');
  assert.ok(page.includes('class="fl-money-summary"'), 'compact ledger row replaces spend analysis');
  const seasonEngine = read('lib/farm_season_engine.php');
  assert.ok(seasonEngine.includes("entry_type IN ('activity','harvest','livestock','input','note')"), 'recent entries only include farmer logs');
  assert.ok(seasonEngine.includes("NOT LIKE 'farm_location_updated%'"), 'farm-location audit events are excluded');
  assert.ok(seasonEngine.includes("NOT LIKE 'enterprise_added%'"), 'enterprise audit events are excluded');
  assert.ok(page.includes('data-busy-label="Saving…"'), 'submit busy lock');
  const css = read('assets/css/farm-log.css');
  assert.ok(css.includes('grid-template-columns: repeat(4, minmax(0, 1fr))'), 'four tabs fit without horizontal overflow');
  assert.ok(css.includes('color: #d1fae5;') && css.includes('color: #052e16;'), 'inactive and active tabs maintain high contrast');
  assert.ok(css.includes('grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr)'), 'title/date row prioritizes title space');
  assert.ok(css.includes('grid-template-columns: minmax(0, 1fr);'), 'narrow phones stack form inputs');
  assert.ok(css.includes('.fl-back-link') && css.includes("content: '→'"), 'back and next actions remain visibly contrasted and directional');
  assert.ok(css.includes('text-overflow: ellipsis;') && css.includes('flex: 0 0 auto;'), 'recent titles truncate while dates stay fixed-width');
});

test('dock: flat third + button, no floating elevation, smart actions', () => {
  const dock = read('includes/components/floating_nav.php');
  // 2026-12-12 master-spec §8.4 override: quick-add row labels.
  assert.ok(dock.includes('Log activity') && dock.includes('Record expense'), 'smart actions');
  assert.ok(dock.includes('farm_log.php?type=activity'), 'activity flow');
  const brand = read('frontend/css/brand-system.css');
  assert.ok(brand.includes('.vy-dock__center-fab .va-icon'), 'centre icon styles');
  assert.ok(!brand.includes('.vy-dock__center-fab { position: relative; flex: none; width: 40px; height: 40px; margin-top: -12px'), 'floating elevation removed');
  assert.ok(brand.includes('width: 34px; height: 34px; margin-top: 0'), 'fits the panel dimensions');
});

test('enhanced analysis model: forecast, economics, correlation, insights', () => {
  const da = read('lib/farm_data_analysis.php');
  for (const fn of ['vayuma_da_forecast', 'vayuma_da_compare', 'vayuma_da_rolling_mean',
    'vayuma_da_cost_per_unit', 'vayuma_da_net_series', 'vayuma_da_correlation', 'vayuma_da_insights']) {
    assert.ok(da.includes('function ' + fn + '('), fn);
  }
  assert.ok(da.includes("'r2'"), 'forecast reports confidence');
  assert.ok(da.includes('break_even_price'), 'production economics');
  assert.ok(da.includes('Pearson') || da.includes('pearson'), 'correlation documented');
});

test('consolidated money report spans every expenditure source', () => {
  const se = read('lib/farm_season_engine.php');
  assert.ok(se.includes('function vayuma_se_money_report('), 'money report');
  assert.ok(se.includes('farm_expenses'), 'reads the real ledger');
  assert.ok(se.includes('farm_log_entries'), 'reads the smart journal');
  assert.ok(se.includes('vayuma_da_forecast('), 'trend + forecast');
  assert.ok(se.includes('vayuma_da_insights('), 'decision insights');
  assert.ok(se.includes('function vayuma_se_experience('), 'per-farmer experience');
  assert.ok(se.includes('vayuma_se_window_fit('), 'crop window in experience');
});

test('dashboard keeps ONE money card that links to the full analysis', () => {
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.includes('vayuma_se_money_report('), 'single card backed by the report');
  assert.ok(dash.includes('farm_analysis.php'), 'links to the full analysis');
  assert.strictEqual((dash.match(/fd-zone-cash__section-head/g) || []).length, 1, 'one money card');
  assert.ok(!dash.includes('$fdZoneExpenseBreakdown'), 'duplicate category builder removed');
  const lib = read('lib/farmer_dashboard.php');
  assert.ok(!lib.includes('function vayuma_fd_render_pulse('), 'duplicate pulse money card removed');
  assert.ok(!lib.includes('function vayuma_fd_render_cashflow('), 'duplicate cashflow money card removed');
});

test('farm analysis page: full money + production reporting', () => {
  const page = read('farm_analysis.php');
  assert.ok(page.includes('vayuma_se_money_report('), 'consolidated report');
  assert.ok(page.includes('by_category'), 'category breakdown');
  assert.ok(page.includes('forecast'), 'trend + forecast');
  assert.ok(page.includes('anomalies'), 'watch list');
  assert.ok(page.includes('fa-insights'), 'decision insights');
  assert.ok(page.includes('window.print()'), 'print/PDF reporting');
  assert.ok(page.includes('Per acre') || page.includes('Kwa ekari'), 'per-acre economics');
});
