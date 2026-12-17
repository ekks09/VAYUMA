<?php
session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/subscription_guard.php';

/*
|--------------------------------------------------------------------------
| EXTENSION OFFICER DASHBOARD
|--------------------------------------------------------------------------
*/

/* Check login */
if (
    !isset($_SESSION['user_id']) ||
    !isset($_SESSION['logged_in']) ||
    $_SESSION['logged_in'] !== true
) {
    header("Location: login.php");
    exit;
}

/* Check role */
$role = strtolower(trim($_SESSION['role'] ?? ''));

if ($role !== 'extension_officer') {
    header("Location: dashboard.php");
    exit;
}

/* User information */
$full_name = $_SESSION['full_name'] ?? 'Extension Officer';
require_once __DIR__ . '/includes/role_dashboard.php';
$rdUserId = (int)$_SESSION['user_id'];
$rdKpi = [
    'farmers' => vayuma_rd_count($conn, "SELECT COUNT(DISTINCT requester_id) AS n FROM extension_support_requests WHERE provider_id = ? AND status IN ('accepted','in_progress','completed')", 'i', $rdUserId),
    'visits' => vayuma_rd_count($conn, "SELECT COUNT(*) AS n FROM extension_field_visits WHERE extension_officer_id = ? AND status = 'planned'", 'i', $rdUserId),
    'reports' => vayuma_rd_count($conn, 'SELECT COUNT(*) AS n FROM extension_field_reports WHERE extension_officer_id = ?', 'i', $rdUserId),
    'support' => vayuma_rd_count($conn, "SELECT COUNT(*) AS n FROM extension_support_requests WHERE provider_id = ? AND status = 'pending'", 'i', $rdUserId),
];
/* Profile completion is prompted, never enforced: the dashboard always opens. */
$extProfileMissing = false;
try {
    $extProfileStmt = $conn->prepare('SELECT user_id FROM extension_profiles WHERE user_id = ? LIMIT 1');
    if ($extProfileStmt) {
        $extProfileStmt->bind_param('i', $rdUserId);
        $extProfileStmt->execute();
        $extProfileMissing = !$extProfileStmt->get_result()->fetch_assoc();
        $extProfileStmt->close();
    }
} catch (Throwable $extProfileError) {
    error_log('VAYUMA extension profile check unavailable.');
}

?>

<!DOCTYPE html>
<html lang="<?= vayuma_html_lang() ?>" data-va-boot="stakeholder">
<head>
<?php require __DIR__ . '/includes/pwa.php'; ?>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
<title>Extension Officer Dashboard | VAYUMA TRIX</title>
<link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="frontend/css/components.css">
<link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
<link rel="stylesheet" href="frontend/css/layout.css">
<link rel="stylesheet" href="frontend/css/pages.css">
<link rel="stylesheet" href="frontend/css/dashboard-shell.css">
<link rel="stylesheet" href="assets/css/dashboard-layout.css?v=dashboard-ui-7">
<link rel="stylesheet" href="frontend/css/mobile-app.css?v=4"></head>
<body class="m-has-nav va-extension-dashboard">
<div class="va-dash-layout">
<div class="va-sidebar-overlay" id="vaSidebarOverlay"></div>
<aside class="va-dash-sidebar" id="vaDashSidebar" aria-label="Extension dashboard navigation">
  <?php require __DIR__ . '/includes/dashboard_brand.php'; ?>
  <nav aria-label="Extension workspace">
    <?php require __DIR__ . '/includes/dashboard_category_link.php'; ?>
<div class="va-dash-sidebar--section">MAIN</div>
<a class="va-dash-sidebar--nav-item va-dash-sidebar--nav-item--active" href="extension_dashboard.php" aria-current="page"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-dashboard"></use></svg><span>Dashboard</span></a>
<div class="va-dash-sidebar--section">FARMER SUPPORT</div>
<a class="va-dash-sidebar--nav-item" href="extension_farmers.php"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-farmers"></use></svg><span>Farmers</span></a>
<a class="va-dash-sidebar--nav-item" href="extension_visits.php"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-visit"></use></svg><span>Farm Visits</span></a>
<a class="va-dash-sidebar--nav-item" href="extension_reports.php"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-report"></use></svg><span>Farm Reports</span></a>
<a class="va-dash-sidebar--nav-item" href="feature_access.php?feature=ai"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-crop"></use></svg><span>Crop Advisory</span></a>
<a class="va-dash-sidebar--nav-item" href="disease_helper.php"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-pest"></use></svg><span>Disease &amp; Pest Help</span></a>
<div class="va-dash-sidebar--section">KNOWLEDGE</div>
<a class="va-dash-sidebar--nav-item" href="climate.php"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-weather"></use></svg><span>Climate Guidance</span></a>
<a class="va-dash-sidebar--nav-item" href="extension_resources.php"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-resources"></use></svg><span>Farming Resources</span></a>
<a class="va-dash-sidebar--nav-item" href="feature_access.php?feature=ai"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-ai"></use></svg><span>VAYUMA TRIX AI</span></a>
  </nav>
  <div class="va-ext-sidebar-footer">
    <?php vayuma_language_selector(); ?>
    <div class="va-sidebar--bottom" aria-label="Account utilities">
      <div class="va-dash-sidebar--section">ACCOUNT</div>
