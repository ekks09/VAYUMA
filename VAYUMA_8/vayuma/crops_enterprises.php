<?php
/**
 * VAYUMA — Crops & Enterprises (farmer workspace, Step 2).
 * Real records from farm_crops, always associated with an owned farm.
 * Add (controlled catalogue), remove, set primary — validated server-side with
 * duplicate prevention. Season data (variety, acreage, harvest window,
 * targets, harvest log) is recorded by the farmer — never invented.
 */
session_start();
require_once __DIR__ . '/includes/language.php';
$simpleShellOnly = true;
$showSidebarMenu = true;
$dashboardShell = true;
$showNav = false;
$mobileNav = true;
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/setup_progress.php';
require_once __DIR__ . '/subscription_guard.php';
require_once __DIR__ . '/includes/subscription_banner.php';
require_once __DIR__ . '/includes/farm_setup_catalogue.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/farm_workspace.php';
require_once __DIR__ . '/lib/farm_season.php';
require_once __DIR__ . '/lib/farmer_hub_intelligence.php';
require_once __DIR__ . '/lib/crop_stage_service.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: login.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'farmer') { header('Location: dashboard.php'); exit; }

$userId = (int)$_SESSION['user_id'];
$activePage = basename($_SERVER['PHP_SELF']);
$navLinks = [
    'Overview' => 'farmer_dashboard.php',
    'My Farms' => 'my_farms.php',
    'Farm Calendar' => 'calendar.php',
    'Crops & Livestock' => 'crops_enterprises.php',
    'Farm Profile' => 'farm.php',
    'Agricultural Services' => 'services.php',
    'Help & Support' => 'help_support.php',
    'Profile & Settings' => 'profile.php?return_to=crops_enterprises.php',
];

$farms = vayuma_farmer_farms($conn, $userId);
$dbFailed = $farms === null;
$farms = $farms ?? [];

/* Selected farm: ?farm_id= must be owned; otherwise the account's active/first farm. */
$farmId = (int)($_GET['farm_id'] ?? 0);
$ownedIds = array_map(static fn($f) => (int)$f['id'], $farms);
if ($farmId < 1 || !in_array($farmId, $ownedIds, true)) {
    try {
        $stmt = $conn->prepare('SELECT active_farm_id FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('i', $userId); $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
            $hint = (int)($row['active_farm_id'] ?? 0);
            if ($hint > 0 && in_array($hint, $ownedIds, true)) $farmId = $hint;
        }
    } catch (Throwable $e) { /* fall through */ }
    if ($farmId < 1 || !in_array($farmId, $ownedIds, true)) $farmId = $ownedIds[0] ?? 0;
}
$selectedFarm = null;
foreach ($farms as $f) if ((int)$f['id'] === $farmId) $selectedFarm = $f;

vayuma_season_ensure_crop_columns($conn);
$crops = $farmId > 0 ? vayuma_farm_crops($conn, $farmId) : [];
$harvestTotals = $farmId > 0 ? vayuma_harvest_totals($conn, $userId, $farmId) : [];
$harvestLogs = $farmId > 0 ? vayuma_harvest_list($conn, $userId, $farmId) : [];
/* Stage overlay: current_stage arrives with the stage migration — merged
   best-effort so cards simply omit the pill when the column is absent. */
try {
    $stageStmt = $conn->prepare('SELECT id, current_stage FROM farm_crops WHERE farm_id = ?');
    if ($stageStmt) {
        $stageStmt->bind_param('i', $farmId);
        if ($stageStmt->execute()) {
            $stageRes = $stageStmt->get_result();
            $stageMap = [];
            while ($stageRow = $stageRes->fetch_assoc()) $stageMap[(int)$stageRow['id']] = $stageRow['current_stage'];
            foreach ($crops as $ci => $cv) {
                if (isset($stageMap[(int)$cv['id']])) $crops[$ci]['current_stage'] = $stageMap[(int)$cv['id']];
            }
        }
        $stageStmt->close();
    }
} catch (Throwable $e) { /* stage column not migrated yet */ }
$flash = (string)($_SESSION['crops_flash'] ?? ''); unset($_SESSION['crops_flash']);
$cropErrors = $_SESSION['crops_errors'] ?? []; unset($_SESSION['crops_errors']);
$cropOld = $_SESSION['crops_old'] ?? []; unset($_SESSION['crops_old']);
if (!is_array($cropErrors)) $cropErrors = [];
if (!is_array($cropOld)) $cropOld = [];
$saved = isset($_GET['saved']);
/* After a crop with a planting/establishment date is saved, its calendar is
   generated automatically; offer the one-tap way there (owned farm only). */
$cropsNext = $_SESSION['crops_next'] ?? null; unset($_SESSION['crops_next']);
$cropsNextUrl = null;
if (is_array($cropsNext) && in_array((int)($cropsNext['farm_id'] ?? 0), $ownedIds, true) && (int)($cropsNext['crop_id'] ?? 0) > 0) {
    $cropsNextUrl = !empty($cropsNext['planned'])
        ? 'calendar.php?' . http_build_query(['view' => 'agenda', 'farm' => (int)$cropsNext['farm_id'], 'crop' => (int)$cropsNext['crop_id']])
        : 'calendar.php?' . http_build_query(['farm' => (int)$cropsNext['farm_id'], 'focus' => 'plan']) . '#fc-enterprises-h';
}

