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
$flashType = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['expense_action']) && $_POST['expense_action'] === 'add') {
    if (!vayuma_csrf_valid()) {
        $_SESSION['expense_error'] = $sw ? 'Kipindi chako kimeisha.' : 'Your session expired.';
        header('Location: expenses.php');
        exit;
    }
    $out = vayuma_expense_save($conn, $userId, [
        'farm_id' => (int)($_POST['farm_id'] ?? 0),
        'expense_name' => trim((string)($_POST['expense_name'] ?? '')),
        'expense_category' => (string)($_POST['expense_category'] ?? 'other'),
        'amount' => $_POST['amount'] ?? null,
        'currency' => (string)($_POST['currency'] ?? 'KES'),
        'expense_date' => (string)($_POST['expense_date'] ?? ''),
        'notes' => trim((string)($_POST['notes'] ?? '')),
        'crop_id' => $_POST['crop_id'] ?? null,
        'plot_id' => $_POST['plot_id'] ?? null,
    ]);
    $expAddReturn = (string)($_POST['return_to'] ?? '');
    $expAddBack = preg_match('/^[a-zA-Z0-9._-]+\.php$/', $expAddReturn) ? $expAddReturn : null;
    if ($out['ok']) {
        $_SESSION[$expAddBack ? 'drawer_flash' : 'expense_success'] = $sw ? 'Gharama imehifadhiwa.' : 'Expense saved.';
    } else {
        $_SESSION[$expAddBack ? 'drawer_error' : 'expense_error'] = $out['error'];
    }
    if ($expAddBack) {
        header('Location: ' . $expAddBack);
        exit;
    }
    $redirectFarm = (int)($_POST['farm_id'] ?? 0);
    header('Location: expenses.php' . ($redirectFarm > 0 ? '?farm=' . $redirectFarm : ''));
    exit;
}

// Handle POST: delete expense
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['expense_action']) && $_POST['expense_action'] === 'delete') {
    if (!vayuma_csrf_valid()) {
        $_SESSION['expense_error'] = $sw ? 'Kipindi chako kimeisha.' : 'Your session expired.';
        header('Location: expenses.php');
        exit;
    }
    $expenseId = (int)($_POST['expense_id'] ?? 0);
    $refFarm = (int)($_POST['ref_farm_id'] ?? 0);
    $expDelReturn = (string)($_POST['return_to'] ?? '');
    $expDelBack = preg_match('/^[a-zA-Z0-9._-]+\.php$/', $expDelReturn) ? $expDelReturn : null;
    if ($expenseId > 0 && vayuma_expense_delete($conn, $expenseId, $userId)) {
        $_SESSION[$expDelBack ? 'drawer_flash' : 'expense_success'] = $sw ? 'Gharama imeyondolewa.' : 'Expense deleted.';
    } else {
        $_SESSION[$expDelBack ? 'drawer_error' : 'expense_error'] = $sw ? 'Hawezi kondoolea gharama.' : 'Could not delete expense.';
    }
    if ($expDelBack) {
        header('Location: ' . $expDelBack);
        exit;
    }
    header('Location: expenses.php' . ($refFarm > 0 ? '?farm=' . $refFarm : ''));
    exit;
}

