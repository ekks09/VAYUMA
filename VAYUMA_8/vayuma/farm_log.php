<?php
/**
 * VAYUMA — Smart Farm Log hub.
 *
 * 2026-12-11 rebuild: replaces the old long-form logging method. One tap on
 * the dock + lands here. The page leads with the long-season path (Kenyan
 * planting/harvest times from the KALRO catalog), then one-tap smart prompts,
 * then compact quick-log flows — activity, money, harvest, livestock, note —
 * with 2-3 fields each and smart defaults. Money entries write the journal
 * AND the expense ledger. The analysis card and personal strip come from the
 * data-analysis model (lib/farm_data_analysis.php) via the season engine.
 */
session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/farm_workspace.php';
require_once __DIR__ . '/lib/farmer_dashboard.php';
require_once __DIR__ . '/includes/svg_glyphs.php';
require_once __DIR__ . '/lib/farm_expenses.php';
require_once __DIR__ . '/lib/farm_season_engine.php';

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$fdLang = vayuma_fd_lang($current_language ?? null);
$dashboardLink = function_exists('vayuma_dashboard_return_route') ? vayuma_dashboard_return_route() : 'farmer_dashboard.php';
$farms = vayuma_farmer_farms($conn, $userId) ?? [];
$farmId = (int)($_GET['farm_id'] ?? $_POST['farm_id'] ?? 0);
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
$county = trim((string)($farm['county'] ?? ''));
$zone = vayuma_se_aez_for_county($county);
$acres = null;
foreach (['acreage', 'acres', 'farm_size_acres'] as $key) {
    if (isset($farm[$key]) && is_numeric($farm[$key])) {
        $acres = (float)$farm[$key];
        break;
    }
}

/* ---------- POST handlers: the compact smart flows ---------- */
$logType = (string)($_GET['type'] ?? 'activity');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!vayuma_csrf_valid()) {
        header('Location: farm_log.php');
        exit;
    }
    $action = (string)($_POST['log_action'] ?? '');
    if ($action === 'entry' && $farmId > 0) {
        $entryType = (string)($_POST['entry_type'] ?? 'note');
        if (!in_array($entryType, ['activity', 'expense', 'income', 'harvest', 'livestock', 'input', 'note'], true)) {
            $entryType = 'note';
        }
        $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 160);
        $notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 2000);
        $amount = isset($_POST['amount_kes']) && is_numeric($_POST['amount_kes']) ? (float)$_POST['amount_kes'] : null;
        $quantity = isset($_POST['quantity']) && is_numeric($_POST['quantity']) ? (float)$_POST['quantity'] : null;
        $unit = mb_substr(trim((string)($_POST['unit'] ?? '')), 0, 24);
        $category = mb_substr(trim((string)($_POST['category'] ?? '')), 0, 40);
        $happened = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['happened_on'] ?? ''))
            ? (string)$_POST['happened_on'] : date('Y-m-d');
        $cropRowId = (int)($_POST['crop_id'] ?? 0) ?: null;
        if ($title === '' && $notes === '' && $amount === null) {
            $title = ucfirst($entryType) . ' log';
        }
        try {
            $stmt = $conn->prepare('INSERT INTO farm_log_entries (farm_id, user_id, crop_id, entry_type, title, amount_kes, quantity, unit, category, notes, happened_on) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
            if ($stmt) {
                $stmt->bind_param('iiisssssssi', $farmId, $userId, $cropRowId, $entryType, $title, $amount, $quantity, $unit, $category, $notes, $happened);
                $stmt->execute();
                $stmt->close();
            }
        } catch (Throwable $e) {
            error_log('VAYUMA farm log entry skipped.');
        }
        // Money flows also land in the real expense ledger.
        if (($entryType === 'expense' || $entryType === 'income') && $amount !== null) {
            try {
                vayuma_expense_save($conn, $userId, [
                    'farm_id' => $farmId,
                    'expense_name' => $title !== '' ? $title : ucfirst($entryType),
                    'expense_category' => $category !== '' ? $category : 'other',
                    'amount' => $amount,
                    'currency' => 'KES',
                    'expense_date' => $happened,
                    'notes' => $notes,
                    'crop_id' => $cropRowId,
                ]);
            } catch (Throwable $e) {
                error_log('VAYUMA expense mirror skipped.');
            }
        }
        // Activity entries stay visible to legacy dashboard readers (compat).
        if ($entryType === 'activity' || $entryType === 'input') {
            try {
                $desc = mb_substr(($title !== '' ? $title : 'activity') . ($notes !== '' ? ' — ' . $notes : ''), 0, 255);
                $stmt = $conn->prepare('INSERT INTO farm_activities (farm_id, user_id, activity_type, description) VALUES (?,?,?,?)');
                if ($stmt) {
                    $stmt->bind_param('iiss', $farmId, $userId, $entryType, $desc);
                    $stmt->execute();
                    $stmt->close();
                }
            } catch (Throwable $e) {
                error_log('VAYUMA legacy activity mirror skipped.');
            }
        }
        $logType = $entryType;
    }
    header('Location: farm_log.php?type=' . urlencode($logType) . '&farm_id=' . $farmId);
    exit;
}

