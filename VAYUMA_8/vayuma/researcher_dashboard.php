<?php
session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/subscription_guard.php';

/*
|--------------------------------------------------------------------------
| RESEARCHER DASHBOARD
|--------------------------------------------------------------------------
*/

/* Protect dashboard */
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

if ($role !== 'researcher') {
    header("Location: dashboard.php");
    exit;
}

/* User information */
$full_name = $_SESSION['full_name'] ?? 'Researcher';
require_once __DIR__ . '/includes/role_dashboard.php';
$rdUserId = (int)$_SESSION['user_id'];
$rdKpi = [
    'sent' => vayuma_rd_count($conn, 'SELECT COUNT(*) AS n FROM stakeholder_offer_requests WHERE requester_id = ?', 'i', $rdUserId),
    'accepted' => vayuma_rd_count($conn, "SELECT COUNT(*) AS n FROM stakeholder_offer_requests WHERE requester_id = ? AND status IN ('accepted','completed')", 'i', $rdUserId),
    'incoming' => vayuma_rd_count($conn, "SELECT COUNT(*) AS n FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id = r.offer_id WHERE o.provider_id = ? AND r.status = 'pending'", 'i', $rdUserId),
    'offers' => vayuma_rd_count($conn, 'SELECT COUNT(*) AS n FROM stakeholder_offers WHERE provider_id = ?', 'i', $rdUserId),
];

?>
<!DOCTYPE html>
<html lang="<?= vayuma_html_lang() ?>" data-va-boot="stakeholder">
<head><?php require __DIR__ . '/includes/pwa.php'; ?>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">

<title>Researcher Dashboard | VAYUMA TRIX</title>

<link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="frontend/css/components.css">
<link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
<link rel="stylesheet" href="frontend/css/layout.css">
<link rel="stylesheet" href="frontend/css/pages.css">
<link rel="stylesheet" href="frontend/css/dashboard-shell.css">
<link rel="stylesheet" href="frontend/css/dashboard-shell-transitions.css">
<style>
</style>
<link rel="stylesheet" href="assets/css/dashboard-layout.css?v=dashboard-ui-6">

<link rel="stylesheet" href="frontend/css/mobile-app.css?v=5"></head>

<body class="m-has-nav">
<div class="va-dash-layout">


<div class="va-sidebar-overlay" id="vaSidebarOverlay"></div>
<!-- SIDEBAR -->

<aside class="va-dash-sidebar" id="vaDashSidebar">

    <?php require __DIR__ . '/includes/dashboard_brand.php'; ?>
    <?php require __DIR__ . '/includes/dashboard_category_link.php'; ?>

    <div class="nav-title">MAIN</div>

    <a class="va-dash-sidebar--nav-item va-dash-sidebar--nav-item--active" href="researcher_dashboard.php" aria-current="page">
        <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-dashboard"/></svg> <span>Dashboard</span>
    </a>

    <div class="nav-title">RESEARCH</div>

    <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Research projects are not available yet">
        <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg> <span>Research Projects</span>
        <small>Planned</small>
    </span>

    <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Research analytics are not available yet">
        <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg> <span>Data & Analytics</span>
        <small>Planned</small>
    </span>

    <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Crop research tools are not available yet">
        <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-crops"/></svg> <span>Crop Studies</span>
        <small>Planned</small>
    </span>

    <a class="va-dash-sidebar--nav-item" href="climate.php">
        <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-weather"/></svg> <span>Climate Guidance</span>
    </a>

    <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Field trial tools are not available yet">
        <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-soil"/></svg> <span>Field Trials</span>
        <small>Planned</small>
    </span>

    <div class="nav-title">COLLABORATION</div>

    <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Researcher collaboration tools are not available yet">
        <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-crops"/></svg> <span>Farmers</span>
        <small>Planned</small>
    </span>

    <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Researcher collaboration tools are not available yet">
        <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg> <span>Collaborations</span>
        <small>Planned</small>
    </span>

    <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Research reports are not available yet">
        <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg> <span>Reports</span>
        <small>Planned</small>
    </span>

    <div class="nav-title">ACCOUNT</div>

    <a class="va-dash-sidebar--nav-item" href="researcher_profile.php?from=researcher_dashboard.php">
        <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-profile"/></svg> <span>My Profile</span>
    </a>



    <?php vayuma_language_selector(); ?>

    <div class="va-sidebar--bottom" aria-label="Account utilities">
      <a class="va-dash-sidebar--nav-item" href="subscription.php"><svg class="va-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261218#va-icon-subscription"/></svg> <span>Subscription</span></a>
      <a class="va-dash-sidebar--nav-item" href="auth/logout.php">
        <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-logout"/></svg> <span>Logout</span>
    </a>
    </div>
