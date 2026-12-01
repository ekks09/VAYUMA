<?php
/**
 * VAYUMA — Agricultural Services (farmer workspace, Step 2).
 * Entry point to the platform's real, working tools. Every entry is checked
 * against the filesystem before display; nothing unfinished is presented as
 * operational.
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
    'Profile & Settings' => 'profile.php?return_to=services.php',
];

/* name, icon, description, href — only shown when the file really exists. */
$serviceGroups = [
    'Farm information' => [
        ['Climate & weather', 'weather', 'Choose your location to view a weather forecast for planning field work.', 'climate.php'],
        ['Soil analysis', 'soil', 'Record measured soil results and understand what information an adviser needs.', 'soil_analysis.php'],
        ['Farming score', 'target', 'An estimate based on your farm profile — not a field measurement.', 'farming_score.php'],
        ['Crop opportunities', 'crops', 'Explore crop suggestions based on the information you provide.', 'crop_opportunities.php'],
        ['Disease helper', 'diseases', 'Explore possible causes of crop symptoms and seek confirmation from a qualified adviser.', 'disease_helper.php'],
    ],
    'Planning & finance' => [
        ['Crop calendar', 'education', 'Plan the season with the crop calendar.', 'crop_calendar.php'],
        ['Budget planner', 'money', 'Plan farming expenses, estimate profits and make better financial decisions.', 'budget_planner.php'],
    ],
    'Market' => [
        ['Market connect', 'marketplace', 'List your harvest, discover produce from other farmers and manage requests.', 'market_connect.php'],
        ['Add produce', 'crops', 'Create a produce listing for buyers to find.', 'add_produce.php'],
        ['My produce', 'orders', 'View and manage your active listings.', 'my_produce.php'],
    ],
    'Support' => [
        ['VAYUMA TRIX AI', 'ai', 'Ask farming questions in your workspace (available when enabled).', 'feature_access.php?feature=ai'],
        ['Help & support', 'help', 'How the workspace works, and where to find things.', 'help_support.php'],
    ],
];

require_once __DIR__ . '/includes/ui_simple.php';
?>

<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php if ($userId > 0): ?>
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <?php endif; ?>

    <div class="va-main--content" style="min-width:0;">
      <link rel="stylesheet" href="frontend/css/farm-workspace.css?v=2">

      <nav class="fw-subnav" aria-label="Workspace sections">
        <a href="farmer_dashboard.php">Overview</a>
        <a href="my_farms.php">My Farms</a>
        <a href="crops_enterprises.php">Crops &amp; Enterprises</a>
        <a href="farm.php">Farm Profile</a>
        <a href="services.php" aria-current="page">Services</a>
        <a href="help_support.php">Help</a>
        <a href="profile.php?return_to=services.php">Settings</a>
      </nav>

      <header class="fw-header va-mb-4">
        <h1 class="fw-greet">Agricultural services</h1>
        <p class="fw-greet-sub">The VAYUMA tools available to your farmer account. Only working services are listed here.</p>
      </header>

      <?php foreach ($serviceGroups as $groupName => $services):
          $available = array_values(array_filter($services, static fn($s) => is_file(__DIR__ . '/' . $s[3])));
          if (!$available) continue; ?>
        <section class="fw-section">
          <div class="fw-section--head"><h2><?= htmlspecialchars($groupName, ENT_QUOTES, 'UTF-8') ?></h2></div>
          <div class="fw-svcgrid">
            <?php foreach ($available as [$name, $icon, $desc, $href]): ?>
            <article class="fw-svc">
              <span class="fw-svc--icon"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-<?= htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') ?>"/></svg></span>
              <h3><?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?></h3>
              <p><?= htmlspecialchars($desc, ENT_QUOTES, 'UTF-8') ?></p>
              <a class="va-btn va-btn--outline va-btn--sm" href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>">Open <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
            </article>
            <?php endforeach; ?>
          </div>
        </section>
      <?php endforeach; ?>

    </div>
  </div>
</main>

<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<script src="frontend/js/farm-workspace.js?v=1" defer></script>
<?php require __DIR__ . '/includes/recommendations_drawer.php'; ?>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
