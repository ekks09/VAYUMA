<?php

session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/subscription_guard.php';
require_once __DIR__ . '/config/db.php';


/*
|--------------------------------------------------------------------------
| REQUIRE LOGIN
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
| REQUIRE FINANCIAL INSTITUTION ROLE
|--------------------------------------------------------------------------
*/

$role = strtolower(trim($_SESSION['role'] ?? ''));

if ($role !== 'financial_institution') {
    header("Location: dashboard.php");
    exit;
}


$full_name = $_SESSION['full_name'] ?? 'Financial Institution';
require_once __DIR__ . '/includes/role_dashboard.php';
$rdUserId = (int)$_SESSION['user_id'];
$rdKpi = [
    'pending' => vayuma_rd_count($conn, "SELECT COUNT(*) AS n FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id = r.offer_id WHERE o.provider_id = ? AND r.status = 'pending'", 'i', $rdUserId),
    'accepted' => vayuma_rd_count($conn, "SELECT COUNT(*) AS n FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id = r.offer_id WHERE o.provider_id = ? AND r.status IN ('accepted','completed')", 'i', $rdUserId),
    'offers' => vayuma_rd_count($conn, 'SELECT COUNT(*) AS n FROM stakeholder_offers WHERE provider_id = ?', 'i', $rdUserId),
];
$verifiedCooperatives = null;
try {
    $cooperativeResult = $conn->query("SELECT COUNT(*) AS total FROM stakeholder_profiles WHERE role='cooperative' AND verification_status='verified'");
    if (!$cooperativeResult) {
        throw new mysqli_sql_exception('Unable to count verified cooperative partners.');
    }
    $row = $cooperativeResult->fetch_assoc();
    if (!$row || !array_key_exists('total', $row)) throw new RuntimeException('Cooperative count unavailable');
    $verifiedCooperatives = $row['total'];
} catch (Throwable $exception) {
    error_log('Verified cooperative count unavailable to finance dashboard: ' . $exception->getMessage());
}

?>

<!DOCTYPE html>
<html lang="<?= vayuma_html_lang() ?>" data-va-boot="stakeholder">

<head><?php require __DIR__ . '/includes/pwa.php'; ?>

<meta charset="UTF-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1.0, viewport-fit=cover, interactive-widget=resizes-content"
>

<title>Financial Dashboard | VAYUMA TRIX</title>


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


    <div class="va-dash-sidebar--section">
        MAIN
    </div>


    <a
        href="finance_dashboard.php"
        class="va-dash-sidebar--nav-item va-dash-sidebar--nav-item--active"
    >
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-dashboard"/></svg></span>
        Dashboard
    </a>


    <div class="va-dash-sidebar--section">
        AGRICULTURAL FINANCE
    </div>


    <a class="va-dash-sidebar--nav-item" href="stakeholder_directory.php">
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-crops"/></svg></span>
        Partner Directory
    </a>


    <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Loan request management is not available yet">
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-bank"/></svg></span>
        Loan Requests <small>Planned</small>
    </span>


    <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Financing management is not available yet">
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-money"/></svg></span>
        Financing <small>Planned</small>
    </span>


    <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Insurance management is not available yet">
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg></span>
        Insurance <small>Planned</small>
    </span>


    <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Financing portfolio is not available yet">
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg></span>
        Portfolio <small>Planned</small>
    </span>


    <div class="va-dash-sidebar--section">
        VAYUMA NETWORK
    </div>


    <a class="va-dash-sidebar--nav-item" href="stakeholder_directory.php">
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-crops"/></svg></span>
        Partner Directory
    </a>


    <a class="va-dash-sidebar--nav-item" href="market_connect.php">
        <span class="va-dash-sidebar--icon">📈</span>
        Marketplace
    </a>


    <a class="va-dash-sidebar--nav-item" href="feature_access.php?feature=ai">
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-ai"/></svg></span>
        VAYUMA TRIX AI
    </a>


    <div class="va-dash-sidebar--section">
        ACCOUNT
    </div>


    <a class="va-dash-sidebar--nav-item" href="finance_profile.php?from=finance_dashboard.php">
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-profile"/></svg></span>
        My Profile
    </a>





    <?php vayuma_language_selector(); ?>

    <div class="va-sidebar--bottom" aria-label="Account utilities">
      <a class="va-dash-sidebar--nav-item" href="subscription.php"><svg class="va-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261218#va-icon-subscription"/></svg> <span>Subscription</span></a>
      <a class="va-dash-sidebar--nav-item" href="auth/logout.php">
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-logout"/></svg></span>
        Logout
    </a>
    </div>
