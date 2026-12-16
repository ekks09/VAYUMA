<?php
/**
 * VAYUMA — Smart Farm Log hub.
 *
 * One-tap Smart Farm Log: the four core farmer-log types are placed directly
 * under the header; money stays in the canonical expenses ledger. Season
 * guidance is available in a collapsed, accessible timeline below the form.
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
/* ---------- POST handlers: the compact smart flows ---------- */
$logType = (string)($_GET['type'] ?? 'activity');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' && in_array($logType, ['money', 'expense', 'income'], true)) {
    $ledgerUrl = 'expenses.php' . ($farmId > 0 ? '?farm=' . $farmId : '');
    header('Location: ' . $ledgerUrl, true, 302);
    exit;
}
if ($logType === 'input') $logType = 'activity';
if (!in_array($logType, ['activity', 'harvest', 'livestock', 'note'], true)) $logType = 'activity';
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
$pathCropName = (string)($pathCrop['crop_name'] ?? $pathCrop['name'] ?? '');
$stageKey = (string)($path['current']['key'] ?? 'planting');
$stageLabels = [
    'en' => ['land_prep' => 'Land preparation', 'planting' => 'Planting', 'emergence' => 'Emergence', 'topdress' => 'Top-dress window', 'flowering' => 'Flowering', 'grain_fill' => 'Grain fill', 'harvest' => 'Harvest'],
    'sw' => ['land_prep' => 'Maandalizi ya shamba', 'planting' => 'Kupanda', 'emergence' => 'Kuota', 'topdress' => 'Kuweka mbolea', 'flowering' => 'Kuchanua', 'grain_fill' => 'Kujaza punje', 'harvest' => 'Kuvuna'],
];
$seasonStageLabel = $stageLabels[$fdLang][$stageKey] ?? ($path['current']['label'] ?? ($fdLang === 'sw' ? 'Kupanda' : 'Planting'));

