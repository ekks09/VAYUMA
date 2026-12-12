<?php
/**
 * VAYUMA — Farm Money & Production Analysis.
 *
 * 2026-12-11: the ONE place that links across ALL expense and expenditure
 * for proper analysis (user request). Consolidates the real expense
 * ledger, the smart-log journal and recorded sales, then runs the
 * data-analysis model (lib/farm_data_analysis.php): category breakdown,
 * monthly trend + forecast, anomaly flags, per-acre economics and
 * decision-support insights. Linked from the dashboard's single money
 * card and from the smart log hub.
 */
session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/farm_workspace.php';
require_once __DIR__ . '/lib/farmer_dashboard.php';
require_once __DIR__ . '/includes/svg_glyphs.php';
require_once __DIR__ . '/lib/farm_data_analysis.php';
require_once __DIR__ . '/lib/farm_season_engine.php';

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$fdLang = vayuma_fd_lang($current_language ?? null);
$sw = $fdLang === 'sw';
$farms = vayuma_farmer_farms($conn, $userId) ?? [];
$farmId = (int)($_GET['farm_id'] ?? 0);
$farm = null;
foreach ($farms as $f) {
    if ((int)($f['id'] ?? 0) === $farmId) {
        $farm = $f;
    }
}
if ($farm === null && $farms) {
    $farm = $farms[0];
    $farmId = (int)($farm['id'] ?? 0);
}
$acres = null;
foreach (['acreage', 'acres', 'farm_size_acres'] as $key) {
    if (isset($farm[$key]) && is_numeric($farm[$key])) {
        $acres = (float)$farm[$key];
        break;
    }
}

$report = vayuma_se_money_report($conn, $userId, $farmId, $acres, $fdLang);