</aside>


<!-- MAIN -->

<main class="va-dash-main">



    <div class="va-dash-topbar vy-user-menu__dashboard-header">
    <button type="button" class="va-mobile-menu-btn" aria-controls="vaDashSidebar" aria-expanded="false" aria-label="Open navigation"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg></button>


        <div class="va-dash-search">
            <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg> &nbsp; Search VAYUMA · Planned
        </div>


        <?php require __DIR__ . '/includes/header_user_menu.php'; ?>


    </div>


    <?= vayuma_rd_assets() ?>
    <div class="vy-rd" data-rd-role="financial_institution">
    <?= vayuma_rd_header([
        'kicker' => vayuma_rd_t('k_financial_institution'),
        'title' => vayuma_greeting() . ', ' . $full_name,
        'sub' => vayuma_rd_t('sub_financial_institution'),
        'unread' => vayuma_rd_unread($conn, $rdUserId),
        'quick' => vayuma_rd_quick('financial_institution'),
    ]) ?>
    <?php require_once __DIR__ . "/includes/subscription_banner.php"; echo render_subscription_banner($conn, (int)$_SESSION["user_id"]); ?>
    <?php /* Next step from real records (lib/next_steps.php); renders nothing when nothing is waiting. */
    require_once __DIR__ . '/lib/next_steps.php';
    echo vayuma_ns_render(vayuma_ns_steps($conn, (int)$_SESSION['user_id'], 'financial_institution')); ?>
    <?php require_once __DIR__ . '/includes/components/ui_kit.php';
            echo vayuma_stat_grid([
                ['icon' => 'orders', 'label' => 'Financing requests', 'value' => $rdKpi['pending'], 'hint' => 'Pending requests on your financing offers', 'href' => 'stakeholder_requests.php', 'tone' => (int)($rdKpi['pending'] ?? 0) > 0 ? 'warn' : ''],
                ['icon' => 'checkmark', 'label' => 'Accepted requests', 'value' => $rdKpi['accepted'], 'hint' => 'Requests you accepted or completed', 'href' => 'stakeholder_requests.php'],
                ['icon' => 'money', 'label' => 'Your offers', 'value' => $rdKpi['offers'], 'hint' => 'Financing and insurance offers you published', 'href' => 'stakeholder_offers.php?view=manage'],
                ['icon' => 'bank', 'label' => 'Cooperatives', 'value' => $verifiedCooperatives === null ? null : number_format((int)$verifiedCooperatives), 'hint' => $verifiedCooperatives === null ? 'Partner data is unavailable' : 'Verified cooperatives on VAYUMA', 'href' => 'stakeholder_directory.php?role=cooperative'],
            ], 'Finance summary'); ?>

    <?= vayuma_rd_role_groups($conn, $rdUserId, 'financial_institution') ?>

    <?php require_once __DIR__ . '/includes/workspace_components.php'; ?>
    <?= vayuma_rd_section('rd-tools', vayuma_rd_t('sec_tools_t'), vayuma_rd_t('sec_tools_s'), vayuma_workspace_quick_actions(vayuma_role_quick_actions('financial_institution'))) ?>
    </div>
</main>


</div>


<?php $activePage = basename($_SERVER['PHP_SELF']); require_once __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<script src="frontend/js/mobile-ui.js?v=2" defer></script>
<script src="frontend/js/vayuma-ui.js?v=2" defer></script>
<script src="assets/js/vayuma-language.js?v=language-5" defer></script>
</body>

</html>
