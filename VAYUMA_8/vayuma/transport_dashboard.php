<?php

session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/subscription_guard.php';


/*
|--------------------------------------------------------------------------
| PROTECT DASHBOARD
|--------------------------------------------------------------------------
*/

if (
    !isset($_SESSION['user_id']) ||
    !isset($_SESSION['logged_in']) ||
    $_SESSION['logged_in'] !== true
) {

    header("Location: login.php");
    exit;
}


/*
|--------------------------------------------------------------------------
| CHECK ROLE
|--------------------------------------------------------------------------
*/

if (
    !isset($_SESSION['role']) ||
    $_SESSION['role'] !== 'transport_provider'
) {

    header("Location: dashboard.php");
    exit;
}


$full_name = $_SESSION['full_name'] ?? "Transport Provider";
require_once __DIR__ . '/includes/workspace_components.php';
$transportSummary = vayuma_transport_summary($conn, (int)$_SESSION['user_id']);
require_once __DIR__ . '/includes/role_dashboard.php';
$transportUserId = (int)$_SESSION['user_id'];
$transportDelivered = vayuma_rd_count($conn, "SELECT COUNT(*) AS n FROM delivery_requests WHERE transport_provider_id = ? AND status = 'delivered'", 'i', $transportUserId);

?>

<!DOCTYPE html>

<html lang="<?= vayuma_html_lang() ?>" data-va-boot="stakeholder">

<head><?php require __DIR__ . '/includes/pwa.php'; ?>

<meta charset="UTF-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1.0, viewport-fit=cover, interactive-widget=resizes-content"
>

<title>Transport Dashboard | VAYUMA TRIX</title>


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
<link rel="stylesheet" href="frontend/css/mobile-app.css?v=5">

</head>


<body class="m-has-nav">
<div class="va-dash-layout">


<div class="va-sidebar-overlay" id="vaSidebarOverlay"></div>
<!-- SIDEBAR -->

<aside class="va-dash-sidebar" id="vaDashSidebar">

    <?php require __DIR__ . '/includes/dashboard_brand.php'; ?>
    <?php require __DIR__ . '/includes/dashboard_category_link.php'; ?>


    <div class="menu-title">
        MAIN
    </div>

    <div class="menu">

        <a class="va-dash-sidebar--nav-item va-dash-sidebar--nav-item--active" href="transport_dashboard.php" aria-current="page">
            <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-dashboard"/></svg> Dashboard
        </a>

        <a class="va-dash-sidebar--nav-item" href="transport_deliveries.php">
            <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-orders"/></svg> Transport Requests
        </a>

        <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Vehicle management is not available yet">
            <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-transport"/></svg> My Vehicles
            <small>Planned</small>
        </span>

        <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Delivery status management is not available yet">
            <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg> Active Deliveries
            <small>Planned</small>
        </span>

        <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Delivery history is not available yet">
            <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg> Delivery History
            <small>Planned</small>
        </span>

    </div>


    <div class="menu-title">
        SERVICES
    </div>

    <div class="menu">

        <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Farmer directory is not available yet">
            <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-crops"/></svg> Farmers
            <small>Planned</small>
        </span>

        <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Buyer directory is not available yet">
            <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-marketplace"/></svg> Buyers
            <small>Planned</small>
        </span>

        <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Earnings tracking is not available yet">
            <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg> Earnings
            <small>Planned</small>
        </span>

    </div>


    <div class="menu-title">
        ACCOUNT
    </div>

    <div class="menu">

        <a class="va-dash-sidebar--nav-item" href="transport_profile.php?from=transport_dashboard.php">
            <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-profile"/></svg> My Profile
        </a>



    </div>

    <?php vayuma_language_selector(); ?>

    <div class="va-sidebar--bottom" aria-label="Account utilities">
      <a class="va-dash-sidebar--nav-item" href="subscription.php"><svg class="va-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261218#va-icon-subscription"/></svg> <span>Subscription</span></a>
      <a class="va-dash-sidebar--nav-item" href="auth/logout.php">
            <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-logout"/></svg> Logout
        </a>
    </div>
