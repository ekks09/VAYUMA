<?php
/**
 * VAYUMA — My Farms (farmer workspace, Step 2).
 * Lists every farm owned by the signed-in farmer with ownership enforced
 * server-side. Add/edit/open actions reuse the Step 1 onboarding flow and the
 * farm profile editor.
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
require_once __DIR__ . '/includes/farm_workspace.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: login.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'farmer') { header('Location: dashboard.php'); exit; }

$userId = (int)$_SESSION['user_id'];
$fullName = (string)($_SESSION['full_name'] ?? '');
$activePage = basename($_SERVER['PHP_SELF']);

$navLinks = [
    'Overview' => 'farmer_dashboard.php',
    'My Farms' => 'my_farms.php',
    'Farm Calendar' => 'calendar.php',
    'Crops & Livestock' => 'crops_enterprises.php',
    'Farm Profile' => 'farm.php',
    'Agricultural Services' => 'services.php',
    'Help & Support' => 'help_support.php',
    'Profile & Settings' => 'profile.php?return_to=my_farms.php',
];

$farms = vayuma_farmer_farms($conn, $userId);
$dbFailed = $farms === null;
$farms = $farms ?? [];
$flash = (string)($_SESSION['farm_edit_flash'] ?? ''); unset($_SESSION['farm_edit_flash']);

/* Completeness per farm, computed from real data only. */
$farmComplete = [];
$progRow = null;
try {
    $progStmt = $conn->prepare('SELECT agronomic_consent_at FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1');
    if ($progStmt) {
        $progStmt->bind_param('i', $userId); $progStmt->execute();
        $progRow = $progStmt->get_result()->fetch_assoc() ?: null; $progStmt->close();
    }
} catch (Throwable $e) { $progRow = null; }
// All farm locations in one query (was one prepared SELECT per farm).
$locByFarm = [];
$farmIds = array_map(static fn($f) => (int)$f['id'], $farms);
$farmIds = array_values(array_filter($farmIds, static fn($id) => $id > 0));
if ($farmIds !== []) {
    try {
        $placeholders = implode(',', array_fill(0, count($farmIds), '?'));
        $locStmt = $conn->prepare('SELECT farm_id, county_id, county_name, sub_county_name, ward_name, village, location_source FROM farm_locations WHERE farm_id IN (' . $placeholders . ')');
        if ($locStmt) {
            $locStmt->bind_param(str_repeat('i', count($farmIds)), ...$farmIds);
            $locStmt->execute();
            $locRes = $locStmt->get_result();
            while ($locRes && ($locRow = $locRes->fetch_assoc())) {
                $locByFarm[(int)$locRow['farm_id']] = $locRow;
            }
            $locStmt->close();
        }
    } catch (Throwable $e) {
        $locByFarm = [];
    }
}
foreach ($farms as $f) {
    try {
        $loc = $locByFarm[(int)$f['id']] ?? null;
        // The grouped farms query already carries the primary enterprise and its
        // dates — build the minimal primary-crop view (no per-farm N+1).
        $primaryView = [];
        if (!empty($f['primary_crop'])) {
            $primaryView = [['crop_name' => (string)$f['primary_crop'], 'is_primary' => 1,
                'planting_date' => $f['primary_planting_date'] ?? null,
                'establishment_date' => $f['primary_establishment_date'] ?? null]];
        }
        $farmComplete[(int)$f['id']] = vayuma_farm_completeness($f, $loc, $primaryView, $progRow);
    } catch (Throwable $e) {
        $farmComplete[(int)$f['id']] = null;
    }
}

require_once __DIR__ . '/includes/ui_simple.php';
?>

