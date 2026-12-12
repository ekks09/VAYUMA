// 2026-12-11 — Smart Farm Log model contract (user spec).
//
// The old long-form logging method is replaced by a farmer-aware model:
// flat third dock button +, compact quick-log flows on farm_log.php (with
// money logging), a KALRO-sourced crop catalog tied to Kenyan planting and
// harvesting times, planting-window advice when dates are off, a
// long-season path, and an explicit data-analysis layer that powers the
// personalized experience.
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

test('smart log hub: compact flows incl. money, KALRO picker, analysis card', () => {
  const page = read('farm_log.php');
  assert.ok(page.includes('name="log_action"'), 'log handler');
  assert.ok(page.includes("name=\"entry_type\""), 'typed entries');
  assert.ok(page.includes('name="amount_kes"'), 'money amount field');
  assert.ok(page.includes('name="category"'), 'money category chips');
  assert.ok(page.includes('vayuma_expense_save('), 'money writes the real ledger');
  assert.ok(page.includes('farm_log_entries'), 'journal writes');
  assert.ok(page.includes('kalro_crop'), 'KALRO crop picker');
  assert.ok(page.includes('vayuma_se_window_fit('), 'planting-window advice');
  assert.ok(page.includes('vayuma_se_season_path('), 'long-season path');
  assert.ok(page.includes('vayuma_se_next_actions('), 'smart prompts');
  assert.ok(page.includes('vayuma_se_personal_profile('), 'personal strip');
  assert.ok(page.includes('vayuma_se_spending_insights('), 'spend analysis card');
  assert.ok(page.includes('data-busy-label="Saving…"'), 'submit busy lock');
  const css = read('assets/css/farm-log.css');
  assert.ok(css.includes('.fl-path__bar'), 'season progress bar');
  assert.ok(css.includes('.fl-chip'), 'compact category chips');
  assert.ok(css.includes('tnum'), 'tabular money');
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
