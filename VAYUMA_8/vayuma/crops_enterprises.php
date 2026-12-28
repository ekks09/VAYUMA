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
      <link rel="stylesheet" href="frontend/css/crops-enterprises.css?v=1">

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
              $entStageNames = ['Planted', 'Sprouting', 'Growing', 'Flowering', 'Ready to harvest'];
              $entStageIndexFor = static function (?string $key): ?int {
                  if ($key === null || $key === '') return null;
                  return match ($key) {
                      'land_prep', 'planting' => 0,
                      'emergence' => 1,
                      'vegetative' => 2,
                      'flowering' => 3,
                      'grain_fill', 'harvest', 'post_harvest' => 4,
                      default => null,
                  };
              };
              $entStageIndex = !$entIsLivestock ? $entStageIndexFor($entLife['key'] ?? null) : null;
              $entNextIndex = !$entIsLivestock ? $entStageIndexFor($entLife['next_key'] ?? null) : null;
              $entIcon = vayuma_enterprise_icon($entCropName, (string)($c['crop_category'] ?? 'crop'));
              if (strtolower(trim($entCropName)) === 'maize') $entIcon = 'crops';
            ?>
            <div class="fw-ent">
              <span class="fw-ent--icon"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261218#va-icon-<?= htmlspecialchars($entIcon, ENT_QUOTES, 'UTF-8') ?>"/></svg></span>
              <div class="fw-ent--body">
                <strong><?= htmlspecialchars((string)$c['crop_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                <?php if ((int)$c['is_primary'] === 1): ?><span class="fw-tag">Main</span><?php endif; ?>
                <span>
                  <?= $c['crop_category'] === 'livestock' ? 'Livestock' : ($c['production_type'] === 'perennial' ? 'Perennial crop' : 'Seasonal crop') ?>
                  <?= $c['plantation_type'] ? ' · ' . htmlspecialchars((string)$c['plantation_type'], ENT_QUOTES, 'UTF-8') : '' ?>
                  <?= !empty($c['planting_date']) ? ' · planted ' . htmlspecialchars(date('j M Y', strtotime((string)$c['planting_date'])), ENT_QUOTES, 'UTF-8') : '' ?>
                  <?= !empty($c['establishment_date']) ? ' · established ' . htmlspecialchars((string)$c['establishment_date'], ENT_QUOTES, 'UTF-8') : '' ?>
                  <?= !empty($c['variety']) ? ' · ' . htmlspecialchars((string)$c['variety'], ENT_QUOTES, 'UTF-8') : '' ?>
                  <?= !empty($c['acreage']) ? ' · ' . rtrim(rtrim((string)(float)$c['acreage'], '0'), '.') . ' acres' : '' ?>
                </span>
                <?php
                $seasonBits = [];
                if (!empty($c['harvest_start'])) $seasonBits[] = 'harvest ' . (string)$c['harvest_start'] . (!empty($c['harvest_end']) ? ' to ' . (string)$c['harvest_end'] : '');
                if (!empty($c['target_yield'])) $seasonBits[] = 'target ' . rtrim(rtrim((string)(float)$c['target_yield'], '0'), '.') . ' ' . (string)($c['target_yield_unit'] ?? '');
                $targetQty = !empty($c['target_yield']) ? (float)$c['target_yield'] : 0.0;
                $targetUnit = (string)($c['target_yield_unit'] ?? '');
                $harvestedQty = ($targetQty > 0 && $targetUnit !== '') ? (float)($harvestTotals[(int)$c['id']][$targetUnit] ?? 0) : 0.0;
                ?>
                <?php if ($seasonBits): ?>
                <span class="fw-season"><?= htmlspecialchars(implode(' · ', $seasonBits), ENT_QUOTES, 'UTF-8') ?></span>
                <?php endif; ?>
                <?php if ($entStageIndex !== null): ?>
                <div class="fw-growth" role="img" aria-label="Stage <?= $entStageIndex + 1 ?> of 5: <?= htmlspecialchars($entStageNames[$entStageIndex], ENT_QUOTES, 'UTF-8') ?>">
                  <div class="fw-growth__head"><strong><?= htmlspecialchars($entStageNames[$entStageIndex], ENT_QUOTES, 'UTF-8') ?></strong><span>Stage <?= $entStageIndex + 1 ?> of 5</span></div>
                  <div class="fw-growth__track" aria-hidden="true">
                    <?php for ($entStep = 0; $entStep < 5; $entStep++): ?><i class="<?= $entStep < $entStageIndex ? 'is-done' : ($entStep === $entStageIndex ? 'is-active' : '') ?>"></i><?php endfor; ?>
                  </div>
                  <div class="fw-growth__labels" aria-hidden="true"><span>Planted</span><span>Sprouting</span><span>Growing</span><span>Flowering</span><span>Harvest</span></div>
                </div>
                <?php endif; ?>
                <?php if ($targetQty > 0 && $harvestedQty > 0): $entPct = min(100, (int)round($harvestedQty / $targetQty * 100)); ?>
                <span class="fw-ent-progress" role="img" aria-label="Harvested <?= $entPct ?> percent of target"><span class="fw-ent-progress__bar" style="width: <?= $entPct ?>%"></span></span>
                <span class="fw-season">Harvested <?= htmlspecialchars(rtrim(rtrim((string)$harvestedQty, '0'), '.'), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars($targetUnit, ENT_QUOTES, 'UTF-8') ?> of <?= htmlspecialchars(rtrim(rtrim((string)$targetQty, '0'), '.'), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars($targetUnit, ENT_QUOTES, 'UTF-8') ?> (<?= $entPct ?>%)</span>
                <?php endif; ?>
              </div>
              <div class="fw-ent--side">
                <?php if (!empty($entLife['next_key']) && $entStageIndex !== null && $entStageIndex < 4 && $entNextIndex !== null): ?>
                <form method="POST" action="auth/update_farm_crops.php" data-offline-queue="update_farm_crops" style="display:inline;">
                  <?= vayuma_csrf_field() ?>
                  <input type="hidden" name="action" value="advance_stage">
                  <input type="hidden" name="farm_id" value="<?= $farmId ?>">
                  <input type="hidden" name="crop_id" value="<?= (int)$c['id'] ?>">
                  <button type="submit" class="va-btn va-btn--outline va-btn--sm" aria-label="Advance <?= htmlspecialchars($entCropName, ENT_QUOTES, 'UTF-8') ?> to the next stage">Next: <?= htmlspecialchars($entNextIndex === 4 ? 'Harvest' : ($entNextIndex !== null ? $entStageNames[$entNextIndex] : 'Growing'), ENT_QUOTES, 'UTF-8') ?> &rarr;</button>
                </form>
                <?php endif; ?>
                <details class="fw-anchor-edit">
                  <summary class="va-btn va-btn--outline va-btn--sm" style="list-style:none;cursor:pointer;">Log harvest</summary>
                  <form method="POST" action="auth/log_harvest.php" data-offline-queue="log_harvest" style="display:grid;gap:6px;margin-top:6px;">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="farm_id" value="<?= $farmId ?>">
                    <input type="hidden" name="crop_id" value="<?= (int)$c['id'] ?>">
                    <label style="font-size:12px;">Quantity <span style="color:#c0392b;">*</span></label>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;">
                      <input type="number" name="quantity" step="0.01" min="0" required placeholder="e.g. 12" style="padding:6px;border:1px solid var(--va-border);border-radius:8px;" aria-label="Harvest quantity">
                      <select name="quantity_unit" required style="padding:6px;border:1px solid var(--va-border);border-radius:8px;" aria-label="Harvest quantity unit">
                        <option value="">Unit…</option>
                        <?php foreach (vayuma_season_units() as $u): ?>
                        <option value="<?= $u ?>"><?= $u ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <label style="font-size:12px;">Harvest date <span style="color:#c0392b;">*</span></label>
                    <input type="date" name="harvest_date" value="<?= date('Y-m-d') ?>" required style="padding:6px;border:1px solid var(--va-border);border-radius:8px;">
                    <button type="submit" class="va-btn va-btn--primary va-btn--sm">Save harvest</button>
                  </form>
                </details>
                <details class="fw-ent-menu">
                  <summary class="fw-ent-menu__btn" aria-label="More actions for <?= htmlspecialchars((string)$c['crop_name'], ENT_QUOTES, 'UTF-8') ?>">•••</summary>
                  <div class="fw-ent-menu__panel">
                <?php if ($c['crop_category'] !== 'livestock'): ?>
                <details class="fw-anchor-edit">
                  <summary class="va-btn va-btn--outline va-btn--sm" style="list-style:none;cursor:pointer;">Change date</summary>
                  <form method="POST" action="auth/update_farm_crops.php" data-offline-queue="update_farm_crops" style="display:grid;gap:6px;margin-top:6px;">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="action" value="anchor">
                    <input type="hidden" name="farm_id" value="<?= $farmId ?>">
                    <input type="hidden" name="crop_id" value="<?= (int)$c['id'] ?>">
                    <label style="font-size:12px;"><?= $c['production_type'] === 'perennial' ? 'Establishment date' : 'Planting date' ?></label>
                    <input type="date" name="anchor_date" value="<?= htmlspecialchars((string)($c['production_type'] === 'perennial' ? ($c['establishment_date'] ?? '') : ($c['planting_date'] ?? '')), ENT_QUOTES, 'UTF-8') ?>" required style="padding:6px;border:1px solid var(--va-border);border-radius:8px;">
                    <button type="submit" class="va-btn va-btn--primary va-btn--sm" data-busy-label="Re-planning calendar…">Save &amp; re-plan calendar</button>
                  </form>
                </details>
                <?php endif; ?>
                <details class="fw-anchor-edit">
                  <summary class="va-btn va-btn--outline va-btn--sm" style="list-style:none;cursor:pointer;">Season details</summary>
                  <form method="POST" action="auth/update_farm_crops.php" data-offline-queue="update_farm_crops" style="display:grid;gap:6px;margin-top:6px;">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="action" value="update_season">
                    <input type="hidden" name="farm_id" value="<?= $farmId ?>">
                    <input type="hidden" name="crop_id" value="<?= (int)$c['id'] ?>">
                    <label style="font-size:12px;">Variety / breed (optional)</label>
                    <input type="text" name="variety" maxlength="120" value="<?= htmlspecialchars((string)($c['variety'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="e.g. H614" style="padding:6px;border:1px solid var(--va-border);border-radius:8px;">
                    <label style="font-size:12px;">Allocated acreage (optional)</label>
                    <input type="number" name="acreage" step="0.01" min="0" value="<?= htmlspecialchars((string)($c['acreage'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="e.g. 2" style="padding:6px;border:1px solid var(--va-border);border-radius:8px;">
                    <label style="font-size:12px;">Expected harvest window (optional)</label>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;">
                      <input type="date" name="harvest_start" value="<?= htmlspecialchars((string)($c['harvest_start'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" style="padding:6px;border:1px solid var(--va-border);border-radius:8px;" aria-label="Harvest window start">
                      <input type="date" name="harvest_end" value="<?= htmlspecialchars((string)($c['harvest_end'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" style="padding:6px;border:1px solid var(--va-border);border-radius:8px;" aria-label="Harvest window end">
                    </div>
                    <label style="font-size:12px;">Target yield (optional)</label>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;">
                      <input type="number" name="target_yield" step="0.01" min="0" value="<?= htmlspecialchars((string)($c['target_yield'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="e.g. 20" style="padding:6px;border:1px solid var(--va-border);border-radius:8px;" aria-label="Target yield quantity">
                      <select name="target_yield_unit" style="padding:6px;border:1px solid var(--va-border);border-radius:8px;" aria-label="Target yield unit">
                        <option value="">Unit…</option>
                        <?php foreach (vayuma_season_units() as $u): ?>
                        <option value="<?= $u ?>" <?= ($c['target_yield_unit'] ?? '') === $u ? 'selected' : '' ?>><?= $u ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <button type="submit" class="va-btn va-btn--primary va-btn--sm">Save season details</button>
                  </form>
                </details>
                <?php if ((int)$c['is_primary'] !== 1): ?>
                  <form method="POST" action="auth/update_farm_crops.php" data-offline-queue="update_farm_crops" style="display:inline;">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="action" value="set_primary">
                    <input type="hidden" name="farm_id" value="<?= $farmId ?>">
                    <input type="hidden" name="crop_id" value="<?= (int)$c['id'] ?>">
                    <button type="submit" class="va-btn va-btn--outline va-btn--sm">Set as main</button>
                  </form>
                <?php endif; ?>
                <form method="POST" action="auth/update_farm_crops.php" data-offline-queue="update_farm_crops" style="display:inline;">
                  <?= vayuma_csrf_field() ?>
                  <input type="hidden" name="action" value="remove">
                  <input type="hidden" name="farm_id" value="<?= $farmId ?>">
                  <input type="hidden" name="crop_id" value="<?= (int)$c['id'] ?>">
                  <button type="submit" class="va-btn va-btn--outline va-btn--sm" data-confirm="Remove <?= htmlspecialchars((string)$c['crop_name'], ENT_QUOTES, 'UTF-8') ?> from this farm? Only this record is removed.">Remove</button>
                </form>
                  </div>
                </details>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
        </section>
        <?php endif; ?>

        <details class="fw-form" id="add-crop" style="max-width:none;" <?= isset($_GET['add']) || $cropErrors ? 'open' : '' ?>>
            <summary style="cursor:pointer;font-weight:800;color:var(--va-primary);margin-bottom:12px;">+ Add a crop or livestock to <?= htmlspecialchars((string)($selectedFarm['farm_name'] ?? 'this farm'), ENT_QUOTES, 'UTF-8') ?></summary>
            <form method="POST" action="auth/update_farm_crops.php" data-offline-queue="update_farm_crops" novalidate>
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="farm_id" value="<?= $farmId ?>">
                <script id="fwCropMap" type="application/json"><?= $cropMapJs ?></script>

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
        </details>
      <?php endif; ?>

    </div>
  </div>
</main>

<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<script src="frontend/js/farm-workspace.js?v=2" defer></script>
<?php require __DIR__ . '/includes/recommendations_drawer.php'; ?>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
