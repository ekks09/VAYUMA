<?php

session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . "/config/db.php";
require_once __DIR__ . '/subscription_guard.php';
require_once __DIR__ . '/includes/role_routes.php';
require_once __DIR__ . '/includes/workspace_components.php';

if (!isset($_SESSION["user_id"]) || ($_SESSION["logged_in"] ?? false) !== true) {
    header("Location: login.php");
    exit;
}

$role = strtolower(trim($_SESSION["role"] ?? ""));
// This route is the strategic-partner dashboard; other roles have dedicated routes.
if ($role !== 'strategic_partner') { header('Location: dashboard.php'); exit; }

$dashboards = [
    "input_supplier" => ["Input Supplier", "crops", "Manage farm inputs and support farmers.", [["📦", "Inventory", "Manage seeds, fertiliser, equipment and stock."], ["🛒", "Farmer Requests", "Respond to input requests from farmers."], ["🚚", "Delivery", "Plan deliveries to your customers."]]],
    "manufacturer" => ["Manufacturer", "farm", "Source agricultural raw materials and manage production.", [["🌽", "Raw Material Marketplace", "Find produce supplied through VAYUMA."], ["🏭", "Production", "Plan production requirements and capacity."], ["📦", "Warehousing", "Coordinate storage of raw materials and products."]]],
    "warehouse_provider" => ["Warehouse Provider", "warehouse", "Make storage capacity visible across the value chain.", [["🏢", "Storage Capacity", "Publish available storage space."], ["📥", "Storage Requests", "Review produce storage requests."], ["✅", "Inventory Records", "Track incoming and outgoing goods."]]],
    "retailer" => ["Retailer", "marketplace", "Source agricultural products and serve your customers.", [["🛒", "Marketplace", "Find products from farmers and suppliers."], ["📦", "Orders", "Manage purchase orders and deliveries."], ["📋️", "Retail Catalogue", "Organise products for resale."]]],
    "agribusiness" => ["Agribusiness / Trader", "tag", "Aggregate, trade and distribute agricultural produce.", [["🌽", "Produce Marketplace", "Discover available produce."], ["✅", "Supplier Network", "Connect with farmers and cooperatives."], ["🚚", "Distribution", "Coordinate transport and deliveries."]]],
    "veterinary_officer" => ["Veterinary Officer", "veterinary", "Support healthy livestock and connect with farmers.", [["🐄", "Livestock Requests", "View livestock-health service requests."], ["✅", "Advisories", "Publish animal-health guidance."], ["✅", "Appointments", "Manage field visits and consultations."]]],
    "insurance_provider" => ["Insurance Provider", "money", "Offer agricultural insurance and manage risk services.", [["✅", "Insurance Products", "Manage crop and livestock cover."], ["✅", "Applications", "Review insurance applications."], ["✅", "Claims", "Track claims and risk assessments."]]],
    "government_officer" => ["Government Officer", "globe", "Coordinate agricultural programmes and public services.", [["📋", "Programmes", "Publish government programmes and opportunities."], ["✅", "Agricultural Insights", "Review ecosystem data and trends."], ["✅", "Verification", "Support farmer and stakeholder verification."]]],
    "ngo_partner" => ["NGO / Development Partner", "ngo", "Deliver agricultural development programmes and support.", [["🌾", "Projects", "Manage agricultural development projects."], ["🎓", "Training", "Publish farmer training opportunities."], ["📋", "Grants", "Share grant and support programmes."]]],
    "agricultural_service_provider" => ["Agricultural Service Provider", "agricultural-services", "Offer practical services that help farms thrive.", [["📋", "Service Catalogue", "List machinery, irrigation, spraying and other services."], ["✅", "Bookings", "Manage farmer service bookings."], ["✅", "Service Areas", "Set the locations you serve."]]],
    "strategic_partner" => ["Strategic Partner", "target", "Collaborate with VAYUMA through a tailored strategic partnership.", [["✅", "Partnership", "Coordinate your partnership activities."], ["✅", "Impact", "Track shared agricultural impact."], ["🌍", "Network", "Connect across the VAYUMA ecosystem."]]],
];

if (!isset($dashboards[$role])) {
    header("Location: dashboard.php");
    exit;
}

[$role_name, $icon, $intro, $cards] = $dashboards[$role];
$user_id = (int) $_SESSION["user_id"];
$profile = null;
try {
    $stmt = $conn->prepare("SELECT organization_name, county, service_focus FROM stakeholder_profiles WHERE user_id = ? LIMIT 1");
    if (!$stmt) throw new RuntimeException('Partner profile prepare failed');
    $stmt->bind_param("i", $user_id);
    if (!$stmt->execute() || !($result = $stmt->get_result())) throw new RuntimeException('Partner profile lookup failed');
    $profile = $result->fetch_assoc();
    $stmt->close();
} catch (Throwable $exception) {
    error_log('Strategic partner profile unavailable: ' . $exception->getMessage());
    http_response_code(503);
    exit('Your dashboard is temporarily unavailable. Please try again later.');
}