</aside>


<!-- MAIN CONTENT -->

<main class="va-dash-main">


    <div class="va-dash-topbar vy-user-menu__dashboard-header">
    <button type="button" class="va-mobile-menu-btn" aria-controls="vaDashSidebar" aria-expanded="false" aria-label="Open navigation"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg></button>

        <div class="va-dash-search">
            <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg> &nbsp; Search VAYUMA · Planned
        </div>

        <?php require __DIR__ . '/includes/header_user_menu.php'; ?>

    </div>


    <?= vayuma_rd_assets() ?>
    <div class="vy-rd" data-rd-role="researcher">
    <?= vayuma_rd_header([
        'kicker' => vayuma_rd_t('k_researcher'),
        'title' => vayuma_greeting() . ', ' . $full_name,
        'sub' => vayuma_rd_t('sub_researcher'),
        'unread' => vayuma_rd_unread($conn, $rdUserId),
        'quick' => vayuma_rd_quick('researcher'),
    ]) ?>
    <?php require_once __DIR__ . "/includes/subscription_banner.php"; echo render_subscription_banner($conn, (int)$_SESSION["user_id"]); ?>
    <?php /* Next step from real records (lib/next_steps.php); renders nothing when nothing is waiting. */
    require_once __DIR__ . '/lib/next_steps.php';
    echo vayuma_ns_render(vayuma_ns_steps($conn, (int)$_SESSION['user_id'], 'researcher')); ?>
    <?php require_once __DIR__ . '/includes/components/ui_kit.php';
echo vayuma_stat_grid([
        ['icon' => 'orders', 'label' => 'Requests sent', 'value' => $rdKpi['sent'], 'hint' => 'Your requests to other members (all statuses).', 'href' => 'stakeholder_requests.php'],
        ['icon' => 'checkmark', 'label' => 'Accepted replies', 'value' => $rdKpi['accepted'], 'hint' => 'Requests a member has accepted.', 'href' => 'stakeholder_requests.php', 'tone' => (int)($rdKpi['accepted'] ?? 0) > 0 ? 'ok' : ''],
        ['icon' => 'help', 'label' => 'Incoming requests', 'value' => $rdKpi['incoming'], 'hint' => 'Pending requests on your offers.', 'href' => 'stakeholder_requests.php', 'tone' => (int)($rdKpi['incoming'] ?? 0) > 0 ? 'warn' : ''],
        ['icon' => 'tag', 'label' => 'Your offers', 'value' => $rdKpi['offers'], 'hint' => 'Data, services or collaborations you published.', 'href' => 'stakeholder_offers.php?view=manage'],
    ], 'Research summary'); ?>

    <?= vayuma_rd_role_groups($conn, $rdUserId, 'researcher') ?>

    <?php require_once __DIR__ . '/includes/workspace_components.php'; ?>
    <?= vayuma_rd_section('rd-tools', vayuma_rd_t('sec_tools_t'), vayuma_rd_t('sec_tools_s'), vayuma_workspace_quick_actions(vayuma_role_quick_actions('researcher'))) ?>
    </div>
</main>
</div>

<script src="frontend/js/vayuma-ui.js?v=2" defer></script>
<script src="assets/js/vayuma-language.js?v=language-5" defer></script>
<?php $activePage = basename($_SERVER['PHP_SELF']); require_once __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<script src="frontend/js/mobile-ui.js?v=2" defer></script>
</body>
</html>