require_once __DIR__ . '/includes/ui_simple.php';
?>
<link rel="stylesheet" href="assets/css/farm-log.css?v=2">
<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid" data-va-drawer-until="1023">
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <div class="va-main--content" style="min-width:0;">
      <header class="vy-workspace-bar">
        <div class="vy-workspace-bar__left">
          <h1 class="vy-workspace-bar__title"><?= $h($fdLang === 'sw' ? 'Kumbukumbu za Shamba' : 'Smart Farm Log') ?></h1>
          <p class="vy-card-sub"><?= $h($fdLang === 'sw' ? 'Andika kwa haraka — ratiba ya msimu inakufahamu' : 'Quick to log — your season path knows your farm') ?></p>
        </div>
        <a class="fl-back-link" href="<?= $h($dashboardLink) ?>"><span aria-hidden="true">←</span> <?= $h($fdLang === 'sw' ? 'Rudi kwenye moduli' : 'Back to modules') ?></a>
      </header>

      <!-- compact quick-log flows -->
      <section class="fl-card" id="fl-log" aria-label="<?= $h($fdLang === 'sw' ? 'Andika kumbukumbu' : 'Quick log') ?>">
        <h2 class="fl-card__title"><?= $h($fdLang === 'sw' ? 'Andika kwa Haraka' : 'Quick Log') ?></h2>
        <nav class="fl-tabs" aria-label="<?= $h($fdLang === 'sw' ? 'Aina za kumbukumbu' : 'Log types') ?>">
          <?php $logLabels = $fdLang === 'sw' ? ['activity' => 'Shughuli', 'harvest' => 'Mavuno', 'livestock' => 'Mifugo', 'note' => 'Dokezo'] : ['activity' => 'Activity', 'harvest' => 'Harvest', 'livestock' => 'Livestock', 'note' => 'Note']; ?>
          <?php foreach ($logLabels as $key => $label): ?>
            <a class="fl-tab<?= $logType === $key ? ' is-active' : '' ?>" href="farm_log.php?type=<?= $key ?>&farm_id=<?= $farmId ?>#fl-log"<?= $logType === $key ? ' aria-current="page"' : '' ?>><?= $h($label) ?></a>
          <?php endforeach; ?>
        </nav>
        <form method="post" action="farm_log.php?type=<?= $h($logType) ?>&farm_id=<?= $farmId ?>" class="fl-form">
          <input type="hidden" name="log_action" value="entry">
          <input type="hidden" name="farm_id" value="<?= $farmId ?>">
          <?= vayuma_csrf_field() ?>
          <input type="hidden" name="entry_type" value="<?= $h($logType) ?>">
          <div class="fl-form__row">
            <label class="fl-field">
              <span><?= $h($fdLang === 'sw' ? 'Umefanya nini?' : 'What did you do?') ?></span>
              <input type="text" name="title" maxlength="160" placeholder="<?= $h($logType === 'harvest' ? ($fdLang === 'sw' ? 'mf. Kuvuna mahindi, shamba A' : 'e.g. Maize harvest, plot A') : ($logType === 'livestock' ? ($fdLang === 'sw' ? 'mf. Chanjo ya mbuzi' : 'e.g. Goat vaccination') : ($logType === 'note' ? ($fdLang === 'sw' ? 'mf. Mvua ya asubuhi' : 'e.g. Morning rain') : ($fdLang === 'sw' ? 'mf. Kupalilia, shamba B' : 'e.g. Weeding, plot B')))) ?>">
            </label>
            <label class="fl-field">
              <span><?= $h($fdLang === 'sw' ? 'Tarehe' : 'Date') ?></span>
              <input type="date" name="happened_on" value="<?= date('Y-m-d') ?>">
            </label>
          </div>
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


      <!-- compact, collapsed season path -->
      <details class="fl-season fl-card">
        <summary class="fl-season__summary">
          <span class="fl-season__status">
            <?php if ($path['milestones']): ?>
              <strong><?= $h($pathCropName !== '' ? $pathCropName : ($fdLang === 'sw' ? 'Zao' : 'Crop')) ?> · <?= $h($seasonStageLabel) ?> (<?= (int)$path['progress'] ?>%)</strong>
              <small><?= $h($fdLang === 'sw' ? 'Gusa kuona hatua 7 za msimu' : 'Tap to view 7-stage timeline') ?></small>
            <?php else: ?>
              <strong><?= $h($fdLang === 'sw' ? 'Njia ya msimu' : 'Season path') ?></strong>
              <small><?= $h($fdLang === 'sw' ? 'Ongeza tarehe ya kupanda ili kuona hatua za msimu' : 'Add a crop planting date to see its timeline') ?></small>
            <?php endif; ?>
          </span>
          <span class="fl-season__chevron" aria-hidden="true">⌄</span>
        </summary>
        <div class="fl-season__details">
          <?php if ($path['milestones']): ?>
            <div class="fl-path__bar" role="progressbar" aria-label="<?= $h($fdLang === 'sw' ? 'Maendeleo ya msimu' : 'Season progress') ?>" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int)$path['progress'] ?>"><span style="width: <?= (int)$path['progress'] ?>%"></span></div>
            <ol class="fl-path__list">
              <?php foreach ($path['milestones'] as $milestone): ?>
                <li class="<?= strtotime($milestone['date']) <= time() ? 'is-done' : '' ?>">
                  <strong><?= $h($fdLang === 'sw' ? ($stageLabels['sw'][$milestone['key']] ?? $milestone['label']) : $milestone['label']) ?></strong><span><?= $h($milestone['date']) ?></span>
                </li>
              <?php endforeach; ?>
            </ol>
          <?php else: ?>
            <p class="fl-hint"><?= $h($fdLang === 'sw' ? 'Ongeza tarehe ya kupanda kwenye zao lako ili tuonyeshe hatua saba za msimu.' : 'Add a planting date to a crop in Crops to see its seven-stage season path here.') ?></p>
          <?php endif; ?>
        </div>
      </details>

      <!-- smart prompts -->
      <?php if ($prompts): ?>
      <section class="fl-card" aria-label="<?= $h($fdLang === 'sw' ? 'Vitendo vinavyofuata' : 'Smart prompts') ?>">
        <h2 class="fl-card__title"><?= $h($fdLang === 'sw' ? 'Fanya Hivi Leo' : 'Do These Next') ?></h2>
        <div class="fl-prompts">
          <?php foreach ($prompts as [$score, $label, $type]): ?>
            <?php
              $promptSw = [
                  'Log planting activity for this season' => 'Rekodi upandaji wa msimu huu',
                  'Log fertilizer / top-dress application' => 'Rekodi uwekaji wa mbolea',
                  'Add a scouting note (pests, disease, rainfall)' => 'Andika kuhusu wadudu, magonjwa au mvua',
                  'Log your harvest' => 'Rekodi mavuno yako',
                  'Start your season log with today\'s activity' => 'Anza kumbukumbu ya msimu kwa shughuli ya leo',
              ];
              $promptText = $fdLang === 'sw' ? ($promptSw[$label] ?? $label) : $label;
              $promptType = $type === 'input' ? 'activity' : $type;
            ?>
            <a class="fl-prompt" href="farm_log.php?type=<?= $h($promptType) ?>&farm_id=<?= $farmId ?>"><?= $h($promptText) ?></a>
          <?php endforeach; ?>
        </div>
      </section>
      <?php endif; ?>

      <!-- compact money summary; all entry flows continue in the main ledger -->
      <a class="fl-money-summary" href="expenses.php<?= $farmId > 0 ? '?farm=' . $farmId : '' ?>">
        <span><?= $h($fdLang === 'sw' ? 'Fedha na matumizi' : 'Money & expenses') ?></span>
        <strong><?= $h($fdLang === 'sw' ? 'Fungua leja' : 'Open ledger') ?> <span aria-hidden="true">→</span></strong>
      </a>

      <!-- recent journal -->
      <section class="fl-card" aria-label="<?= $h($fdLang === 'sw' ? 'Kumbukumbu za karibuni' : 'Recent entries') ?>">
        <h2 class="fl-card__title"><?= $h($fdLang === 'sw' ? 'Kumbukumbu za Karibuni' : 'Recent Entries') ?></h2>
        <?php if (empty($summary['recent'])): ?>
          <p class="fl-hint"><?= $h($fdLang === 'sw' ? 'Bado hakuna kumbukumbu. Andika ya kwanza hapo juu!' : 'No entries yet — log your first one above.') ?></p>
        <?php else: ?>
          <ul class="fl-entries">
            <?php foreach ($summary['recent'] as $entry): ?>
              <?php
                $entryType = (string)($entry['entry_type'] ?? 'note');
                $entryTypes = $fdLang === 'sw'
                    ? ['activity' => 'Shughuli', 'input' => 'Ingizo la shamba', 'harvest' => 'Mavuno', 'livestock' => 'Mifugo', 'note' => 'Dokezo']
                    : ['activity' => 'Activity', 'input' => 'Farm input', 'harvest' => 'Harvest', 'livestock' => 'Livestock', 'note' => 'Note'];
                $entryTitle = trim((string)($entry['title'] ?? ''));
                if ($entryTitle === '') $entryTitle = $entryTypes[$entryType] ?? ($fdLang === 'sw' ? 'Kumbukumbu' : 'Farm entry');
                $entryDate = (string)($entry['happened_on'] ?? '');
              ?>
              <li>
                <span class="fl-entry__type"><?= $h($entryTypes[$entryType] ?? ($fdLang === 'sw' ? 'Kumbukumbu' : 'Farm log')) ?></span>
                <span class="fl-entry__title" title="<?= $h($entryTitle) ?>"><?= $h($entryTitle) ?></span>
                <time class="fl-entry__date" datetime="<?= $h($entryDate) ?>"><?= $h($entryDate) ?></time>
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