// Per-crop economics from the journal + ledger (crop-linked spend).
$cropSpend = [];
try {
    $stmt = $conn->prepare("SELECT c.crop_name AS name, SUM(e.amount_kes) AS spend, COUNT(*) AS n
        FROM farm_log_entries e JOIN farm_crops c ON c.id = e.crop_id
        WHERE e.user_id = ? AND e.entry_type IN ('expense','input') AND e.crop_id IS NOT NULL
        GROUP BY c.crop_name ORDER BY spend DESC");
    if ($stmt) {
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($result && ($row = $result->fetch_assoc())) {
            $cropSpend[] = $row;
        }
        $stmt->close();
    }
} catch (Throwable $e) {
    $cropSpend = [];
}

require_once __DIR__ . '/includes/ui_simple.php';
?>
<link rel="stylesheet" href="assets/css/farm-log.css?v=1">
<style>
  .fa-print { float: right; padding: 6px 12px; border: 1px solid var(--va-border, #DDE7E0); border-radius: 8px; background: #fff; font-size: 12px; font-weight: 600; cursor: pointer; }
  .fa-months { display: flex; gap: 4px; align-items: flex-end; height: 90px; margin: 8px 0; }
  .fa-month { flex: 1; display: flex; flex-direction: column; justify-content: flex-end; gap: 3px; min-width: 0; }
  .fa-month__bar { border-radius: 4px 4px 0 0; background: #1F6B42; min-height: 2px; }
  .fa-month__bar.is-forecast { background: #B7D8C2; border: 1px dashed #1F6B42; }
  .fa-month__label { font-size: 9px; color: var(--va-muted, #5A6B60); text-align: center; overflow: hidden; }
  .fa-insights { margin: 0; padding-left: 18px; }
  .fa-insights li { margin: 0 0 6px; font-size: 13px; line-height: 1.55; }
  .fa-anomaly { display: flex; justify-content: space-between; padding: 5px 0; border-bottom: 1px solid var(--va-border, #DDE7E0); font-size: 12px; }
  .fa-anomaly strong { color: #8a2f2f; }
  .fa-table { width: 100%; border-collapse: collapse; font-size: 12px; }
  .fa-table th, .fa-table td { padding: 5px 6px; border-bottom: 1px solid var(--va-border, #DDE7E0); text-align: left; }
  .fa-table td.tnum, .fa-table th.tnum { text-align: right; }
  @media print { .fa-print, .va-mobile-nav, .m-nav { display: none !important; } }
</style>
<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid" data-va-drawer-until="1023">
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <div class="va-main--content" style="min-width:0;">
      <header class="vy-workspace-bar">
        <div class="vy-workspace-bar__left">
          <h1 class="vy-workspace-bar__title"><?= $h($sw ? 'Uchambuzi wa Shamba' : 'Farm Money Analysis') ?></h1>
          <p class="vy-card-sub"><?= $h($sw ? 'Fedha zote, matumizi yote — mahali pamoja' : 'All your money and spending, analysed in one place') ?></p>
        </div>
        <button type="button" class="fa-print" onclick="window.print()"><?= $h($sw ? 'Chapisha' : 'Print / PDF') ?></button>
      </header>

      <!-- headline money -->
      <section class="fl-card" aria-label="<?= $h($sw ? 'Muhtasari wa fedha' : 'Money summary') ?>">
        <h2 class="fl-card__title"><?= $h($sw ? 'Muhtasari wa Fedha' : 'Money Summary') ?></h2>
        <div class="fl-stats">
          <div class="fl-stat"><span><?= $h($sw ? 'Mapato' : 'Income') ?></span><strong class="tnum">KES <?= number_format((float)$report['income']) ?></strong></div>
          <div class="fl-stat"><span><?= $h($sw ? 'Matumizi' : 'Spent') ?></span><strong class="tnum">KES <?= number_format((float)$report['expense']) ?></strong></div>
          <div class="fl-stat"><span><?= $h($sw ? 'Sawa' : 'Net') ?></span><strong class="tnum" style="color: <?= $report['net'] >= 0 ? '#1F6B42' : '#8a2f2f' ?>">KES <?= number_format((float)$report['net']) ?></strong></div>
        </div>
        <p class="fl-hint">
          <?php if ($report['forecast_next'] !== null): ?>
            <?= $h($sw ? 'Mwelekeo wa mwezi ujao: ' : 'Next-month trend: ') ?><strong class="tnum">KES <?= number_format((float)$report['forecast_next']) ?></strong>
            <?= $report['r2'] !== null ? ' (R² ' . $h((string)round((float)$report['r2'], 2)) . ')' : '' ?>
          <?php endif; ?>
          <?php if ($report['per_acre'] !== null): ?>
            · <?= $h($sw ? 'Kwa ekari: ' : 'Per acre: ') ?><strong class="tnum">KES <?= number_format((float)$report['per_acre']) ?></strong>
          <?php endif; ?>
        </p>
      </section>

      <!-- decision intelligence -->
      <?php if (!empty($report['insights'])): ?>
      <section class="fl-card" aria-label="<?= $h($sw ? 'Mapendekezo' : 'Decision insights') ?>">
        <h2 class="fl-card__title"><?= $h($sw ? 'Maamuzi kwa Akili' : 'Smart Recommendations') ?></h2>
        <ol class="fa-insights">
          <?php foreach ($report['insights'] as $insight): ?>
            <li><?= $h($insight) ?></li>
          <?php endforeach; ?>
        </ol>
      </section>
      <?php endif; ?>

      <!-- category breakdown -->
      <section class="fl-card" aria-label="<?= $h($sw ? 'Matumizi kwa aina' : 'Spending by category') ?>">
        <h2 class="fl-card__title"><?= $h($sw ? 'Matumizi kwa Aina' : 'Spending by Category') ?></h2>
        <?php if (empty($report['by_category'])): ?>
          <p class="fl-hint"><?= $h($sw ? 'Bado hakuna matumizi yaliyorekodiwa.' : 'No expenses recorded yet.') ?></p>
        <?php else: $maxCat = max($report['by_category']); ?>
          <ul class="fl-breakdown">
            <?php foreach ($report['by_category'] as $cat => $amount): ?>
              <li>
                <span><?= $h(ucfirst((string)$cat)) ?></span>
                <span class="fl-breakdown__bar"><span style="width: <?= $maxCat > 0 ? round($amount / $maxCat * 100) : 0 ?>%"></span></span>
                <span class="tnum">KES <?= number_format((float)$amount) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </section>

      <!-- monthly trend + forecast -->
      <section class="fl-card" aria-label="<?= $h($sw ? 'Mwenendo wa kila mwezi' : 'Monthly trend') ?>">
        <h2 class="fl-card__title"><?= $h($sw ? 'Mwenendo wa Matumizi' : 'Spending Trend') ?></h2>
        <?php if (!empty($report['monthly'])): $maxMonth = max($report['monthly']) ?: 1; ?>
          <div class="fa-months" role="img" aria-label="<?= $h($sw ? 'Chati ya matumizi ya kila mwezi' : 'Monthly spending chart') ?>">
            <?php foreach ($report['monthly'] as $month => $amount): ?>
              <div class="fa-month" title="<?= $h($month) ?>: KES <?= number_format((float)$amount) ?>">
                <div class="fa-month__bar" style="height: <?= max(3, round($amount / $maxMonth * 70)) ?>px"></div>
                <div class="fa-month__label"><?= $h(substr((string)$month, 2)) ?></div>
              </div>
            <?php endforeach; ?>
            <?php if ($report['forecast_next'] !== null): ?>
              <div class="fa-month" title="<?= $h($sw ? 'Mwelekeo' : 'Forecast') ?>: KES <?= number_format((float)$report['forecast_next']) ?>">
                <div class="fa-month__bar is-forecast" style="height: <?= max(3, round($report['forecast_next'] / $maxMonth * 70)) ?>px"></div>
                <div class="fa-month__label">~</div>
              </div>
            <?php endif; ?>
          </div>
          <p class="fl-hint"><?= $h($sw ? 'Mshale wa kijani = matumizi halisi. Uliopigwa mstari = makadirio.' : 'Solid bars = actual spend. Dashed bar = forecast.') ?></p>
        <?php endif; ?>
      </section>

      <!-- anomalies -->
      <?php if (!empty($report['anomalies'])): ?>
      <section class="fl-card" aria-label="<?= $h($sw ? 'Matumizi ya kawaida' : 'Unusual expenses') ?>">
        <h2 class="fl-card__title"><?= $h($sw ? 'Angalizo: Matumizi ya Kawaida' : 'Watch List: Unusual Expenses') ?></h2>
        <?php foreach ($report['anomalies'] as $anomaly): ?>
          <div class="fa-anomaly">
            <span><?= $h((string)($anomaly['category'] ?? '')) ?> · <?= $h((string)($anomaly['date'] ?? '')) ?></span>
            <strong class="tnum">KES <?= number_format((float)($anomaly['amount'] ?? 0)) ?></strong>
          </div>
        <?php endforeach; ?>
      </section>
      <?php endif; ?>

      <!-- crop economics -->
      <?php if ($cropSpend): ?>
      <section class="fl-card" aria-label="<?= $h($sw ? 'Gharama kwa zao' : 'Crop economics') ?>">
        <h2 class="fl-card__title"><?= $h($sw ? 'Gharama kwa Zao' : 'Cost by Crop') ?></h2>
        <table class="fa-table">
          <thead><tr><th><?= $h($sw ? 'Zao' : 'Crop') ?></th><th class="tnum"><?= $h($sw ? 'Matumizi' : 'Spend') ?></th><th class="tnum"><?= $h($sw ? 'Kumbukumbu' : 'Entries') ?></th><?php if ($acres !== null): ?><th class="tnum"><?= $h($sw ? 'Kwa ekari' : 'Per acre') ?></th><?php endif; ?></tr></thead>
          <tbody>
            <?php foreach ($cropSpend as $row): ?>
              <tr>
                <td><?= $h((string)$row['name']) ?></td>
                <td class="tnum">KES <?= number_format((float)$row['spend']) ?></td>
                <td class="tnum"><?= (int)$row['n'] ?></td>
                <?php if ($acres !== null): ?><td class="tnum">KES <?= number_format((float)$row['spend'] / max(1e-9, $acres)) ?></td><?php endif; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </section>
      <?php endif; ?>

      <!-- recent money entries (all sources) -->
      <section class="fl-card" aria-label="<?= $h($sw ? 'Kumbukumbu za fedha' : 'Recent money entries') ?>">
        <h2 class="fl-card__title"><?= $h($sw ? 'Kumbukumbu za Karibuni za Fedha' : 'Recent Money Entries') ?></h2>
        <?php if (empty($report['recent'])): ?>
          <p class="fl-hint"><?= $h($sw ? 'Bado hakuna kumbukumbu.' : 'No money entries yet.') ?></p>
        <?php else: ?>
          <ul class="fl-entries">
            <?php foreach (array_reverse($report['recent']) as $entry): ?>
              <li>
                <span class="fl-entry__type"><?= $h((string)($entry['src'] ?? 'ledger')) ?></span>
                <span class="fl-entry__title"><?= $h((string)($entry['t'] ?? '')) ?> · <?= $h((string)($entry['c'] ?? '')) ?></span>
                <span class="tnum">KES <?= number_format((float)($entry['a'] ?? 0)) ?></span>
                <span class="fl-entry__date"><?= $h((string)($entry['d'] ?? '')) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </section>
    </div>
  </div>
</main>
<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
