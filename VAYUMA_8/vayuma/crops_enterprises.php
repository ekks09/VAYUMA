<?php
/**
 * VAYUMA — Crops & Enterprises (farmer workspace, Step 2).
 * Real records from farm_crops, always associated with an owned farm.
 * Add (controlled catalogue), remove, set primary — validated server-side with
 * duplicate prevention. No invented stages, yields or harvest dates.
 */
session_start();
require_once __DIR__ . '/includes/language.php';
$simpleShellOnly = true;
$showSidebarMenu = true;
$dashboardShell = true;
$showNav = false;
$mobileNav = true;
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/subscription_guard.php';
require_once __DIR__ . '/includes/subscription_banner.php';
require_once __DIR__ . '/includes/farm_setup_catalogue.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/farm_workspace.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: login.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'farmer') { header('Location: dashboard.php'); exit; }

$userId = (int)$_SESSION['user_id'];
$activePage = basename($_SERVER['PHP_SELF']);
$navLinks = [
    'Overview' => 'farmer_dashboard.php',
    'My Farms' => 'my_farms.php',
    'Farm Calendar' => 'calendar.php',
    'Crops & Enterprises' => 'crops_enterprises.php',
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

$crops = $farmId > 0 ? vayuma_farm_crops($conn, $farmId) : [];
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

<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php if ($userId > 0): ?>
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <?php endif; ?>

    <div class="va-main--content" style="min-width:0;">
      <link rel="stylesheet" href="frontend/css/farm-workspace.css?v=1">

      <nav class="fw-subnav" aria-label="Workspace sections">
        <a href="farmer_dashboard.php">Overview</a>
        <a href="my_farms.php">My Farms</a>
        <a href="crops_enterprises.php" aria-current="page">Crops &amp; Enterprises</a>
        <a href="farm.php">Farm Profile</a>
        <a href="services.php">Services</a>
        <a href="help_support.php">Help</a>
        <a href="profile.php?return_to=crops_enterprises.php">Settings</a>
      </nav>

      <?php if ($flash !== ''): ?><div class="fw-savednote" role="status"><?= htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
      <?php if ($cropsNextUrl !== null): ?>
        <p class="fw-nextstep" data-crops-next><a class="va-btn va-btn--primary va-btn--sm" href="<?= htmlspecialchars($cropsNextUrl, ENT_QUOTES, 'UTF-8') ?>"><?= !empty($cropsNext['planned']) ? 'Open your calendar' : 'Plan activities in the calendar' ?> <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a></p>
      <?php endif; ?>
      <?php if ($saved && $flash === ''): ?><div class="fw-savednote" role="status">Saved to your account ✓</div><?php endif; ?>

      <header class="fw-header va-mb-4">
        <h1 class="fw-greet">Crops &amp; enterprises</h1>
        <p class="fw-greet-sub">What each of your farms grows or keeps. The main enterprise drives your farm's recommendations and completeness.</p>
      </header>

      <?php if ($dbFailed): ?>
        <div class="fw-errorbox" role="alert">We could not load your enterprises right now. Check your connection and <a href="crops_enterprises.php" style="color:inherit;">refresh</a>.</div>
      <?php elseif (!$farms): ?>
        <div class="fw-empty">
          <h3>No farms yet</h3>
          <p>Enterprises are recorded per farm. Register a farm first, then add what you grow or keep on it.</p>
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
            <h3>No enterprises recorded on <?= htmlspecialchars((string)($selectedFarm['farm_name'] ?? 'this farm'), ENT_QUOTES, 'UTF-8') ?></h3>
            <p>Add your main crop or livestock below — it takes under a minute and improves the guidance you receive.</p>
          </div>
        <?php else: ?>
        <section class="fw-section">
          <div class="fw-section--head">
            <div><h2>On <?= htmlspecialchars((string)($selectedFarm['farm_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?> (<?= count($crops) ?>)</h2></div>
            <a class="fw-more" href="farm.php?id=<?= $farmId ?>">View farm <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
          </div>
          <div class="fw-entlist">
            <?php foreach ($crops as $c): ?>
            <div class="fw-ent">
              <span class="fw-ent--icon"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-<?= htmlspecialchars(vayuma_enterprise_icon((string)$c['crop_name'], (string)$c['crop_category']), ENT_QUOTES, 'UTF-8') ?>"/></svg></span>
              <div class="fw-ent--body">
                <strong><?= htmlspecialchars((string)$c['crop_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                <span>
                  <?= $c['crop_category'] === 'livestock' ? 'Livestock' : ($c['production_type'] === 'perennial' ? 'Perennial crop' : 'Seasonal crop') ?>
                  <?= $c['plantation_type'] ? ' · ' . htmlspecialchars((string)$c['plantation_type'], ENT_QUOTES, 'UTF-8') : '' ?>
                  <?= !empty($c['planting_date']) ? ' · planted ' . htmlspecialchars((string)$c['planting_date'], ENT_QUOTES, 'UTF-8') : '' ?>
                  <?= !empty($c['establishment_date']) ? ' · established ' . htmlspecialchars((string)$c['establishment_date'], ENT_QUOTES, 'UTF-8') : '' ?>
                </span>
              </div>
              <div class="fw-ent--side">
                <?php if ($c['crop_category'] !== 'livestock'): ?>
                <details class="fw-anchor-edit">
                  <summary class="va-btn va-btn--outline va-btn--sm" style="list-style:none;cursor:pointer;">Change date</summary>
                  <form method="POST" action="auth/update_farm_crops.php" style="display:grid;gap:6px;margin-top:6px;">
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
                <?php if ((int)$c['is_primary'] === 1): ?>
                  <span class="fw-tag">Main</span>
                <?php else: ?>
                  <form method="POST" action="auth/update_farm_crops.php" style="display:inline;">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="action" value="set_primary">
                    <input type="hidden" name="farm_id" value="<?= $farmId ?>">
                    <input type="hidden" name="crop_id" value="<?= (int)$c['id'] ?>">
                    <button type="submit" class="va-btn va-btn--outline va-btn--sm">Set as main</button>
                  </form>
                <?php endif; ?>
                <form method="POST" action="auth/update_farm_crops.php" style="display:inline;">
                  <?= vayuma_csrf_field() ?>
                  <input type="hidden" name="action" value="remove">
                  <input type="hidden" name="farm_id" value="<?= $farmId ?>">
                  <input type="hidden" name="crop_id" value="<?= (int)$c['id'] ?>">
                  <button type="submit" class="va-btn va-btn--outline va-btn--sm" data-confirm="Remove <?= htmlspecialchars((string)$c['crop_name'], ENT_QUOTES, 'UTF-8') ?> from this farm? Only this record is removed.">Remove</button>
                </form>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
        </section>
        <?php endif; ?>

        <details class="fw-form" id="add-crop" style="max-width:none;" <?= isset($_GET['add']) || $cropErrors ? 'open' : '' ?>>
            <summary style="cursor:pointer;font-weight:800;color:var(--va-primary);margin-bottom:12px;">+ Add an enterprise to <?= htmlspecialchars((string)($selectedFarm['farm_name'] ?? 'this farm'), ENT_QUOTES, 'UTF-8') ?></summary>
            <form method="POST" action="auth/update_farm_crops.php" novalidate>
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

                <div class="fw-actions">
                    <span class="va-text-muted va-text-sm">Duplicate records for the same farm are rejected automatically.</span>
                    <button type="submit" class="va-btn va-btn--primary" data-busy-label="Saving enterprise…">Save enterprise</button>
                </div>
            </form>
        </details>
      <?php endif; ?>

    </div>
  </div>
</main>

<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<script src="frontend/js/farm-workspace.js?v=1" defer></script>
<?php require __DIR__ . '/includes/recommendations_drawer.php'; ?>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
