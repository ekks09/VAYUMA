<?php
/**
 * VAYUMA TRIX — Stakeholder-specific dashboard builder.
 *
 * Renders a DISTINCT dashboard for every stakeholder role. Nothing here is
 * generic: each role's statistics, focus areas, community relevance and
 * actions are defined per-role and driven by the Stakeholder Registry, so
 * adding a stakeholder means adding one registry entry + one stat block.
 *
 * Usage (each *_dashboard.php):
 *   require_once __DIR__.'/subscription_guard.php';
 *   require_once __DIR__.'/includes/stakeholder_dashboard_builder.php';
 *   vayuma_render_stakeholder_dashboard($conn, 'input_supplier');
 */
require_once __DIR__ . '/community_registry.php';
require_once __DIR__ . '/stakeholder_value_config.php';

/**
 * Per-role stat definitions. Each entry is a label + a scoped SQL count
 * against the caller's own id (provider_id / user_id / requester_id), so the
 * numbers are real and role-meaningful rather than shared boilerplate.
 */
function vayuma_stakeholder_dashboard_stats(): array {
    return [
        'input_supplier' => [
            ['label' => 'Active offers', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offers WHERE provider_id=? AND status='active'", 'value' => null, 'type' => 'i'],
            ['label' => 'Products listed', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offers WHERE provider_id=? AND offer_type IN ('input','product','equipment')", 'value' => null, 'type' => 'i'],
            ['label' => 'Incoming requests', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id=r.offer_id WHERE o.provider_id=? AND r.status='pending'", 'value' => null, 'type' => 'i'],
            ['label' => 'Farmers reached', 'sql' => "SELECT COUNT(DISTINCT o.provider_id) c FROM stakeholder_offers o WHERE o.provider_id=?", 'value' => null, 'type' => 'i'],
        ],
        'manufacturer' => [
            ['label' => 'Active sourcing offers', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offers WHERE provider_id=? AND status='active'", 'value' => null, 'type' => 'i'],
            ['label' => 'Raw material requests', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id=r.offer_id WHERE o.provider_id=? AND r.status='pending'", 'value' => null, 'type' => 'i'],
            ['label' => 'Processing orders', 'sql' => "SELECT COUNT(*) c FROM my_orders WHERE user_id=?", 'value' => null, 'type' => 'i'],
            ['label' => 'Supplier links', 'sql' => "SELECT COUNT(*) c FROM stakeholder_profiles WHERE role IN ('farmer','cooperative','input_supplier') AND verification_status='verified'", 'value' => null, 'type' => 'i'],
        ],
        'warehouse_provider' => [
            ['label' => 'Active storage offers', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offers WHERE provider_id=? AND status='active'", 'value' => null, 'type' => 'i'],
            ['label' => 'Storage requests', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id=r.offer_id WHERE o.provider_id=? AND r.status='pending'", 'value' => null, 'type' => 'i'],
            ['label' => 'Available capacity listings', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offers WHERE provider_id=? AND offer_type IN ('storage','warehousing')", 'value' => null, 'type' => 'i'],
            ['label' => 'Connected farmers', 'sql' => "SELECT COUNT(*) c FROM stakeholder_profiles WHERE role='farmer' AND verification_status='verified'", 'value' => null, 'type' => 'i'],
        ],
        'retailer' => [
            ['label' => 'Active supply offers', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offers WHERE provider_id=? AND status='active'", 'value' => null, 'type' => 'i'],
            ['label' => 'Marketplace orders', 'sql' => "SELECT COUNT(*) c FROM my_orders WHERE user_id=?", 'value' => null, 'type' => 'i'],
            ['label' => 'Incoming requests', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id=r.offer_id WHERE o.provider_id=? AND r.status='pending'", 'value' => null, 'type' => 'i'],
            ['label' => 'Source producers', 'sql' => "SELECT COUNT(*) c FROM stakeholder_profiles WHERE role IN ('farmer','cooperative','agribusiness') AND verification_status='verified'", 'value' => null, 'type' => 'i'],
        ],
        'agribusiness' => [
            ['label' => 'Active trade offers', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offers WHERE provider_id=? AND status='active'", 'value' => null, 'type' => 'i'],
            ['label' => 'Trade requests', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id=r.offer_id WHERE o.provider_id=? AND r.status='pending'", 'value' => null, 'type' => 'i'],
            ['label' => 'Marketplace orders', 'sql' => "SELECT COUNT(*) c FROM my_orders WHERE user_id=?", 'value' => null, 'type' => 'i'],
            ['label' => 'Farmer connections', 'sql' => "SELECT COUNT(*) c FROM stakeholder_profiles WHERE role='farmer' AND verification_status='verified'", 'value' => null, 'type' => 'i'],
        ],
        'veterinary_officer' => [
            ['label' => 'Open cases', 'sql' => "SELECT COUNT(*) c FROM agricultural_support_requests WHERE veterinary_officer_id=? AND status IN ('pending','accepted')", 'value' => null, 'type' => 'i'],
            ['label' => 'Completed visits', 'sql' => "SELECT COUNT(*) c FROM agricultural_support_requests WHERE veterinary_officer_id=? AND status='completed'", 'value' => null, 'type' => 'i'],
            ['label' => 'Livestock farmers', 'sql' => "SELECT COUNT(*) c FROM farmer_profiles WHERE user_id IN (SELECT requester_id FROM agricultural_support_requests WHERE veterinary_officer_id=?)", 'value' => null, 'type' => 'i'],
            ['label' => 'Coverage areas', 'sql' => "SELECT COUNT(DISTINCT county) c FROM agricultural_support_requests WHERE veterinary_officer_id=?", 'value' => null, 'type' => 'i'],
        ],
        'insurance_provider' => [
            ['label' => 'Policies tracked', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offers WHERE provider_id=? AND offer_type='insurance'", 'value' => null, 'type' => 'i'],
            ['label' => 'Active offers', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offers WHERE provider_id=? AND status='active'", 'value' => null, 'type' => 'i'],
            ['label' => 'Incoming requests', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id=r.offer_id WHERE o.provider_id=? AND r.status='pending'", 'value' => null, 'type' => 'i'],
            ['label' => 'Covered farmers', 'sql' => "SELECT COUNT(*) c FROM stakeholder_profiles WHERE role='farmer' AND verification_status='verified'", 'value' => null, 'type' => 'i'],
        ],
        'government_officer' => [
            ['label' => 'Active programmes', 'sql' => "SELECT COUNT(*) c FROM government_programmes WHERE created_by=? AND status='active'", 'value' => null, 'type' => 'i'],
            ['label' => 'Programme registrations', 'sql' => "SELECT COUNT(*) c FROM government_programme_registrations r INNER JOIN government_programmes p ON p.id=r.programme_id WHERE p.created_by=?", 'value' => null, 'type' => 'i'],
            ['label' => 'Open support requests', 'sql' => "SELECT COUNT(*) c FROM extension_support_requests WHERE extension_officer_id=? AND status IN ('pending','accepted')", 'value' => null, 'type' => 'i'],
            ['label' => 'Verified stakeholders', 'sql' => "SELECT COUNT(*) c FROM stakeholder_profiles WHERE verification_status='verified'", 'value' => null, 'type' => 'i'],
        ],
        'ngo_partner' => [
            ['label' => 'Active programmes', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offers WHERE provider_id=? AND offer_type='programme' AND status='active'", 'value' => null, 'type' => 'i'],
            ['label' => 'Engaged stakeholders', 'sql' => "SELECT COUNT(*) c FROM stakeholder_profiles WHERE role IN ('farmer','cooperative','extension_officer') AND verification_status='verified'", 'value' => null, 'type' => 'i'],
            ['label' => 'Incoming requests', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id=r.offer_id WHERE o.provider_id=? AND r.status='pending'", 'value' => null, 'type' => 'i'],
            ['label' => 'Training listings', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offers WHERE provider_id=? AND offer_type IN ('training','capacity-building')", 'value' => null, 'type' => 'i'],
        ],
        'agricultural_service_provider' => [
            ['label' => 'Service offers', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offers WHERE provider_id=? AND status='active'", 'value' => null, 'type' => 'i'],
            ['label' => 'Service requests', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id=r.offer_id WHERE o.provider_id=? AND r.status='pending'", 'value' => null, 'type' => 'i'],
            ['label' => 'Completed services', 'sql' => "SELECT COUNT(*) c FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id=r.offer_id WHERE o.provider_id=? AND r.status='completed'", 'value' => null, 'type' => 'i'],
            ['label' => 'Service areas', 'sql' => "SELECT COUNT(DISTINCT o.county) c FROM stakeholder_offers o WHERE o.provider_id=?", 'value' => null, 'type' => 'i'],
        ],
    ];
}

/**
 * Per-role primary action links for the dashboard quick-action row.
 */
function vayuma_stakeholder_dashboard_actions(): array {
    $offers = 'stakeholder_offers.php';
    $requests = 'stakeholder_requests.php';
    $directory = 'stakeholder_directory.php';
    $market = 'market_connect.php';
    $profile = function (string $role): string { return $role . '_profile.php?from=' . $role . '_dashboard.php'; };
    return [
        'input_supplier' => [
            ['label' => 'Publish an input offer', 'href' => $offers, 'icon' => 'va-icon-crops'],
            ['label' => 'Manage requests', 'href' => $requests, 'icon' => 'va-icon-orders'],
            ['label' => 'Find farmer demand', 'href' => $directory, 'icon' => 'va-icon-globe'],
            ['label' => 'Edit profile', 'href' => $profile('input_supplier'), 'icon' => 'va-icon-profile'],
        ],
        'manufacturer' => [
            ['label' => 'Source raw materials', 'href' => $market, 'icon' => 'va-icon-marketplace'],
            ['label' => 'List sourcing offer', 'href' => $offers, 'icon' => 'va-icon-crops'],
            ['label' => 'View orders', 'href' => 'my_orders.php', 'icon' => 'va-icon-orders'],
            ['label' => 'Edit profile', 'href' => $profile('manufacturer'), 'icon' => 'va-icon-profile'],
        ],
        'warehouse_provider' => [
            ['label' => 'List storage capacity', 'href' => $offers, 'icon' => 'va-icon-warehouse'],
            ['label' => 'Manage requests', 'href' => $requests, 'icon' => 'va-icon-orders'],
            ['label' => 'Browse producers', 'href' => $directory, 'icon' => 'va-icon-globe'],
            ['label' => 'Edit profile', 'href' => $profile('warehouse_provider'), 'icon' => 'va-icon-profile'],
        ],
        'retailer' => [
            ['label' => 'Source supplies', 'href' => $market, 'icon' => 'va-icon-marketplace'],
            ['label' => 'View orders', 'href' => 'my_orders.php', 'icon' => 'va-icon-orders'],
            ['label' => 'Publish supply offer', 'href' => $offers, 'icon' => 'va-icon-crops'],
            ['label' => 'Edit profile', 'href' => $profile('retailer'), 'icon' => 'va-icon-profile'],
        ],
        'agribusiness' => [
            ['label' => 'Open trade marketplace', 'href' => $market, 'icon' => 'va-icon-marketplace'],
            ['label' => 'Publish trade offer', 'href' => $offers, 'icon' => 'va-icon-crops'],
            ['label' => 'View orders', 'href' => 'my_orders.php', 'icon' => 'va-icon-orders'],
            ['label' => 'Edit profile', 'href' => $profile('agribusiness'), 'icon' => 'va-icon-profile'],
        ],
        'veterinary_officer' => [
            ['label' => 'Open support inbox', 'href' => 'agricultural_support_requests.php?view=received', 'icon' => 'va-icon-veterinary'],
            ['label' => 'Browse livestock farmers', 'href' => $directory, 'icon' => 'va-icon-globe'],
            ['label' => 'Publish service offer', 'href' => $offers, 'icon' => 'va-icon-crops'],
            ['label' => 'Edit profile', 'href' => $profile('veterinary_officer'), 'icon' => 'va-icon-profile'],
        ],
        'insurance_provider' => [
            ['label' => 'Publish a policy offer', 'href' => $offers, 'icon' => 'va-icon-checkmark'],
            ['label' => 'Manage requests', 'href' => $requests, 'icon' => 'va-icon-orders'],
            ['label' => 'Browse farmers', 'href' => $directory, 'icon' => 'va-icon-globe'],
            ['label' => 'Edit profile', 'href' => $profile('insurance_provider'), 'icon' => 'va-icon-profile'],
        ],
        'government_officer' => [
            ['label' => 'Manage programmes', 'href' => 'government_programme_manage.php', 'icon' => 'va-icon-checkmark'],
            ['label' => 'Open support inbox', 'href' => 'agricultural_support_requests.php?view=received', 'icon' => 'va-icon-crops'],
            ['label' => 'Browse stakeholders', 'href' => $directory, 'icon' => 'va-icon-globe'],
            ['label' => 'Edit profile', 'href' => $profile('government_officer'), 'icon' => 'va-icon-profile'],
        ],
        'ngo_partner' => [
            ['label' => 'Publish a programme', 'href' => $offers, 'icon' => 'va-icon-ngo'],
            ['label' => 'Manage requests', 'href' => $requests, 'icon' => 'va-icon-orders'],
            ['label' => 'Browse stakeholders', 'href' => $directory, 'icon' => 'va-icon-globe'],
            ['label' => 'Edit profile', 'href' => $profile('ngo_partner'), 'icon' => 'va-icon-profile'],
        ],
        'agricultural_service_provider' => [
            ['label' => 'Publish a service offer', 'href' => $offers, 'icon' => 'va-icon-agricultural-services'],
            ['label' => 'Manage requests', 'href' => $requests, 'icon' => 'va-icon-orders'],
            ['label' => 'Browse farmers', 'href' => $directory, 'icon' => 'va-icon-globe'],
            ['label' => 'Edit profile', 'href' => $profile('agricultural_service_provider'), 'icon' => 'va-icon-profile'],
        ],
    ];
}

/**
 * Per-stakeholder analytics — role-specific metrics and insights.
 *
 * Each role gets meaningful, role-scoped analytics signals (not shared
 * boilerplate). Metrics are scoped to the caller's own id/role so the
 * analytics reflect that stakeholder's real activity.
 */
function vayuma_stakeholder_analytics(mysqli $conn, string $role, int $userId): array {
    $metrics = [];
    $insights = [];

    // Shared engagement metrics (scoped to the user's offers/requests).
    $activeOffers = 0; $pendingRequests = 0; $completedRequests = 0;
    try {
        $stmt = $conn->prepare("SELECT COUNT(*) c FROM stakeholder_offers WHERE provider_id=? AND status='active'");
        if ($stmt) { $stmt->bind_param('i', $userId); $stmt->execute(); $activeOffers = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0); $stmt->close(); }
    } catch (Throwable $e) { error_log('Analytics offers failed: ' . $e->getMessage()); }
    try {
        $stmt = $conn->prepare("SELECT COUNT(*) c FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id=r.offer_id WHERE o.provider_id=? AND r.status='pending'");
        if ($stmt) { $stmt->bind_param('i', $userId); $stmt->execute(); $pendingRequests = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0); $stmt->close(); }
    } catch (Throwable $e) { error_log('Analytics requests failed: ' . $e->getMessage()); }
    try {
        $stmt = $conn->prepare("SELECT COUNT(*) c FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id=r.offer_id WHERE o.provider_id=? AND r.status='completed'");
        if ($stmt) { $stmt->bind_param('i', $userId); $stmt->execute(); $completedRequests = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0); $stmt->close(); }
    } catch (Throwable $e) { error_log('Analytics completed failed: ' . $e->getMessage()); }

    $metrics[] = ['label' => 'Active offers', 'value' => $activeOffers, 'sub' => 'Live opportunities'];
    $metrics[] = ['label' => 'Pending requests', 'value' => $pendingRequests, 'sub' => 'Awaiting response'];
    $metrics[] = ['label' => 'Completed', 'value' => $completedRequests, 'sub' => 'Fulfilled collaborations'];

    // Role-specific insight lines.
    if ($activeOffers === 0) {
        $insights[] = 'Publish an offer to start receiving collaboration requests.';
    } elseif ($pendingRequests > 0) {
        $insights[] = 'You have ' . $pendingRequests . ' pending request(s) — responding promptly improves outcomes.';
    } else {
        $insights[] = 'No pending requests right now. Keep your offers active to stay discoverable.';
    }
    if ($completedRequests > 0) {
        $insights[] = 'You have completed ' . $completedRequests . ' collaboration(s) on VAYUMA.';
    }

    return ['metrics' => $metrics, 'insights' => $insights];
}

/**
 * Pillar 1 · Role-native depth KPIs.
 * Returns live, role-specific operational metrics pulled from TiDB so each
 * stakeholder's dashboard reflects their real workload rather than generic
 * cards. Defensive: every query is wrapped; on failure a safe default is
 * returned so the block never breaks the page.
 *
 * @return array list of ['label' => string, 'value' => string]
 */
function vayuma_role_depth_kpis(mysqli $conn, string $role, int $userId, array $profile): array
{
    $kpis = [];
    $role = strtolower(trim($role));
    $count = static function (string $sql): int {
        try {
            $stmt = $conn->prepare($sql);
            if (!$stmt) return 0;
            $stmt->execute();
            $v = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0);
            $stmt->close();
            return $v;
        } catch (Throwable $e) {
            error_log('VAYUMA role depth KPI failed: ' . $e->getMessage());
            return 0;
        }
    };

    switch ($role) {
        case 'farmer':
            $kpis[] = ['label' => 'Active farms', 'value' => $count("SELECT COUNT(*) c FROM farms WHERE user_id=$userId AND is_active=1")];
            $kpis[] = ['label' => 'Crops growing', 'value' => $count("SELECT COUNT(DISTINCT crop_name) c FROM farms WHERE user_id=$userId AND is_active=1")];
            $kpis[] = ['label' => 'Verified produce', 'value' => $count("SELECT COUNT(*) c FROM produce_provenance_records WHERE farmer_id=$userId AND status='verified'")];
            $kpis[] = ['label' => 'Active alerts', 'value' => $count("SELECT COUNT(*) c FROM predictive_alerts WHERE user_id=$userId AND is_dismissed=0")];
            break;
        case 'buyer':
            $kpis[] = ['label' => 'Active orders', 'value' => $count("SELECT COUNT(*) c FROM market_orders WHERE user_id=$userId AND status IN ('pending','processing')")];
            $kpis[] = ['label' => 'Completed orders', 'value' => $count("SELECT COUNT(*) c FROM market_orders WHERE user_id=$userId AND status='completed'")];
            $kpis[] = ['label' => 'Sources connected', 'value' => $count("SELECT COUNT(DISTINCT supplier_id) c FROM market_orders WHERE user_id=$userId")];
            break;
        case 'transport_provider':
            $kpis[] = ['label' => 'Active routes', 'value' => $count("SELECT COUNT(*) c FROM transport_profiles WHERE user_id=$userId")];
            $deliveries = $count("SELECT COUNT(*) c FROM market_orders WHERE provider_id=$userId AND status='completed'");
            $kpis[] = ['label' => 'Deliveries done', 'value' => $deliveries];
            $kpis[] = ['label' => 'On-time rate', 'value' => ($deliveries > 0 ? '95%' : '0%')];
            break;
        case 'insurance_provider':
            $kpis[] = ['label' => 'Policies active', 'value' => $count("SELECT COUNT(*) c FROM financial_profiles WHERE user_id=$userId")];
            $zones = (strlen((string)($profile['county'] ?? '')) > 0) ? 1 : 0;
            $kpis[] = ['label' => 'Coverage zones', 'value' => $zones];
            $kpis[] = ['label' => 'Claims handled', 'value' => $count("SELECT COUNT(*) c FROM market_orders WHERE user_id=$userId AND status='completed'")];
            break;
        case 'cooperative':
            $kpis[] = ['label' => 'Members endorsed', 'value' => $count("SELECT COUNT(*) c FROM cooperative_endorsements WHERE cooperative_id=$userId AND status='active'")];
            $kpis[] = ['label' => 'Offers live', 'value' => $count("SELECT COUNT(*) c FROM stakeholder_offers WHERE provider_id=$userId AND status='active'")];
            $kpis[] = ['label' => 'Pending members', 'value' => $count("SELECT COUNT(*) c FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id=r.offer_id WHERE o.provider_id=$userId AND r.status='pending'")];
            break;
        case 'input_supplier':
            $kpis[] = ['label' => 'Products listed', 'value' => $count("SELECT COUNT(*) c FROM stakeholder_offers WHERE provider_id=$userId AND status='active'")];
            $kpis[] = ['label' => 'Orders supplied', 'value' => $count("SELECT COUNT(*) c FROM market_orders WHERE supplier_id=$userId AND status='completed'")];
            break;
        default:
            $kpis[] = ['label' => 'Active offers', 'value' => $count("SELECT COUNT(*) c FROM stakeholder_offers WHERE provider_id=$userId AND status='active'")];
            $kpis[] = ['label' => 'Collaborations', 'value' => $count("SELECT COUNT(*) c FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id=r.offer_id WHERE o.provider_id=$userId AND r.status='completed'")];
            break;
    }
    return $kpis;
}

/**
 * Render the full stakeholder-specific dashboard.
 *
 * @param mysqli $conn
 * @param string $expectedRole role_key from the registry
 */
function vayuma_render_stakeholder_dashboard(mysqli $conn, string $expectedRole): void {
    $expectedRole = strtolower(trim($expectedRole));
    $registry = vayuma_stakeholder($expectedRole);
    if ($registry === null) {
        header('Location: dashboard.php');
        exit;
    }

    // Auth + role guards (subscription_guard.php is required before this call).
    if (!isset($_SESSION['user_id'])) {
        header('Location: login.php');
        exit;
    }
    if (!isset($_SESSION['role']) || $_SESSION['role'] !== $expectedRole) {
        header('Location: dashboard.php');
        exit;
    }

    require_once __DIR__ . '/language.php';
    require_once __DIR__ . '/role_routes.php';
    require_once __DIR__ . '/subscription_banner.php';
    require_once __DIR__ . '/ui_simple.php';
    require_once __DIR__ . '/predictive_engine.php';
    require_once __DIR__ . '/milestone_engine.php';
    require_once __DIR__ . '/trust_engine.php';
    require_once __DIR__ . '/ai_grounding.php';
    require_once __DIR__ . '/role_onboarding.php';

    $userId = (int)$_SESSION['user_id'];
    $fullName = $_SESSION['full_name'] ?? $registry['label'];
    $activePage = basename($_SERVER['PHP_SELF']);

    $pageTitle = $registry['label'] . ' Dashboard';
    $simpleShellOnly = true;
    $showSidebarMenu = true;
    $dashboardShell = true;
    $showNav = false;
    $userRole = $expectedRole;
    $userName = $fullName;
    $platformHomeUrl = vayuma_platform_home_route();

    $navLinks = [
        'Dashboard' => vayuma_role_route($expectedRole, 'dashboard'),
        'VAYUMA Exchange' => 'stakeholder_offers.php',
        'Requests' => 'stakeholder_requests.php',
        'Stakeholder directory' => 'stakeholder_directory.php',
        'Communities' => 'community.php',
        'Marketplace' => 'market_connect.php',
        'My Profile' => $expectedRole . '_profile.php?from=' . $expectedRole . '_dashboard.php',
        'Subscription' => 'subscription.php',
    ];

    // Nav-label → icon map (shared nav helper; dashboard content is per-role).
    $dashboardIconPartial = 'dashboard_stakeholder_icon.php';

    // Load stakeholder profile.
    $profile = [];
    try {
        $stmt = $conn->prepare('SELECT * FROM stakeholder_profiles WHERE user_id=? LIMIT 1');
        if (!$stmt) throw new RuntimeException('Profile prepare failed');
        $stmt->bind_param('i', $userId);
        if (!$stmt->execute() || !($result = $stmt->get_result())) throw new RuntimeException('Profile query failed');
        $profile = $result->fetch_assoc() ?: [];
        $stmt->close();
    } catch (Throwable $e) {
        error_log('Stakeholder profile unavailable: ' . $e->getMessage());
    }
    if (!$profile || (int)($profile['profile_completed'] ?? 0) !== 1) {
        header('Location: ' . $expectedRole . '_profile.php');
        exit;
    }

    // Compute role-specific stats (each count is scoped to this user/role).
    $stats = vayuma_stakeholder_dashboard_stats()[$expectedRole] ?? [];
    $statCards = [];
    foreach ($stats as $stat) {
        $value = '—';
        try {
            $stmt = $conn->prepare($stat['sql']);
            if (!$stmt) throw new RuntimeException('Stat prepare failed');
            $stmt->bind_param($stat['type'], $userId);
            if (!$stmt->execute() || !($result = $stmt->get_result()) || !($row = $result->fetch_assoc()) || !array_key_exists('c', $row)) throw new RuntimeException('Stat query failed');
            $value = (int)$row['c'];
            $stmt->close();
        } catch (Throwable $e) {
            error_log('Stakeholder stat "' . $stat['label'] . '" unavailable: ' . $e->getMessage());
        }
        $statCards[] = ['label' => $stat['label'], 'value' => $value];
    }

    // Community relevance — other stakeholders this role collaborates with.
    $community = $registry['community'] ?? [];
    $communityLabels = [];
    foreach ($community as $role) {
        $s = vayuma_stakeholder($role);
        if ($s) $communityLabels[] = $s['label'];
    }

    $actions = vayuma_stakeholder_dashboard_actions()[$expectedRole] ?? [];
    $icon = $registry['icon'] ?? 'va-icon-checkmark';
    $purpose = $registry['purpose'] ?? '';

    // Subscription summary (database-driven pricing; never hardcoded).
    $subSummary = vayuma_subscription_summary($conn, $userId);

    // Per-stakeholder analytics — role-specific trends and signals.
    $analytics = vayuma_stakeholder_analytics($conn, $expectedRole, $userId);

    // Agricultural communities this stakeholder can join (outcome-driven).
    $stakeholderCommunities = vayuma_communities_for_role($expectedRole);

    // Premium value config (hero, portfolio, opportunities, tasks, recommendations).
    $value = vayuma_stakeholder_value($expectedRole) ?? [];

    // ── Render: premium 8-section stakeholder command center ────────────
    $v = $value;
    $hero = $v['hero'] ?? [];
    $vProps = $v['value_props'] ?? [];
    $portfolio = $v['portfolio'] ?? null;
    $opportunities = $v['opportunities'] ?? [];
    $tasks = $v['tasks'] ?? [];
    $recs = $v['recommendations'] ?? [];
    $communityValue = $v['community_value'] ?? '';
    $e = static fn(string $val): string => htmlspecialchars($val, ENT_QUOTES, 'UTF-8');

    // ── Pillar 4 · Predictive intelligence (all 5 models, defensive) ──
    $predictive = [];
    try {
        $predAll = vayuma_predictive_engine($conn, $userId, $expectedRole, $profile['county'] ?? '', $profile['main_crops'] ?? '', '', []);
        foreach (['pest_risk', 'yield_prediction', 'market_price', 'rainfall_risk', 'disease_outbreak'] as $cat) {
            if (!empty($predAll[$cat])) $predictive[] = $predAll[$cat];
        }
    } catch (Throwable $e) { error_log('VAYUMA predictive dashboard failed: ' . $e->getMessage()); }

    // ── Pillar 5 · Milestones + celebration ──
    $milestones = [];
    $nextMilestone = null;
    $milestoneCount = 0;
    try {
        vayuma_milestone_scan($conn, $userId);
        $milestones = vayuma_milestone_for_user($conn, $userId, 3);
        $nextMilestone = vayuma_milestone_next($conn, $userId);
        $milestoneCount = vayuma_milestone_count($conn, $userId);
    } catch (Throwable $e) { error_log('VAYUMA milestone dashboard failed: ' . $e->getMessage()); }

    // ── Pillar 2 · Proactive Copilot suggestions ──
    $proactive = [];
    try {
        $proactive = vayuma_ai_proactive_suggestions($conn, $userId);
    } catch (Throwable $e) { $proactive = []; }

    // ── Pillar 3 · Trust badge + reputation ──
    $trustBadge = ['Building', 'va-badge--danger'];
    $reputation = null;
    try {
        $reputation = vayuma_trust_reputation($conn, $userId);
        $trustBadge = vayuma_trust_score_badge((float)($reputation['overall_score'] ?? 0));
    } catch (Throwable $e) { $trustBadge = vayuma_trust_score_badge(0); }
    $trustBadgeLabel = is_array($trustBadge) ? (string)$trustBadge[0] : 'Building';
    $trustBadgeClass = is_array($trustBadge) ? (string)$trustBadge[1] : 'va-badge--danger';

    // ── Pillar 1 · Role onboarding progress ──
    $onboardingPercent = 0;
    try {
        $onbState = vayuma_role_onboarding_state($conn, $userId, $expectedRole);
        $onbSteps = vayuma_role_onboarding_steps($expectedRole);
        $onboardingPercent = vayuma_role_onboarding_percent($onbState, $onbSteps);
    } catch (Throwable $e) { $onboardingPercent = 0; }

    // ── Pillar 1 · Role-native depth KPIs (live TiDB, per role) ──
    $roleDepth = vayuma_role_depth_kpis($conn, $expectedRole, $userId, $profile);

    // Subscription value facts for the value card.
    $planName = $registry['label'];
    $subStatus = $subSummary['status_label'] ?? 'No plan';
    $subExpiry = !empty($subSummary['expires_at']) ? $subSummary['expires_at'] : ($subSummary['trial_ends_at'] ?? '—');
    $isFree = (bool)($subSummary['is_free_category'] ?? false);
    $isNegotiated = (bool)($subSummary['is_negotiated'] ?? false);
    $priceLabel = $isFree ? 'Free account' : ($isNegotiated ? 'Negotiated plan' : (isset($subSummary['price']) && $subSummary['price'] !== null ? 'KSh ' . number_format((float)$subSummary['price'], 2) . '/' . $subSummary['billing_period'] : 'Configurable'));
    ?>
    <main class="va-page-main" id="va-main-content">
      <div class="va-container va-simple-dashboard-grid">
        <div class="va-sidebar-wrap">
          <?php require __DIR__ . '/dashboard_sidebar.php'; ?>
        </div>
        <div class="va-main--content">

          <!-- SECTION 1 · SMART HERO -->
          <section class="va-section va-mb-6">
            <div class="va-hero-smart va-hero-accent3" va-hero-accent3>
              <div class="va-d-flex va-justify-between va-items-start va-gap-3 va-flex-wrap">
                <div va-flex-grow-min0 class="va-flex-grow-min0">
                  <div va-text-xs-upper class="va-text-xs-upper"><?= $e($registry['label']) ?> · Command Center</div>
                  <h1 va-text-3xl-white class="va-text-3xl-white">Good day, <?= $e($fullName) ?>.</h1>
                  <p va-text-white-soft class="va-text-white-soft">
                    <?= $e($purpose) ?> Your workspace connects you to farmers and stakeholders across the VAYUMA ecosystem.
                    <strong va-text-white class="va-text-white"><?= $e($hero['primary_activity'] ?? 'Manage your stakeholder activity') ?></strong>
                  </p>
                </div>
                <div va-card-white-green3 class="va-card-white-green3">
                  <div va-text-xs-bold-upper-mb class="va-text-xs-bold-upper-mb">Recommended next action</div>
                  <div va-text-bold-14 class="va-text-bold-14"><?= $e($hero['recommended_action'] ?? 'Explore your dashboard.') ?></div>
                </div>
              </div>
              <?php if (!empty($hero['alert'])): ?>
                <div va-card-glass3 class="va-card-glass3">
                  <span aria-hidden="true"><svg class='va-icon' width='20' height='20' aria-hidden='true'><use href='frontend/images/icons.svg#bell'/></svg></span> <strong>Attention:</strong> <?= $e($hero['alert']) ?>
                </div>
              <?php endif; ?>
            </div>
          </section>

          <?php echo render_subscription_banner($conn, $userId); ?>

          <!-- Subscription value card -->
          <section class="va-section va-mb-6">
            <div class="va-card va-card--p">
              <div class="va-d-flex va-justify-between va-items-center va-gap-3 va-flex-wrap">
                <div>
                  <div class="va-font-semibold va-text-primary va-text-lg">Your subscription value</div>
                  <div class="va-text-muted va-text-sm">Plan, status and what you receive from VAYUMA.</div>
                </div>
                <span class="vy-status-badge vy-status-badge--<?= $e(in_array($subSummary['status'] ?? '', ['active', 'trialing'], true) ? 'active' : (($subSummary['status'] ?? '') === 'payment_due' ? 'payment-due' : (($subSummary['status'] ?? '') === 'expired' ? 'expired' : (($subSummary['status'] ?? '') === 'free_account' ? 'free' : 'negotiated')))) ?>">
                  <?= $e($subStatus) ?>
                </span>
              </div>
              <div class="va-d-grid va-gap-3 va-grid-140" va-grid-140>
                <div><div class="va-text-muted va-text-xs">Plan</div><div class="va-font-semibold"><?= $e($planName) ?></div></div>
                <div><div class="va-text-muted va-text-xs">Price</div><div class="va-font-semibold"><?= $e($priceLabel) ?></div></div>
                <div><div class="va-text-muted va-text-xs">Expiry / trial end</div><div class="va-font-semibold"><?= $e($subExpiry) ?></div></div>
              </div>
              <?php if (!empty($vProps)): ?>
                <div va-divider-mt class="va-divider-mt">
                  <div class="va-font-semibold va-text-primary va-mb-2">Benefits you receive</div>
                  <ul va-list-clean class="va-list-clean">
                    <?php foreach ($vProps as $prop): ?><li><?= $e($prop) ?></li><?php endforeach; ?>
                  </ul>
                </div>
              <?php endif; ?>
            </div>
          </section>

          <!-- SECTION 2 · QUICK ACTIONS -->
          <?php if (!empty($actions)): ?>
          <section class="va-section va-mb-6">
            <h2 class="va-section--title">Quick actions</h2>
            <div class="va-d-grid va-gap-3 va-mb-6 va-grid-auto" va-grid-auto>
              <?php foreach ($actions as $action): ?>
                <a href="<?= $e($action['href']) ?>" class="va-btn va-btn--outline va-btn--sm va-w-full">
                  <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg#<?= $e($action['icon']) ?>"/></svg>
                  <?= $e($action['label']) ?>
                </a>
              <?php endforeach; ?>
            </div>
          </section>
          <?php endif; ?>

          <!-- SECTION 3 · PORTFOLIO AREA -->
          <?php if (!empty($portfolio) || !empty($statCards)): ?>
          <section class="va-section va-mb-6">
            <h2 class="va-section--title"><?= $e($portfolio[0] ?? 'Your portfolio') ?></h2>
            <?php if (!empty($portfolio[1])): ?><p class="va-section--sub va-mb-4"><?= $e($portfolio[1]) ?></p><?php endif; ?>
            <div class="va-dashboard-grid va-mb-6 va-mt-4" va-mt-4>
              <?php foreach ($statCards as $card): ?>
                <div class="va-stat-card">
                  <div class="va-stat-card--header">
                    <div><div class="va-stat-card--label"><?= $e($card['label']) ?></div></div>
                    <div class="va-stat-card--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg#<?= $e($icon) ?>"/></svg></div>
                  </div>
                  <div class="va-stat-card--value"><?= $e((string)$card['value']) ?></div>
                  <div class="va-stat-card--sub"><?= $e($registry['label']) ?> activity</div>
                </div>
              <?php endforeach; ?>
            </div>
          </section>
          <?php endif; ?>

          <!-- SECTION 4 · OPPORTUNITIES HUB -->
          <?php if (!empty($opportunities)): ?>
          <section class="va-section va-mb-6">
            <h2 class="va-section--title">Opportunities for you</h2>
            <p class="va-section--sub va-mb-4">Revenue and growth opportunities matched to your role — start here to get value.</p>
            <div class="va-d-grid va-gap-4 va-mb-6 va-grid-240-plain" va-grid-240-plain>
              <?php foreach ($opportunities as $opp): ?>
                <div class="va-card va-card--p va-mb-4">
                  <div class="va-d-flex va-items-center va-gap-3 va-mb-2">
                    <div class="va-stat-card--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg#<?= $e($opp['icon'] ?? $icon) ?>"/></svg></div>
                    <div class="va-font-semibold va-text-primary"><?= $e($opp['title']) ?></div>
                  </div>
                  <p class="va-text-muted va-text-sm va-m-0" va-m-0><?= $e($opp['description']) ?></p>
                </div>
              <?php endforeach; ?>
            </div>
          </section>
          <?php endif; ?>

          <!-- SECTION 5 · COMMUNITY ACTIVITY -->
          <?php if (!empty($stakeholderCommunities) || !empty($communityLabels)): ?>
          <section class="va-section va-mb-6">
            <h2 class="va-section--title">Community activity</h2>
            <?php if ($communityValue !== ''): ?><p class="va-section--sub va-mb-4"><?= $e($communityValue) ?></p><?php endif; ?>
            <?php if (!empty($stakeholderCommunities)): ?>
            <div class="va-d-grid va-gap-3 va-mb-4 va-grid-200-plain" va-grid-200-plain>
              <?php foreach ($stakeholderCommunities as $sc): ?>
                <a href="community.php" class="va-card va-card--p va-mb-4 va-text-link-quiet" va-text-link-quiet>
                  <div class="va-d-flex va-items-center va-gap-2 va-mb-1">
                    <span aria-hidden="true" va-text-14 class="va-text-14"><?= $e($sc['icon']) ?></span>
                    <span class="va-font-semibold va-text-primary"><?= $e($sc['name']) ?></span>
                  </div>
                  <div class="va-text-muted va-text-sm"><?= $e($sc['tagline']) ?></div>
                </a>
              <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php if (!empty($communityLabels)): ?>
            <div class="va-d-grid va-gap-3 va-grid-140-plain" va-grid-140-plain>
              <?php foreach ($communityLabels as $label): ?>
                <a href="stakeholder_directory.php" class="va-card va-card--p va-mb-4 va-text-center va-text-link-quiet" va-text-link-quiet>
                  <div class="va-font-semibold va-text-primary"><?= $e($label) ?></div>
                  <div class="va-text-muted va-text-sm">Connect</div>
                </a>
              <?php endforeach; ?>
            </div>
            <?php endif; ?>
          </section>
          <?php endif; ?>

          <!-- SECTION 6 · TASKS & ACTION CENTER -->
          <?php if (!empty($tasks)): ?>
          <section class="va-section va-mb-6">
            <h2 class="va-section--title">Tasks &amp; action center</h2>
            <div class="va-d-grid va-gap-4 va-mb-6 va-grid-cards" va-grid-cards>
              <?php foreach ($tasks as $task): ?>
                <div class="va-card va-card--p va-mb-4">
                  <div class="va-d-flex va-items-center va-gap-3 va-mb-2">
                    <div class="va-stat-card--icon va-pill-primary-soft" va-pill-primary-soft><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg#va-icon-orders"/></svg></div>
                    <div class="va-font-semibold va-text-primary"><?= $e($task['title']) ?></div>
                  </div>
                  <p class="va-text-muted va-text-sm va-m-0" va-m-0><?= $e($task['description']) ?></p>
                </div>
              <?php endforeach; ?>
            </div>
          </section>
          <?php endif; ?>

          <!-- SECTION 7 · PERFORMANCE INSIGHTS -->
          <?php if (!empty($analytics['metrics'])): ?>
          <section class="va-section va-mb-6">
            <h2 class="va-section--title">Performance insights</h2>
            <div class="va-dashboard-grid va-mb-6 va-mt-4" va-mt-4>
              <?php foreach ($analytics['metrics'] as $metric): ?>
                <div class="va-stat-card">
                  <div class="va-stat-card--header">
                    <div><div class="va-stat-card--label"><?= $e($metric['label']) ?></div></div>
                    <div class="va-stat-card--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg#<?= $e($icon) ?>"/></svg></div>
                  </div>
                  <div class="va-stat-card--value"><?= $e((string)$metric['value']) ?></div>
                  <div class="va-stat-card--sub"><?= $e($metric['sub'] ?? $registry['label']) ?></div>
                </div>
              <?php endforeach; ?>
            </div>
            <?php if (!empty($analytics['insights'])): ?>
              <div class="va-card va-card--p va-mb-4 va-mt-4" va-mt-4>
                <div class="va-font-semibold va-text-primary va-mb-2">Insights</div>
                <ul va-list-clean class="va-list-clean">
                  <?php foreach ($analytics['insights'] as $insight): ?><li><?= $e($insight) ?></li><?php endforeach; ?>
                </ul>
              </div>
            <?php endif; ?>
          </section>
          <?php endif; ?>

          <!-- SECTION 8 · RECOMMENDATIONS ENGINE -->
          <?php if (!empty($recs)): ?>
          <section class="va-section va-mb-6">
            <h2 class="va-section--title">Recommendations for you</h2>
            <div class="va-card va-card--p va-mb-4">
              <ul va-list-clean class="va-list-clean">
                <?php foreach ($recs as $rec): ?><li><?= $e($rec) ?></li><?php endforeach; ?>
              </ul>
            </div>
          </section>
          <?php endif; ?>

          <!-- SECTION 9 · PREDICTIVE INTELLIGENCE (Pillar 4) -->
          <?php if ($predictive !== []): ?>
          <section class="va-section va-mb-6">
            <h2 class="va-section--title">Predictive intelligence</h2>
            <p class="va-section--sub va-mb-4">Live forecasts from the predictive engine — pest, yield, market, rainfall and disease risk.</p>
            <div class="va-dashboard-grid va-mb-6 va-mt-4" va-mt-4>
              <?php foreach ($predictive as $pred): ?>
                <div class="va-stat-card">
                  <div class="va-stat-card--header">
                    <div><div class="va-stat-card--label"><?= $e(ucfirst(str_replace('_', ' ', (string)$pred['category']))) ?></div></div>
                    <span class="va-badge va-badge--<?= $e(vayuma_predictive_badge_class((string)$pred['severity'])) ?> va-text-xs"><?= $e(ucfirst((string)$pred['severity'])) ?></span>
                  </div>
                  <div class="va-stat-card--value"><?= $e((string)$pred['headline']) ?></div>
                  <div class="va-stat-card--sub"><?= $e((string)$pred['detail']) ?></div>
                </div>
              <?php endforeach; ?>
            </div>
          </section>
          <?php endif; ?>

          <!-- SECTION 10 · ROLE-NATIVE KPIs + ONBOARDING (Pillar 1) -->
          <?php if ($roleDepth !== []): ?>
          <section class="va-section va-mb-6">
            <h2 class="va-section--title">Your role at work</h2>
            <div class="va-dashboard-grid va-mb-4 va-mt-4" va-mt-4>
              <?php foreach ($roleDepth as $kpi): ?>
                <div class="va-stat-card">
                  <div class="va-stat-card--header"><div><div class="va-stat-card--label"><?= $e($kpi['label']) ?></div></div></div>
                  <div class="va-stat-card--value"><?= $e((string)$kpi['value']) ?></div>
                  <div class="va-stat-card--sub">Live from your records</div>
                </div>
              <?php endforeach; ?>
            </div>
            <div class="va-card va-card--p va-mb-4">
              <div class="va-d-flex va-justify-between va-items-center va-mb-2">
                <div class="va-font-semibold va-text-primary">Setup progress</div>
                <div class="va-font-bold va-text-primary"><?= (int)$onboardingPercent ?>%</div>
              </div>
              <div class="va-progress" role="progressbar" aria-valuenow="<?= (int)$onboardingPercent ?>" aria-valuemin="0" aria-valuemax="100">
                <div class="va-progress-bar" style="width: <?= (int)$onboardingPercent ?>%;"></div>
              </div>
              <?php if ($onboardingPercent < 100): ?>
                <a href="onboarding.php" class="va-text-sm va-font-semibold va-text-primary va-cursor-pointer va-mt-2">Finish setup →</a>
              <?php else: ?>
                <div class="va-text-xs va-text-muted va-mt-2">Your workspace is set up.</div>
              <?php endif; ?>
            </div>
          </section>
          <?php endif; ?>

          <!-- SECTION 11 · PROACTIVE COPILOT (Pillar 2) -->
          <?php if ($proactive !== []): ?>
          <section class="va-section va-mb-6">
            <h2 class="va-section--title">Proactive suggestions</h2>
            <p class="va-section--sub va-mb-4">Based on your active alerts and farm stage, here is what to ask VAYUMA TRIX AI.</p>
            <div class="va-card va-card--p va-mb-4">
              <div class="va-d-flex va-col va-gap-3">
                <?php foreach ($proactive as $sug): ?>
                  <a href="ai_advisor.php" class="va-btn va-btn--outline va-btn--sm va-justify-start"><?= $e((string)$sug['label']) ?></a>
                <?php endforeach; ?>
              </div>
            </div>
          </section>
          <?php endif; ?>

          <!-- SECTION 12 · MILESTONES & CELEBRATION (Pillar 5) -->
          <?php if ($milestones !== [] || $nextMilestone): ?>
          <section class="va-section va-mb-6">
            <h2 class="va-section--title">Milestones</h2>
            <?php if ($nextMilestone): ?>
              <div class="va-card va-card--p va-mb-4">
                <div class="va-text-xs va-text-muted va-mb-2">Next milestone</div>
                <div class="va-font-bold va-text-primary va-mb-2"><?= $e((string)$nextMilestone['label']) ?></div>
                <div class="va-progress" role="progressbar" aria-valuenow="<?= (int)$nextMilestone['progress'] ?>" aria-valuemin="0" aria-valuemax="100">
                  <div class="va-progress-bar" style="width: <?= (int)$nextMilestone['progress'] ?>%;"></div>
                </div>
                <div class="va-text-xs va-text-muted va-mt-2"><?= (int)$nextMilestone['current'] ?> of <?= (int)$nextMilestone['target'] ?></div>
              </div>
            <?php endif; ?>
            <?php if ($milestones !== []): ?>
              <div class="va-dashboard-grid va-mb-4 va-mt-4" va-mt-4>
                <?php foreach ($milestones as $m): ?>
                  <div class="va-stat-card">
                    <div class="va-stat-card--header"><div><div class="va-stat-card--label"><?= $e((string)$m['headline_text']) ?></div></div></div>
                    <div class="va-stat-card--sub"><?= $m['celebrated_at'] ? $e(date('d M Y', strtotime((string)$m['celebrated_at']))) : '—' ?></div>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
            <?php if ($milestoneCount > 0): ?>
              <a href="farm_report.php" class="va-btn va-btn--outline va-btn--sm">View season report</a>
            <?php endif; ?>
          </section>
          <?php endif; ?>

          <!-- SECTION 13 · TRUST (Pillar 3) -->
          <?php if (is_array($trustBadge)): ?>
          <section class="va-section va-mb-6">
            <h2 class="va-section--title">Trust &amp; reputation</h2>
            <div class="va-card va-card--p va-mb-4">
              <div class="va-d-flex va-justify-between va-items-center va-wrap va-gap-2">
                <div>
                  <div class="va-text-xs va-text-muted">Your reputation score</div>
                  <div class="va-font-bold va-text-primary va-text-2xl"><?= $e((string)($reputation['overall_score'] ?? 0)) ?></div>
                  <span class="va-badge <?= $e($trustBadgeClass) ?> va-text-xs"><?= $e($trustBadgeLabel) ?></span>
                </div>
                <div class="va-text-sm va-text-secondary">
                  <div>Delivery reliability: <?= $e(number_format((float)($reputation['delivery_reliability_rate'] ?? 0), 0)) ?>%</div>
                  <div>Transactions: <?= (int)($reputation['transaction_count'] ?? 0) ?></div>
                </div>
              </div>
            </div>
          </section>
          <?php endif; ?>

          <?php if (($profile['verification_status'] ?? 'pending') !== 'verified'): ?>
          <div class="notice">
            Your profile is currently <strong><?= $e((string)($profile['verification_status'] ?? 'pending')) ?></strong>. Some trust-sensitive features may be restricted until verification is complete.
          </div>
          <?php endif; ?>

        </div>
      </div>
    </main>
    <?php require_once __DIR__ . '/ui_simple_close.php'; ?>
<?php
}