/* ---------- analysis + season state ---------- */
$crops = [];
if ($farmId > 0) {
    try {
        $stmt = $conn->prepare('SELECT * FROM farm_crops WHERE farm_id = ? ORDER BY id ASC');
        if ($stmt) {
            $stmt->bind_param('i', $farmId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($result && ($row = $result->fetch_assoc())) {
                $crops[] = $row;
            }
            $stmt->close();
        }
    } catch (Throwable $e) {
        $crops = [];
    }
}
$summary = $farmId > 0 ? vayuma_se_journal_summary($conn, $farmId) : ['entries' => 0, 'by_type' => [], 'money_by_category' => [], 'recent' => []];
$spend = $farmId > 0 ? vayuma_se_spending_insights($conn, $farmId, $acres) : ['total' => 0, 'breakdown' => [], 'monthly' => [], 'trend_slope' => 0, 'anomalies' => [], 'per_acre' => 0];

// Long-season path from the first crop's planting date (KALRO maturity).
$kalroCatalog = vayuma_se_catalog($conn);
$kalroByCrop = [];
foreach ($kalroCatalog as $row) {
    $kalroByCrop[(string)$row['crop_name']][] = $row;
}
$pathCrop = null;
foreach ($crops as $c) {
    if (!empty($c['planting_date']) || !empty($c['planted_on']) || !empty($c['sowing_date'])) {
        $pathCrop = $c;
        break;
    }
}
$path = ['milestones' => [], 'current' => null, 'progress' => 0];
if ($pathCrop !== null) {
    $planting = (string)($pathCrop['planting_date'] ?? $pathCrop['planted_on'] ?? $pathCrop['sowing_date'] ?? '');
    $cropName = (string)($pathCrop['crop_name'] ?? $pathCrop['name'] ?? '');
    $days = 120;
    foreach ($kalroByCrop[$cropName] ?? [] as $row) {
        $days = (int)$row['days_to_maturity'];
        break;
    }
    if ($planting !== '') {
        $path = vayuma_se_season_path($planting, $days, date('Y-m-d'));
    }
}
$prompts = vayuma_se_next_actions($path, $summary, date('Y-m-d'));
$profileLines = vayuma_se_personal_profile($summary, $spend, $path);
// 2026-12-11: the farmer's OWN experience — their zone, their crops'
// stages (KALRO calendar), their money style, their name.
$experience = null;
try {
    $experience = vayuma_se_experience($conn, $userId, $farmId, $county, $crops, $fdLang, $_SESSION['full_name'] ?? $_SESSION['name'] ?? null);
} catch (Throwable $e) {
    $experience = null;
}
$experienceLines = is_array($experience) ? array_merge($experience['lines'], $profileLines) : $profileLines;

// KALRO picker advisory (seeded from ?kalro_crop=).
$kalroPick = (string)($_GET['kalro_crop'] ?? 'Maize');
$kalroAdvice = null;
foreach ($kalroByCrop[$kalroPick] ?? [] as $row) {
    $kalroAdvice = vayuma_se_window_fit($row, $zone, date('Y-m-d'));
    $kalroAdvice['variety'] = (string)$row['variety_name'];
    break;
}

require_once __DIR__ . '/includes/ui_simple.php';
?>
<link rel="stylesheet" href="assets/css/farm-log.css?v=1">
<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid" data-va-drawer-until="1023">
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <div class="va-main--content" style="min-width:0;">
      <header class="vy-workspace-bar">
        <div class="vy-workspace-bar__left">
          <h1 class="vy-workspace-bar__title"><?= $h($fdLang === 'sw' ? 'Kumbukumbu za Shamba' : 'Smart Farm Log') ?></h1>
          <p class="vy-card-sub"><?= $h($fdLang === 'sw' ? 'Andika kwa haraka — ratiba ya msimu inakufahamu' : 'Quick to log — your season path knows your farm') ?></p>
        </div>
      </header>

      <!-- personal strip (farmer-aware profile) -->
      <?php if ($experienceLines): ?>
      <section class="fl-strip" aria-label="<?= $h($fdLang === 'sw' ? 'Muhtasari wako' : 'Your profile') ?>">
        <?php foreach ($experienceLines as $line): ?>
          <p class="fl-strip__line"><?= $h($line) ?></p>
        <?php endforeach; ?>
      </section>
      <?php endif; ?>

      <!-- my crops: stage + KALRO window, one card each -->
      <?php if (!empty($experience['crops'])): ?>
      <section class="fl-croprow" aria-label="<?= $h($fdLang === 'sw' ? 'Mazao yangu' : 'My crops') ?>">
        <?php foreach ($experience['crops'] as $card): ?>
          <article class="fl-cropcard">
            <h3><?= $h($card['name']) ?><?= $card['variety'] !== '' ? ' <small>' . $h($card['variety']) . '</small>' : '' ?></h3>
            <?php if ($card['stage'] !== ''): ?>
              <p class="fl-cropcard__stage"><?= $h($card['stage']) ?><?= isset($card['progress']) ? ' · ' . (int)$card['progress'] . '%' : '' ?></p>
            <?php endif; ?>
            <?php if (!empty($card['window']) && ($card['window']['advice'] ?? '') !== ''): ?>
              <p class="fl-cropcard__window fl-advice--<?= $h((string)$card['window']['status']) ?>"><?= $h((string)$card['window']['advice']) ?></p>
            <?php endif; ?>
          </article>
        <?php endforeach; ?>
      </section>
      <?php endif; ?>

      <!-- long-season path -->
      <section class="fl-card" aria-label="<?= $h($fdLang === 'sw' ? 'Msimu wako' : 'Your season path') ?>">
        <h2 class="fl-card__title"><?= $h($fdLang === 'sw' ? 'Njia ya Msimu Mrefu' : 'Your Long-Season Path') ?></h2>
        <?php if ($path['milestones']): ?>
          <div class="fl-path">
            <div class="fl-path__bar"><span style="width: <?= (int)$path['progress'] ?>%"></span></div>
            <p class="fl-path__now"><?= $h($path['current']['label'] ?? 'Season start') ?> · <?= (int)$path['progress'] ?>%</p>
            <ol class="fl-path__list">
              <?php foreach ($path['milestones'] as $milestone): ?>
                <li class="<?= strtotime($milestone['date']) <= time() ? 'is-done' : '' ?>">
                  <strong><?= $h($milestone['label']) ?></strong><span><?= $h($milestone['date']) ?></span>
                </li>
              <?php endforeach; ?>
            </ol>
          </div>
        <?php else: ?>
          <p class="fl-hint"><?= $h($fdLang === 'sw' ? 'Ongeza tarehe ya kupanda kwenye shamba lako ili tuonyeshe njia ya msimu.' : 'Add a planting date to your farm crop and the season path appears here.') ?></p>
        <?php endif; ?>
      </section>

      <!-- smart prompts -->
      <?php if ($prompts): ?>
      <section class="fl-card" aria-label="<?= $h($fdLang === 'sw' ? 'Vitendo vinavyofuata' : 'Smart prompts') ?>">
        <h2 class="fl-card__title"><?= $h($fdLang === 'sw' ? 'Fanya Hivi Leo' : 'Do These Next') ?></h2>
        <div class="fl-prompts">
          <?php foreach ($prompts as [$score, $label, $type]): ?>
            <a class="fl-prompt" href="farm_log.php?type=<?= $h($type) ?>&farm_id=<?= $farmId ?>"><?= $h($label) ?></a>
          <?php endforeach; ?>
        </div>
      </section>
      <?php endif; ?>

      <!-- compact quick-log flows -->
      <section class="fl-card" id="fl-log" aria-label="<?= $h($fdLang === 'sw' ? 'Andika kumbukumbu' : 'Quick log') ?>">
        <h2 class="fl-card__title"><?= $h($fdLang === 'sw' ? 'Andika kwa Haraka' : 'Quick Log') ?></h2>
        <nav class="fl-tabs" aria-label="Log types">
          <?php foreach (['activity' => 'Activity', 'money' => 'Money', 'harvest' => 'Harvest', 'livestock' => 'Livestock', 'note' => 'Note'] as $key => $label): ?>
            <a class="fl-tab<?= $logType === $key || ($key === 'money' && ($logType === 'expense' || $logType === 'income')) ? ' is-active' : '' ?>" href="farm_log.php?type=<?= $key ?>&farm_id=<?= $farmId ?>#fl-log"><?= $h($label) ?></a>
          <?php endforeach; ?>
        </nav>
        <form method="post" action="farm_log.php?type=<?= $h($logType) ?>&farm_id=<?= $farmId ?>" class="fl-form">
          <input type="hidden" name="log_action" value="entry">
          <input type="hidden" name="farm_id" value="<?= $farmId ?>">
          <?= vayuma_csrf_field() ?>
          <?php $isMoney = ($logType === 'money' || $logType === 'expense' || $logType === 'income'); ?>
          <input type="hidden" name="entry_type" value="<?= $h($isMoney ? 'expense' : ($logType === 'harvest' ? 'harvest' : ($logType === 'livestock' ? 'livestock' : ($logType === 'note' ? 'note' : 'activity')))) ?>">
          <div class="fl-form__row">
            <label class="fl-field">
              <span><?= $h($fdLang === 'sw' ? 'Kichwa' : 'What did you do?') ?></span>
              <input type="text" name="title" maxlength="160" placeholder="<?= $h($isMoney ? 'e.g. Fertilizer top-dress' : ($logType === 'harvest' ? 'e.g. Maize harvest, plot A' : 'e.g. Weeding, plot B')) ?>">
            </label>
            <label class="fl-field">
              <span><?= $h($fdLang === 'sw' ? 'Tarehe' : 'Date') ?></span>
              <input type="date" name="happened_on" value="<?= date('Y-m-d') ?>">
            </label>
          </div>
          <?php if ($isMoney): ?>
          <div class="fl-form__row">
            <label class="fl-field">
              <span><?= $h($fdLang === 'sw' ? 'Aina' : 'Type') ?></span>
              <select name="entry_type">
                <option value="expense"><?= $h($fdLang === 'sw' ? 'Matumizi' : 'Expense') ?></option>
                <option value="income"><?= $h($fdLang === 'sw' ? 'Mapato' : 'Income') ?></option>
              </select>
            </label>
            <label class="fl-field">
              <span><?= $h($fdLang === 'sw' ? 'Kiasi (KES)' : 'Amount (KES)') ?></span>
              <input type="number" name="amount_kes" step="0.01" min="1" inputmode="decimal" placeholder="0" class="tnum">
            </label>
          </div>
          <div class="fl-chips" role="group" aria-label="Money category">
            <?php foreach (['seeds', 'fertilizer', 'chemicals', 'labour', 'transport', 'fuel', 'equipment', 'vet', 'feed', 'other'] as $cat): ?>
              <label class="fl-chip"><input type="radio" name="category" value="<?= $h($cat) ?>"<?= $cat === 'other' ? ' checked' : '' ?>> <?= $h(ucfirst($cat)) ?></label>
            <?php endforeach; ?>
          </div>
          <?php else: ?>
          <div class="fl-form__row">
            <label class="fl-field">
              <span><?= $h($fdLang === 'sw' ? 'Idadi' : 'Quantity') ?></span>
              <input type="number" name="quantity" step="0.01" inputmode="decimal" placeholder="0" class="tnum">
            </label>
            <label class="fl-field">
              <span><?= $h($fdLang === 'sw' ? 'Kipimo' : 'Unit') ?></span>
              <input type="text" name="unit" maxlength="24" placeholder="kg / acre / hrs">
            </label>
          </div>
          <?php endif; ?>
          <?php if ($crops): ?>
          <label class="fl-field">
            <span><?= $h($fdLang === 'sw' ? 'Mazao' : 'Crop') ?></span>
            <select name="crop_id">
              <option value=""><?= $h($fdLang === 'sw' ? '-- Shamba zima --' : '-- Whole farm --') ?></option>
              <?php foreach ($crops as $c): ?>
                <option value="<?= (int)($c['id'] ?? 0) ?>"><?= $h((string)($c['crop_name'] ?? $c['name'] ?? 'Crop')) ?><?= !empty($c['variety']) ? ' · ' . $h((string)$c['variety']) : '' ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <?php endif; ?>
          <label class="fl-field">
            <span><?= $h($fdLang === 'sw' ? 'Maelezo' : 'Notes') ?></span>
            <textarea name="notes" maxlength="2000" rows="2" placeholder="<?= $h($fdLang === 'sw' ? 'Hiari...' : 'Optional...') ?>"></textarea>
          </label>
          <button type="submit" class="vc-btn fl-submit" data-busy-label="Saving…"><?= $h($fdLang === 'sw' ? 'Hifadhi' : 'Save log') ?></button>
        </form>
      </section>

      <!-- KALRO crop picker with planting-window advice -->
      <section class="fl-card" aria-label="<?= $h($fdLang === 'sw' ? 'Mazao ya KALRO' : 'KALRO crop options') ?>">
        <h2 class="fl-card__title"><?= $h($fdLang === 'sw' ? 'Mazao kwa Ratiba ya KALRO' : 'Crops by KALRO Calendar') ?></h2>
        <form method="get" action="farm_log.php" class="fl-form__row">
          <input type="hidden" name="farm_id" value="<?= $farmId ?>">
          <label class="fl-field">
            <span><?= $h($fdLang === 'sw' ? 'Zao' : 'Crop') ?></span>
            <select name="kalro_crop">
              <?php foreach (array_keys($kalroByCrop) as $cropName): ?>
                <option value="<?= $h($cropName) ?>"<?= $kalroPick === $cropName ? ' selected' : '' ?>><?= $h($cropName) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <button type="submit" class="vc-btn vc-btn--ghost fl-submit"><?= $h($fdLang === 'sw' ? 'Angalia ratiba' : 'Check window') ?></button>
        </form>
        <?php if ($kalroAdvice): ?>
          <p class="fl-advice fl-advice--<?= $h($kalroAdvice['status']) ?>">
            <?= $h($kalroAdvice['advice']) ?>
            <?php if (!empty($kalroAdvice['variety'])): ?>
              <span class="fl-advice__variety"><?= $h($kalroPick) ?> · <?= $h($kalroAdvice['variety']) ?></span>
            <?php endif; ?>
          </p>
        <?php endif; ?>
      </section>

      <!-- spend analysis (data-analysis model) -->
      <section class="fl-card" aria-label="<?= $h($fdLang === 'sw' ? 'Uchambuzi wa matumizi' : 'Spend analysis') ?>">
        <h2 class="fl-card__title"><?= $h($fdLang === 'sw' ? 'Uchambuzi wa Fedha' : 'Spend Analysis') ?></h2>
        <div class="fl-stats">
          <div class="fl-stat"><span><?= $h($fdLang === 'sw' ? 'Jumla' : 'Total spent') ?></span><strong class="tnum">KES <?= number_format((float)$spend['total']) ?></strong></div>
          <div class="fl-stat"><span><?= $h($fdLang === 'sw' ? 'Kwa ekari' : 'Per acre') ?></span><strong class="tnum">KES <?= number_format((float)$spend['per_acre']) ?></strong></div>
          <div class="fl-stat"><span><?= $h($fdLang === 'sw' ? 'Wastani' : 'Average') ?></span><strong class="tnum">KES <?= number_format((float)($spend['mean'] ?? 0)) ?></strong></div>
        </div>
        <?php if (!empty($spend['breakdown'])): ?>
          <ul class="fl-breakdown">
            <?php foreach (array_slice($spend['breakdown'], 0, 5) as $row): ?>
              <li>
                <span><?= $h(ucfirst((string)$row['category'])) ?></span>
                <span class="fl-breakdown__bar"><span style="width: <?= (float)$row['share'] ?>%"></span></span>
                <span class="tnum"><?= (float)$row['share'] ?>%</span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <?php if (!empty($spend['anomalies'])): ?>
          <p class="fl-hint"><?= $h($fdLang === 'sw' ? 'Baadhi ya matumizi ni ya kawaida — angalia kwenye orodha.' : 'Some expenses look unusual versus your pattern — review them.') ?></p>
        <?php endif; ?>
        <a class="fl-prompt" href="farm_analysis.php<?= $farmId > 0 ? '?farm_id=' . $farmId : '' ?>"><?= $h($fdLang === 'sw' ? 'Uchambuzi kamili wa fedha →' : 'Full money analysis →') ?></a>
      </section>

      <!-- recent journal -->
      <section class="fl-card" aria-label="<?= $h($fdLang === 'sw' ? 'Kumbukumbu za karibuni' : 'Recent entries') ?>">
        <h2 class="fl-card__title"><?= $h($fdLang === 'sw' ? 'Kumbukumbu za Karibuni' : 'Recent Entries') ?></h2>
        <?php if (empty($summary['recent'])): ?>
          <p class="fl-hint"><?= $h($fdLang === 'sw' ? 'Bado hakuna kumbukumbu. Andika ya kwanza hapo juu!' : 'No entries yet — log your first one above.') ?></p>
        <?php else: ?>
          <ul class="fl-entries">
            <?php foreach ($summary['recent'] as $entry): ?>
              <li>
                <span class="fl-entry__type"><?= $h((string)($entry['entry_type'] ?? 'note')) ?></span>
                <span class="fl-entry__title"><?= $h((string)($entry['title'] ?? '')) ?></span>
                <?php if ($entry['amount_kes'] !== null): ?><span class="tnum">KES <?= number_format((float)$entry['amount_kes']) ?></span><?php endif; ?>
                <span class="fl-entry__date"><?= $h((string)($entry['happened_on'] ?? '')) ?></span>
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