<a class="va-dash-sidebar--nav-item" href="extension_profile.php?from=extension_dashboard.php"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-profile"></use></svg><span>My Profile</span></a>
<a class="va-dash-sidebar--nav-item" href="subscription.php"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-subscription"></use></svg><span>Subscription</span></a>
<a class="va-dash-sidebar--nav-item" href="auth/logout.php"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-logout"></use></svg><span>Logout</span></a>
    </div>
  </div>
</aside>
<main class="va-dash-main" id="va-main-content">
  <header class="va-dash-topbar vy-user-menu__dashboard-header">
    <button type="button" class="va-mobile-menu-btn" aria-controls="vaDashSidebar" aria-expanded="false" aria-label="Open navigation"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg></button>
    <div class="va-dash-search va-ext-search" aria-label="Search VAYUMA: not available yet"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-search"></use></svg><span>Search VAYUMA</span><small>Planned</small></div>
    <?php require __DIR__ . '/includes/header_user_menu.php'; ?>
  </header>
  <?php if ($extProfileMissing): ?>
  <div class="va-ext-profile-prompt" role="status" style="margin:12px 16px;padding:12px 16px;border-radius:12px;background:#f1faf3;border:1px solid #d5e9db;color:#17663a;font-weight:600;">
    Complete your extension profile so farmers can find and request your advice. <a href="extension_profile.php?from=extension_dashboard.php" style="color:#087d42;font-weight:800;">Complete profile</a>
  </div>
  <?php endif; ?>
  <nav class="va-ext-actions" aria-label="Extension account actions">
    <a href="extension_profile.php?from=extension_dashboard.php"><svg aria-hidden="true"><use href="frontend/images/icons.svg#va-ext-profile"></use></svg>Edit extension profile</a>
    <a href="agricultural_support_requests.php?view=received"><svg aria-hidden="true"><use href="frontend/images/icons.svg#va-ext-advice"></use></svg>Manage farmer support requests</a>
    <a href="agricultural_support_requests.php?view=sent"><svg aria-hidden="true"><use href="frontend/images/icons.svg#va-ext-report"></use></svg>My sent requests</a>
  </nav>
  <?= vayuma_rd_assets() ?>
  <div class="vy-rd" data-rd-role="extension_officer">
  <?= vayuma_rd_header([
      'kicker' => vayuma_rd_t('k_extension_officer'),
      'title_html' => htmlspecialchars(vayuma_greeting(), ENT_QUOTES, 'UTF-8') . ', ' . htmlspecialchars($full_name, ENT_QUOTES, 'UTF-8'),
      'sub' => vayuma_rd_t('sub_extension_officer'),
      'unread' => vayuma_rd_unread($conn, $rdUserId),
      'quick' => vayuma_rd_quick('extension_officer'),
  ]) ?>
  <?php require_once __DIR__ . "/includes/subscription_banner.php"; echo render_subscription_banner($conn, (int)$_SESSION["user_id"], true); ?>
    <?php /* Next step from real records (lib/next_steps.php); renders nothing when nothing is waiting. */
    require_once __DIR__ . '/lib/next_steps.php';
    echo vayuma_ns_render(vayuma_ns_steps($conn, (int)$_SESSION['user_id'], 'extension_officer')); ?>
    <?php require_once __DIR__ . '/includes/components/ui_kit.php';
