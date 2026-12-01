<?php
/**
 * VAYUMA — Farm detail (farmer workspace, Step 2).
 * Structured view of ONE owned farm: overview, location, size & tenure,
 * enterprises, profile completeness and available actions.
 * The farm id in the URL is only a hint: ownership is verified against the
 * signed-in account on every request.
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
    'Profile & Settings' => 'profile.php?return_to=farm.php',
];

$farmId = (int)($_GET['id'] ?? 0);
if ($farmId < 1) {
    // No id given: open the farmer's first farm, or send them to My Farms.
    $farms = vayuma_farmer_farms($conn, $userId);
    if (is_array($farms) && $farms) { header('Location: farm.php?id=' . (int)$farms[0]['id']); exit; }
    header('Location: my_farms.php'); exit;
}

$farm = vayuma_owned_farm($conn, $farmId, $userId);
$crops = $farm ? vayuma_farm_crops($conn, $farmId) : [];
$prog = null;
try {
    $stmt = $conn->prepare('SELECT current_step, identity_done, location_done, baseline_done, review_done, active_farm_id, agronomic_consent_at FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $userId); $stmt->execute();
        $prog = $stmt->get_result()->fetch_assoc() ?: null; $stmt->close();
    }
} catch (Throwable $e) { $prog = null; }
$completeness = $farm ? vayuma_farm_completeness($farm, $farm['location'] ?? null, $crops, $prog) : null;
$flash = (string)($_SESSION['farm_edit_flash'] ?? ''); unset($_SESSION['farm_edit_flash']);
$saved = isset($_GET['saved']);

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
        <a href="crops_enterprises.php">Crops &amp; Enterprises</a>
        <a href="farm.php" aria-current="page">Farm Profile</a>
        <a href="services.php">Services</a>
        <a href="help_support.php">Help</a>
        <a href="profile.php?return_to=farm.php">Settings</a>
      </nav>

      <?php if ($saved): ?><div class="fw-savednote" role="status">Saved to your account <svg class="va-icon" width="14" height="14" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261201#va-icon-checkmark"/></svg></div><?php endif; ?>
      <?php if ($flash !== ''): ?><div class="fw-errorbox va-mb-4" role="alert"><?= htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

      <?php if (!$farm): ?>
        <div class="fw-empty">
          <h3>Farm not found on your account</h3>
          <p>This farm does not exist, or it belongs to a different account. Open one of your own farms from My Farms.</p>
          <a class="va-btn va-btn--primary" href="my_farms.php">Go to My Farms <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
        </div>
      <?php else: ?>
        <header class="fw-header va-mb-4">
          <h1 class="fw-greet"><?= htmlspecialchars((string)$farm['farm_name'], ENT_QUOTES, 'UTF-8') ?></h1>
          <p class="fw-greet-sub">Farm profile — details, location, enterprises and completeness for this farm only.</p>
          <div class="fw-focus--actions">
            <a class="va-btn va-btn--primary va-btn--sm" href="farm_edit.php?id=<?= (int)$farm['id'] ?>">Edit farm details</a>
            <a class="va-btn va-btn--outline va-btn--sm" href="crops_enterprises.php?farm_id=<?= (int)$farm['id'] ?>">Manage enterprises</a>
            <a class="va-btn va-btn--outline va-btn--sm" href="my_farms.php">All my farms</a>
          </div>
        </header>

        <section class="fw-detail-section">
          <h2>Farm overview</h2>
          <dl class="fw-kv">
            <div><dt>Farm name</dt><dd><?= htmlspecialchars((string)$farm['farm_name'], ENT_QUOTES, 'UTF-8') ?></dd></div>
            <div><dt>Status</dt><dd><?= htmlspecialchars(ucfirst((string)$farm['status']), ENT_QUOTES, 'UTF-8') ?></dd></div>
            <div><dt>Registered</dt><dd><?= $farm['created_at'] ? htmlspecialchars(date('j M Y', strtotime((string)$farm['created_at'])), ENT_QUOTES, 'UTF-8') : '—' ?></dd></div>
            <div><dt>Last updated</dt><dd><?= $farm['updated_at'] ? htmlspecialchars(date('j M Y', strtotime((string)$farm['updated_at'])), ENT_QUOTES, 'UTF-8') : '—' ?></dd></div>
          </dl>
        </section>

        <section class="fw-detail-section" id="location">
          <h2>Location <a href="farm_edit.php?id=<?= (int)$farm['id'] ?>#location">Edit</a></h2>
          <?php $loc = $farm['location'] ?? null; if ($loc): ?>
          <dl class="fw-kv">
            <div><dt>County</dt><dd><?= htmlspecialchars((string)($loc['county_name'] ?? '—'), ENT_QUOTES, 'UTF-8') ?>
              <?php if (($loc['location_source'] ?? '') === 'manual'): ?><span class="fw-tag fw-tag--manual">manual entry — not from the official list</span>
              <?php else: ?><span class="fw-tag fw-tag--verified">official list</span><?php endif; ?></dd></div>
            <div><dt>Sub-county</dt><dd><?= htmlspecialchars((string)($loc['sub_county_name'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></dd></div>
            <div><dt>Ward</dt><dd><?= htmlspecialchars((string)($loc['ward_name'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></dd></div>
            <div><dt>Village / estate</dt><dd><?= htmlspecialchars((string)($loc['village'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></dd></div>
          </dl>
          <?php else: ?>
          <p class="va-text-muted va-text-sm" style="margin:0;">No location recorded yet. Add it so guidance and logistics fit your area.</p>
          <?php endif; ?>
        </section>

        <section class="fw-detail-section">
          <h2>Size &amp; tenure <a href="farm_edit.php?id=<?= (int)$farm['id'] ?>">Edit</a></h2>
          <dl class="fw-kv">
            <div><dt>Farm size</dt><dd><?= $farm['farm_size'] !== null ? htmlspecialchars(rtrim(rtrim((string)$farm['farm_size'], '0'), '.') . ' ' . (string)$farm['farm_size_unit'], ENT_QUOTES, 'UTF-8') : '—' ?></dd></div>
            <div><dt>Land tenure</dt><dd><?= htmlspecialchars((string)($farm['land_tenure'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></dd></div>
          </dl>
        </section>

        <section class="fw-detail-section">
          <h2>Crops &amp; enterprises (<?= count($crops) ?>) <a href="crops_enterprises.php?farm_id=<?= (int)$farm['id'] ?>">Manage</a></h2>
          <?php if (!$crops): ?>
            <p class="va-text-muted va-text-sm" style="margin:0;">No enterprises recorded on this farm yet. <a href="crops_enterprises.php?farm_id=<?= (int)$farm['id'] ?>&add=1" style="color:var(--va-primary);font-weight:700;text-decoration:none;">Add what you grow <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a></p>
          <?php else: ?>
          <div class="fw-entlist">
            <?php foreach ($crops as $c): ?>
            <div class="fw-ent">
              <span class="fw-ent--icon"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261201#va-icon-<?= htmlspecialchars(vayuma_enterprise_icon((string)$c['crop_name'], (string)$c['crop_category']), ENT_QUOTES, 'UTF-8') ?>"/></svg></span>
              <div class="fw-ent--body">
                <strong><?= htmlspecialchars((string)$c['crop_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                <span>
                  <?= $c['crop_category'] === 'livestock' ? 'Livestock' : ($c['production_type'] === 'perennial' ? 'Perennial crop' : 'Seasonal crop') ?>
                  <?= $c['plantation_type'] ? ' · ' . htmlspecialchars((string)$c['plantation_type'], ENT_QUOTES, 'UTF-8') : '' ?>
                  <?= !empty($c['planting_date']) ? ' · planted ' . htmlspecialchars((string)$c['planting_date'], ENT_QUOTES, 'UTF-8') : '' ?>
                  <?= !empty($c['establishment_date']) ? ' · established ' . htmlspecialchars((string)$c['establishment_date'], ENT_QUOTES, 'UTF-8') : '' ?>
                </span>
              </div>
              <span class="fw-ent--side"><?= (int)$c['is_primary'] === 1 ? '<span class="fw-tag">Main</span>' : '' ?></span>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </section>

        <?php if ($completeness): ?>
        <section class="fw-detail-section">
          <h2>Farm profile completeness</h2>
          <div class="fw-complete" style="border:none;padding:0;">
            <div class="fw-bar" role="img" aria-label="Profile completeness: <?= $completeness['percent'] ?> percent"><span style="width:<?= $completeness['percent'] ?>%;"></span></div>
            <ul class="fw-checklist">
              <?php foreach ($completeness['items'] as $item): ?>
              <li class="<?= $item['done'] ? 'is-done' : 'is-todo' ?>">
                <span class="fw-dot" aria-hidden="true"><?= $item['done'] ? '<svg class="va-icon" width="12" height="12"><use href="frontend/images/icons.svg?v=20261201#va-icon-checkmark"/></svg>' : '!' ?></span>
                <span><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></span>
                <?php if (!$item['done']): ?><a href="<?= htmlspecialchars($item['href'], ENT_QUOTES, 'UTF-8') ?>">Complete <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a><?php endif; ?>
              </li>
              <?php endforeach; ?>
            </ul>
            <p class="fw-complete--note">This shows how much of this farm's profile is recorded. It is not a measure of farm performance.</p>
          </div>
        </section>
        <?php endif; ?>
      <?php endif; ?>

    </div>
  </div>
</main>

<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<script src="frontend/js/farm-workspace.js?v=1" defer></script>
<?php require __DIR__ . '/includes/recommendations_drawer.php'; ?>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