// Handle POST: add sale
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sale_action']) && $_POST['sale_action'] === 'add') {
    if (!vayuma_csrf_valid()) {
        $_SESSION['expense_error'] = $sw ? 'Kipindi chako kimeisha.' : 'Your session expired.';
        header('Location: expenses.php');
        exit;
    }
    $out = vayuma_sale_save($conn, $userId, [
        'farm_id' => (int)($_POST['farm_id'] ?? 0),
        'sale_name' => trim((string)($_POST['sale_name'] ?? '')),
        'sale_category' => (string)($_POST['sale_category'] ?? 'produce'),
        'amount' => $_POST['amount'] ?? null,
        'currency' => 'KES',
        'quantity' => $_POST['quantity'] ?? null,
        'quantity_unit' => (string)($_POST['quantity_unit'] ?? ''),
        'sale_date' => (string)($_POST['sale_date'] ?? ''),
        'notes' => trim((string)($_POST['notes'] ?? '')),
        'crop_id' => $_POST['crop_id'] ?? null,
        'plot_id' => $_POST['plot_id'] ?? null,
    ]);
    $saleAddReturn = (string)($_POST['return_to'] ?? '');
    $saleAddBack = preg_match('/^[a-zA-Z0-9._-]+\.php$/', $saleAddReturn) ? $saleAddReturn : null;
    if ($out['ok']) {
        $_SESSION[$saleAddBack ? 'drawer_flash' : 'expense_success'] = $sw ? 'Mauzo yamehifadhiwa.' : 'Sale saved.';
    } else {
        $_SESSION[$saleAddBack ? 'drawer_error' : 'expense_error'] = $out['error'];
    }
    if ($saleAddBack) {
        header('Location: ' . $saleAddBack);
        exit;
    }
    $redirectFarm = (int)($_POST['farm_id'] ?? 0);
    header('Location: expenses.php' . ($redirectFarm > 0 ? '?farm=' . $redirectFarm : '') . '#sales');
    exit;
}

// Handle POST: delete sale
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sale_action']) && $_POST['sale_action'] === 'delete') {
    if (!vayuma_csrf_valid()) {
        $_SESSION['expense_error'] = $sw ? 'Kipindi chako kimeisha.' : 'Your session expired.';
        header('Location: expenses.php');
        exit;
    }
    $saleId = (int)($_POST['sale_id'] ?? 0);
    $refFarm = (int)($_POST['ref_farm_id'] ?? 0);
    $saleDelReturn = (string)($_POST['return_to'] ?? '');
    $saleDelBack = preg_match('/^[a-zA-Z0-9._-]+\.php$/', $saleDelReturn) ? $saleDelReturn : null;
    if ($saleId > 0 && vayuma_sale_delete($conn, $saleId, $userId)) {
        $_SESSION[$saleDelBack ? 'drawer_flash' : 'expense_success'] = $sw ? 'Mauzo yameondolewa.' : 'Sale deleted.';
    } else {
        $_SESSION[$saleDelBack ? 'drawer_error' : 'expense_error'] = $sw ? 'Haikuweza kufuta mauzo.' : 'Could not delete sale.';
    }
    if ($saleDelBack) {
        header('Location: ' . $saleDelBack);
        exit;
    }
    header('Location: expenses.php' . ($refFarm > 0 ? '?farm=' . $refFarm : '') . '#sales');
    exit;
}

$flashMsg = (string)($_SESSION['expense_success'] ?? '');
$flashType = 'success';
if ((string)($_SESSION['expense_error'] ?? '') !== '') {
    $flashMsg = (string)$_SESSION['expense_error'];
    $flashType = 'error';
}
unset($_SESSION['expense_success'], $_SESSION['expense_error']);

// Load farms + selected farm's expenses + crops + plots
$farms = [];
try {
    $stmt = $conn->prepare('SELECT id, farm_name FROM farms WHERE user_id=? AND status="active" ORDER BY updated_at DESC LIMIT 20');
    if ($stmt) {
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) $farms[] = $row;
        $stmt->close();
    }
} catch (Throwable $e) {
    error_log('VAYUMA expense farm list unavailable: ' . $e->getMessage());
}

$selectedFarmId = (int)($_GET['farm'] ?? 0);
if ($selectedFarmId < 1 && count($farms) > 0) $selectedFarmId = (int)$farms[0]['id'];