echo vayuma_stat_grid([
    ['icon_id' => 'va-ext-farmers', 'label' => 'Farmers Supported', 'value' => $rdKpi['farmers'], 'value_aria' => $rdKpi['farmers'] === null ? 'Count not available' : '', 'hint' => $rdKpi['farmers'] === null ? 'Support count not available yet.' : 'Farmers whose requests you accepted.', 'href' => 'extension_farmers.php', 'cta' => 'Browse farmers'],
    ['icon_id' => 'va-ext-visit', 'label' => 'Farm Visits', 'value' => $rdKpi['visits'], 'value_aria' => $rdKpi['visits'] === null ? 'Count not available' : '', 'hint' => $rdKpi['visits'] === null ? 'Visit count not available yet.' : 'Visits planned and not yet recorded.', 'href' => 'extension_visits.php', 'cta' => 'View visits'],
    ['icon_id' => 'va-ext-report', 'label' => 'Farm Reports', 'value' => $rdKpi['reports'], 'value_aria' => $rdKpi['reports'] === null ? 'Count not available' : '', 'hint' => $rdKpi['reports'] === null ? 'Report count not available yet.' : 'Field reports you have written.', 'href' => 'extension_reports.php', 'cta' => 'View reports'],
    ['icon_id' => 'va-ext-advice', 'label' => 'Farmer Advisories', 'value' => $rdKpi['support'], 'value_aria' => $rdKpi['support'] === null ? 'Count not available' : '', 'hint' => $rdKpi['support'] === null ? 'Advisory count not available yet.' : 'Support requests waiting for your reply.', 'href' => 'agricultural_support_requests.php?view=received', 'cta' => 'Open crop advisory', 'tone' => (int)($rdKpi['support'] ?? 0) > 0 ? 'warn' : ''],
], 'Extension activity summaries'); ?>

  <?= vayuma_rd_role_groups($conn, $rdUserId, 'extension_officer') ?>

  <div class="vy-dash-group vy-rd-group" id="rd-tools-group">
  <h2 class="vy-dash-group__title"><?= htmlspecialchars(vayuma_rd_t('grp_tools'), ENT_QUOTES, 'UTF-8') ?></h2>
  <?php require_once __DIR__ . '/includes/workspace_components.php'; $vaQuick = vayuma_role_quick_actions('extension_officer'); if ($vaQuick): ?><?= vayuma_rd_section('rd-shortcuts', vayuma_rd_t('sec_short_t'), vayuma_rd_t('sec_short_s'), vayuma_workspace_quick_actions($vaQuick)) ?><?php endif; ?>
  <div class="va-dash-content-grid va-ext-content-grid">
    <section class="va-dash-panel va-ext-activities" aria-labelledby="extension-activities-title">
      <h2 id="extension-activities-title">Extension Activities</h2>
<div class="va-dash-feature"><div class="va-dash-feature-icon"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-farmers"></use></svg></div><div><strong>Farmer Support</strong><span>Connect with farmers and provide personalized agricultural guidance.</span></div></div>
<div class="va-dash-feature"><div class="va-dash-feature-icon"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-crop"></use></svg></div><div><strong>Crop Advisory</strong><span>Recommend suitable crops, planting practices and crop management methods.</span></div></div>
<div class="va-dash-feature"><div class="va-dash-feature-icon"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-pest"></use></svg></div><div><strong>Disease &amp; Pest Assistance</strong><span>Help farmers identify crop diseases, pests and appropriate management practices.</span></div></div>
<div class="va-dash-feature"><div class="va-dash-feature-icon"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-weather"></use></svg></div><div><strong>Climate-Smart Guidance</strong><span>Help farmers make decisions based on climate and weather information.</span></div></div>
<div class="va-dash-feature"><div class="va-dash-feature-icon"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-report"></use></svg></div><div><strong>Field Reports</strong><span>Record farm observations, challenges and recommendations.</span></div></div>
    </section>
    <section class="va-dash-panel va-ext-quick" aria-labelledby="extension-quick-title">
      <h2 id="extension-quick-title">Quick Actions</h2>
<a class="va-dash-action va-ext-action" href="extension_farmers.php"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-farmers"></use></svg><span>View / Find Farmers</span><span class="va-ext-action__arrow" aria-hidden="true"><svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span></a>
<a class="va-dash-action va-ext-action" href="extension_visits.php"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-visit"></use></svg><span>Schedule Farm Visit</span><span class="va-ext-action__arrow" aria-hidden="true"><svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span></a>
<a class="va-dash-action va-ext-action" href="extension_reports.php"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-report"></use></svg><span>Create Farm Report</span><span class="va-ext-action__arrow" aria-hidden="true"><svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span></a>
<a class="va-dash-action va-ext-action" href="feature_access.php?feature=ai"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-crop"></use></svg><span>Give Crop Advice</span><span class="va-ext-action__arrow" aria-hidden="true"><svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span></a>
<a class="va-dash-action va-ext-action" href="disease_helper.php"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-pest"></use></svg><span>Open Disease &amp; Pest Helper</span><span class="va-ext-action__arrow" aria-hidden="true"><svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span></a>
<a class="va-dash-action va-ext-action" href="feature_access.php?feature=ai"><svg class="va-ext-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=extension-1#va-ext-ai"></use></svg><span>Ask VAYUMA TRIX AI</span><span class="va-ext-action__arrow" aria-hidden="true"><svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span></a>
    </section>
    <section class="va-dash-panel va-ext-mission" aria-labelledby="extension-mission-title">
      <h2 id="extension-mission-title">VAYUMA TRIX Mission</h2>
      <p>Help connect agricultural knowledge with farmers so they can make better, climate-smart and profitable decisions.</p>
    </section>
  </div>
  </div>
  </div>
</main>
</div>
<script src="assets/js/vayuma-language.js" defer></script>
<script src="frontend/js/vayuma-ui.js?v=2" defer></script>
<?php $activePage = basename($_SERVER['PHP_SELF']); require_once __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<script src="frontend/js/mobile-ui.js?v=2" defer></script>
</body></html>
