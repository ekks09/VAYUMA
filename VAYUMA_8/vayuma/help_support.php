<?php
/**
 * VAYUMA — Help & Support (farmer workspace, Step 2).
 * Real, accurate guidance about the workspace as it exists today. Future
 * capabilities are labelled as planned, never as operational.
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
    'Crops & Livestock' => 'crops_enterprises.php',
    'Farm Profile' => 'farm.php',
    'Agricultural Services' => 'services.php',
    'Help & Support' => 'help_support.php',
    'Profile & Settings' => 'profile.php?return_to=help_support.php',
];

require_once __DIR__ . '/includes/ui_simple.php';
?>

<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php if ($userId > 0): ?>
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <?php endif; ?>

    <div class="va-main--content" style="min-width:0;">
      <link rel="stylesheet" href="frontend/css/farm-workspace.css?v=4">
      <link rel="stylesheet" href="assets/css/flow.css?v=1">

      <?php /* No in-content subnav: the sidebar + mobile dock already link every workspace section. */ ?>

      <header class="fw-header va-mb-4">
        <h1 class="fw-greet">Help &amp; support</h1>
        <p class="fw-greet-sub">How the farmer workspace works, and where to find things.</p>
      </header>

      <div class="fw-help">
        <h2>Getting started</h2>
        <figure class="vy-tour vy-tour--help">
          <video class="vy-tour__video" controls playsinline preload="metadata" poster="assets/media/welcome/welcome_trailer_poster.jpg" aria-label="VAYUMA TRIX welcome tour, about two minutes">
            <source src="assets/media/welcome/welcome_trailer.mp4" type="video/mp4">
            Your browser cannot play this video — the steps are listed below.
          </video>
          <figcaption class="vy-tour__caption">New to VAYUMA? Watch the 2-minute tour: what each part does and where to find it — records, weather, markets, community and advice.</figcaption>
        </figure>
        <div class="vy-help-links">
          <h2>Explore VAYUMA</h2>
          <ul>
            <li><a href="climate.php">Weather &amp; climate</a> — hourly and 7-day forecasts for your farm, plus climate guidance.</li>
            <li><a href="calendar.php">Smart calendar</a> — planting, spraying and harvest activities with reminders.</li>
            <li><a href="farmer_community.php">Community</a> — farm updates, photos and upvotes from farmers near you.</li>
            <li><a href="category.php">Marketplace</a> — list produce, find buyers and compare prices.</li>
            <li><a href="ai_advisor.php">VAYUMA TRIX AI</a> — ask anything about farming or your business, in English or Kiswahili.</li>
            <li><a href="budget_planner.php">Budget planner</a> — plan input costs against expected returns.</li>
          </ul>
        </div>
        <ul>
          <li><a href="farm_setup.php">Farm setup</a> — register a farm step by step. Your answers are saved at every step, so you can leave and continue later.</li>
          <li><a href="my_farms.php">My Farms</a> — every farm on your account. You can manage more than one farm; each keeps its own location and enterprises.</li>
          <li><a href="crops_enterprises.php">Crops &amp; Enterprises</a> — record what each farm grows or keeps, and choose the main enterprise.</li>
          <li><a href="profile_setup.php">National ID</a> — your ID is recorded on your farmer profile for account identity checks.</li>
        </ul>

        <h2>Common questions</h2>
        <ul>
          <li><strong>Why does my farm show “profile incomplete”?</strong> The checklist counts real saved information only: farm identity, size, location, main enterprise, planting/establishment date and your data consent. Each incomplete item links straight to the page where you can complete it. It is a profile indicator, not a farm performance score.</li>
          <li><strong>My area is missing from the location list.</strong> Switch to “Manual entry” on the location form. Your sub-county and ward will be saved as typed and clearly marked as manual — they are not verified against the official list.</li>
          <li><strong>Can I remove an enterprise?</strong> Yes, from Crops &amp; Enterprises. Only that record is removed; the rest of your farm information is untouched. If you remove the main enterprise, another recorded enterprise becomes the main one automatically.</li>
          <li><strong>Does a duplicate crop get saved twice?</strong> No. Adding the same crop twice on one farm is rejected with a message, so your records stay clean.</li>
          <li><strong>What happens if I lose connection while editing?</strong> If a save could not reach the server, you will see a clear error and your unsaved input is kept on the form. Nothing is ever marked as saved unless the server confirmed it.</li>
          <li><strong>What works offline?</strong> VAYUMA needs a connection for your account, marketplace and payments. While offline, the app shows an honest “offline” notice; pages will not load or save until you reconnect.</li>
        </ul>

        <h2>Account &amp; security</h2>
        <ul>
          <li><a href="profile.php?return_to=help_support.php">Profile &amp; Settings</a> — your name, phone number, password and account details.</li>
          <li><a href="subscription.php">Subscription</a> — your plan and access period.</li>
          <li>Always sign out on shared phones: the sign-out button is at the bottom of the menu.</li>
        </ul>

        <h2>Coming to VAYUMA</h2>
        <p>These capabilities are planned, not yet available, and will appear in your workspace once they are ready:</p>
        <ul>
          <li>Farm activity &amp; operations tracking (records of what was done on each farm).</li>
          <li>The full TRIX farm calendar and task planning.</li>
          <li>Deeper AI agronomic recommendations built on your farm records.</li>
        </ul>
        <p>Voice support and SMS/USSD are not available yet. Where AI support is enabled, you can use the text assistant from your dashboard.</p>

        <h2>Still stuck?</h2>
        <p>Open <a href="profile.php?return_to=help_support.php">Profile &amp; Settings</a> to check your account details, or use the in-app feedback option in your account menu. Describing the page you were on and what you expected helps the team fix issues quickly.</p>
      </div>

    </div>
  </div>
</main>

<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<script src="frontend/js/farm-workspace.js?v=1" defer></script>
<?php require __DIR__ . '/includes/recommendations_drawer.php'; ?>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