</aside>


<!-- MAIN CONTENT -->

<main class="va-dash-main">



    <div class="va-dash-topbar vy-user-menu__dashboard-header">
    <button type="button" class="va-mobile-menu-btn" aria-controls="vaDashSidebar" aria-expanded="false" aria-label="Open navigation"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg></button>

        <div class="va-dash-search">
            <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg> Search VAYUMA · Planned
        </div>

        <?php require __DIR__ . '/includes/header_user_menu.php'; ?>

    </div>


    <?= vayuma_rd_assets() ?>
    <div class="vy-rd" data-rd-role="transport_provider">
    <?= vayuma_rd_header([
        'kicker' => vayuma_rd_t('k_transport_provider'),
        'title' => vayuma_greeting() . ', ' . $full_name,
        'sub' => vayuma_rd_t('sub_transport_provider'),
        'unread' => vayuma_rd_unread($conn, $transportUserId),
        'quick' => vayuma_rd_quick('transport_provider'),
    ]) ?>

    <?php require_once __DIR__ . "/includes/subscription_banner.php"; echo render_subscription_banner($conn, (int)$_SESSION["user_id"]); ?>
    <?php /* Next step from real records (lib/next_steps.php); renders nothing when nothing is waiting. */
    require_once __DIR__ . '/lib/next_steps.php';
    echo vayuma_ns_render(vayuma_ns_steps($conn, (int)$_SESSION['user_id'], 'transport_provider')); ?>
    <?php require_once __DIR__ . '/includes/components/ui_kit.php';
        echo vayuma_stat_grid([
            ['icon' => 'transport', 'label' => 'Available Requests', 'value' => $transportSummary['open'] !== null ? (int)$transportSummary['open'] : null, 'hint' => $transportSummary['open'] !== null ? 'open request' . ((int)$transportSummary['open'] === 1 ? '' : 's') . ' on the network.' : 'Browse available transport requests.', 'href' => 'transport_deliveries.php', 'cta' => 'View transport requests', 'tone' => (int)($transportSummary['open'] ?? 0) > 0 ? 'warn' : ''],
            ['icon' => 'checkmark', 'label' => 'Active Deliveries', 'value' => $transportSummary['active'] !== null ? (int)$transportSummary['active'] : null, 'hint' => $transportSummary['active'] !== null ? 'assigned to you and in progress.' : 'Deliveries assigned to you appear here.', 'href' => 'transport_deliveries.php', 'cta' => 'Manage deliveries', 'tone' => (int)($transportSummary['active'] ?? 0) > 0 ? 'ok' : ''],
            ['icon' => 'checkmark', 'label' => 'Completed', 'value' => $transportDelivered, 'hint' => $transportDelivered === null ? 'Delivery history is not available right now.' : 'deliveries you have completed.', 'href' => 'transport_deliveries.php'],
            ['icon' => 'money', 'label' => 'Earnings', 'value' => null, 'hint' => 'Earnings and delivery history are planned and not available yet.'],
        ], 'Transport summary'); ?>

    <?= vayuma_rd_role_groups($conn, $transportUserId, 'transport_provider') ?>

    <?= vayuma_rd_section('rd-tools', vayuma_rd_t('sec_tools_t'), vayuma_rd_t('sec_tools_s'), vayuma_workspace_quick_actions(vayuma_role_quick_actions('transport_provider'))) ?>
    </div>

</main>
</div>


<script src="frontend/js/vayuma-ui.js?v=2" defer></script>
<script src="assets/js/vayuma-language.js?v=language-5" defer></script>
<?php $activePage = basename($_SERVER['PHP_SELF']); require_once __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<script src="frontend/js/mobile-ui.js?v=2" defer></script>
</body>

</html>
