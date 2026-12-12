// Phase A season foundations: per-crop season data, recorded sales income,
// harvest yield log. Revenue on the dashboard and ledger is recorded sales
// (honest zeros), never the old listed-produce proxy.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const app = path.join(__dirname, '../vayuma');
const read = (p) => fs.readFileSync(path.join(app, p), 'utf8');
const count = (s, needle) => s.split(needle).length - 1;

test('season + sales libs exist with the full API', () => {
  const season = read('lib/farm_season.php');
  for (const fn of ['vayuma_season_units', 'vayuma_season_ensure_crop_columns', 'vayuma_season_validate_crop',
    'vayuma_harvest_ensure_tables', 'vayuma_harvest_list', 'vayuma_harvest_save', 'vayuma_harvest_delete', 'vayuma_harvest_totals']) {
    assert.ok(season.includes('function ' + fn + '('), fn);
  }
  const sales = read('lib/farm_sales.php');
  for (const fn of ['vayuma_sale_categories', 'vayuma_sale_ensure_tables', 'vayuma_sale_list', 'vayuma_sale_save', 'vayuma_sale_delete']) {
    assert.ok(sales.includes('function ' + fn + '('), fn);
  }
});

test('revenue is recorded sales; the listings proxy is gone', () => {
  const lib = read('lib/farm_expenses.php');
  assert.ok(!lib.includes('produce_listings'), 'listings proxy SQL remains');
  assert.ok(!lib.includes('price_per_unit'), 'proxy price math remains');
  assert.ok(lib.includes('FROM farm_sales WHERE user_id=?'));
  assert.ok(lib.includes("'sale_count'"));
});

test('crop handler adds update_season as a 5th synced action', () => {
  const uc = read('auth/update_farm_crops.php');
  assert.ok(uc.includes("require_once __DIR__ . '/../lib/farm_season.php';"));
  assert.ok(uc.includes('vayuma_season_ensure_crop_columns($conn);'));
  assert.ok(uc.includes("if ($action === 'update_season')"));
  assert.ok(uc.includes('UPDATE farm_crops SET variety=?, acreage=?, harvest_start=?, harvest_end=?, target_yield=?, target_yield_unit=? WHERE id=? AND farm_id=?'));
  assert.equal(count(uc, 'syncFarmerDashboardState($conn, $userId, $farmId)'), 5);
  assert.equal(count(uc, 'VAYUMA dashboard sync skipped.'), 5);
  assert.ok(uc.includes('VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)'), '14-column INSERT');
});

test('crops page captures season data and quick-logs harvests', () => {
  const ce = read('crops_enterprises.php');
  for (const f of ['name="variety"', 'name="acreage"', 'name="harvest_start"', 'name="harvest_end"', 'name="target_yield"', 'name="target_yield_unit"']) {
    assert.ok(ce.includes(f), f);
  }
  assert.ok(ce.includes('name="action" value="update_season"'));
  assert.ok(ce.includes('action="auth/log_harvest.php"'));
  assert.ok(ce.includes('name="quantity"') && ce.includes('name="quantity_unit"') && ce.includes('name="harvest_date"'));
  assert.ok(ce.includes('vayuma_harvest_totals($conn, $userId, $farmId)'));
  assert.ok(ce.includes('class="fw-season"'));
});

test('harvest logger guards itself and returns to the crops page', () => {
  const lh = read('auth/log_harvest.php');
  assert.ok(lh.includes("!== 'POST'"));
  assert.ok(lh.includes("($_SESSION['role'] ?? '') !== 'farmer'"));
  assert.ok(lh.includes('vayuma_csrf_valid()'));
  assert.ok(lh.includes('vayuma_harvest_save($conn, $userId'));
  assert.ok(count(lh, 'crops_enterprises.php') >= 2);
});

test('ledger records sales beside expenses', () => {
  // 2026-12-12 money UI spec override: one entry sheet records both sides,
  // saved through the idempotent api/ledger/entry.php (soft delete + restore).
  const ex = read('expenses.php');
  assert.ok(ex.includes('data-entry-open="sale"'), 'sales entry reachable');
  assert.ok(ex.includes('data-entry-open="expense"'), 'expense entry reachable');
  assert.ok(ex.includes('api/ledger/entry.php'), 'entries save through the ledger API');
  assert.ok(ex.includes('vayuma_ledger_entries('), 'list merges sales and expenses');
  assert.ok(ex.includes('vayuma_ledger_summary('), 'summary counts both sides');
});

test('cashflow labels say recorded sales in both languages', () => {
  const lang = read('includes/lang_dashboard.php');
  assert.ok(lang.includes("'fd_cash_sales' => 'Sales (recorded)'"));
  assert.ok(lang.includes("'fd_cash_sales' => 'Mauzo (yaliyorekodiwa)'"));
  assert.ok(!lang.includes('Listed produce value'));
  const php = read('includes/language.php');
  assert.equal(count(php, "'sale_heading' => 'Sales & Income',"), 2, 'sale keys en+sw');
  assert.equal(count(php, "'expense_revenue' => 'Recorded sales',"), 2, 'revenue label en+sw');
});

test('migration ships the season columns + ledger tables idempotently', () => {
  const mig = read('database/migrations/2026_12_season_foundations.sql');
  assert.equal(count(mig, 'information_schema.COLUMNS'), 6);
  assert.equal(count(mig, 'ALTER TABLE farm_crops ADD COLUMN'), 6);
  assert.ok(mig.includes('CREATE TABLE IF NOT EXISTS farm_sales'));
  assert.ok(mig.includes('CREATE TABLE IF NOT EXISTS farm_harvests'));
  const core = read('database/migrations/farms_core.sql');
  for (const col of ['variety VARCHAR(120)', 'acreage DECIMAL(10,4)', 'harvest_start DATE', 'harvest_end DATE', 'target_yield DECIMAL(12,2)', 'target_yield_unit VARCHAR(12)']) {
    assert.ok(core.includes(col), col);
  }
});