if (!$profile) {
    header("Location: stakeholder_profile.php");
    exit;
}

$full_name = $_SESSION["full_name"] ?? "Member";
?>
<!doctype html>
<html lang="<?= vayuma_html_lang() ?>" data-va-boot="stakeholder">
<head><?php require __DIR__ . '/includes/pwa.php'; ?>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <title><?php echo htmlspecialchars($role_name, ENT_QUOTES, "UTF-8"); ?> Dashboard | VAYUMA TRIX</title>
    <link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="frontend/css/components.css">
<link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
<link rel="stylesheet" href="frontend/css/layout.css">
<link rel="stylesheet" href="frontend/css/pages.css">
<link rel="stylesheet" href="frontend/css/dashboard-shell.css">
<style>
</style>
<link rel="stylesheet" href="assets/css/dashboard-layout.css?v=dashboard-ui-6">
<link rel="stylesheet" href="frontend/css/mobile-app.css?v=5">
</head>
<body class="m-has-nav">
<div class="va-dash-layout"><?php
$dashboardLinks = ['Dashboard' => 'stakeholder_dashboard.php', 'Marketplace' => 'market_connect.php', 'Exchange' => 'stakeholder_offers.php', 'Requests' => 'stakeholder_requests.php', 'Edit profile' => 'stakeholder_profile.php?from=stakeholder_dashboard.php'];
require __DIR__ . '/includes/dashboard_generic_sidebar.php'; ?>
    <main class="shell va-generic-main">
        <header class="top vy-user-menu__stakeholder-header"><button type="button" class="va-mobile-menu-btn" aria-controls="vaDashSidebar" aria-expanded="false" aria-label="Open navigation"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg></button><div class="brand">VAYUMA TRIX<small>AGRITECH INNOVATIONS KENYA</small></div><?php require __DIR__ . '/includes/header_user_menu.php'; ?></header>
        <?php require_once __DIR__ . '/includes/role_dashboard.php'; echo vayuma_rd_assets(); ?>
        <div class="vy-rd" data-rd-role="strategic_partner">
        <?= vayuma_rd_header([
            'kicker' => vayuma_rd_t('k_generic', $role_name),
            'title' => vayuma_greeting() . ', ' . $full_name,
            'sub' => $intro . ' ' . vayuma_rd_t('sub_generic'),
            'unread' => vayuma_rd_unread($conn, $user_id),
            'quick' => vayuma_rd_quick($role),
        ]) ?>
        <?php require_once __DIR__ . "/includes/subscription_banner.php"; echo render_subscription_banner($conn, (int)$_SESSION["user_id"]); ?>
        <?php /* Next step from real records (lib/next_steps.php); renders nothing when nothing is waiting. */
        require_once __DIR__ . '/lib/next_steps.php';
        echo vayuma_ns_render(vayuma_ns_steps($conn, $user_id, $role, ['current_page' => 'stakeholder_dashboard.php'])); ?>
        <?= vayuma_rd_role_groups($conn, $user_id, $role) ?>
        <?php $vaQuick = vayuma_role_quick_actions($role); if ($vaQuick): ?><div class="va-ws-quickwrap"><h2>Quick actions</h2><?= vayuma_workspace_quick_actions($vaQuick) ?></div><?php endif; ?><section class="profile"><div><h2><?php echo htmlspecialchars($profile["organization_name"], ENT_QUOTES, "UTF-8"); ?></h2><p><?php echo htmlspecialchars($profile["county"], ENT_QUOTES, "UTF-8"); ?><?php echo $profile["service_focus"] ? " · " . htmlspecialchars($profile["service_focus"], ENT_QUOTES, "UTF-8") : ""; ?></p></div><a class="va-dash-sidebar--nav-item button" href="stakeholder_profile.php?from=stakeholder_dashboard.php">Edit Profile</a></section>
        <h2 class="section-title">Your workspace</h2>
        <?php require_once __DIR__ . '/includes/components/ui_kit.php';
        echo vayuma_bento_grid([
            vayuma_bento_card(['icon' => 'cooperative', 'title' => 'Partnership activities', 'text' => 'Dedicated partnership coordination tools are not available yet.', 'badge' => ['Planned', 'info'], 'stagger' => 0]),
            vayuma_bento_card(['icon' => 'target', 'title' => 'Impact reporting', 'text' => 'Partnership impact tracking is not available yet.', 'badge' => ['Planned', 'info'], 'stagger' => 1]),
            vayuma_bento_card(['icon' => 'globe', 'title' => 'Stakeholder directory', 'text' => 'Browse stakeholder profiles and their verification status.', 'href' => 'stakeholder_directory.php', 'cta' => 'Browse directory', 'stagger' => 2]),
        ], 'Your workspace'); ?>
        </div>
    </main>
</div>
<?php $activePage = basename($_SERVER['PHP_SELF']); require_once __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<script src="frontend/js/mobile-ui.js?v=2" defer></script>
<script src="frontend/js/vayuma-ui.js?v=2" defer></script>
<script src="assets/js/vayuma-language.js?v=language-5" defer></script>
</body>
</html>