<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php if ($userId > 0): ?>
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <?php endif; ?>

    <div class="va-main--content" style="min-width:0;">
      <link rel="stylesheet" href="frontend/css/farm-workspace.css?v=4">

      <?php /* No in-content subnav: the sidebar + mobile dock already link every workspace section. */ ?>

      <?php if ($flash !== ''): ?><div class="fw-errorbox va-mb-4" role="alert"><?= htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

      <header class="fw-header va-mb-4">
        <h1 class="fw-greet">My farms</h1>
        <?= vayuma_setup_strip_for_page($conn, $userId, (int)($farmId ?? 0), null) ?>
        <p class="fw-greet-sub">Every farm on your account, with its location, size and enterprises. Open a farm to see or edit its details.</p>
      </header>

      <?php if ($dbFailed): ?>
        <div class="fw-errorbox" role="alert">
          We could not load your farms right now. Check your connection and <a href="my_farms.php" style="color:inherit;">refresh</a>. Nothing was changed.
        </div>
      <?php elseif (!$farms): ?>
        <div class="fw-empty">
          <h3>No farms registered yet</h3>
          <p>Register your first farm to unlock VAYUMA's farm tools — it takes about three minutes and saves at every step.</p>
          <a class="va-btn va-btn--primary" href="farm_setup.php?step=identity&start=1">Register your first farm <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
        </div>
      <?php else: ?>
        <div class="fw-section--head va-mb-4">
          <div>
            <h2 class="va-section--title">Farms on your account (<?= count($farms) ?>)</h2>
            <p class="va-section--sub">One farmer can manage several farms — each keeps its own location and enterprises.</p>
          </div>
          <a class="va-btn va-btn--primary va-btn--sm" href="farm_setup.php?step=identity&intent=new">+ Add another farm</a>
        </div>

        <div class="fw-farmgrid">
          <?php foreach ($farms as $f): $fid = (int)$f['id']; $comp = $farmComplete[$fid] ?? null; ?>
          <article class="fw-farmcard">
            <div class="fw-farmcard--head">
              <strong><?= htmlspecialchars((string)$f['farm_name'], ENT_QUOTES, 'UTF-8') ?></strong>
              <a class="fw-more" style="font-size:13px;font-weight:700;color:var(--va-primary);text-decoration:none;" href="farm.php?id=<?= $fid ?>">Open <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
            </div>
            <p class="fw-farmcard--meta">
              <?= $f['farm_size'] !== null ? htmlspecialchars(rtrim(rtrim((string)$f['farm_size'], '0'), '.') . ' ' . (string)$f['farm_size_unit'], ENT_QUOTES, 'UTF-8') . ' · ' : '' ?>
              <?= htmlspecialchars((string)($f['county_name'] ?? ($f['village'] ?? 'Location not set')), ENT_QUOTES, 'UTF-8') ?>
              <?= ($f['location_source'] ?? '') === 'manual' ? ' <span class="fw-tag fw-tag--manual" style="font-size:11px;">manual entry</span>' : '' ?>
              <br>
              <?= (int)$f['crop_count'] ?> enterprise<?= (int)$f['crop_count'] === 1 ? '' : 's' ?><?= $f['primary_crop'] ? ' · Main: ' . htmlspecialchars((string)$f['primary_crop'], ENT_QUOTES, 'UTF-8') : '' ?>
            </p>
            <div class="fw-farmcard--foot">
              <?php if ($comp): ?>
                <span class="fw-tag <?= $comp['percent'] >= 100 ? '' : 'fw-tag--warn' ?>">Profile <?= $comp['percent'] ?>% complete</span>
              <?php endif; ?>
              <a href="farm_edit.php?id=<?= $fid ?>" style="font-size:13px;font-weight:700;color:var(--va-primary);text-decoration:none;">Edit</a>
              <a href="crops_enterprises.php?farm_id=<?= $fid ?>" style="font-size:13px;font-weight:700;color:var(--va-primary);text-decoration:none;">Enterprises</a>
            </div>
          </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

    </div>
  </div>
</main>

<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<script src="frontend/js/farm-workspace.js?v=1" defer></script>
<?php require __DIR__ . '/includes/recommendations_drawer.php'; ?>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
