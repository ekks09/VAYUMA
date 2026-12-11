<?php
/**
 * VAYUMA — Farm Sales & Revenue ledger page.
 * Produce sales, livestock product sales (milk, eggs, meat) and other farm
 * income with save states, offline queue support and a history list that
 * feeds the top Profit/Loss summary.
 */
session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/farm_workspace.php';
require_once __DIR__ . '/lib/farm_sales.php';
require_once __DIR__ . '/includes/svg_glyphs.php';
require_once __DIR__ . '/lib/farm_expenses.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: login.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'farmer') { header('Location: dashboard.php'); exit; }
$userId = (int)$_SESSION['user_id'];
$currentLanguage = (string)($_SESSION['vayuma_language'] ?? 'en');
$sw = $currentLanguage === 'sw';
$h = static function ($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };

$farms = [];
try {
    $st = $conn->prepare('SELECT id, farm_name FROM farms WHERE user_id = ? AND status = "active" ORDER BY id');
    if ($st) { $st->bind_param('i', $userId); $st->execute(); $farms = $st->get_result()->fetch_all(MYSQLI_ASSOC); $st->close(); }
} catch (Throwable $e) { $farms = []; }
$selectedFarmId = (int)($_GET['farm'] ?? $_POST['farm_id'] ?? 0);
if ($selectedFarmId < 1 && $farms) $selectedFarmId = (int)$farms[0]['id'];

$flash = $_SESSION['fd_save_flash'] ?? null; unset($_SESSION['fd_save_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!vayuma_csrf_valid()) {
        $_SESSION['fd_save_flash'] = ['error', $sw ? 'Kipindi chako kimeisha. Jaribu tena.' : 'Your session expired. Try again.'];
        header('Location: farm_sales.php' . ($selectedFarmId > 0 ? '?farm=' . $selectedFarmId : ''));
        exit;
    }
    $action = (string)($_POST['sale_action'] ?? '');
    if ($action === 'add') {
        $out = vayuma_sale_save($conn, $userId, [
            'farm_id' => (int)($_POST['farm_id'] ?? 0),
            'sale_name' => trim((string)($_POST['sale_name'] ?? '')),
            'sale_category' => (string)($_POST['sale_category'] ?? 'produce'),
            'amount' => $_POST['amount'] ?? null,
            'currency' => 'KES',
            'quantity' => $_POST['quantity'] ?? null,
            'quantity_unit' => trim((string)($_POST['quantity_unit'] ?? '')),
            'sale_date' => (string)($_POST['sale_date'] ?? ''),
            'notes' => trim((string)($_POST['notes'] ?? '')),
        ]);
        $_SESSION['fd_save_flash'] = $out['ok']
            ? ['ok', $sw ? 'Mauzo yamehifadhiwa — muhtasari wa faida umesasishwa.' : 'Sale recorded — your Profit/Loss summary is up to date.']
            : ['error', (string)($out['error'] ?? 'Could not save the sale.')];
    } elseif ($action === 'delete') {
        $saleId = (int)($_POST['sale_id'] ?? 0);
        $ok = $saleId > 0 && vayuma_sale_delete($conn, $saleId, $userId);
        $_SESSION['fd_save_flash'] = $ok
            ? ['ok', $sw ? 'Mauzo yamefutwa.' : 'Sale removed.']
            : ['error', $sw ? 'Haikuweza kufuta.' : 'Could not remove that sale.'];
    } else {
        $_SESSION['fd_save_flash'] = ['error', 'Unknown action.'];
    }
    header('Location: farm_sales.php' . ($selectedFarmId > 0 ? '?farm=' . $selectedFarmId : ''));
    exit;
}

$sales = [];
$summary = ['total_expenses' => 0.0, 'expense_count' => 0, 'total_revenue' => 0.0, 'sale_count' => 0, 'profit' => 0.0];
try {
    $sales = vayuma_sale_list($conn, $userId, $selectedFarmId > 0 ? $selectedFarmId : null);
    $summary = vayuma_expense_season_summary($conn, $userId, $selectedFarmId > 0 ? $selectedFarmId : null) + $summary;
} catch (Throwable $e) { error_log('VAYUMA sale ledger read skipped.'); }

