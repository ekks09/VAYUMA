<?php
/**
 * VAYUMA — Phase A season foundations (CLI only, no network, no DB).
 *
 *   php tests/season_foundations_tests.php
 *
 * Covers: the pure season-field validator, the shared unit/category sets,
 * the farm_sales + farm_harvests libs, the update_season handler action,
 * the crops page season/harvest forms, the harvest logger, the ledger
 * sales section, the recorded-sales revenue source and the migration SQL.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

$appRoot = dirname(__DIR__);
date_default_timezone_set('UTC');
if (session_status() !== PHP_SESSION_ACTIVE) { $_SESSION = []; }
require_once $appRoot . '/lib/farm_season.php';
require_once $appRoot . '/lib/farm_sales.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; echo "  FAIL  $name\n"; }
}
$src = static fn(string $f): string => (string)file_get_contents(dirname(__DIR__) . '/' . $f);

echo "== Season validator (pure) ==\n";
$empty = vayuma_season_validate_crop([]);
check('empty input passes with all-null values', $empty['errors'] === []
    && $empty['values'] === ['variety' => null, 'acreage' => null, 'harvest_start' => null, 'harvest_end' => null, 'target_yield' => null, 'target_yield_unit' => null]);
$full = vayuma_season_validate_crop(['variety' => '  H614 ', 'acreage' => '2.5', 'harvest_start' => '2027-02-01',
    'harvest_end' => '2027-03-15', 'target_yield' => '20', 'target_yield_unit' => 'bags']);
check('full valid input passes and trims', $full['errors'] === [] && $full['values']['variety'] === 'H614'
    && $full['values']['acreage'] === 2.5 && $full['values']['harvest_start'] === '2027-02-01'
    && $full['values']['harvest_end'] === '2027-03-15' && $full['values']['target_yield'] === 20.0
    && $full['values']['target_yield_unit'] === 'bags');
foreach (['abc', '-2', '0'] as $bad) {
    $r = vayuma_season_validate_crop(['acreage' => $bad]);
    check("acreage '$bad' rejected", isset($r['errors']['acreage']));
}
$flip = vayuma_season_validate_crop(['harvest_start' => '2027-03-15', 'harvest_end' => '2027-02-01']);
check('window end before start rejected', isset($flip['errors']['harvest_end']));
$halfA = vayuma_season_validate_crop(['target_yield' => '20']);
check('yield without unit rejected', isset($halfA['errors']['target_yield_unit']));
$halfB = vayuma_season_validate_crop(['target_yield_unit' => 'bags']);
check('unit without yield rejected', isset($halfB['errors']['target_yield_unit']));
$badUnit = vayuma_season_validate_crop(['target_yield' => '20', 'target_yield_unit' => 'wheelbarrows']);
check('unknown unit rejected', isset($badUnit['errors']['target_yield_unit']));
$long = vayuma_season_validate_crop(['variety' => str_repeat('x', 121)]);
check('variety over 120 chars rejected', isset($long['errors']['variety']));
$badDay = vayuma_season_validate_crop(['harvest_start' => 'not-a-date']);
check('non-date window start rejected', isset($badDay['errors']['harvest_start']));
check('shared unit set is exact', vayuma_season_units() === ['kg', 'bags', 'tonnes', 'crates', 'litres', 'units']);
check('sale categories are exact', vayuma_sale_categories() === ['produce', 'livestock', 'other']);

echo "== Lib functions exist ==\n";
foreach (['vayuma_season_ensure_crop_columns', 'vayuma_harvest_ensure_tables', 'vayuma_harvest_list',
    'vayuma_harvest_save', 'vayuma_harvest_delete', 'vayuma_harvest_totals'] as $fn) {
    check("farm_season defines $fn", function_exists($fn));
}
foreach (['vayuma_sale_ensure_tables', 'vayuma_sale_list', 'vayuma_sale_save', 'vayuma_sale_delete'] as $fn) {
    check("farm_sales defines $fn", function_exists($fn));
}

echo "== Crop handler (Phase A actions) ==\n";
$uc = $src('auth/update_farm_crops.php');
check('handler loads the season lib + ensures columns', str_contains($uc, "require_once __DIR__ . '/../lib/farm_season.php';")
    && str_contains($uc, 'vayuma_season_ensure_crop_columns($conn);'));
check('add validates season fields and keeps them on errors', str_contains($uc, 'vayuma_season_validate_crop($_POST)')
    && str_contains($uc, "'harvest_start' => (string)(\$_POST['harvest_start'] ?? '')"));
check('add INSERT carries all 14 columns', str_contains($uc, 'variety, acreage, harvest_start, harvest_end, target_yield, target_yield_unit) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)'));
check('update_season action updates owned rows only', str_contains($uc, "if (\$action === 'update_season')")
    && str_contains($uc, 'UPDATE farm_crops SET variety=?, acreage=?, harvest_start=?, harvest_end=?, target_yield=?, target_yield_unit=? WHERE id=? AND farm_id=?'));

echo "== Crops page (season forms + harvest log) ==\n";
$ce = $src('crops_enterprises.php');
check('page ensures season columns before listing', str_contains($ce, "require_once __DIR__ . '/lib/farm_season.php';")
    && str_contains($ce, 'vayuma_season_ensure_crop_columns($conn);'));
foreach (['name="variety"', 'name="acreage"', 'name="harvest_start"', 'name="harvest_end"', 'name="target_yield"', 'name="target_yield_unit"'] as $field) {
    check("add form carries $field", str_contains($ce, $field));
}
check('per-crop season edit posts update_season', substr_count($ce, 'name="action" value="update_season"') === 1);
check('per-crop harvest quick-log posts to the logger', str_contains($ce, 'action="auth/log_harvest.php"')
    && str_contains($ce, 'name="quantity"') && str_contains($ce, 'name="quantity_unit"') && str_contains($ce, 'name="harvest_date"'));
check('season badges render recorded data + harvest totals', str_contains($ce, 'vayuma_harvest_totals($conn, $userId, $farmId)')
    && str_contains($ce, 'class="fw-season"'));

echo "== Harvest logger guards ==\n";
$lh = $src('auth/log_harvest.php');
check('logger is POST-only, farmer-only, CSRF-checked', str_contains($lh, "REQUEST_METHOD'] ?? '') !== 'POST'")
    && str_contains($lh, "(\$_SESSION['role'] ?? '') !== 'farmer'") && str_contains($lh, 'vayuma_csrf_valid()'));
check('logger saves via the lib and returns to the crops page', str_contains($lh, 'vayuma_harvest_save($conn, $userId')
    && substr_count($lh, 'crops_enterprises.php') >= 2);

echo "== Ledger sales + recorded revenue ==\n";
$ex = $src('expenses.php');
check('ledger loads sales + season libs', str_contains($ex, "require_once __DIR__ . '/lib/farm_sales.php';")
    && str_contains($ex, "require_once __DIR__ . '/lib/farm_season.php';"));
check('sale add/delete handlers save via the lib', str_contains($ex, "isset(\$_POST['sale_action']) && \$_POST['sale_action'] === 'add'")
    && str_contains($ex, "isset(\$_POST['sale_action']) && \$_POST['sale_action'] === 'delete'")
    && str_contains($ex, 'vayuma_sale_save($conn, $userId') && str_contains($ex, 'vayuma_sale_delete($conn, $saleId, $userId)')
    && str_contains($ex, 'vayuma_sale_list($conn, $userId'));
check('sale form posts name/category/amount/quantity/date', str_contains($ex, 'id="saleForm"')
    && str_contains($ex, 'name="sale_name"') && str_contains($ex, 'name="sale_category"') && str_contains($ex, 'name="sale_date"'));
check('expense + sale notes both post as notes', substr_count($ex, 'name="notes"') === 2 && !str_contains($ex, 'name="expense_notes"'));
$fe = $src('lib/farm_expenses.php');
check('revenue reads recorded farm_sales, never listings', !str_contains($fe, 'produce_listings')
    && str_contains($fe, 'FROM farm_sales WHERE user_id=?') && str_contains($fe, "'sale_count'"));
check('summary keys stay dashboard-compatible', str_contains($fe, "'total_revenue'") && str_contains($fe, "'total_expenses'") && str_contains($fe, "'profit'"));

echo "== Labels (recorded, honest) ==\n";
$lang = $src('includes/language.php');
check('sale keys exist in en + sw', substr_count($lang, "'sale_heading' => 'Sales & Income',") === 2
    && substr_count($lang, "'sale_add' => 'Add sale',") === 2);
check('revenue label is recorded sales in both languages', substr_count($lang, "'expense_revenue' => 'Recorded sales',") === 2
    && !str_contains($lang, 'Revenue estimate'));
$dash = $src('includes/lang_dashboard.php');
check('cashflow labels say recorded sales (en+sw)', str_contains($dash, "'fd_cash_sales' => 'Sales (recorded)'")
    && str_contains($dash, "'fd_cash_sales' => 'Mauzo (yaliyorekodiwa)'")
    && !str_contains($dash, 'Listed produce value') && !str_contains($dash, 'yaliyoorodheshwa'));

echo "== Migration SQL ==\n";
$core = $src('database/migrations/farms_core.sql');
foreach (['variety VARCHAR(120)', 'acreage DECIMAL(10,4)', 'harvest_start DATE', 'harvest_end DATE', 'target_yield DECIMAL(12,2)', 'target_yield_unit VARCHAR(12)'] as $col) {
    check("farms_core carries $col", str_contains($core, $col));
}
$mig = $src('database/migrations/2026_12_season_foundations.sql');
check('idempotent migration adds all 6 columns', substr_count($mig, 'information_schema.COLUMNS') === 6
    && substr_count($mig, 'ALTER TABLE farm_crops ADD COLUMN') === 6);
check('migration creates farm_sales + farm_harvests idempotently', str_contains($mig, 'CREATE TABLE IF NOT EXISTS farm_sales')
    && str_contains($mig, 'CREATE TABLE IF NOT EXISTS farm_harvests'));
$seasonLib = $src('lib/farm_season.php');
check('runtime self-heal mirrors the migration columns', str_contains($seasonLib, "'variety' => 'VARCHAR(120) NULL'")
    && str_contains($seasonLib, "'target_yield_unit' => 'VARCHAR(12) NULL'"));

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