$expenses = vayuma_expense_list($conn, $userId, $selectedFarmId > 0 ? $selectedFarmId : null);
$sales = vayuma_sale_list($conn, $userId, $selectedFarmId > 0 ? $selectedFarmId : null);
$summary = vayuma_expense_season_summary($conn, $userId, $selectedFarmId > 0 ? $selectedFarmId : null);
$summaryAvailable = !array_key_exists('available', $summary) || !empty($summary['available']);
$farm = null;
$crops = [];
$plots = [];
if ($selectedFarmId > 0) {
    try {
        $stmt = $conn->prepare('SELECT id, farm_name FROM farms WHERE id=? AND user_id=? AND status="active" LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('ii', $selectedFarmId, $userId);
            $stmt->execute();
            $farm = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
    } catch (Throwable $e) { error_log('VAYUMA expense farm load unavailable: ' . $e->getMessage()); }
    if ($farm) {
        try {
            $stmt = $conn->prepare('SELECT id, crop_name FROM farm_crops WHERE farm_id=? ORDER BY is_primary DESC, id ASC');
            if ($stmt) {
                $stmt->bind_param('i', $selectedFarmId);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($row = $res->fetch_assoc()) $crops[] = $row;
                $stmt->close();
            }
        } catch (Throwable $e) { error_log('VAYUMA expense crop list unavailable: ' . $e->getMessage()); }
        try {
            $plots = vayuma_plot_list($conn, $selectedFarmId, $userId);
        } catch (Throwable $e) { error_log('VAYUMA expense plot list unavailable: ' . $e->getMessage()); }
    }
}
$requestedCropId = (int)($_GET['crop'] ?? 0);
$selectedCropId = 0;
foreach ($crops as $cropOption) {
    if ((int)($cropOption['id'] ?? 0) === $requestedCropId) {
        $selectedCropId = $requestedCropId;
        break;
    }
}

$categoryLabels = [
    'seed' => $sw ? 'Mbegu' : 'Seed',
    'fertilizer' => $sw ? 'Mbolea' : 'Fertiliser',
    'pesticide' => $sw ? 'Dawa za shambamba' : 'Pesticide',
    'labor' => $sw ? 'Uajiri' : 'Labour',
    'fuel' => $sw ? 'Maafo' : 'Fuel',
    'equipment' => $sw ? 'Vifaa' : 'Equipment',
    'irrigation' => $sw ? 'Mchangaji' : 'Irrigation',
    'other' => $sw ? 'Nyingine' : 'Other',
];
$saleCategoryLabels = [
    'produce' => t('sale_category_produce'),
    'livestock' => t('sale_category_livestock'),
    'other' => t('sale_category_other'),
];
$seasonUnits = vayuma_season_units();

?>
<!DOCTYPE html>
<html lang="<?= $h(vayuma_html_lang() ?? $currentLanguage) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <title><?= $h(t('expense_title', 'Expense Tracker')) ?> | VAYUMA TRIX</title>
    <?php require __DIR__ . '/includes/pwa.php'; ?>
    <link rel="stylesheet" href="assets/css/components-phase8.css?v=phase-8">
</head>
<body class="va-page">
    <div class="ch-page">
        <header class="ch-header">
            <a class="ch-brand" href="farmer_dashboard.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/><path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/></svg>
                <span>VAYUMA TRIX</span>
            </a>
            <a class="ch-exit" href="farmer_dashboard.php"><?= $h(t('dashboard', 'Dashboard')) ?> <?= $arrowSvg ?></a>
        </header>

        <?php if ($flashMsg !== ''): ?>
        <p class="ch-success <?= $flashType === 'error' ? 'ch-error' : '' ?>" role="<?= $flashType === 'error' ? 'alert' : 'status' ?>" style="background: <?= $flashType === 'error' ? 'rgba(239,68,68,0.14)' : 'rgba(16,185,129,0.14)' ?>; border: 1px solid <?= $flashType === 'error' ? 'rgba(239,68,68,0.35)' : 'rgba(16,185,129,0.35)' ?>; color: <?= $flashType === 'error' ? '#ef4444' : '#10b981' ?>;">
            <?= $h($flashMsg) ?>
        </p>
        <?php endif; ?>

        <?php if ($selectedFarmId > 0 && $farm): ?>
        <section class="ch-card">
            <h1><?= $h(t('expense_heading', 'Farm Expenses')) ?></h1>
            <p class="ch-lead"><?= $h(t('expense_lead', 'Log input costs and sales income by farm, plot and crop. Farm cashflow is all recorded sales minus all recorded expenses.')) ?></p>

            <!-- Farm ledger totals -->
            <?php if (!$summaryAvailable): ?>
            <p class="ch-lead" role="status"><?= $h(t('expense_summary_unavailable', 'Farm totals are temporarily unavailable. Your recorded transactions are unchanged.')) ?></p>
            <?php endif; ?>
            <div class="vy-expense-summary">
                <div class="vy-expense-summary__card">
                    <div>
                        <div class="vy-expense-summary__label"><?= $h(t('expense_total_expenses', 'Total expenses')) ?></div>
                        <div class="vy-expense-summary__value tnum"><?= $summaryAvailable ? $h(t('expense_currency', 'KES')) . ' ' . number_format($summary['total_expenses'], 2) : '—' ?></div>
                    </div>
                    <div class="vy-expense-summary__value<?= $summaryAvailable ? ' vy-expense-summary__value--' . ($summary['profit'] >= 0 ? 'profit' : 'loss') : '' ?>">
                        <?= $summaryAvailable ? $h(t('expense_profit', 'Profit')) . ': ' . $h(t('expense_currency', 'KES')) . ' ' . number_format(abs($summary['profit']), 2) : '—' ?>
                    </div>
                </div>
                <div class="vy-expense-summary__card">
                    <div>
                        <div class="vy-expense-summary__label"><?= $h(t('expense_revenue', 'Recorded sales')) ?></div>
                        <div class="vy-expense-summary__value tnum"><?= $summaryAvailable ? $h(t('expense_currency', 'KES')) . ' ' . number_format($summary['total_revenue'], 2) : '—' ?></div>
                    </div>
                    <div>
                        <div class="vy-expense-summary__label"><?= $h(t('expense_count', 'Items logged')) ?></div>
                        <div class="vy-expense-summary__value"><?= $summaryAvailable ? (int)$summary['expense_count'] : '—' ?></div>
                    </div>
                </div>
            </div>

            <!-- Add expense form -->
            <form method="POST" action="expenses.php" id="expenseForm" novalidate>
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="expense_action" value="add">
                <input type="hidden" name="farm_id" value="<?= (int)$selectedFarmId ?>">

                <div class="vy-expense-form">
                    <div class="vy-expense-form__row">
                        <div class="vy-expense-form__field">
                            <label for="expenseName"><?= $h(t('expense_name', 'Expense name')) ?> <span class="vy-req">*</span></label>
                            <input id="expenseName" name="expense_name" type="text" maxlength="120" required
                                   placeholder="<?= $h(t('expense_name_placeholder', 'e.g. DAP fertiliser')) ?>">
                        </div>
                        <div class="vy-expense-form__field">
                            <label for="expenseCategory"><?= $h(t('expense_category', 'Category')) ?> <span class="vy-req">*</span></label>
                            <select id="expenseCategory" name="expense_category" required>
                                <?php foreach ($categoryLabels as $cat => $label): ?>
                                <option value="<?= $h($cat) ?>"><?= $h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="vy-expense-form__field">
                            <label for="expenseAmount"><?= $h(t('expense_amount', 'Amount')) ?> <span class="vy-req">*</span></label>
                            <input id="expenseAmount" name="amount" type="number" step="0.01" min="0" required
                                   placeholder="0.00">
                        </div>
                        <div class="vy-expense-form__field">
                            <label for="expenseDate"><?= $h(t('expense_date', 'Date')) ?> <span class="vy-req">*</span></label>
                            <input id="expenseDate" name="expense_date" type="date" required
                                   value="<?= date('Y-m-d') ?>">
                        </div>
                    </div>
                    <div class="vy-expense-form__row">
                        <div class="vy-expense-form__field">
                            <label for="expenseCrop"><?= $h(t('expense_crop', 'Crop (optional)')) ?></label>
                            <select id="expenseCrop" name="crop_id">
                                <option value=""><?= $h(t('expense_no_crop', 'None')) ?></option>
                                <?php foreach ($crops as $c): ?>
                                <option value="<?= (int)$c['id'] ?>" <?= $selectedCropId === (int)$c['id'] ? 'selected' : '' ?>><?= $h($c['crop_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="vy-expense-form__field">
                            <label for="expensePlot"><?= $h(t('expense_plot', 'Plot (optional)')) ?></label>
                            <select id="expensePlot" name="plot_id">
                                <option value=""><?= $h(t('expense_no_plot', 'None')) ?></option>
                                <?php foreach ($plots as $p): ?>
                                <option value="<?= (int)$p['id'] ?>"><?= $h($p['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="vy-expense-form__field" style="grid-column: 1 / -1;">
                            <label for="expenseNotes"><?= $h(t('expense_notes', 'Notes')) ?></label>
                            <textarea id="expenseNotes" name="notes" maxlength="500" placeholder="<?= $h(t('expense_notes_placeholder', 'Supplier, quantity, purpose…')) ?>"></textarea>
                        </div>
                    </div>
                    <div class="ch-actions">
                        <a class="ch-btn-back" href="expenses.php"><?= $h(t('expense_cancel', 'Cancel')) ?></a>
                        <button type="submit" class="ch-btn-next"><?= $h(t('expense_add', 'Add expense')) ?> <?= $arrowSvg ?></button>
                    </div>
                </div>
            </form>

            <!-- Expense list -->
            <?php if (count($expenses) > 0): ?>
            <div class="vy-expense-list">
                <?php foreach ($expenses as $exp): ?>
                <div class="vy-expense-item">
                    <div class="vy-expense-item__info">
                        <div class="vy-expense-item__name"><?= $h($exp['expense_name']) ?></div>
                        <div class="vy-expense-item__meta">
                            <?= $h($categoryLabels[$exp['expense_category']] ?? $exp['expense_category']) ?>
                            <?php if ($exp['crop_name']): ?> · <?= $h($exp['crop_name']) ?><?php endif; ?>
                            · <?= $h(date('d M Y', strtotime((string)$exp['expense_date']))) ?>
                        </div>
                    </div>
                    <div class="vy-expense-item__amount tnum"><?= $h(t('expense_currency', 'KES')) ?> <?= number_format((float)$exp['amount'], 2) ?></div>
                    <div class="vy-expense-item__actions">
                        <form method="POST" action="expenses.php" style="margin:0;" onsubmit="return confirm('<?= $h(t('expense_delete_confirm', 'Delete this expense?')) ?>');">
                            <?= vayuma_csrf_field() ?>
                            <input type="hidden" name="expense_action" value="delete">
                            <input type="hidden" name="expense_id" value="<?= (int)$exp['id'] ?>">
                            <input type="hidden" name="ref_farm_id" value="<?= (int)$selectedFarmId ?>">
                            <button type="submit" class="ch-btn-back" style="font-size:0.75rem;padding:4px 10px;color:#ef4444;border-color:rgba(239,68,68,0.35);"><?= $h(t('expense_delete', 'Delete')) ?></button>
                        </form>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="vy-empty vy-empty--compact" role="status">
                <span class="vy-empty--icon" aria-hidden="true">💰</span>
                <h2 class="vy-empty--title"><?= $h(t('expense_no_expenses', 'No expenses yet')) ?></h2>
                <p class="vy-empty--body"><?= $h(t('expense_no_expenses_body', 'Log your first input cost to start tracking recorded farm expenses and cashflow.')) ?></p>
            </div>
            <?php endif; ?>

            <!-- Recorded sales -->
            <div id="sales" style="margin-top:28px;">
            <h2><?= $h(t('sale_heading')) ?></h2>
            <p class="ch-lead"><?= $h(t('sale_lead')) ?></p>

            <div class="vy-expense-summary">
                <div class="vy-expense-summary__card">
                    <div>
                        <div class="vy-expense-summary__label"><?= $h(t('sale_total')) ?></div>
                        <div class="vy-expense-summary__value"><?= $summaryAvailable ? $h(t('expense_currency')) . ' ' . number_format($summary['total_revenue'], 2) : '—' ?></div>
                    </div>
                    <div>
                        <div class="vy-expense-summary__label"><?= $h(t('sale_count')) ?></div>
                        <div class="vy-expense-summary__value"><?= $summaryAvailable ? (int)($summary['sale_count'] ?? 0) : '—' ?></div>
                    </div>
                </div>
            </div>

            <form method="POST" action="expenses.php" id="saleForm" novalidate>
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="sale_action" value="add">
                <input type="hidden" name="farm_id" value="<?= (int)$selectedFarmId ?>">

                <div class="vy-expense-form">
                    <div class="vy-expense-form__row">
                        <div class="vy-expense-form__field">
                            <label for="saleName"><?= $h(t('sale_name')) ?> <span class="vy-req">*</span></label>
                            <input id="saleName" name="sale_name" type="text" maxlength="120" required
                                   placeholder="<?= $h(t('sale_name_placeholder')) ?>">
                        </div>
                        <div class="vy-expense-form__field">
                            <label for="saleCategory"><?= $h(t('sale_category')) ?> <span class="vy-req">*</span></label>
                            <select id="saleCategory" name="sale_category" required>
                                <?php foreach ($saleCategoryLabels as $cat => $label): ?>
                                <option value="<?= $h($cat) ?>"><?= $h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="vy-expense-form__field">
                            <label for="saleAmount"><?= $h(t('sale_amount')) ?> <span class="vy-req">*</span></label>
                            <input id="saleAmount" name="amount" type="number" step="0.01" min="0" required
                                   placeholder="0.00">
                        </div>
                        <div class="vy-expense-form__field">
                            <label for="saleDate"><?= $h(t('sale_date')) ?> <span class="vy-req">*</span></label>
                            <input id="saleDate" name="sale_date" type="date" required
                                   value="<?= date('Y-m-d') ?>">
                        </div>
                    </div>
                    <div class="vy-expense-form__row">
                        <div class="vy-expense-form__field">
                            <label for="saleQuantity"><?= $h(t('sale_quantity')) ?></label>
                            <input id="saleQuantity" name="quantity" type="number" step="0.01" min="0"
                                   placeholder="0.00">
                        </div>
                        <div class="vy-expense-form__field">
                            <label for="saleUnit"><?= $h(t('sale_unit')) ?></label>
                            <select id="saleUnit" name="quantity_unit">
                                <option value=""><?= $h(t('sale_unit_none')) ?></option>
                                <?php foreach ($seasonUnits as $u): ?>
                                <option value="<?= $h($u) ?>"><?= $h($u) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="vy-expense-form__field">
                            <label for="saleCrop"><?= $h(t('sale_crop')) ?></label>
                            <select id="saleCrop" name="crop_id">
                                <option value=""><?= $h(t('sale_no_crop')) ?></option>
                                <?php foreach ($crops as $c): ?>
                                <option value="<?= (int)$c['id'] ?>" <?= $selectedCropId === (int)$c['id'] ? 'selected' : '' ?>><?= $h($c['crop_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="vy-expense-form__field">
                            <label for="salePlot"><?= $h(t('sale_plot')) ?></label>
                            <select id="salePlot" name="plot_id">
                                <option value=""><?= $h(t('sale_no_plot')) ?></option>
                                <?php foreach ($plots as $p): ?>
                                <option value="<?= (int)$p['id'] ?>"><?= $h($p['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="vy-expense-form__field" style="grid-column: 1 / -1;">
                            <label for="saleNotes"><?= $h(t('sale_notes')) ?></label>
                            <textarea id="saleNotes" name="notes" maxlength="500" placeholder="<?= $h(t('sale_notes_placeholder')) ?>"></textarea>
                        </div>
                    </div>
                    <div class="ch-actions">
                        <a class="ch-btn-back" href="expenses.php?farm=<?= (int)$selectedFarmId ?>#sales"><?= $h(t('expense_cancel')) ?></a>
                        <button type="submit" class="ch-btn-next"><?= $h(t('sale_add')) ?> <?= $arrowSvg ?></button>
                    </div>
                </div>
            </form>

            <?php if (count($sales) > 0): ?>
            <div class="vy-expense-list">
                <?php foreach ($sales as $s): ?>
                <div class="vy-expense-item">
                    <div class="vy-expense-item__info">
                        <div class="vy-expense-item__name"><?= $h($s['sale_name']) ?></div>
                        <div class="vy-expense-item__meta">
                            <?= $h($saleCategoryLabels[$s['sale_category']] ?? $s['sale_category']) ?>
                            <?php if (!empty($s['crop_name'])): ?> · <?= $h($s['crop_name']) ?><?php endif; ?>
                            <?php if (!empty($s['quantity'])): ?> · <?= $h(rtrim(rtrim((string)(float)$s['quantity'], '0'), '.')) ?> <?= $h((string)($s['quantity_unit'] ?? '')) ?><?php endif; ?>
                            · <?= $h(date('d M Y', strtotime((string)$s['sale_date']))) ?>
                        </div>
                    </div>
                    <div class="vy-expense-item__amount"><?= $h(t('expense_currency')) ?> <?= number_format((float)$s['amount'], 2) ?></div>
                    <div class="vy-expense-item__actions">
                        <form method="POST" action="expenses.php" style="margin:0;" onsubmit="return confirm('<?= $h(t('sale_delete_confirm')) ?>');">
                            <?= vayuma_csrf_field() ?>
                            <input type="hidden" name="sale_action" value="delete">
                            <input type="hidden" name="sale_id" value="<?= (int)$s['id'] ?>">
                            <input type="hidden" name="ref_farm_id" value="<?= (int)$selectedFarmId ?>">
                            <button type="submit" class="ch-btn-back" style="font-size:0.75rem;padding:4px 10px;color:#ef4444;border-color:rgba(239,68,68,0.35);"><?= $h(t('sale_delete')) ?></button>
                        </form>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="vy-empty vy-empty--compact" role="status">
                <span class="vy-empty--icon" aria-hidden="true">🧾</span>
                <h2 class="vy-empty--title"><?= $h(t('sale_no_sales')) ?></h2>
                <p class="vy-empty--body"><?= $h(t('sale_no_sales_body')) ?></p>
            </div>
            <?php endif; ?>
            </div>
        </section>
        <?php else: ?>
        <section class="ch-card">
            <h1><?= $h(t('expense_heading', 'Farm Expenses')) ?></h1>
            <p class="ch-lead"><?= $h(t('expense_select_farm', 'Select a farm to log and track expenses.')) ?></p>
            <div class="ch-field" style="margin:0;">
                <label><?= $h(t('expense_select_farm_label', 'Select your farm')) ?></label>
                <select onchange="if(this.value)location.href='expenses.php?farm='+this.value">
                    <option value=""><?= $h(t('expense_select_farm', 'Select your farm')) ?></option>
                    <?php foreach ($farms as $f): ?>
                    <option value="<?= (int)$f['id'] ?>"><?= $h($f['farm_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </section>
        <?php endif; ?>
    </div>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
</body>
</html>
