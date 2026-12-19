<?php
/** VAYUMA Phase 8 — Expense tracker page (+ Phase A recorded sales).
 *
 * Log input costs and sales income by farm/plot/crop; farm cashflow is
 * all recorded sales minus all recorded expenses. Honest zeros until data exists.
 * Farmer-only. CSRF + authenticated session on every POST.
 */

session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/farm_workspace.php';
require_once __DIR__ . '/lib/farm_expenses.php';
require_once __DIR__ . '/lib/farm_sales.php';
require_once __DIR__ . '/lib/farm_season.php';
require_once __DIR__ . '/lib/farm_plots.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}
if (($_SESSION['role'] ?? '') !== 'farmer') {
    header('Location: dashboard.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$fullName = (string)($_SESSION['full_name'] ?? 'Farmer');
$currentLanguage = (string)($_SESSION['vayuma_language'] ?? 'en');
$sw = $currentLanguage === 'sw';
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$arrowSvg = '<svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';

// Handle POST: add expense
$flash = '';

require_once __DIR__ . '/includes/svg_glyphs.php';
require_once __DIR__ . '/lib/ledger.php';
require_once __DIR__ . '/includes/components/ledger_sheets.php';

$tr = static fn(string $en, string $s): string => $sw ? $s : $en; // T68: honour the active language (was always Swahili)
$isSW = $sw;

/* ---- ledger VM (2026-12-12 money UI spec §6) ---- */
// This page is also the dashboard's direct Cashbook destination. Load and
// validate the same owned workspace data as the dashboard before using a farm
// query parameter; previously $farms was never initialized here and a normal
// dashboard link with ?farm=<id> could fatal before the ledger rendered.
$farms = vayuma_farmer_farms($conn, $userId) ?? [];
$ownedFarmIds = array_map(static fn(array $farm): int => (int)($farm['id'] ?? 0), $farms);
$farmId = (int)($_GET['farm'] ?? $_SESSION['fw_farm_id'] ?? 0);
if ($farmId < 1 || !in_array($farmId, $ownedFarmIds, true)) {
    $farmId = in_array((int)($_SESSION['fw_farm_id'] ?? 0), $ownedFarmIds, true)
        ? (int)$_SESSION['fw_farm_id']
        : (int)($ownedFarmIds[0] ?? 0);
}
if ($farmId > 0) {
    $_SESSION['fw_farm_id'] = $farmId;
}
$crops = $farmId > 0 ? vayuma_farm_crops($conn, $farmId) : [];
foreach ($crops as &$ledgerCrop) {
    $ledgerCrop['crop_id'] = (int)($ledgerCrop['id'] ?? 0);
}
unset($ledgerCrop);
$period = in_array($_GET['period'] ?? '', ['season', 'month', 'all'], true) ? (string)$_GET['period'] : 'season';
$filter = [
    'type' => in_array($_GET['type'] ?? '', ['sale', 'expense'], true) ? (string)$_GET['type'] : null,
    'category' => trim((string)($_GET['category'] ?? '')),
    'crop_id' => (int)($_GET['crop_id'] ?? 0),
    'q' => trim((string)($_GET['q'] ?? '')),
    'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? (string)$_GET['from'] : '',
    'to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? (string)$_GET['to'] : '',
    'payment' => in_array($_GET['payment'] ?? '', ['cash', 'mpesa', 'bank', 'other'], true) ? (string)$_GET['payment'] : '',
];
$ledgerFarmScope = $farmId > 0 ? $farmId : null;
$sum = vayuma_ledger_summary($conn, $userId, $ledgerFarmScope, $period === 'all' ? 'all' : ($period === 'month' ? 'month' : 'season'));
$entriesRes = vayuma_ledger_entries($conn, $userId, $ledgerFarmScope, $filter, (string)($_GET['cursor'] ?? '') ?: null, 30);
$filteredTotals = vayuma_ledger_filtered_totals($conn, $userId, $ledgerFarmScope, $filter);
$csrfToken = (string)($_SESSION['vayuma_csrf_token'] ?? '');

/* ---- Dock money drawer + no-JS forms (2026-12-12 restore): save through the
   existing libs, then land in the ledger report where the amounts and the
   Profit/Loss state are already updated. ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['expense_action']) || isset($_POST['sale_action']))) {
    if (!vayuma_csrf_valid()) {
        $_SESSION['expense_error'] = $sw ? 'Kipindi chako kimeisha.' : 'Your session expired.';
        header('Location: farmer_dashboard.php');
        exit;
    }
    $backFarm = (int)($_POST['farm_id'] ?? 0);
    $entryDate = trim((string)($_POST['expense_date'] ?? $_POST['sale_date'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $entryDate)) $entryDate = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d');
    $entryName = trim((string)($_POST['expense_name'] ?? $_POST['sale_name'] ?? ''));
    $entryAmount = $_POST['amount'] ?? null;
    $entryCrop = (int)($_POST['crop_id'] ?? 0) ?: null;
    $entryNotes = trim((string)($_POST['notes'] ?? ''));
    try {
        if (isset($_POST['sale_action'])) {
            vayuma_sale_save($conn, $userId, [
                'farm_id' => $backFarm, 'sale_name' => $entryName !== '' ? $entryName : 'Sale',
                'sale_category' => (string)($_POST['sale_category'] ?? 'produce'),
                'amount' => $entryAmount, 'currency' => 'KES',
                'quantity' => $_POST['quantity'] ?? null, 'quantity_unit' => (string)($_POST['quantity_unit'] ?? ''),
                'sale_date' => $entryDate, 'notes' => $entryNotes, 'crop_id' => $entryCrop,
            ]);
        } else {
            vayuma_expense_save($conn, $userId, [
                'farm_id' => $backFarm, 'expense_name' => $entryName !== '' ? $entryName : 'Expense',
                'expense_category' => (string)($_POST['expense_category'] ?? 'other'),
                'amount' => $entryAmount, 'currency' => 'KES',
                'expense_date' => $entryDate, 'notes' => $entryNotes, 'crop_id' => $entryCrop,
            ]);
        }
    } catch (Throwable $e) {
        error_log('VAYUMA drawer money save failed: ' . substr($e->getMessage(), 0, 120));
        $_SESSION['expense_error'] = $sw ? 'Haikuweza kuhifadhi.' : 'Could not save.';
    }
    header('Location: expenses.php' . ($backFarm > 0 ? '?farm=' . $backFarm : ''));
    exit;
}

$expenseCategoryLabels = ['seed' => $isSW ? 'Mbegu' : 'Seeds', 'fertilizer' => $isSW ? 'Mbolea' : 'Fertiliser', 'labor' => $isSW ? 'Kazi' : 'Labour', 'pesticide' => $isSW ? 'Dawa' : 'Chemicals', 'fuel' => $isSW ? 'Mafuta' : 'Fuel', 'equipment' => $isSW ? 'Vifaa' : 'Equipment', 'irrigation' => $isSW ? 'Umwagiliaji' : 'Irrigation', 'transport' => $isSW ? 'Usafiri' : 'Transport', 'veterinary' => $isSW ? 'Ufugaji' : 'Veterinary', 'other' => $isSW ? 'Nyingine' : 'Other'];
$saleCategoryLabels = ['produce' => t('sale_category_produce'), 'livestock' => t('sale_category_livestock'), 'other' => t('sale_category_other')];
$seasonUnits = vayuma_season_units();

?>
<!DOCTYPE html>
<html lang="<?= $h(vayuma_html_lang() ?? $currentLanguage) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <title><?= $h($tr('Ledger', 'Leja')) ?> | VAYUMA TRIX</title>
    <?php require __DIR__ . '/includes/pwa.php'; ?>
    <link rel="stylesheet" href="assets/css/components-phase8.css?v=phase-8">
    <link rel="stylesheet" href="assets/css/ledger.css?v=4">
</head>
<body class="va-page">
    <div class="ch-page">
    <div class="ledger-page">
        <header class="ch-header" style="min-height:56px;">
            <a class="ch-back" href="farmer_dashboard.php<?= $farmId > 0 ? '?farm=' . (int)$farmId : '' ?>" aria-label="<?= $h($tr('Back to dashboard', 'Rudi kwenye dashibodi')) ?>">&larr;</a>
            <h1 style="font-size:20px;margin:0;"><?= $h($tr('Money Ledger', 'Leja ya Fedha')) ?></h1>
            <button type="button" class="btn btn--tonal" data-sheet-open="ledger-export" style="margin-left:auto;min-height:44px;"><?= $h($tr('Export', 'Hamisha')) ?></button>
        </header>

        <?php if (empty($sum['available'])): ?>
        <p class="ch-card" role="alert"><?= $h($tr('Ledger summary is temporarily unavailable. Your entries have not been changed; please try again.', 'Muhtasari wa leja haupatikani kwa muda. Rekodi zako hazijabadilishwa; tafadhali jaribu tena.')) ?></p>
        <?php else: ?>
        <!-- T63: account-balance hero — the balance is the first thing read,
             with Revenue/Sales and Expenses one-tap filters beside it. -->
        <section class="ch-card ledger-hero" aria-label="<?= $h($tr('Account balance', 'Salio la akaunti')) ?>">
            <p class="ledger-hero__label"><?= $h($tr('Account balance', 'Salio la akaunti')) ?></p>
            <p class="ledger-hero__balance tnum" data-money-balance><?= $h(vayuma_ledger_kes((int)$sum['net_cents'], true)) ?></p>
            <span class="ledger-hero__state"><?= $h(['profit' => $tr('Profit', 'Faida'), 'loss' => $tr('Loss', 'Hasara'), 'even' => $tr('Even', 'Sawa'), 'none' => $tr('No records yet', 'Hakuna rekodi')][vayuma_ledger_net_state((int)$sum['sales']['cents'], (int)$sum['expenses']['cents'])]) ?> &middot; <?= $h(['season' => $tr('This season', 'Msimu huu'), 'month' => $tr('This month', 'Mwezi huu'), 'all' => $tr('All time', 'Mara zote')][$period]) ?></span>
            <div class="ledger-hero__tiles">
                <a class="ledger-tile" href="?<?= $h(http_build_query(array_merge($_GET, ['type' => 'sale']))) ?>">
                    <span class="ledger-tile__label"><?= $h($tr('Revenue/Sales', 'Mapato/Mauzo')) ?></span>
                    <span class="ledger-tile__val tnum is-in"><?= $h(vayuma_ledger_kes((int)$sum['sales']['cents'], true)) ?></span>
                    <span class="ledger-tile__meta"><?= (int)$sum['sales']['count'] ?><?= $h($tr(' records', ' rekodi')) ?></span>
                </a>
                <a class="ledger-tile" href="?<?= $h(http_build_query(array_merge($_GET, ['type' => 'expense']))) ?>">
                    <span class="ledger-tile__label"><?= $h($tr('Expenses', 'Gharama')) ?></span>
                    <span class="ledger-tile__val tnum is-out"><?= $h(vayuma_ledger_kes((int)$sum['expenses']['cents'], true)) ?></span>
                    <span class="ledger-tile__meta"><?= (int)$sum['expenses']['count'] ?><?= $h($tr(' records', ' rekodi')) ?></span>
                </a>
            </div>
            <div class="ledger-gauge-wrap">
                <?= vayuma_ledger_gauge_markup($sum, 168, true, $sw ? 'sw' : 'en') /* T68: 4th arg is the lang string — an array here fataled the whole page (TypeError) */ ?>
            </div>
        </section>
        <p class="ledger-refresh-status" data-ledger-refresh-status hidden></p>
        <?php endif; ?>

        <!-- period + filters (§6) -->
        <nav class="ch-tabs" aria-label="<?= $h($tr('Period', 'Kipindi')) ?>">
            <a class="ch-tab<?= $period === 'season' ? ' is-active' : '' ?>" href="?<?= $h(http_build_query(array_merge($_GET, ['period' => 'season']))) ?>"><?= $h($tr('This season', 'Msimu huu')) ?></a>
            <a class="ch-tab<?= $period === 'month' ? ' is-active' : '' ?>" href="?<?= $h(http_build_query(array_merge($_GET, ['period' => 'month']))) ?>"><?= $h($tr('This month', 'Mwezi huu')) ?></a>
            <a class="ch-tab<?= $period === 'all' ? ' is-active' : '' ?>" href="?<?= $h(http_build_query(array_merge($_GET, ['period' => 'all']))) ?>"><?= $h($tr('All time', 'Mara zote')) ?></a>
        </nav>
        <form method="get" class="ledger-filterbar" id="ledgerFilters">
            <input type="hidden" name="farm" value="<?= $h((string)$farmId) ?>">
            <input type="hidden" name="period" value="<?= $h($period) ?>">
            <select name="type" class="chip" aria-label="<?= $h($tr('Type', 'Aina')) ?>">
                <option value=""><?= $h($tr('Type: All', 'Aina: Zote')) ?></option>
                <option value="sale"<?= $filter['type'] === 'sale' ? ' selected' : '' ?>><?= $h($tr('Type: Sales', 'Aina: Mauzo')) ?></option>
                <option value="expense"<?= $filter['type'] === 'expense' ? ' selected' : '' ?>><?= $h($tr('Type: Expenses', 'Aina: Gharama')) ?></option>
            </select>
            <select name="category" class="chip" aria-label="<?= $h($tr('Category', 'Aina')) ?>">
                <option value=""><?= $h($tr('Category: All', 'Aina: Zote')) ?></option>
                <?php foreach ($expenseCategoryLabels as $ck => $cl): ?><option value="<?= $h((string)$ck) ?>"<?= $filter['category'] === (string)$ck ? ' selected' : '' ?>><?= $h((string)$cl) ?></option><?php endforeach; ?>
                <?php foreach ($saleCategoryLabels as $ck => $cl): ?><option value="<?= $h((string)$ck) ?>"<?= $filter['category'] === (string)$ck ? ' selected' : '' ?>><?= $h((string)$cl) ?></option><?php endforeach; ?>
            </select>
            <select name="crop_id" class="chip" aria-label="<?= $h($tr('Crop', 'Zao')) ?>">
                <option value=""><?= $h($tr('Crop: All', 'Zao: Zote')) ?></option>
                <?php foreach ($crops as $crop): ?><option value="<?= (int)($crop['crop_id'] ?? 0) ?>"<?= $filter['crop_id'] === (int)($crop['crop_id'] ?? 0) ? ' selected' : '' ?>><?= $h((string)($crop['crop_name'] ?? $crop['crop'] ?? '')) ?></option><?php endforeach; ?>
            </select>
            <select name="payment" class="chip" aria-label="<?= $h($tr('Payment', 'Malipo')) ?>">
                <option value=""><?= $h($tr('Payment: All', 'Malipo: Yote')) ?></option>
                <option value="cash"<?= $filter['payment'] === 'cash' ? ' selected' : '' ?>><?= $h($tr('Cash', 'Taslimu')) ?></option>
                <option value="mpesa"<?= $filter['payment'] === 'mpesa' ? ' selected' : '' ?>>M-Pesa</option>
                <option value="bank"<?= $filter['payment'] === 'bank' ? ' selected' : '' ?>><?= $h($tr('Bank', 'Benki')) ?></option>
            </select>
            <input type="date" name="from" class="chip" value="<?= $h($filter['from']) ?>" aria-label="<?= $h($tr('From', 'Toka')) ?>">
            <input type="date" name="to" class="chip" value="<?= $h($filter['to']) ?>" aria-label="<?= $h($tr('To', 'Hadi')) ?>">
            <button type="submit" class="chip"><?= $h($tr('Apply', 'Tumia')) ?></button>
        </form>
        <div class="ledger-filters-active">
            <?php foreach (['type' => $filter['type'], 'category' => $filter['category'], 'crop_id' => $filter['crop_id'] ?: null, 'payment' => $filter['payment'], 'from' => $filter['from'], 'to' => $filter['to'], 'q' => $filter['q']] as $fk => $fv):
                if ($fv === null || $fv === '' || $fv === 0) continue;
                $clean = array_filter($_GET + ['type' => null, 'category' => null, 'crop_id' => null, 'payment' => null, 'from' => null, 'to' => null, 'q' => null], static fn($k) => $k !== $fk, ARRAY_FILTER_USE_KEY); ?>
                <a class="chip is-on" href="?<?= $h(http_build_query($clean)) ?>"><?= $h((string)$fv) ?> &times;</a>
            <?php endforeach; ?>
            <?php if ($filter['type'] || $filter['category'] || $filter['crop_id'] || $filter['payment'] || $filter['from'] || $filter['to'] || $filter['q']): ?>
                <a class="ledger-clear" href="?farm=<?= $h((string)$farmId) ?>"><?= $h($tr('Clear all', 'Futa zote')) ?></a>
            <?php endif; ?>
        </div>
        <p class="ledger-totals-line tnum"><?= $h($tr('Showing', 'Inaonyesha')) ?> <?= (int)$filteredTotals['count'] ?><?= $h($tr(' entries &middot; ', ' rekodi &middot; ')) ?><?= $h(vayuma_ledger_kes((int)$filteredTotals['sales_cents'], true)) ?> / <?= $h(vayuma_ledger_kes((int)$filteredTotals['expenses_cents'], true)) ?></p>

        <!-- entry list (§6) -->
        <div id="ledgerList">
        <?php $prevDay = ''; $daySales = 0; $dayExp = 0; $todayIso = (new DateTimeImmutable('today', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d'); $yIso = (new DateTimeImmutable('yesterday', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d'); ?>
        <?php foreach ($entriesRes['items'] as $i => $row):
            $iso = (string)$row['occurred_on'];
            if ($iso !== $prevDay):
                if ($prevDay !== ''): ?>
                    <p class="ledger-daygroup__head"><span></span><span class="tnum"><?= $h(vayuma_ledger_kes($daySales, true)) ?> / <?= $h(vayuma_ledger_kes($dayExp, true)) ?></span></p>
                <?php endif; $prevDay = $iso; $daySales = 0; $dayExp = 0;
                $dt = new DateTimeImmutable($iso, new DateTimeZone('Africa/Nairobi'));
                $label = $iso === $todayIso ? $tr('Today', 'Leo') : ($iso === $yIso ? $tr('Yesterday', 'Jana') : $dt->format('D, j M')); ?>
                <div class="ledger-daygroup"><h2 class="ledger-daygroup__head"><?= $h((string)$label) ?><span class="tnum" data-day-total></span></h2>
            <?php endif;
            if ($row['type'] === 'sale') $daySales += (int)$row['amount_cents']; else $dayExp += (int)$row['amount_cents'];
            $isSale = $row['type'] === 'sale';
            $cats = $isSale ? $saleCategoryLabels : $expenseCategoryLabels;
            $catLabel = (string)($cats[(string)$row['category']] ?? $tr('Other', 'Nyingine'));
            $tileIcon = ['seed' => 'sprout', 'fertilizer' => 'flask-conical', 'labor' => 'users', 'pesticide' => 'spray-can', 'transport' => 'truck', 'produce' => 'banknote', 'livestock' => 'cattle'][(string)$row['category']] ?? ($isSale ? 'banknote' : 'money'); ?>
            <button type="button" class="ledger-entry<?= $i < 3 ? ' is-new' : '' ?>" style="content-visibility:auto;contain-intrinsic-size:auto 64px;"
                data-entry-row
                data-type="<?= $h((string)$row['type']) ?>" data-id="<?= (int)$row['id'] ?>"
                data-amount="<?= $h(number_format(((int)$row['amount_cents']) / 100, 2, '.', '')) ?>"
                data-category="<?= $h((string)$row['category']) ?>" data-crop="<?= (int)($row['crop_id'] ?? 0) ?>"
                data-note="<?= $h((string)$row['note']) ?>" data-date="<?= $h($iso) ?>"
                data-label="<?= $h((string)$row['label']) ?>">
                <span class="ledger-entry__tile" aria-hidden="true"><?= vayuma_svg_glyph($tileIcon) ?></span>
                <span>
                    <span class="ledger-entry__title"><?= $h((string)$row['label']) ?></span>
                    <span class="ledger-entry__sub"><?= $h($catLabel) ?><?= !empty($row['crop_name']) ? ' &middot; ' . $h((string)$row['crop_name']) : '' ?><?= !empty($row['note']) ? ' &middot; ' . $h((string)$row['note']) : '' ?></span>
                </span>
                <span>
                    <span class="ledger-entry__amt <?= $isSale ? 'is-in' : 'is-out' ?>"><?= $h(vayuma_ledger_kes((int)$row['amount_cents'], true)) ?></span>
                    <span class="ledger-entry__time"><?= $h(!empty($row['pending']) ? $tr('Waiting', 'Inasubiri') : ($row['created_at'] ? date('H:i', strtotime((string)$row['created_at'])) : '')) ?></span>
                </span>
            </button>
        <?php endforeach; ?>
        <?php if ($prevDay !== ''): ?>
                    <p class="ledger-daygroup__head"><span></span><span class="tnum"><?= $h(vayuma_ledger_kes($daySales, true)) ?> / <?= $h(vayuma_ledger_kes($dayExp, true)) ?></span></p></div>
        <?php endif; ?>
        </div>
        <?php if (!$entriesRes['items'] && ($filter['type'] || $filter['category'] || $filter['crop_id'] || $filter['payment'] || $filter['from'] || $filter['to'] || $filter['q'])): ?>
            <p class="ledger-empty"><?= $h($tr('No entries match these filters.', 'Hakuna rekodi zinazolingana na vichujio hivi.')) ?></p>
        <?php elseif (!$entriesRes['items']): ?>
            <p class="ledger-empty"><?= $h($tr('No entries yet. Record your first sale or expense.', 'Hakuna rekodi bado. Rekodi mauzo au gharama yako ya kwanza.')) ?></p>
        <?php endif; ?>
        <?php if ($entriesRes['next_cursor']): ?>
            <p style="text-align:center;"><a class="btn btn--tonal" href="?<?= $h(http_build_query(array_merge($_GET, ['cursor' => $entriesRes['next_cursor']]))); ?>"><?= $h($tr('Show 30 more', 'Onyesha 30 zaidi')) ?></a></p>
        <?php endif; ?>

        <!-- fixed actions (§6): two buttons, not a FAB -->
        <div class="ledger-actions" aria-label="<?= $h($tr('Record money', 'Rekodi fedha')) ?>">
            <button type="button" class="btn btn--tonal" data-entry-open="expense">&minus; <?= $h($tr('Expense', 'Gharama')) ?></button>
            <button type="button" class="btn btn--gold" data-entry-open="sale">+ <?= $h($tr('Sale', 'Mauzo')) ?></button>
        </div>

        <!-- export sheet -->
        <dialog class="sheet" id="ledger-export" aria-label="<?= $h($tr('Export', 'Hamisha')) ?>">
            <div class="sheet__handle" aria-hidden="true"></div>
            <h2 class="sheet__title"><?= $h($tr('Export ledger', 'Hamisha leja')) ?></h2>
            <a class="btn btn--primary" style="min-height:48px;margin-bottom:8px;" href="farm_season_report_pdf.php<?= $farmId > 0 ? '?farm_id=' . $farmId : '' ?>" target="_blank" rel="noopener"><?= $h($tr('PDF (season report)', 'PDF (ripoti ya msimu)')) ?></a>
            <a class="btn btn--tonal" style="min-height:48px;" href="api/ledger/entries.php?format=csv&farm_id=<?= $h((string)$farmId) ?>"><?= $h($tr('CSV', 'CSV')) ?></a>
            <button type="button" class="btn btn--tonal" data-sheet-close style="min-height:48px;margin-top:8px;"><?= $h($tr('Close', 'Funga')) ?></button>
        </dialog>

        <!-- detail sheet -->
        <dialog class="sheet" id="ledger-detail" aria-label="<?= $h($tr('Entry', 'Rekodi')) ?>">
            <div class="sheet__handle" aria-hidden="true"></div>
            <h2 class="sheet__title" id="detailTitle"></h2>
            <p class="ledger-totals-line tnum" id="detailSub"></p>
            <div class="ledger-sheet-actions">
                <button type="button" class="btn btn--primary" id="detailEdit" style="min-height:48px;"><?= $h($tr('Edit', 'Hariri')) ?></button>
                <button type="button" class="btn btn--tonal" id="detailDup" style="min-height:48px;"><?= $h($tr('Duplicate', 'Nakili')) ?></button>
                <button type="button" class="btn btn--tonal" id="detailDelete" style="min-height:48px;color:#FCA5A5;"><?= $h($tr('Delete', 'Futa')) ?></button>
                <button type="button" class="btn btn--tonal" data-sheet-close style="min-height:48px;"><?= $h($tr('Close', 'Funga')) ?></button>
            </div>
        </dialog>

        <?php echo vayuma_ledger_sheets_html($sum, [
            'lang' => ['fd_money_new_entry' => $tr('New entry', 'Rekodi mpya'), 'fd_money_type' => $tr('Type', 'Aina'), 'fd_money_expense' => $tr('Expense', 'Gharama'), 'fd_money_sale' => $tr('Sale', 'Mauzo'), 'fd_money_farm' => $tr('Farm', 'Shamba'), 'fd_money_amount' => $tr('Amount', 'Kiasi'), 'fd_money_category' => $tr('Category', 'Aina'), 'fd_money_crop' => $tr('Crop', 'Zao'), 'fd_money_crop_none' => $tr('No crop', 'Hakuna zao'), 'fd_money_optional' => $tr('optional', 'hiari'), 'fd_money_quantity' => $tr('Quantity', 'Idadi'), 'fd_money_unit' => $tr('Unit', 'Kipimo'), 'fd_money_date' => $tr('Date', 'Tarehe'), 'fd_money_payment' => $tr('Payment', 'Malipo'), 'fd_money_none' => $tr('None', 'Hakuna'), 'fd_money_pay_cash' => $tr('Cash', 'Taslimu'), 'fd_money_pay_mpesa' => 'M-Pesa', 'fd_money_pay_bank' => $tr('Bank', 'Benki'), 'fd_money_note' => $tr('Note', 'Maelezo'), 'fd_money_save_expense' => $tr('Save expense', 'Hifadhi gharama'), 'fd_money_save_sale' => $tr('Save sale', 'Hifadhi mauzo'), 'fd_money_cat_seed' => $tr('Seeds', 'Mbegu'), 'fd_money_cat_fertilizer' => $tr('Fertiliser', 'Mbolea'), 'fd_money_cat_labor' => $tr('Labour', 'Kazi'), 'fd_money_cat_chemicals' => $tr('Chemicals', 'Dawa'), 'fd_money_cat_transport' => $tr('Transport', 'Usafiri'), 'fd_money_other' => $tr('Other', 'Nyingine'), 'fd_money_close' => $tr('Close', 'Funga'), 'fd_money_where' => $tr('Where expenses went', 'Gharama zilienda wapi'), 'fd_money_no_expenses' => $tr('No expenses yet', 'Hakuna gharama bado'), 'fd_money_breakdown' => $tr('Money breakdown', 'Mchanganuo wa fedha'), 'fd_zone_cashflow_view' => $tr('Open full ledger', 'Fungua leja kamili'), 'fd_money_open_analysis' => $tr('Financial analysis', 'Uchambuzi wa kifedha'), 'fd_zone_sales' => $tr('Sales', 'Mauzo'), 'fd_zone_expenses' => $tr('Expenses', 'Gharama'), 'fd_zone_net' => $tr('Net', 'Bilansi'), 'fd_zone_sale_records' => '%d records', 'fd_zone_expense_records' => '%d records'],
            'csrf' => $csrfToken,
            'ledger_href' => 'expenses.php' . ($farmId > 0 ? '?farm=' . $farmId : ''),
            'analysis_href' => 'farm_analysis.php' . ($farmId > 0 ? '?farm_id=' . $farmId : ''),
            'farms' => $farms,
            'crops' => $crops,
        ]); ?>
    </div>
    <script>window.VAYUMA_FARM_ID = <?= (int)$farmId ?>;</script>
    <script src="assets/js/ledger-live.js?v=2" defer></script>
    <script>
    (function () {
      'use strict';
      var detail = document.getElementById('ledger-detail');
      var lastRow = null;
      function openDetail(row) {
        lastRow = row;
        document.getElementById('detailTitle').textContent = row.getAttribute('data-label') || '';
        document.getElementById('detailSub').textContent = row.getAttribute('data-type') + ' · ' + row.getAttribute('data-amount') + ' · ' + row.getAttribute('data-date');
        if (detail && detail.showModal) detail.showModal();
      }
      document.addEventListener('click', function (ev) {
        var t = ev.target;
        if (!(t instanceof Element)) return;
        var opener = t.closest('[data-sheet-open]');
        if (opener) { ev.preventDefault(); var d = document.getElementById(opener.getAttribute('data-sheet-open')); if (d && d.showModal) d.showModal(); return; }
        var row = t.closest('[data-entry-row]');
        if (row) { ev.preventDefault(); openDetail(row); }
      });
      var csrf = '<?= $h($csrfToken) ?>';
      function call(method, body, done) {
        fetch('api/ledger/entry.php', { method: method, credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(Object.assign({ csrf_token: csrf, farm_id: <?= (int)$farmId ?> }, body)) })
          .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { return { response: r, json: j }; }); })
          .then(function (result) {
            var j = result.json;
            if (result.response.ok && j && j.ok) {
              if (j.summary && window.VayumaLedger) window.VayumaLedger.render(j.summary);
              if (typeof done === 'function') done(j);
              return;
            }
            var message = window.VayumaFeedback
              ? window.VayumaFeedback.responseText({ status: result.response.status, error: j && j.error }, j && j.error && j.error.code)
              : 'We couldn’t save that change. Please try again.';
            if (window.VayumaUI && window.VayumaUI.toast) window.VayumaUI.toast(message, 'error');
          })
          .catch(function () {
            var message = window.VayumaFeedback ? window.VayumaFeedback.failureText('offline', 0) : 'Connection interrupted. Please try again.';
            if (window.VayumaUI && window.VayumaUI.toast) window.VayumaUI.toast(message, 'error');
          });
      }
      var editBtn = document.getElementById('detailEdit');
      if (editBtn) editBtn.addEventListener('click', function () {
        if (!lastRow) return;
        if (window.VayumaLedger && VayumaLedger.openEntry) {
          VayumaLedger.openEntry(lastRow.getAttribute('data-type'), {
            id: parseInt(lastRow.getAttribute('data-id') || '0', 10),
            amount: lastRow.getAttribute('data-amount'), category: lastRow.getAttribute('data-category'),
            crop_id: lastRow.getAttribute('data-crop'), note: lastRow.getAttribute('data-note'), occurred_on: lastRow.getAttribute('data-date')
          });
        }
        if (detail) detail.close();
      });
      var dupBtn = document.getElementById('detailDup');
      if (dupBtn) dupBtn.addEventListener('click', function () {
        if (!lastRow) return;
        call('POST', {
          type: lastRow.getAttribute('data-type'), amount: lastRow.getAttribute('data-amount'),
          category: lastRow.getAttribute('data-category'), crop_id: parseInt(lastRow.getAttribute('data-crop') || '0', 10),
          note: lastRow.getAttribute('data-note'), occurred_on: new Date().toISOString().slice(0, 10),
          client_uuid: (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : String(Date.now())
        }, function () { if (detail) detail.close(); if (window.VayumaLedger) VayumaLedger.refresh(); });
      });
      var delBtn = document.getElementById('detailDelete');
      if (delBtn) delBtn.addEventListener('click', function () {
        if (!lastRow) return;
        var row = lastRow;
        call('DELETE', { type: row.getAttribute('data-type'), id: parseInt(row.getAttribute('data-id') || '0', 10) }, function () {
          if (detail) detail.close();
          if (window.VayumaLedger) VayumaLedger.refresh();
          var bar = document.createElement('div');
          bar.className = 'snackbar'; bar.setAttribute('role', 'status');
          var span = document.createElement('span'); span.textContent = '<?= $h($tr('Entry deleted', 'Rekodi imefutwa')) ?>';
          bar.appendChild(span);
          var undo = document.createElement('button');
          undo.type = 'button'; undo.className = 'btn btn--tonal'; undo.style.minHeight = '36px'; undo.textContent = '<?= $h($tr('Undo', 'Tengua')) ?>';
          undo.addEventListener('click', function () {
            call('POST', { restore: 1, type: row.getAttribute('data-type'), id: parseInt(row.getAttribute('data-id') || '0', 10) }, function () {
              if (window.VayumaLedger) VayumaLedger.refresh();
            });
            if (bar.parentNode) bar.parentNode.removeChild(bar);
          });
          bar.appendChild(undo);
          document.body.appendChild(bar);
          setTimeout(function () { if (bar.parentNode) bar.parentNode.removeChild(bar); }, 5000);
        });
      });
      // §8.9: ?new=expense|sale opens the entry sheet
      var params = new URLSearchParams(location.search);
      if (params.get('new') === 'expense' || params.get('new') === 'sale') {
        document.addEventListener('DOMContentLoaded', function () {
          var btn = document.createElement('button');
          btn.setAttribute('data-entry-open', params.get('new'));
          btn.style.display = 'none';
          document.body.appendChild(btn);
          btn.click();
        });
      }
    })();
    </script>
    <?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
</body>
</html>
