<?php

session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/subscription_guard.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/workspace_components.php';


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
| REQUIRE COOPERATIVE ROLE
|--------------------------------------------------------------------------
*/

$role = strtolower(trim($_SESSION['role'] ?? ''));

if ($role !== 'cooperative') {
    header("Location: dashboard.php");
    exit;
}


$full_name = $_SESSION['full_name'] ?? 'Cooperative User';
require_once __DIR__ . '/includes/role_dashboard.php';
$rdUserId = (int)$_SESSION['user_id'];
$rdPending = vayuma_rd_count($conn, "SELECT COUNT(*) AS n FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id = r.offer_id WHERE o.provider_id = ? AND r.status = 'pending'", 'i', $rdUserId);
$rdMembers = null;
$rdCoopProfile = vayuma_rd_rows($conn, 'SELECT member_count FROM cooperative_profiles WHERE user_id = ? LIMIT 1', 'i', [$rdUserId], 1);
if (!empty($rdCoopProfile[0]) && is_numeric($rdCoopProfile[0]['member_count'] ?? null)) $rdMembers = number_format((int)$rdCoopProfile[0]['member_count']);
$userId = (int)$_SESSION['user_id'];
$cooperativeStats = null;
try {
    $statsStmt = $conn->prepare(
        "SELECT
            (SELECT COUNT(*) FROM produce_listings WHERE farmer_id=? AND status='available') AS listing_count,
            (SELECT COUNT(*) FROM orders WHERE seller_id=?) AS order_count,
            (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE seller_id=? AND status='paid') AS sales_total"
    );
    if (!$statsStmt) {
        throw new mysqli_sql_exception('Unable to prepare cooperative dashboard metrics.');
    }
    $statsStmt->bind_param('iii', $userId, $userId, $userId);
    if (!$statsStmt->execute() || !($result = $statsStmt->get_result())) throw new RuntimeException('Cooperative metrics unavailable');
    $cooperativeStats = $result->fetch_assoc();
    if (!$cooperativeStats) throw new RuntimeException('Cooperative metrics unavailable');
    $statsStmt->close();
} catch (Throwable $exception) {
    error_log('Cooperative dashboard metrics unavailable: ' . $exception->getMessage());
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

<title>Cooperative Dashboard | VAYUMA TRIX</title>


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


    <div class="va-dash-sidebar--section">
        MAIN
    </div>


    <a
        href="cooperative_dashboard.php"
        class="va-dash-sidebar--nav-item va-dash-sidebar--nav-item--active"
    >
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-dashboard"/></svg></span>
        Dashboard
    </a>


    <div class="va-dash-sidebar--section">
        COOPERATIVE
    </div>


    <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Member management is not available yet">
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-crops"/></svg></span>
        Members <small>Planned</small>
    </span>


    <a class="va-dash-sidebar--nav-item" href="my_produce.php">
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-crops"/></svg></span>
        Produce
    </a>


    <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Cooperative inventory is not available yet">
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-orders"/></svg></span>
        Inventory <small>Planned</small>
    </span>


    <a class="va-dash-sidebar--nav-item" href="market_connect.php">
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-marketplace"/></svg></span>
        Market Connect
    </a>


    <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Cooperative transport coordination is not available yet">
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-transport"/></svg></span>
        Transport <small>Planned</small>
    </span>


    <div class="va-dash-sidebar--section">
        SERVICES
    </div>


    <a class="va-dash-sidebar--nav-item" href="climate.php">
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-weather"/></svg></span>
        Climate Guidance
    </a>


    <a class="va-dash-sidebar--nav-item" href="feature_access.php?feature=ai">
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-ai"/></svg></span>
        VAYUMA TRIX AI
    </a>


    <span class="va-dash-sidebar--nav-item" aria-disabled="true" title="Cooperative reporting is not available yet">
        <span class="va-dash-sidebar--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg></span>
        Reports <small>Planned</small>
    </span>


    <div class="va-dash-sidebar--section">
        ACCOUNT
    </div>


    <a class="va-dash-sidebar--nav-item" href="cooperative_profile.php?from=cooperative_dashboard.php">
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
    <div class="vy-rd" data-rd-role="cooperative">
    <?= vayuma_rd_header([
        'kicker' => vayuma_rd_t('k_cooperative'),
        'title' => vayuma_greeting() . ', ' . $full_name,
        'sub' => vayuma_rd_t('sub_cooperative'),
        'unread' => vayuma_rd_unread($conn, $rdUserId),
        'quick' => vayuma_rd_quick('cooperative'),
    ]) ?>
    <?php require_once __DIR__ . "/includes/subscription_banner.php"; echo render_subscription_banner($conn, (int)$_SESSION["user_id"]); ?>
    <?php /* Next step from real records (lib/next_steps.php); renders nothing when nothing is waiting. */
    require_once __DIR__ . '/lib/next_steps.php';
    echo vayuma_ns_render(vayuma_ns_steps($conn, (int)$_SESSION['user_id'], 'cooperative')); ?>
    <?php require_once __DIR__ . '/includes/components/ui_kit.php';
            echo vayuma_stat_grid([
                ['icon' => 'cooperative', 'label' => 'Members', 'value' => $rdMembers, 'hint' => $rdMembers === null ? 'Add your member count to your cooperative profile' : 'Members on your cooperative profile', 'href' => 'cooperative_profile.php'],
                ['icon' => 'orders', 'label' => 'Member requests', 'value' => $rdPending, 'hint' => 'Pending requests on your offers', 'href' => 'stakeholder_requests.php', 'tone' => (int)($rdPending ?? 0) > 0 ? 'warn' : ''],
                ['icon' => 'crops', 'label' => 'Produce', 'value' => $cooperativeStats === null ? null : number_format((int)$cooperativeStats['listing_count']), 'hint' => $cooperativeStats === null ? 'Listing data is unavailable' : 'Available listings on your account', 'href' => 'my_produce.php'],
                ['icon' => 'marketplace', 'label' => 'Market Orders', 'value' => $cooperativeStats === null ? null : number_format((int)$cooperativeStats['order_count']), 'hint' => $cooperativeStats === null ? 'Order data is unavailable' : 'Orders for your listings'],
                ['icon' => 'money', 'label' => 'Sales', 'value' => $cooperativeStats === null ? null : 'KES ' . number_format((float)$cooperativeStats['sales_total'], 2), 'hint' => $cooperativeStats === null ? 'Payment data is unavailable' : 'Verified paid orders', 'tone' => $cooperativeStats !== null && (float)$cooperativeStats['sales_total'] > 0 ? 'ok' : ''],
            ], 'Cooperative summary'); ?>

    <?= vayuma_rd_role_groups($conn, $rdUserId, 'cooperative') ?>

    <?php require_once __DIR__ . '/includes/workspace_components.php'; ?>
    <?= vayuma_rd_section('rd-tools', vayuma_rd_t('sec_tools_t'), vayuma_rd_t('sec_tools_s'), vayuma_workspace_quick_actions(vayuma_role_quick_actions('cooperative'))) ?>
    </div>
</main>


</div>


<script src="frontend/js/vayuma-ui.js?v=2" defer></script>
<script src="assets/js/vayuma-language.js?v=language-5" defer></script>
<?php $activePage = basename($_SERVER['PHP_SELF']); require_once __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<script src="frontend/js/mobile-ui.js?v=2" defer></script>
</body>

</html>