/* Catalogue grouped for the picker */
$catalogue = vayuma_crop_catalogue();
$seasonal = []; $perennial = []; $livestock = [];
foreach ($catalogue as $name => [$cat, $pt]) {
    if ($cat === 'livestock') $livestock[] = $name;
    elseif ($pt === 'perennial') $perennial[] = $name;
    else $seasonal[] = $name;
}
$cropMapJs = json_encode(array_map(static fn($m) => ['c' => $m[0], 'p' => $m[1]], $catalogue), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$oldCropName = (string)($cropOld['crop_name'] ?? '');

require_once __DIR__ . '/includes/ui_simple.php';
?>

<main class="va-page-main fw-crops-page" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php if ($userId > 0): ?>
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <?php endif; ?>

    <div class="va-main--content" style="min-width:0;">
      <link rel="stylesheet" href="frontend/css/farm-workspace.css?v=4">
      <link rel="stylesheet" href="frontend/css/farm-calendar.css?v=4">
      <link rel="stylesheet" href="frontend/css/crops-enterprises.css?v=4">

      <?php /* No in-content subnav: the sidebar + mobile dock already link every workspace section. */ ?>

      <?php if ($flash !== ''): ?><div class="fw-savednote" role="status"><?= htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
      <?php if ($cropsNextUrl !== null): ?>
        <p class="fw-nextstep" data-crops-next><a class="va-btn va-btn--primary va-btn--sm" href="<?= htmlspecialchars($cropsNextUrl, ENT_QUOTES, 'UTF-8') ?>"><?= !empty($cropsNext['planned']) ? 'Open your calendar' : 'Plan activities in the calendar' ?> <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a></p>
      <?php endif; ?>
      <?php if ($saved && $flash === ''): ?><div class="fw-savednote" role="status">Saved to your account ✓</div><?php endif; ?>

      <header class="fw-header va-mb-4">
        <h1 class="fw-greet">Crops &amp; Livestock</h1>
        <?= vayuma_setup_strip_for_page($conn, $userId, (int)($farmId ?? 0), null) ?>
        <p class="fw-greet-sub">What each of your farms grows or keeps. The main crop or livestock drives your farm's recommendations and completeness.</p>
      </header>

      <?php if ($dbFailed): ?>
        <div class="fw-errorbox" role="alert">We could not load your crops and livestock right now. Check your connection and <a href="crops_enterprises.php" style="color:inherit;">refresh</a>.</div>
      <?php elseif (!$farms): ?>
        <div class="fw-empty">
          <h3>No farms yet</h3>
          <p>Crops and livestock are recorded per farm. Register a farm first, then add what you grow or keep on it.</p>
          <ul class="fw-unlocks">
            <li>Stage-based tasks and spray windows timed to each crop's growth</li>
            <li>Harvest readiness and yield tracking against your target</li>
            <li>Better buyer matching when you list produce from a tracked crop or livestock</li>
          </ul>
          <a class="va-btn va-btn--primary" href="farm_setup.php?step=identity&start=1">Register your first farm <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
        </div>
      <?php else: ?>
        <div class="fw-headerrow va-mb-4">
          <form method="GET" action="crops_enterprises.php" class="fw-farmselect">
            <label for="fwFarmSelect">Farm</label>
            <select id="fwFarmSelect" name="farm_id" data-base="crops_enterprises.php">
              <?php foreach ($farms as $f): ?>
              <option value="<?= (int)$f['id'] ?>" <?= (int)$f['id'] === $farmId ? 'selected' : '' ?>><?= htmlspecialchars((string)$f['farm_name'], ENT_QUOTES, 'UTF-8') ?></option>
              <?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="va-btn va-btn--outline va-btn--sm">Switch</button></noscript>
          </form>
          <?php if ($selectedFarm && $selectedFarm['county_name']): ?>
            <span class="fw-tag <?= ($selectedFarm['location_source'] ?? '') === 'manual' ? 'fw-tag--manual' : 'fw-tag--verified' ?>">
              <?= htmlspecialchars((string)$selectedFarm['county_name'], ENT_QUOTES, 'UTF-8') ?><?= ($selectedFarm['location_source'] ?? '') === 'manual' ? ' (manual entry)' : '' ?>
            </span>
          <?php endif; ?>
        </div>

        <?php if (!$crops): ?>
          <div class="fw-empty va-mb-4">
            <h3>No crops or livestock recorded on <?= htmlspecialchars((string)($selectedFarm['farm_name'] ?? 'this farm'), ENT_QUOTES, 'UTF-8') ?></h3>
            <p>Add your main crop or livestock below — it takes under a minute and improves the guidance you receive.</p>
            <ul class="fw-unlocks">
              <li>Stage-based tasks and spray windows timed to each crop's growth</li>
              <li>Harvest readiness and yield tracking against your target</li>
              <li>Better buyer matching when you list produce from a tracked crop or livestock</li>
            </ul>
          </div>
        <?php else: ?>
        <section class="fw-section fw-recovery" data-recovery aria-labelledby="fwRecoveryTitle" hidden>
          <div class="fw-section--head">
            <div><h2 id="fwRecoveryTitle">Saved changes need attention</h2><p class="fw-recovery__count" data-recovery-count></p></div>
          </div>
          <p class="fw-recovery__intro">These stage changes were saved on this device but were not applied as entered. Nothing is applied again until you confirm it.</p>
          <ul class="fw-recovery__list" data-recovery-list></ul>
        </section>
        <section class="fw-section">
          <div class="fw-section--head">
            <div><h2>On <?= htmlspecialchars((string)($selectedFarm['farm_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?> (<?= count($crops) ?>)</h2></div>
            <a class="fw-more" href="farm.php?id=<?= $farmId ?>">View farm <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
          </div>
          <div class="fw-entlist">
            <?php foreach ($crops as $c): ?>
            <?php
              $entLife = vayuma_fh_lifecycle($c, date('Y-m-d'));
              $entCropName = (string)($c['crop_name'] ?? '');
              $entIsLivestock = (string)($c['crop_category'] ?? '') === 'livestock';
              $entLivestockStages = ['Young', 'Growing', 'Producing', 'Sold / completed'];
              /* Crops: all 8 lifecycle stages, the same stage the Intelligence Engine uses. */
              $entCropStages = vayuma_fh_stages();
              $entStageNames = array_map(static fn(array $st): string => vayuma_fh_tr((string)$st['label_key']), $entCropStages);
              $entRawStage = (string)($c['current_stage'] ?? '');
              $entStageIndex = $entIsLivestock
                  ? (match ($entRawStage) { 'young' => 0, 'growing' => 1, 'producing' => 2, 'sold_closed' => 3, default => 0 })
                  : ($entLife['index'] ?? null);
              $entShownStages = $entIsLivestock ? $entLivestockStages : $entStageNames;
              $entStageKeys = $entIsLivestock ? ['young', 'growing', 'producing', 'sold_closed'] : array_column($entCropStages, 'key');
              $entIdx = $entStageIndex ?? -1;
              $entIcon = vayuma_enterprise_icon($entCropName, (string)($c['crop_category'] ?? 'crop'));
              if (strtolower(trim($entCropName)) === 'maize') $entIcon = 'crops';
            ?>
            <?php
              $entId = (int)$c['id'];
              $entTitle = htmlspecialchars($entCropName, ENT_QUOTES, 'UTF-8');
              $entCurrentLabel = $entIdx >= 0 ? $entShownStages[$entIdx] : '';
              $entNextLabel = $entIdx >= count($entShownStages) - 1 ? '' : $entShownStages[$entIdx + 1];
              $entPrevKey = $entIdx > 0 ? $entStageKeys[$entIdx - 1] : '';
              $entTargetKey = $entIdx < count($entStageKeys) - 1 ? $entStageKeys[$entIdx + 1] : '';
              $seasonBits = [];
              if (!empty($c['harvest_start'])) $seasonBits[] = 'Harvest ' . (string)$c['harvest_start'] . (!empty($c['harvest_end']) ? ' to ' . (string)$c['harvest_end'] : '');
              if (!empty($c['target_yield'])) $seasonBits[] = 'Target ' . rtrim(rtrim((string)(float)$c['target_yield'], '0'), '.') . ' ' . (string)($c['target_yield_unit'] ?? '');
              $targetQty = !empty($c['target_yield']) ? (float)$c['target_yield'] : 0.0;
              $targetUnit = (string)($c['target_yield_unit'] ?? '');
              $harvestedQty = ($targetQty > 0 && $targetUnit !== '') ? (float)($harvestTotals[$entId][$targetUnit] ?? 0) : 0.0;
              $entHarvestRows = array_slice(array_values(array_filter($harvestLogs, static fn($row) => (int)($row['crop_id'] ?? 0) === $entId)), 0, 3);
            ?>
            <article class="fw-ent" data-crop-card data-stored-stage="<?= htmlspecialchars((string)($c['current_stage'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" data-locked="<?= !empty($c['stage_locked_at']) ? '1' : '0' ?>" data-crop-id="<?= $entId ?>" data-crop-name="<?= $entTitle ?>" data-stage-index="<?= $entStageIndex ?>" data-stage-count="<?= count($entShownStages) ?>" data-stage-keys="<?= htmlspecialchars(json_encode($entStageKeys), ENT_QUOTES, 'UTF-8') ?>" data-stage-labels="<?= htmlspecialchars(json_encode($entShownStages, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>">
              <div class="fw-ent__top">
                <span class="fw-ent--icon"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261218#va-icon-<?= htmlspecialchars($entIcon, ENT_QUOTES, 'UTF-8') ?>"/></svg></span>
                <div class="fw-ent__identity">
                  <div class="fw-ent__title"><strong><?= $entTitle ?></strong><?php if ((int)$c['is_primary'] === 1): ?><span class="fw-tag">Main crop</span><?php endif; ?></div>
                  <span class="fw-ent__meta"><?= !empty($c['planting_date']) ? 'Planted ' . htmlspecialchars(date('j M Y', strtotime((string)$c['planting_date'])), ENT_QUOTES, 'UTF-8') : ($entIsLivestock ? 'Livestock' : 'Crop') ?> · <?= htmlspecialchars($entIsLivestock ? 'Livestock' : ($c['production_type'] === 'perennial' ? 'Perennial' : 'Seasonal'), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <button type="button" class="fw-ent-menu__btn" data-sheet-open="crop-options-<?= $entId ?>" aria-label="More actions for <?= $entTitle ?>">•••</button>
              </div>
              <?php if ($entStageIndex !== null): ?>
              <div class="fw-growth" style="--stage-count:<?= count($entShownStages) ?>" aria-label="<?= htmlspecialchars($entCurrentLabel, ENT_QUOTES, 'UTF-8') ?>, stage <?= $entStageIndex + 1 ?> of <?= count($entShownStages) ?>">
                <div class="fw-growth__head"><strong>Stage <?= $entStageIndex + 1 ?>: <span data-stage-current><?= htmlspecialchars($entCurrentLabel, ENT_QUOTES, 'UTF-8') ?></span></strong><span data-stage-count>Step <?= $entStageIndex + 1 ?> of <?= count($entShownStages) ?></span></div>
                <div class="fw-growth__track" aria-hidden="true"><?php for ($entStep = 0; $entStep < count($entShownStages); $entStep++): ?><i class="<?= $entStep < $entStageIndex ? 'is-done' : ($entStep === $entStageIndex ? 'is-active' : '') ?>"></i><?php endfor; ?></div>
                <div class="fw-growth__labels" aria-hidden="true"><?php foreach ($entShownStages as $entStep => $entLabel): ?><span class="<?= $entStep === $entStageIndex ? 'is-active' : '' ?>"><?= htmlspecialchars($entLabel === 'Ready to harvest' ? 'Harvest' : $entLabel, ENT_QUOTES, 'UTF-8') ?></span><?php endforeach; ?></div>
              </div>
              <?php endif; ?>
              <?php if ($seasonBits): ?><p class="fw-ent__season"><?= htmlspecialchars(implode(' · ', $seasonBits), ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
              <?php if ($targetQty > 0 && $harvestedQty > 0): $entPct = min(100, (int)round($harvestedQty / $targetQty * 100)); ?><div class="fw-ent__harvest-progress"><span style="width:<?= $entPct ?>%"></span></div><p class="fw-ent__season">Harvested <?= htmlspecialchars(rtrim(rtrim((string)$harvestedQty, '0'), '.'), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars($targetUnit, ENT_QUOTES, 'UTF-8') ?> of <?= htmlspecialchars(rtrim(rtrim((string)$targetQty, '0'), '.'), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars($targetUnit, ENT_QUOTES, 'UTF-8') ?> (<?= $entPct ?>%)</p><?php endif; ?>
              <div class="fw-ent__actions">
                <form method="post" action="auth/update_farm_crops.php" data-stage-form data-stage-direction="back" data-offline-queue="update_farm_crops">
                  <?= vayuma_csrf_field() ?><input type="hidden" name="action" value="set_stage"><input type="hidden" name="farm_id" value="<?= $farmId ?>"><input type="hidden" name="crop_id" value="<?= $entId ?>"><input type="hidden" name="expected_stage" value="<?= htmlspecialchars((string)($c['current_stage'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="stage" value="<?= htmlspecialchars($entPrevKey, ENT_QUOTES, 'UTF-8') ?>">
                  <button type="submit" class="fw-stage-back" <?= ($entPrevKey === '' || !empty($c['stage_locked_at'])) ? 'disabled aria-disabled="true"' : '' ?> aria-label="Move <?= $entTitle ?> to the previous stage">←</button>
                </form>
                <form method="post" action="auth/update_farm_crops.php" data-stage-form data-stage-direction="next" data-offline-queue="update_farm_crops">
                  <?= vayuma_csrf_field() ?><input type="hidden" name="action" value="set_stage"><input type="hidden" name="farm_id" value="<?= $farmId ?>"><input type="hidden" name="crop_id" value="<?= $entId ?>"><input type="hidden" name="expected_stage" value="<?= htmlspecialchars((string)($c['current_stage'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="stage" value="<?= htmlspecialchars($entTargetKey, ENT_QUOTES, 'UTF-8') ?>">
                  <button type="submit" class="fw-stage-next" <?= ($entTargetKey === '' || !empty($c['stage_locked_at'])) ? 'disabled aria-disabled="true"' : '' ?> data-stage-next>Next</button>
                </form>
                <button type="button" class="fw-harvest-open" data-sheet-open="harvest-<?= $entId ?>">Log harvest</button>
              </div>
            </article>
            <dialog class="fw-sheet" id="harvest-<?= $entId ?>" aria-labelledby="harvest-title-<?= $entId ?>">
              <div class="fw-sheet__head"><h2 id="harvest-title-<?= $entId ?>">Log harvest — <?= $entTitle ?></h2><button type="button" class="fw-sheet__close" data-sheet-close aria-label="Close">×</button></div>
              <form method="POST" action="auth/log_harvest.php" data-offline-queue="log_harvest" class="fw-sheet__form">
                <?= vayuma_csrf_field() ?><input type="hidden" name="farm_id" value="<?= $farmId ?>"><input type="hidden" name="crop_id" value="<?= $entId ?>">
                <div class="fw-sheet__row"><label>Quantity *<input type="number" name="quantity" step="0.01" min="0.01" required placeholder="e.g. 12"></label><label>Unit *<select name="quantity_unit" required><option value="">Choose unit</option><?php foreach (vayuma_season_units() as $u): ?><option value="<?= htmlspecialchars($u, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($u, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label></div>
                <label>Harvest date *<input type="date" name="harvest_date" value="<?= date('Y-m-d') ?>" required></label>
                <button type="submit" class="fw-sheet__submit">Save harvest</button>
              </form>
            </dialog>
            <dialog class="fw-sheet" id="crop-options-<?= $entId ?>" aria-labelledby="crop-options-title-<?= $entId ?>">
              <div class="fw-sheet__head"><h2 id="crop-options-title-<?= $entId ?>"><?= $entTitle ?> options</h2><button type="button" class="fw-sheet__close" data-sheet-close aria-label="Close">×</button></div>
              <div class="fw-sheet__actions">
                <?php if ($entStageIndex > 0): ?><form method="post" action="auth/update_farm_crops.php" data-stage-form data-stage-direction="back" data-crop-card-id="<?= $entId ?>" data-offline-queue="update_farm_crops"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="set_stage"><input type="hidden" name="farm_id" value="<?= $farmId ?>"><input type="hidden" name="crop_id" value="<?= $entId ?>"><input type="hidden" name="expected_stage" value="<?= htmlspecialchars((string)($c['current_stage'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="stage" value="<?= htmlspecialchars($entPrevKey, ENT_QUOTES, 'UTF-8') ?>"><button type="submit">← Go back to previous stage</button></form><?php endif; ?>
                <?php if (!$entIsLivestock): ?><form method="post" action="auth/update_farm_crops.php" data-offline-queue="update_farm_crops" class="fw-sheet__inline-form"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="anchor"><input type="hidden" name="farm_id" value="<?= $farmId ?>"><input type="hidden" name="crop_id" value="<?= $entId ?>"><label><?= $c['production_type'] === 'perennial' ? 'Establishment date' : 'Planting date' ?><input type="date" name="anchor_date" value="<?= htmlspecialchars((string)($c['production_type'] === 'perennial' ? ($c['establishment_date'] ?? '') : ($c['planting_date'] ?? '')), ENT_QUOTES, 'UTF-8') ?>" required></label><button type="submit">Save date</button></form>
                <form method="post" action="auth/update_farm_crops.php" data-offline-queue="update_farm_crops" class="fw-sheet__inline-form"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="update_season"><input type="hidden" name="farm_id" value="<?= $farmId ?>"><input type="hidden" name="crop_id" value="<?= $entId ?>"><label>Variety (optional)<input type="text" name="variety" maxlength="120" value="<?= htmlspecialchars((string)($c['variety'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="e.g. H614"></label><label>Farm area in acres (optional)<input type="number" name="acreage" min="0" step="0.01" value="<?= htmlspecialchars((string)($c['acreage'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></label><div class="fw-sheet__row"><label>Harvest from<input type="date" name="harvest_start" value="<?= htmlspecialchars((string)($c['harvest_start'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></label><label>Harvest until<input type="date" name="harvest_end" value="<?= htmlspecialchars((string)($c['harvest_end'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></label></div><div class="fw-sheet__row"><label>Target yield<input type="number" name="target_yield" min="0" step="0.01" value="<?= htmlspecialchars((string)($c['target_yield'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></label><label>Yield unit<select name="target_yield_unit"><option value="">Choose</option><?php foreach (vayuma_season_units() as $u): ?><option value="<?= htmlspecialchars($u, ENT_QUOTES, 'UTF-8') ?>" <?= ($c['target_yield_unit'] ?? '') === $u ? 'selected' : '' ?>><?= htmlspecialchars($u, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label></div><button type="submit">Save season details</button></form><?php endif; ?>
                <?php if ((int)$c['is_primary'] !== 1): ?><form method="post" action="auth/update_farm_crops.php" data-offline-queue="update_farm_crops"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="set_primary"><input type="hidden" name="farm_id" value="<?= $farmId ?>"><input type="hidden" name="crop_id" value="<?= $entId ?>"><button type="submit">☆ Set as main crop</button></form><?php endif; ?>
                <?php if (!$entIsLivestock):
                  /* 8-stage selection: save & lock. A saved stage is the lock the Intelligence Engine follows. */
                  $stageLocked = !empty($entLife['manual']);
                  $stageSince = '';
                  if ($stageLocked && !empty($c['stage_updated_at'])) {
                      $stageTs = strtotime((string)$c['stage_updated_at']);
                      if ($stageTs) $stageSince = date('j M Y', $stageTs);
                  }
                  $stageNowKey = $entIdx >= 0 && isset($entStageKeys[$entIdx]) ? $entStageKeys[$entIdx] : '';
                  $cropLocked = !empty($c['stage_locked_at']);
                ?>
                <div class="fw-stage" data-stage-panel>
                  <p class="fw-stage__status">
                    <?php if ($cropLocked): ?>
                      🔒 Locked at <strong><?= htmlspecialchars($entCurrentLabel, ENT_QUOTES, 'UTF-8') ?></strong><?= $stageSince !== '' ? ' · saved ' . htmlspecialchars($stageSince, ENT_QUOTES, 'UTF-8') : '' ?>
                    <?php elseif ($stageLocked): ?>
                      Saved at <strong><?= htmlspecialchars($entCurrentLabel, ENT_QUOTES, 'UTF-8') ?></strong><?= $stageSince !== '' ? ' · saved ' . htmlspecialchars($stageSince, ENT_QUOTES, 'UTF-8') : '' ?>
                    <?php elseif ($stageNowKey !== ''): ?>
                      Following planting dates: <strong><?= htmlspecialchars($entCurrentLabel, ENT_QUOTES, 'UTF-8') ?></strong>
                    <?php else: ?>
                      No stage yet. Choose one to start tracking.
                    <?php endif; ?>
                  </p>
                  <form method="POST" action="auth/update_farm_crops.php" data-offline-queue="update_farm_crops" class="fw-stage__form">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="action" value="set_stage">
                    <input type="hidden" name="farm_id" value="<?= $farmId ?>">
                    <input type="hidden" name="crop_id" value="<?= $entId ?>">
                    <input type="hidden" name="expected_stage" value="<?= htmlspecialchars((string)($c['current_stage'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <fieldset class="fw-stage__opts">
                      <legend class="fw-stage__legend">Crop stage</legend>
                      <?php foreach ($entCropStages as $stageOpt): ?>
                        <label class="fw-stage__opt<?= $stageOpt['key'] === $stageNowKey ? ' is-current' : '' ?>">
                          <input type="radio" name="stage" value="<?= htmlspecialchars($stageOpt['key'], ENT_QUOTES, 'UTF-8') ?>"<?= $stageOpt['key'] === $stageNowKey ? ' checked' : '' ?><?= $cropLocked ? ' disabled' : '' ?>>
                          <span><?= htmlspecialchars(vayuma_fh_tr($stageOpt['label_key']), ENT_QUOTES, 'UTF-8') ?></span>
                        </label>
                      <?php endforeach; ?>
                    </fieldset>
                    <div class="fw-stage__actions">
                      <button type="submit" class="va-btn va-btn--primary va-btn--sm"<?= $cropLocked ? ' disabled' : '' ?>>Save stage</button>
                    </div>
                  </form>
                  <?php if ($stageLocked && !$cropLocked): ?>
                  <form method="POST" action="auth/update_farm_crops.php" class="fw-stage__unlock">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="action" value="clear_stage">
                    <input type="hidden" name="farm_id" value="<?= $farmId ?>">
                    <input type="hidden" name="crop_id" value="<?= $entId ?>">
                    <button type="submit" class="va-btn va-btn--outline va-btn--sm">Use planting dates instead</button>
                  </form>
                  <?php endif; ?>
                  <?php if ($cropLocked): ?>
                  <div class="fw-stage__locked" role="status">
                    <strong>🔒 Locked · stage saved</strong>
                    <p>Manual stage changes are turned off for this crop, and its planting and establishment dates are locked too. The Intelligence Engine uses this saved stage for recommendations. Automated stage progression for locked crops is not available yet. For further assistance or changes, please contact the VAYUMA Administrator.</p>
                  </div>
                  <?php elseif ($stageLocked): ?>
                  <button type="button" class="va-btn va-btn--outline va-btn--sm fw-stage__lock-open" data-lock-open aria-haspopup="dialog">Lock Current Growth Stage</button>
                  <dialog class="fw-lock-dialog" data-lock-dialog aria-labelledby="fwLockTitle<?= $entId ?>">
                    <form method="POST" action="auth/update_farm_crops.php" class="fw-lock-dialog__form">
                      <?= vayuma_csrf_field() ?>
                      <input type="hidden" name="action" value="lock_stage">
                      <input type="hidden" name="farm_id" value="<?= $farmId ?>">
                      <input type="hidden" name="crop_id" value="<?= $entId ?>">
                      <h3 id="fwLockTitle<?= $entId ?>">Lock <?= $entTitle ?> at <?= htmlspecialchars($entCurrentLabel, ENT_QUOTES, 'UTF-8') ?>?</h3>
                      <p>Once locked, you will no longer be able to change this crop's growth stage manually. VAYUMA will retain the recorded stage and use available agricultural intelligence to provide relevant guidance. Automated stage progression is not currently available. For assistance with changing a locked crop, contact the VAYUMA Administrator.</p>
                      <div class="fw-lock-dialog__actions">
                        <button type="button" class="va-btn va-btn--outline va-btn--sm" data-lock-cancel>Cancel</button>
                        <button type="submit" class="va-btn va-btn--primary va-btn--sm">Confirm &amp; Lock</button>
                      </div>
                    </form>
                  </dialog>
                  <?php endif; ?>
                  <p class="fw-stage__note">The Intelligence Engine uses this stage for recommendations and growth actions.</p>
                </div>
                <?php endif; ?>
                <section class="fw-harvest-history"><strong>Recent harvests</strong><?php if (!$entHarvestRows): ?><p>No harvests recorded yet.</p><?php else: ?><?php foreach ($entHarvestRows as $entHarvest): ?><p><span><?= htmlspecialchars(date('j M Y', strtotime((string)$entHarvest['harvest_date'])), ENT_QUOTES, 'UTF-8') ?></span><strong><?= htmlspecialchars(rtrim(rtrim((string)$entHarvest['quantity'], '0'), '.') . ' ' . (string)$entHarvest['quantity_unit'], ENT_QUOTES, 'UTF-8') ?></strong></p><?php endforeach; ?><?php endif; ?></section>
                <form method="post" action="auth/update_farm_crops.php" data-offline-queue="update_farm_crops" data-remove-crop><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="farm_id" value="<?= $farmId ?>"><input type="hidden" name="crop_id" value="<?= $entId ?>"><button type="button" class="fw-sheet__remove" data-remove-open>Remove crop from farm</button><div class="fw-remove-confirm" hidden><p>Remove <?= $entTitle ?> from this farm?</p><button type="button" data-remove-cancel>Cancel</button><button type="submit">Yes, remove</button></div></form>
              </div>
            </dialog>
            <?php endforeach; ?>
          </div>
        </section>
        <?php endif; ?>

        <button type="button" class="fw-add-open" data-sheet-open="add-crop">＋ Add crop or livestock</button>
        <aside class="fw-advisor-card">
          <div><strong>✨ Ask Crop Advisor</strong><span>Get simple advice for <?= htmlspecialchars(implode(' & ', array_slice(array_map(static fn($item) => (string)$item['crop_name'], $crops), 0, 2)) ?: 'your farm', ENT_QUOTES, 'UTF-8') ?></span></div>
          <button type="button" data-recs-open>Ask ›</button>
        </aside>
        <div class="fw-stage-toast" role="status" aria-live="polite" data-stage-toast hidden></div>
        <dialog class="fw-sheet fw-sheet--add" id="add-crop" aria-labelledby="add-crop-title" <?= isset($_GET['add']) || $cropErrors ? 'open' : '' ?>>
            <div class="fw-sheet__head"><h2 id="add-crop-title">Add to <?= htmlspecialchars((string)($selectedFarm['farm_name'] ?? 'this farm'), ENT_QUOTES, 'UTF-8') ?></h2><button type="button" class="fw-sheet__close" data-sheet-close aria-label="Close">×</button></div>
            <form method="POST" action="auth/update_farm_crops.php" data-offline-queue="update_farm_crops" novalidate>
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="farm_id" value="<?= $farmId ?>">
                <script id="fwCropMap" type="application/json"><?= $cropMapJs ?></script>

                <div class="fw-quick-picks" aria-label="Common crops and livestock">
                    <?php foreach (['Maize', 'Beans', 'Potatoes', 'Tomatoes', 'Kale (Sukuma)', 'Cabbage', 'Avocado', 'Coffee', 'Tea', 'Dairy Cattle', 'Broilers', 'Layers', 'Kienyeji Chicken', 'Goats', 'Sheep', 'Pigs'] as $quickPick): ?>
                    <?php if (isset($catalogue[$quickPick])): ?><button type="button" data-crop-pick="<?= htmlspecialchars($quickPick, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($quickPick, ENT_QUOTES, 'UTF-8') ?></button><?php endif; ?>
                    <?php endforeach; ?>
                </div>

                <div class="fw-field">
                    <label for="fwCropSelect">Crop or livestock <span class="fs-req" style="color:#c0392b;">*</span></label>
                    <select id="fwCropSelect" name="crop_name" required>
                        <option value="">Select…</option>
                        <optgroup label="Seasonal crops">
                            <?php foreach ($seasonal as $c): ?><option value="<?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?>" <?= strcasecmp($oldCropName, $c) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                        </optgroup>
                        <optgroup label="Perennial crops">
                            <?php foreach ($perennial as $c): ?><option value="<?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?>" <?= strcasecmp($oldCropName, $c) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                        </optgroup>
                        <optgroup label="Livestock">
                            <?php foreach ($livestock as $c): ?><option value="<?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?>" <?= strcasecmp($oldCropName, $c) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                        </optgroup>
                        <option value="__other__" <?= $oldCropName === '__other__' || ($oldCropName !== '' && !vayuma_crop_catalogue_entry($oldCropName)) ? 'selected' : '' ?>>Other (type it below)</option>
                    </select>
                    <?php if ($e = $cropErrors['crop_name'] ?? null): ?><p class="fw-fielderror"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                </div>

                <div class="fw-field" id="fwCropOtherWrap" <?= ($oldCropName === '__other__' || ($oldCropName !== '' && !vayuma_crop_catalogue_entry($oldCropName))) ? '' : 'hidden' ?>>
                    <label for="crop_other">Other — what do you grow or keep?</label>
                    <input id="crop_other" name="crop_other" type="text" maxlength="120" value="<?= htmlspecialchars((string)($cropOld['crop_other'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="e.g. Pyrethrum">
                </div>

                <div class="fw-field" id="fwCropTypeWrap" hidden>
                    <span class="fw-field" style="margin:0;"><legend style="font-size:13px;font-weight:700;color:#2c4638;margin-bottom:6px;display:block;">Is it a seasonal crop, perennial crop or livestock?</legend></span>
                    <div class="fs-radio-row">
                        <label><input type="radio" name="crop_type" value="seasonal" <?= ($cropOld['crop_type'] ?? '') === 'seasonal' ? 'checked' : '' ?>> Seasonal crop</label>
                        <label><input type="radio" name="crop_type" value="perennial" <?= ($cropOld['crop_type'] ?? '') === 'perennial' ? 'checked' : '' ?>> Perennial crop</label>
                        <label><input type="radio" name="crop_type" value="livestock" <?= ($cropOld['crop_type'] ?? '') === 'livestock' ? 'checked' : '' ?>> Livestock</label>
                    </div>
                </div>

                <div id="fwPerennialWrap" hidden>
                    <div class="fw-field">
                        <label for="plantation_type">Plantation type</label>
                        <select id="plantation_type" name="plantation_type">
                            <option value="">Select…</option>
                            <?php foreach (vayuma_plantation_type_options() as $p): ?>
                            <option value="<?= htmlspecialchars($p, ENT_QUOTES, 'UTF-8') ?>" <?= strcasecmp((string)($cropOld['plantation_type'] ?? ''), $p) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($p, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($e = $cropErrors['plantation_type'] ?? null): ?><p class="fw-fielderror"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                    </div>
                    <div class="fw-field">
                        <label for="establishment_date">Established (date or year) <span class="fs-req" style="color:#c0392b;">*</span></label>
                        <input id="establishment_date" name="establishment_date" type="date" value="<?= htmlspecialchars((string)($cropOld['establishment_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        <?php if ($e = $cropErrors['establishment_date'] ?? null): ?><p class="fw-fielderror"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                    </div>
                </div>

                <div class="fw-field">
                    <label for="planting_date">Current season planting date (optional)</label>
                    <input id="planting_date" name="planting_date" type="date" value="<?= htmlspecialchars((string)($cropOld['planting_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>

                <details class="fw-field">
                    <summary style="cursor:pointer;font-weight:700;color:var(--va-primary);">Season details (optional)</summary>
                    <div class="fw-field">
                        <label for="variety">Variety / breed</label>
                        <input id="variety" name="variety" type="text" maxlength="120" value="<?= htmlspecialchars((string)($cropOld['variety'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="e.g. H614">
                        <?php if ($e = $cropErrors['variety'] ?? null): ?><p class="fw-fielderror"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                    </div>
                    <div class="fw-field">
                        <label for="acreage">Allocated acreage</label>
                        <input id="acreage" name="acreage" type="number" step="0.01" min="0" value="<?= htmlspecialchars((string)($cropOld['acreage'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="e.g. 2">
                        <?php if ($e = $cropErrors['acreage'] ?? null): ?><p class="fw-fielderror"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                    </div>
                    <div class="fw-field">
                        <label for="harvest_start">Expected harvest window</label>
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
                            <input id="harvest_start" name="harvest_start" type="date" value="<?= htmlspecialchars((string)($cropOld['harvest_start'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" aria-label="Harvest window start">
                            <input id="harvest_end" name="harvest_end" type="date" value="<?= htmlspecialchars((string)($cropOld['harvest_end'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" aria-label="Harvest window end">
                        </div>
                        <?php if ($e = $cropErrors['harvest_start'] ?? null): ?><p class="fw-fielderror"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                        <?php if ($e = $cropErrors['harvest_end'] ?? null): ?><p class="fw-fielderror"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                    </div>
                    <div class="fw-field">
                        <label for="target_yield">Target yield</label>
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
                            <input id="target_yield" name="target_yield" type="number" step="0.01" min="0" value="<?= htmlspecialchars((string)($cropOld['target_yield'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="e.g. 20" aria-label="Target yield quantity">
                            <select id="target_yield_unit" name="target_yield_unit" aria-label="Target yield unit">
                                <option value="">Unit…</option>
                                <?php foreach (vayuma_season_units() as $u): ?>
                                <option value="<?= $u ?>" <?= ($cropOld['target_yield_unit'] ?? '') === $u ? 'selected' : '' ?>><?= $u ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php if ($e = $cropErrors['target_yield'] ?? null): ?><p class="fw-fielderror"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                        <?php if ($e = $cropErrors['target_yield_unit'] ?? null): ?><p class="fw-fielderror"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                    </div>
                </details>

                <div class="fw-actions">
                    <span class="va-text-muted va-text-sm">Duplicate records for the same farm are rejected automatically.</span>
                    <button type="submit" class="va-btn va-btn--primary" data-busy-label="Saving…">Save crop or livestock</button>
                </div>
            </form>
        </dialog>
      <?php endif; ?>

    </div>
  </div>
</main>

<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<script src="frontend/js/farm-workspace.js?v=5" defer></script>
<?php $hideRecsFab = true; ?>
<?php require __DIR__ . '/includes/recommendations_drawer.php'; ?>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