$catLabels = [
    'produce' => $sw ? 'Mazao' : 'Produce sales',
    'livestock' => $sw ? 'Mifugo (maziwa, mayai, nyama)' : 'Livestock products (milk, eggs, meat)',
    'other' => $sw ? 'Mapato mengine ya shamba' : 'Other farm income',
];
?>
<!doctype html>
<html lang="<?= $sw ? 'sw' : 'en' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= $sw ? 'Mauzo na Mapato' : 'Farm Sales & Revenue' ?> | VAYUMA</title>
<?php require __DIR__ . '/includes/pwa.php'; ?>
<link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="assets/css/vayuma-tokens.css?v=2">
<link rel="stylesheet" href="frontend/css/farm-workspace.css?v=4">
<link rel="stylesheet" href="assets/css/components-phase8.css?v=phase-8">
<link rel="stylesheet" href="assets/css/ledger-pages.css?v=1">
</head>
<body>
<?php vayuma_language_selector(); ?>
<main class="ch-page">
  <nav class="fw-topbar" aria-label="<?= $sw ? 'Urambazaji' : 'Navigation' ?>">
    <a class="va-btn va-btn--outline va-btn--sm" href="farmer_dashboard.php"><?= vayuma_svg_glyph('arrow-left') ?> <?= $sw ? 'Dashibodi' : 'Dashboard' ?></a>
    <a class="va-btn va-btn--outline va-btn--sm" href="farm_expenses.php<?= $selectedFarmId > 0 ? '?farm=' . (int)$selectedFarmId : '' ?>"><?= vayuma_svg_glyph('arrow-left') ?> <?= $sw ? 'Gharama' : 'Expenses' ?></a>
    <a class="va-btn va-btn--outline va-btn--sm" href="expenses.php<?= $selectedFarmId > 0 ? '?farm=' . (int)$selectedFarmId : '' ?>"><?= $sw ? 'Daftari kamili' : 'Full cashbook' ?></a>
  </nav>

  <header class="fw-head">
    <h1 class="fw-greet"><?= $sw ? 'Mauzo na Mapato ya Shamba' : 'Farm Sales & Revenue' ?></h1>
    <p class="fw-greet-sub"><?= $sw ? 'Rekodi mauzo ya mazao, maziwa/mayai na mapato mengine — faida hukokotwa papo hapo.' : 'Record produce sales, milk/egg sales and any other farm income — Profit/Loss updates live.' ?></p>
  </header>

  <?php if (is_array($flash) && (string)($flash[0] ?? '') !== ''): ?>
    <div class="vy-toast-banner fd-overview-notice va-mb-4" role="status" aria-label="Saved">
      <div>
        <strong><?= ($flash[0] ?? '') === 'error' ? ($sw ? 'Imeshindikana' : 'We could not save that') : ($sw ? 'Imehifadhiwa' : 'Saved') ?></strong>
        <p><?= $h((string)($flash[1] ?? '')) ?></p>
      </div>
    </div>
  <?php endif; ?>

  <section class="vy-expense-summary vy-bento-card" aria-label="<?= $sw ? 'Muhtasari' : 'Summary' ?>">
    <div class="vy-expense-summary__cell">
      <div class="vy-expense-summary__label"><?= $sw ? 'Mauzo jumla' : 'Total sales' ?></div>
      <div class="vy-expense-summary__value tnum">KES <?= $h(number_format((float)($summary['total_revenue'] ?? 0), 0)) ?></div>
    </div>
    <div class="vy-expense-summary__cell">
      <div class="vy-expense-summary__label"><?= $sw ? 'Gharama' : 'Expenses' ?></div>
      <div class="vy-expense-summary__value tnum">KES <?= $h(number_format((float)($summary['total_expenses'] ?? 0), 0)) ?></div>
    </div>
    <div class="vy-expense-summary__cell">
      <div class="vy-expense-summary__label"><?= $sw ? 'Faida / Hasara' : 'Net Profit / Loss' ?></div>
      <div class="vy-expense-summary__value tnum"><?= (float)($summary['profit'] ?? 0) >= 0 ? '+' : '−' ?>KES <?= $h(number_format(abs((float)($summary['profit'] ?? 0)), 0)) ?></div>
    </div>
  </section>

  <section class="vy-bento-card va-card--p" aria-labelledby="add-sale-title">
    <h2 id="add-sale-title" class="va-section--title"><?= $sw ? 'Ongeza mauzo' : 'Record a sale' ?></h2>
    <form method="POST" action="farm_sales.php" data-offline-queue="farm_sale_add" novalidate>
      <?= vayuma_csrf_field() ?>
      <input type="hidden" name="sale_action" value="add">
      <input type="hidden" name="farm_id" value="<?= (int)$selectedFarmId ?>">
      <div class="fw-form-grid">
        <label class="fw-field"><span><?= $sw ? 'Jina la mauzo' : 'What did you sell' ?></span>
          <input class="vy-input" type="text" name="sale_name" maxlength="120" required placeholder="<?= $sw ? 'Mfano: mahindi, maziwa' : 'e.g. maize, milk, eggs' ?>">
        </label>
        <label class="fw-field"><span><?= $sw ? 'Aina' : 'Category' ?></span>
          <select class="vy-input vy-input--select" name="sale_category" required>
            <?php foreach ($catLabels as $key => $label): ?>
              <option value="<?= $h($key) ?>"><?= $h($label) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="fw-field"><span><?= $sw ? 'Kiasi (KES)' : 'Amount (KES)' ?></span>
          <input class="vy-input" type="number" name="amount" min="1" step="any" inputmode="decimal" required placeholder="0">
        </label>
        <label class="fw-field"><span><?= $sw ? 'Kiasi cha bidhaa (hiari)' : 'Quantity (optional)' ?></span>
          <input class="vy-input" type="number" name="quantity" min="0" step="any" inputmode="decimal" placeholder="0">
        </label>
        <label class="fw-field"><span><?= $sw ? 'Kipimo (hiari)' : 'Unit (optional)' ?></span>
          <input class="vy-input" type="text" name="quantity_unit" maxlength="40" placeholder="<?= $sw ? 'kg, lita, kipande' : 'kg, litres, trays' ?>">
        </label>
        <label class="fw-field"><span><?= $sw ? 'Tarehe' : 'Date' ?></span>
          <input class="vy-input" type="date" name="sale_date" value="<?= $h(date('Y-m-d')) ?>" required>
        </label>
        <label class="fw-field fw-field--wide"><span><?= $sw ? 'Maelezo (hiari)' : 'Notes (optional)' ?></span>
          <input class="vy-input" type="text" name="notes" maxlength="255" placeholder="<?= $sw ? 'Mfano: soko la Kibera' : 'e.g. sold at Kibera market' ?>">
        </label>
      </div>
      <button type="submit" class="va-btn va-btn--primary" data-busy-label="<?= $sw ? 'Inahifadhiwa…' : 'Saving…' ?>"><?= $sw ? 'Hifadhi mauzo' : 'Save sale' ?></button>
    </form>
  </section>

  <section class="vy-bento-card va-card--p" aria-labelledby="sale-history-title">
    <h2 id="sale-history-title" class="va-section--title"><?= $sw ? 'Historia ya mauzo' : 'Sales history' ?></h2>
    <?php if (!$sales): ?>
      <p class="vy-card-copy"><?= $sw ? 'Bado hakuna mauzo yaliyorekodiwa.' : 'No sales recorded yet. Your first entry appears here and in the dashboard summary.' ?></p>
    <?php else: ?>
      <ul class="fw-ledger-list">
        <?php foreach ($sales as $row): ?>
          <li class="fw-ledger-row">
            <span class="fw-ledger-row__main">
              <strong><?= $h((string)($row['sale_name'] ?? '')) ?></strong>
              <span class="fw-chip"><?= $h($catLabels[(string)($row['sale_category'] ?? 'other')] ?? (string)($row['sale_category'] ?? 'other')) ?> · <?= $h((string)($row['sale_date'] ?? '')) ?><?= !empty($row['quantity']) ? ' · ' . $h((string)$row['quantity']) . ' ' . $h((string)($row['quantity_unit'] ?? '')) : '' ?></span>
            </span>
            <span class="fw-ledger-row__amount tnum">+ KES <?= $h(number_format((float)($row['amount'] ?? 0), 0)) ?></span>
            <form method="POST" action="farm_sales.php" class="fw-ledger-row__del">
              <?= vayuma_csrf_field() ?>
              <input type="hidden" name="sale_action" value="delete">
              <input type="hidden" name="farm_id" value="<?= (int)$selectedFarmId ?>">
              <input type="hidden" name="sale_id" value="<?= (int)($row['id'] ?? 0) ?>">
              <button type="submit" class="va-btn va-btn--outline va-btn--sm" data-busy-label="…" aria-label="<?= $sw ? 'Futa' : 'Delete' ?>"><?= vayuma_svg_glyph('close') ?></button>
            </form>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
</main>
</body>
</html>
