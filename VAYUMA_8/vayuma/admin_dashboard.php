<?php
require_once __DIR__ . '/includes/auth_session_guard.php';
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/admin.php';
require_once __DIR__ . '/includes/account_admin.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/admin_console.php';
require_once __DIR__ . '/includes/app_version.php';
vayuma_version_headers();
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true || !vayuma_admin_panel_access()) {
    http_response_code(403);
    exit('Administrator access is not enabled for this account. Open Admin from Staff Access after unlocking admin tools.');
}
$adminId = (int)$_SESSION['user_id'];
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$scalar = static function (string $sql) use ($conn): ?int {
    try {
        $res = $conn->query($sql);
        if (!$res) return null;
        $row = $res->fetch_row();
        $res->free();
        return isset($row[0]) ? (int)$row[0] : null;
    } catch (Throwable $ignored) { return null; }
};
$adminName = 'Administrator';
try {
    $stmt = $conn->prepare('SELECT full_name FROM users WHERE id=? LIMIT 1');
    if ($stmt) { $stmt->bind_param('i', $adminId); $stmt->execute(); $adminName = (string)($stmt->get_result()->fetch_assoc()['full_name'] ?? $adminName); $stmt->close(); }
} catch (Throwable $ignored) {}

// One admin entry point: actions stay here, deep tools are grouped below.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $message = 'That action could not be completed. Refresh and try again.';
    $tone = 'error';
    if (!vayuma_csrf_valid()) {
        $message = 'Your security token expired. Refresh the page and retry.';
    } else {
        $action = is_string($_POST['ad_action'] ?? null) ? $_POST['ad_action'] : '';
        try {
            // 2026-12-22 (user report: developer buttons + raw JSON in the
            // Community panel): the seeding and feed-probe actions are gone from
            // this screen. Starter content ships from System setup → Database
            // Setup (its SQL seed step); runtime feed state is reported read-only
            // below and by health.php?check=community. Only moderation writes
            // stay on this page, so no ingestion payload can be dumped here.
            if ($action === 'ad_post_moderate') {
                $r = vayuma_ac_moderate_post($conn, $adminId, (int)($_POST['post_id'] ?? 0), (string)($_POST['mod_action'] ?? ''));
                $message = (string)($r['message'] ?? 'Community post action completed.');
                $tone = !empty($r['ok']) ? 'success' : 'error';
            } elseif ($action === 'ad_listing_state') {
                $r = vayuma_ac_listing_set_status($conn, $adminId, (int)($_POST['listing_id'] ?? 0), (string)($_POST['listing_status'] ?? 'removed'));
                $message = (string)($r['message'] ?? 'Marketplace action completed.');
                $tone = !empty($r['ok']) ? 'success' : 'error';
            } else {
                $message = 'That admin action is not available.';
            }
        } catch (Throwable $e) {
            error_log('VAYUMA admin dashboard action failed: ' . $action);
            $message = 'The action failed safely. Check setup status and try again.';
        }
    }
    $_SESSION['admin_dashboard_flash'] = ['message' => $message, 'tone' => $tone];
    header('Location: admin_dashboard.php', true, 303);
    exit;
}
$flash = is_array($_SESSION['admin_dashboard_flash'] ?? null) ? $_SESSION['admin_dashboard_flash'] : null;
unset($_SESSION['admin_dashboard_flash']);
$stats = [
    'users' => $scalar('SELECT COUNT(*) FROM users'),
    'online' => $scalar("SELECT COUNT(*) FROM user_presence WHERE last_seen >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE)"),
    'staffOnline' => $scalar("SELECT COUNT(DISTINCT p.user_id) FROM user_presence p INNER JOIN onboarding_records r ON r.onboarded_by_user_id=p.user_id WHERE p.last_seen >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE)"),
    'records' => $scalar('SELECT COUNT(*) FROM onboarding_records'),
    'unclaimed' => $scalar('SELECT COUNT(*) FROM onboarding_records WHERE claimed_by_user_id IS NULL'),
    'claimed' => $scalar('SELECT COUNT(*) FROM onboarding_records WHERE claimed_by_user_id IS NOT NULL'),
    'staffTotal' => $scalar('SELECT COUNT(DISTINCT onboarded_by_user_id) FROM onboarding_records WHERE onboarded_by_user_id IS NOT NULL'),
    'listings' => $scalar("SELECT COUNT(*) FROM produce_listings WHERE status='available'"),
    'orders' => $scalar('SELECT COUNT(*) FROM marketplace_orders'),
    // Truthful community count (2026-12-22): what a member's feed can actually render.
    // Example field notes ('vf-*'), non-canonical county copies ('kn:*') and expired
    // alerts are published rows that the feed rules never serve, so counting them made
    // this KPI a number no member could ever reconcile with the app.
    'community' => $scalar("SELECT COUNT(*) FROM community_posts p WHERE p.status='published'
        AND (p.valid_until IS NULL OR p.valid_until >= CURDATE())
        AND (p.seed_key IS NULL OR p.seed_key NOT LIKE 'vf-%')
        AND (p.seed_key IS NULL OR p.seed_key NOT LIKE 'kn:%' OR RIGHT(p.seed_key,4) = ':1:1')"),
    'communityAll' => $scalar("SELECT COUNT(*) FROM community_posts WHERE status='published'"),
    'communityPending' => $scalar("SELECT COUNT(*) FROM community_posts WHERE status='pending_review'"),
    'verificationPending' => $scalar("SELECT COUNT(*) FROM stakeholder_profiles WHERE verification_status='pending'"),
    'knowledgePending' => $scalar("SELECT COUNT(*) FROM agro_knowledge_records WHERE verification_status='pending_review' AND is_active=1"),
    'negotiatedPending' => $scalar("SELECT COUNT(*) FROM user_subscriptions s WHERE s.negotiated_approved=0 AND s.status='negotiated_plan'"),
    'bankPending' => $scalar("SELECT COUNT(*) FROM payments WHERE payment_method='bank' AND status='pending'"),
];

// ---- Account type breakdown (roles) ----
$roleBreakdown = [];
try {
    $stmt = $conn->query("SELECT role, COUNT(*) AS n FROM users GROUP BY role ORDER BY n DESC");
    while ($stmt && ($row = $stmt->fetch_assoc())) {
        $roleBreakdown[] = ['role' => $row['role'] ?? 'none', 'n' => (int)$row['n']];
    }
    if ($stmt) $stmt->free();
} catch (Throwable $e) { error_log('VAYUMA_ADMIN_ERROR ' . json_encode(['timestamp' => gmdate(DATE_ATOM), 'endpoint' => 'admin_dashboard.php', 'operation' => 'role_breakdown', 'exception_class' => get_class($e)])); }

// ---- Subscription status breakdown ----
$subStatusBreakdown = [];
try {
    $stmt = $conn->query("SELECT status, COUNT(*) AS n FROM user_subscriptions GROUP BY status ORDER BY n DESC");
    while ($stmt && ($row = $stmt->fetch_assoc())) {
        $subStatusBreakdown[] = ['status' => $row['status'] ?? 'none', 'n' => (int)$row['n']];
    }
    if ($stmt) $stmt->free();
} catch (Throwable $e) { error_log('VAYUMA_ADMIN_ERROR ' . json_encode(['timestamp' => gmdate(DATE_ATOM), 'endpoint' => 'admin_dashboard.php', 'operation' => 'subscription_status_breakdown', 'exception_class' => get_class($e)])); }

// ---- Recent registrations (last 7 days) ----
$recentRegistrations = [];
try {
    $stmt = $conn->query("SELECT id, full_name, phone, email, role, created_at FROM users WHERE created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY) ORDER BY created_at DESC LIMIT 8");
    while ($stmt && ($row = $stmt->fetch_assoc())) {
        $recentRegistrations[] = $row;
    }
    if ($stmt) $stmt->free();
} catch (Throwable $e) { error_log('VAYUMA_ADMIN_ERROR ' . json_encode(['timestamp' => gmdate(DATE_ATOM), 'endpoint' => 'admin_dashboard.php', 'operation' => 'recent_registrations', 'exception_class' => get_class($e)])); }

// ---- Staff accounts with onboarding data (recent staff) ----
$staffAccounts = [];
try {
    $stmt = $conn->query("
        SELECT u.id, u.full_name, u.phone, u.email, u.role, u.created_at,
               r.county, r.stakeholder_role AS onboarded_role, r.created_at AS onboarded_at,
               COUNT(f.id) AS farm_count,
               s.status AS sub_status, s.expires_at
        FROM users u
        LEFT JOIN onboarding_records r ON r.claimed_by_user_id = u.id
        LEFT JOIN farms f ON f.user_id = u.id
        LEFT JOIN user_subscriptions s ON s.user_id = u.id
        WHERE u.role IN ('farmer','extension_officer','veterinary_officer','agricultural_service_provider','input_supplier','transporter','transport_provider','warehouse_provider','retailer','buyer','consumer','ngo_partner','researcher','government_officer','cooperative','manufacturer','agribusiness','insurance_provider','financial_institution','strategic_partner')
           OR EXISTS (SELECT 1 FROM onboarding_records r2 WHERE r2.onboarded_by_user_id = u.id)
        GROUP BY u.id
        ORDER BY u.created_at DESC
        LIMIT 12
    ");
    while ($stmt && ($row = $stmt->fetch_assoc())) {
        $staffAccounts[] = $row;
    }
    if ($stmt) $stmt->free();
} catch (Throwable $e) { error_log('VAYUMA_ADMIN_ERROR ' . json_encode(['timestamp' => gmdate(DATE_ATOM), 'endpoint' => 'admin_dashboard.php', 'operation' => 'staff_accounts', 'exception_class' => get_class($e)])); }
$queueKeys = ['communityPending','verificationPending','knowledgePending','negotiatedPending','bankPending'];
$queueTotal = 0;
foreach ($queueKeys as $key) $queueTotal += (int)($stats[$key] ?? 0);
$listings = vayuma_ac_listings($conn, 6);
$pendingPosts = vayuma_ac_pending_posts($conn, 6);

// Community management data (2026-12-22): read-only ingestion diagnostics plus
// the gating that decides whether the single Sync control is usable. The button
// is disabled with a stated reason instead of letting an admin click into a raw
// 403 JSON response.
$communityDiag = vayuma_admin_source_diagnostics();
// 2026-12-22: the community no longer depends on external ingestion to be alive.
// This is the read that matters day to day — what the local heartbeat has published
// and which circles have gone quiet.
require_once __DIR__ . '/lib/community/heartbeat.php';
$communityHeart = vayuma_cm_heartbeat_health($conn);
$communityHeartLast = $communityHeart['last_run'] === null ? 'Never'
    : (function ($v) { $age = (time() - (int)strtotime((string)$v . ' UTC')) / 60;
        return $age < 1 ? 'Just now' : ($age < 60 ? number_format($age) . ' min ago' : number_format($age / 60) . ' h ago'); })($communityHeart['last_run']);
$communityAdminSession = !empty($_SESSION['user_id']) && ($_SESSION['logged_in'] ?? false) === true
    && vayuma_admin_panel_access();
$communitySyncBlock = !$communityAdminSession ? 'Admin session required'
    : (!$communityDiag['available'] ? 'Source configuration is not readable on this host'
    : (!$communityDiag['trigger_configured'] ? 'The ingestion trigger secret is not configured on this host' : ''));
$canSyncCommunityFeeds = $communitySyncBlock === '';
/*
 * CONTROL ROOM CONSOLE (2026-12-22). The operator's report: "that entire Admin Dashboard
 * needs a massive revamp … those new functions don't do any meaning". So the dashboard is
 * now a tabbed console whose every tab can act, not only measure: People (edit any
 * account, change category, grant/revoke Staff, deactivate, merge, delete), Subscriptions
 * (activate a member whose payment failed), Marketplace (add produce with its photo, stored
 * in TiDB), Community (who is online, who posted, what the engine published) and Staff Ops
 * (per-account onboarding progress). Reads are server-side so the page is useful even when
 * JavaScript is off; each form posts to api/admin/*.php and comes back here with a flash.
 */
require_once __DIR__ . '/lib/admin/console.php';
// Defines only — no output, no exit. Supplies vayuma_payment_readiness_panel(), which the
// Subscriptions tab renders. Loaded here rather than in the panel include so a host without
// the file shows an absent block instead of a fatal on the page.
if (is_file(__DIR__ . '/includes/payment_gate.php')) {
    require_once __DIR__ . '/includes/payment_gate.php';
}
$console = ['ready' => false, 'notice' => '', 'query' => '', 'people' => [], 'person' => null, 'queue' => [],
    'counts' => [], 'paymentsAttention' => 0, 'market' => ['categories' => [], 'recent' => []],
    'staff' => [], 'presence' => ['online' => 0, 'people' => []], 'actions' => [], 'payments' => null];
$consoleQuery = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
$console['query'] = $consoleQuery;
$consolePersonId = (int)($_GET['account'] ?? 0);
$adminTab = (string)preg_replace('/[^a-z]/', '', (string)($_GET['tab'] ?? ''));
try {
    $console['ready'] = vayuma_ac_table($conn, 'user_account_flags')
        && $conn->query('SELECT is_staff, staff_note FROM user_account_flags LIMIT 1') !== false
        && vayuma_ac_table($conn, 'admin_console_audit');
    if (!$console['ready']) {
        $console['notice'] = 'Console tables are not migrated on this host yet. Run database/migrations/2026_12_22_admin_console.sql in TiDB, then reload — the rest of the Control Room keeps working without it.';
    } else {
        $console['people'] = vayuma_ac_people($conn, $consoleQuery, 15, 0);
        if ($consolePersonId > 0) $console['person'] = vayuma_ac_person($conn, $consolePersonId);
        $console['queue'] = vayuma_ac_subscription_queue($conn, 15);
        $res = $conn->query('SELECT status, COUNT(*) AS n FROM user_subscriptions GROUP BY status');
        while ($res && ($r = $res->fetch_assoc())) $console['counts'][(string)$r['status']] = (int)$r['n'];
        $res = $conn->query("SELECT COUNT(*) AS n FROM subscription_payments WHERE status IN ('failed','pending')
            AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)");
        $console['paymentsAttention'] = (int)(($res && ($r = $res->fetch_assoc())) ? $r['n'] : 0);
        $console['market'] = vayuma_ac_marketplace_state($conn, 12);
        $console['staff'] = vayuma_ac_staff_ops($conn, 40);
        $console['presence'] = vayuma_ac_presence($conn, 5, 24);
        $console['actions'] = vayuma_ac_recent_actions($conn, 12);
        // Payments readiness is environment state, not table state, so it is reported even
        // when the console tables are unvalidated. vayuma_payment_readiness_panel() answers a
        // structured failure itself, so it can never be the reason this page does not load.
        if (function_exists('vayuma_payment_readiness_panel')) {
            $console['payments'] = vayuma_payment_readiness_panel();
        }
    }
} catch (Throwable $consoleError) {
    // A console read must never blank the Control Room: report it, keep the rest rendering.
    $console['notice'] = 'Console data could not be read: ' . $consoleError->getMessage();
    error_log('VAYUMA admin console read failed: ' . $consoleError->getMessage());
}
$produceCategories = array_values(array_unique(array_merge(
    array_column($console['market']['categories'], 'category'),
    ['Maize', 'Beans', 'Vegetables', 'Fruits', 'Dairy', 'Poultry', 'Irish potatoes', 'Fish', 'Honey', 'Seeds', 'Firewood', 'Other']
)));
$roleOptions = function_exists('vayuma_account_roles') ? vayuma_account_roles() : [];
$nextTab = static fn(string $tab): string => 'admin_dashboard.php?tab=' . $tab;

$clip = static fn(string $text, int $limit): string => mb_strlen($text) > $limit
    ? rtrim(mb_substr($text, 0, $limit - 1)) . '…' : $text;
$adminLinks = [
    ['group' => 'Platform', 'label' => 'Overview', 'href' => 'admin_dashboard.php', 'icon' => 'grid'],
    ['group' => 'Platform', 'label' => 'Staff onboarding', 'href' => 'onboarding.php', 'icon' => 'users'],
    ['group' => 'Platform', 'label' => 'Accounts & access', 'href' => 'staff_accounts.php', 'icon' => 'shield'],
    ['group' => 'Operations', 'label' => 'Marketplace', 'href' => 'admin_marketplace.php', 'icon' => 'market'],
    ['group' => 'Operations', 'label' => 'Orders & payments', 'href' => 'admin.php', 'icon' => 'money'],
    ['group' => 'Operations', 'label' => 'Community', 'href' => 'community.php', 'icon' => 'chat'],
    ['group' => 'Trust & growth', 'label' => 'Verification queue', 'href' => 'admin_verification.php', 'icon' => 'check'],
    ['group' => 'Trust & growth', 'label' => 'Subscriptions & pricing', 'href' => 'admin_subscriptions.php', 'icon' => 'card'],
    ['group' => 'Trust & growth', 'label' => 'Categories', 'href' => 'admin_categories.php', 'icon' => 'tag'],
    ['group' => 'Intelligence', 'label' => 'Knowledge base', 'href' => 'admin_agro_knowledge.php', 'icon' => 'book'],
    ['group' => 'Intelligence', 'label' => 'Scheduling rules', 'href' => 'admin_agro_rules.php', 'icon' => 'calendar'],
    ['group' => 'Intelligence', 'label' => 'AI operations', 'href' => 'admin_ai_dashboard.php', 'icon' => 'spark'],
    ['group' => 'System', 'label' => 'Database & email setup', 'href' => 'admin_setup.php', 'icon' => 'settings'],
];
$groups = [];
foreach ($adminLinks as $link) $groups[$link['group']][] = $link;
$icons = [
    'grid'=>'<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
    'users'=>'<path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="10" cy="7" r="4"/><path d="M20 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
    'shield'=>'<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/>',
    'market'=>'<path d="M3 9h18l-2-6H5L3 9Z"/><path d="M5 9v12h14V9M9 21v-7h6v7"/>',
    'money'=>'<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M7 15h.01M17 15h.01"/>',
    'chat'=>'<path d="M21 11.5a8.5 8.5 0 0 1-12.8 7.3L3 20l1.2-4.2A8.5 8.5 0 1 1 21 11.5Z"/>',
    'check'=>'<circle cx="12" cy="12" r="9"/><path d="m8 12 2.5 2.5L16 9"/>',
    'card'=>'<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/>',
    'tag'=>'<path d="M20.6 13.4 13.4 20.6a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8Z"/><circle cx="7.5" cy="7.5" r="1"/>',
    'book'=>'<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2Z"/>',
    'calendar'=>'<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
    'spark'=>'<path d="m12 3 1.9 5.8L20 11l-6.1 2.2L12 19l-1.9-5.8L4 11l6.1-2.2L12 3Z"/><path d="m19 14 1 2.5 2 1-2 1-1 2.5-1-2.5-2-1 2-1 1-2.5Z"/>',
    'settings'=>'<circle cx="12" cy="12" r="3"/><path d="m19.4 15 .1.1 1.4 1.1-1.4 2.4-1.7-.7a8 8 0 0 1-1.8 1l-.3 1.8h-2.8l-.3-1.8a8 8 0 0 1-1.8-1l-1.7.7-1.4-2.4L7.1 15a8 8 0 0 1 0-2l-1.4-1.1 1.4-2.4 1.7.7a8 8 0 0 1 1.8-1l.3-1.8h2.8l.3 1.8a8 8 0 0 1 1.8 1l1.7-.7 1.4 2.4L19.4 13a8 8 0 0 1 0 2Z"/>',
];
?><!doctype html>
<html lang="<?= $h(vayuma_html_lang()) ?>" data-va-boot="staff">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content"><meta name="theme-color" content="#07140f"><meta name="robots" content="noindex,nofollow">
<title>Admin Control Room | VAYUMA TRIX</title>
<?php require __DIR__ . '/includes/pwa.php'; ?>
<link rel="stylesheet" href="<?= vayuma_asset('assets/css/admin-control.css?v=5') ?>">
</head>
<body class="admin-control-page">
<div class="ac-shell">
  <button class="ac-scrim" type="button" data-admin-close aria-label="Close navigation" hidden></button>
  <aside class="ac-sidebar" id="adminNavigation" aria-label="Admin navigation">
    <a class="ac-brand" href="admin_dashboard.php"><span class="ac-brand-mark" aria-hidden="true">V</span><span><strong>VAYUMA</strong><small>CONTROL ROOM</small></span></a>
    <div class="ac-side-status"><i aria-hidden="true"></i><span>Admin access active</span></div>
    <?php foreach ($groups as $group => $links): ?><div class="ac-nav-group"><p><?= $h($group) ?></p><?php foreach ($links as $link): ?><a class="ac-nav-link<?= $link['href'] === 'admin_dashboard.php' ? ' is-active' : '' ?>" href="<?= $h($link['href']) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons[$link['icon']] ?? '' ?></svg><span><?= $h($link['label']) ?></span><?php if ($link['href'] === 'admin_verification.php' && (int)($stats['verificationPending'] ?? 0) > 0): ?><b><?= (int)$stats['verificationPending'] ?></b><?php endif; ?></a><?php endforeach; ?></div><?php endforeach; ?>
    <a class="ac-sidebar-back" href="onboarding.php">← Return to Staff Access</a>
  </aside>
  <main class="ac-main">
    <header class="ac-topbar">
      <button class="ac-menu-toggle" type="button" aria-controls="adminNavigation" aria-expanded="false" data-admin-open><span class="sr-only">Open admin navigation</span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg></button>
      <div class="ac-topbar-title"><span>VAYUMA TRIX</span><b>Platform administration</b></div>
      <div class="ac-topbar-user"><span class="ac-user-avatar"><?= $h(strtoupper(substr($adminName, 0, 1))) ?></span><span><strong><?= $h($adminName) ?></strong><small>Administrator</small></span><a href="auth/logout.php">Sign out</a></div>
    </header>
    <div class="ac-content">
      <section class="ac-hero">
        <div><p class="ac-eyebrow">PLATFORM OVERVIEW <span><?= gmdate('D, d M Y · H:i') ?> UTC</span></p><h1>Good to see you, <?= $h(explode(' ', trim($adminName))[0] ?: 'Admin') ?>.</h1><p>One place to monitor VAYUMA and take action across onboarding, marketplace, community and trust.</p></div>
        <div class="ac-hero-actions"><a class="ac-button ac-button--light" href="onboarding.php">Open Staff Access <span aria-hidden="true">↗</span></a><a class="ac-button ac-button--outline" href="admin_setup.php">System setup</a></div>
        <div class="ac-hero-glow" aria-hidden="true"></div>
      </section>
      <?php if ($flash): ?><div class="ac-flash ac-flash--<?= $h($flash['tone'] ?? 'success') ?>" role="status" aria-live="polite"><?= $h($flash['message'] ?? '') ?></div><?php endif; ?>
      <?php
      $acTabs = ['overview' => 'Overview', 'people' => 'People', 'subs' => 'Subscriptions',
          'market' => 'Marketplace', 'community' => 'Community', 'staff' => 'Staff ops'];
      $activeTab = in_array($adminTab, array_keys($acTabs), true) ? $adminTab : 'overview';
      ?>
      <nav class="ac-tabs" role="tablist" aria-label="Control Room sections">
        <?php foreach ($acTabs as $tabKey => $tabLabel): ?>
          <button class="ac-tab<?= $tabKey === $activeTab ? ' is-active' : '' ?>" type="button" role="tab"
                  aria-selected="<?= $tabKey === $activeTab ? 'true' : 'false' ?>" data-ac-tab="<?= $h($tabKey) ?>">
            <?= $h($tabLabel) ?><?php if ($tabKey === 'subs' && $console['paymentsAttention'] > 0): ?><b><?= (int)$console['paymentsAttention'] ?></b><?php endif; ?><?php if ($tabKey === 'people' && $console['presence']['online'] > 0): ?><b><?= (int)$console['presence']['online'] ?></b><?php endif; ?>
          </button>
        <?php endforeach; ?>
      </nav>
      <?php if ($console['notice'] !== ''): ?>
        <p class="ac-console-notice" role="status"><?= $h($console['notice']) ?></p>
      <?php endif; ?>
      <section class="ac-tab-panel<?= $activeTab === 'overview' ? ' is-active' : '' ?>" data-ac-panel="overview" role="tabpanel" aria-label="Overview">
      <section class="ac-section-head"><div><p class="ac-eyebrow">AT A GLANCE</p><h2>Platform pulse</h2></div><span class="ac-update-note"><i aria-hidden="true"></i> Live database · Online = active in last 5 minutes</span></section>
      <section class="ac-metrics" aria-label="Platform metrics">
        <a class="ac-metric ac-metric--online" href="staff_accounts.php"><span class="ac-metric-top"><span>Online users</span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8 12h8M12 8v8"/></svg></span><strong><?= $stats['online'] === null ? '—' : number_format($stats['online']) ?></strong><small><?= $stats['users'] === null ? 'Presence setup required' : number_format($stats['users']) . ' registered accounts' ?></small></a>
        <a class="ac-metric" href="staff_accounts.php"><span class="ac-metric-top"><span>Onboarding staff active</span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8 12h8M12 8v8"/></svg></span><strong><?= $stats['staffOnline'] === null ? '—' : number_format($stats['staffOnline']) ?></strong><small><?= number_format((int)$stats['staffTotal']) . ' total staff on record' ?></small></a>
        <a class="ac-metric" href="onboarding.php#records"><span class="ac-metric-top"><span>Onboarding records</span><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons['shield'] ?></svg></span><strong><?= $stats['records'] === null ? '—' : number_format($stats['records']) ?></strong><small><?= $stats['unclaimed'] === null ? 'Record status unavailable' : number_format($stats['unclaimed']) . ' unclaimed · ' . number_format((int)$stats['claimed']) . ' claimed' ?></small></a>
        <a class="ac-metric ac-metric--queue" href="#action-queue"><span class="ac-metric-top"><span>Needs attention</span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 2.8 19h18.4L12 3Z"/><path d="M12 9v4m0 3h.01"/></svg></span><strong><?= number_format($queueTotal) ?></strong><small>across reviews and approvals</small></a>
      </section>

      <!-- New: Account type & subscription breakdown -->
      <section class="ac-section-head"><div><p class="ac-eyebrow">ACCOUNT MIX</p><h2>Who is on the platform</h2></div><span class="ac-update-note">Live database · role and subscription status</span></section>
      <section class="ac-breakdown-grid" aria-label="Account breakdown">
        <?php if ($roleBreakdown): ?>
          <?php foreach ($roleBreakdown as $rb): ?>
            <a class="ac-metric ac-metric--role" href="staff_accounts.php?role=<?= urlencode($rb['role']) ?>">
              <span class="ac-metric-top"><span><?= ucfirst(str_replace('_', ' ', $rb['role'])) ?></span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="10" cy="7" r="4"/></svg></span>
              <strong><?= number_format($rb['n']) ?></strong><small><?= $rb['n'] > 0 ? number_format(($rb['n'] / $stats['users']) * 100, 1) . '% of users' : 'no users' ?></small>
            </a>
          <?php endforeach; ?>
        <?php else: ?>
          <div class="ac-empty">Role breakdown unavailable.</div>
        <?php endif; ?>
      </section>

      <section class="ac-breakdown-grid" aria-label="Subscription status">
        <?php if ($subStatusBreakdown): ?>
          <?php foreach ($subStatusBreakdown as $sb): ?>
            <a class="ac-metric ac-metric--sub" href="admin_subscriptions.php">
              <span class="ac-metric-top"><span><?= ucfirst(str_replace('_', ' ', $sb['status'])) ?></span><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M7 15h.01M17 15h.01"/></svg></span>
              <strong><?= number_format($sb['n']) ?></strong><small><?= $sb['n'] > 0 ? number_format(($sb['n'] / max(1, $stats['users'] ?: 1)) * 100, 1) . '% of subscriptions' : 'none' ?></small>
            </a>
          <?php endforeach; ?>
        <?php else: ?>
          <div class="ac-empty">Subscription breakdown unavailable.</div>
        <?php endif; ?>
      </section>
      <section class="ac-section-head" id="action-queue"><div><p class="ac-eyebrow">WORK QUEUE</p><h2>What needs attention</h2></div><span class="ac-update-note">Open a queue to review and resolve</span></section>
      <section class="ac-queue-grid">
        <a class="ac-queue-card" href="admin_verification.php?status=pending"><span class="ac-queue-icon ac-queue-icon--gold"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons['check'] ?></svg></span><span><strong>Stakeholder verification</strong><small>Review identity and organization submissions</small></span><b><?= $stats['verificationPending'] === null ? '—' : number_format($stats['verificationPending']) ?></b><span class="ac-arrow">↗</span></a>
        <a class="ac-queue-card" href="community.php"><span class="ac-queue-icon ac-queue-icon--blue"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons['chat'] ?></svg></span><span><strong>Community moderation</strong><small>Pending posts, circles and feed operations</small></span><b><?= $stats['communityPending'] === null ? '—' : number_format($stats['communityPending']) ?></b><span class="ac-arrow">↗</span></a>
        <a class="ac-queue-card" href="admin_agro_knowledge.php?status=pending_review"><span class="ac-queue-icon ac-queue-icon--green"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons['book'] ?></svg></span><span><strong>Knowledge review</strong><small>Approve trusted agronomy content</small></span><b><?= $stats['knowledgePending'] === null ? '—' : number_format($stats['knowledgePending']) ?></b><span class="ac-arrow">↗</span></a>
        <a class="ac-queue-card" href="admin_subscriptions.php"><span class="ac-queue-icon ac-queue-icon--violet"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons['card'] ?></svg></span><span><strong>Plans &amp; payment review</strong><small>Negotiated plans and bank transfers</small></span><b><?= number_format((int)($stats['negotiatedPending'] ?? 0) + (int)($stats['bankPending'] ?? 0)) ?></b><span class="ac-arrow">↗</span></a>
      </section>
      <section class="ac-ops-grid">
        <article class="ac-panel ac-panel--market">
          <div class="ac-panel-heading"><div><p class="ac-eyebrow">COMMERCE</p><h2>Marketplace</h2><p>Keep listings and trade moving.</p></div><a class="ac-icon-link" href="admin_marketplace.php" aria-label="Open marketplace control">↗</a></div>
          <div class="ac-panel-stats"><div><strong><?= $stats['listings'] === null ? '—' : number_format($stats['listings']) ?></strong><small>live listings</small></div><div><strong><?= $stats['orders'] === null ? '—' : number_format($stats['orders']) ?></strong><small>market orders</small></div></div>
          <div class="ac-list"><h3>Recent listings</h3><?php if (!$listings): ?><p class="ac-empty">No marketplace listings yet.</p><?php endif; ?><?php foreach ($listings as $listing): ?><div class="ac-list-row"><span class="ac-list-avatar"><?= $h(strtoupper(substr((string)($listing['produce_name'] ?? 'M'), 0, 1))) ?></span><span class="ac-list-copy"><strong><?= $h($listing['produce_name'] ?? 'Listing') ?></strong><small><?= $h($listing['location'] ?? 'Location not supplied') ?> · <?= $h(($listing['quantity'] ?? '') . ' ' . ($listing['unit'] ?? '')) ?></small></span><span class="ac-status ac-status--<?= $h($listing['status'] ?? 'available') ?>"><?= $h(ucfirst((string)($listing['status'] ?? 'available'))) ?></span><?php if (($listing['status'] ?? '') !== 'available'): ?><form method="post"><?= vayuma_csrf_field() ?><input type="hidden" name="ad_action" value="ad_listing_state"><input type="hidden" name="listing_id" value="<?= (int)$listing['id'] ?>"><input type="hidden" name="listing_status" value="available"><button class="ac-mini-action" type="submit">Restore</button></form><?php endif; ?><?php if (($listing['status'] ?? '') !== 'removed'): ?><form method="post"><?= vayuma_csrf_field() ?><input type="hidden" name="ad_action" value="ad_listing_state"><input type="hidden" name="listing_id" value="<?= (int)$listing['id'] ?>"><input type="hidden" name="listing_status" value="removed"><button class="ac-mini-action ac-mini-action--danger" type="submit">Remove</button></form><?php endif; ?></div><?php endforeach; ?></div>
          <a class="ac-panel-link" href="admin_marketplace.php">Open marketplace console <span>→</span></a>
        </article>
        <article class="ac-panel ac-panel--community">
          <div class="ac-panel-heading"><div><p class="ac-eyebrow">MEMBER EXPERIENCE</p><h2>Community</h2><p>Moderate member posts and watch the external feed sources.</p></div><a class="ac-icon-link" href="community.php" aria-label="Open community">↗</a></div>
          <?php $communityCounts = $communityDiag['counts']; ?>
          <?php $communitySyncAge = (int)($communityDiag['last_sync_age_minutes'] ?? 0);
              $communityLastSync = $communityDiag['last_sync_at'] === null ? 'Never'
                  : ($communitySyncAge < 1 ? 'Just now' : number_format($communitySyncAge) . ' min ago'); ?>
          <!-- 1. KPI strip (compact) -->
          <div class="ac-kpi-strip" role="group" aria-label="Community summary">
            <div class="ac-kpi"><span>Feed-visible posts</span><strong><?= $stats['community'] === null ? '—' : number_format((int)$stats['community']) ?></strong><small>what members can actually load<?= ($stats['communityAll'] ?? null) !== null && (int)$stats['communityAll'] > (int)$stats['community'] ? ' · ' . number_format((int)$stats['communityAll'] - (int)$stats['community']) . ' published rows hidden by feed rules' : '' ?></small></div>
            <div class="ac-kpi ac-kpi--warn"><span>Pending review</span><strong><?= $stats['communityPending'] === null ? '—' : number_format((int)$stats['communityPending']) ?></strong><small>awaiting moderation</small></div>
            <div class="ac-kpi"><span>Active sources</span><strong><?= (int)$communityCounts['healthy'] ?> / <?= (int)$communityCounts['active'] ?></strong><small>healthy of active<?= (int)$communityCounts['degraded'] > 0 ? ' · ' . (int)$communityCounts['degraded'] . ' degraded' : '' ?></small></div>
            <div class="ac-kpi"><span>Last sync</span><strong><?= $h($communityLastSync) ?></strong><small><?= $communityDiag['runtime_state'] === 'synced' ? 'server-side ingestion' . ($communityDiag['artifact_posts'] > 0 ? ' · ' . number_format((int)$communityDiag['artifact_posts']) . ' updates cached' : '') : 'no server-side run yet' ?></small></div>
          </div>
          <!-- 2. the local feed engine: what actually keeps Community alive here -->
          <div class="ac-engine">
            <div class="ac-engine-heading"><h3>Feed engine</h3>
              <span class="ac-engine-note">Runs on ordinary feed traffic — no cron, no CI secret, no external source required.</span>
            </div>
            <dl class="ac-engine-stats">
              <div><dt>Circles with no posts</dt><dd><?= count($communityHeart['starved_circles']) === 0 ? 'None' : number_format(count($communityHeart['starved_circles'])) ?></dd></div>
              <div><dt>Quiet over 36h</dt><dd><?= number_format(count($communityHeart['quiet_circles'])) ?></dd></div>
              <div><dt>Desk prompts today</dt><dd><?= number_format((int)$communityHeart['published_today']) ?> / 6</dd></div>
              <div><dt>Last heartbeat</dt><dd><?= $h($communityHeartLast) ?></dd></div>
              <div><dt>Repeat risk</dt><dd><?= $h(ucfirst((string)($communityHeart['unseen_risk'] ?? 'Unknown'))) ?>
                <span class="ac-engine-hint"><?= number_format((int)($communityHeart['corpus'] ?? 0)) ?> published posts</span></dd></div>
            </dl>
            <?php if (!empty($communityHeart['starved_circles'])): ?>
              <p class="ac-engine-warn">Empty circles: <?= $h(implode(', ', array_slice($communityHeart['starved_circles'], 0, 8))) ?><?= count($communityHeart['starved_circles']) > 8 ? ' …' : '' ?></p>
            <?php endif; ?>
            <form class="community-heartbeat-form" method="post" action="api/admin/community/heartbeat.php">
              <?= vayuma_csrf_field() ?>
              <input type="hidden" name="cap" value="">
              <button class="ac-button ac-button--soft" type="submit" data-community-heartbeat
                      <?= $communityAdminSession ? '' : 'disabled' ?>>Publish due prompts now</button>
            </form>
          </div>

          <!-- 2. primary action + 3. quick navigation. One control only, and it
               is disabled (never clickable-into-an-error) when this session or
               this host cannot run a refresh. -->
          <div class="ac-panel-actions">
            <form class="community-sync-form" method="post" action="api/admin/community/trigger_ingest.php">
              <?= vayuma_csrf_field() ?>
              <input type="hidden" name="dry_run" value="false">
              <button class="ac-button ac-button--primary" type="submit" data-community-sync
                      title="<?= $h($canSyncCommunityFeeds ? 'Refresh the external feed cache on this host' : $communitySyncBlock) ?>"
                      <?= $canSyncCommunityFeeds ? '' : 'disabled' ?>>Sync External Feeds</button>
            </form>
            <a class="ac-button ac-button--soft" href="community_inbox.php">Open Community Inbox</a>
            <a class="ac-button ac-button--soft" href="community.php">Open Community</a>
          </div>
          <?php if (!$canSyncCommunityFeeds): ?>
            <p class="ac-sync-note ac-sync-note--blocked" id="community-sync-note"><?= $h($communitySyncBlock) ?> — feed synchronisation is unavailable from this screen right now. <?= $communityDiag['trigger_configured'] ? '' : 'Set VAYUMA_COMMUNITY_INGEST_TOKEN in the application environment (and the same value under GitHub → Settings → Secrets and variables → Actions).' ?></p>
          <?php else: ?>
            <p class="ac-sync-note" id="community-sync-note">Optional enrichment only. Community stays live from the feed engine above; this additionally pulls the repository-managed external publishers and republishes the runtime feed cache.</p>
          <?php endif; ?>
          <p class="ac-sync-status" id="community-sync-status" role="status" aria-live="polite" hidden></p>
          <!-- 4. moderation queue stays front and centre -->
          <div class="ac-list"><h3>Pending posts</h3><?php if (!$pendingPosts): ?><p class="ac-empty">No posts awaiting moderation.</p><?php endif; ?><?php foreach ($pendingPosts as $post): ?><div class="ac-list-row"><span class="ac-list-avatar ac-list-avatar--blue">C</span><span class="ac-list-copy"><strong><?= $h($post['title'] ?? 'Community post') ?></strong><small><?= $h($post['circle_slug'] ?? 'Community') ?> · <?= $h($post['post_type'] ?? '') ?></small></span><form method="post"><?= vayuma_csrf_field() ?><input type="hidden" name="ad_action" value="ad_post_moderate"><input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>"><input type="hidden" name="mod_action" value="publish"><button class="ac-mini-action" type="submit">Publish</button></form><form method="post" onsubmit="return confirm('Reject this community post?');"><?= vayuma_csrf_field() ?><input type="hidden" name="ad_action" value="ad_post_moderate"><input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>"><input type="hidden" name="mod_action" value="reject"><button class="ac-mini-action ac-mini-action--danger" type="submit">Reject</button></form></div><?php endforeach; ?></div>
          <!-- 5. compact source health table -->
          <div class="ac-sources">
            <h3>External source ingestion <span class="ac-sources-overall">· <?= $h($communityDiag['status_line']) ?><?= $communityDiag['tls_trust'] !== '' ? ' · certificates verified via ' . $h($communityDiag['tls_trust']) : '' ?></span></h3>
            <?php if (!$communityDiag['available']): ?>
              <p class="ac-empty">Source configuration is not readable on this host, so per-source health cannot be shown.</p>
            <?php else: ?>
              <?php if ($communityDiag['attention']): ?>
                <ul class="ac-attention"><?php foreach ($communityDiag['attention'] as $line): ?><li><?= $h($line) ?></li><?php endforeach; ?></ul>
              <?php endif; ?>
              <?php if ($communityDiag['active_sources']): ?>
                <table class="ac-source-table">
                  <caption class="sr-only">Active external feed sources with status, last sync and item count</caption>
                  <thead><tr><th scope="col">Source</th><th scope="col">Status</th><th scope="col">Last sync</th><th scope="col">Items</th></tr></thead>
                  <tbody>
                    <?php foreach ($communityDiag['active_sources'] as $src): ?>
                      <tr class="ac-source-row is-<?= $h($src['badge']) ?>">
                        <th scope="row"><span><?= $h($src['name']) ?></span><small><?= $h($src['id']) ?> · <?= $h(str_replace('_', ' ', $src['endpoint_status'])) ?><?= $src['failure_kind'] !== null ? ' · ' . $h($src['failure_kind']) : '' ?></small></th>
                        <td><span class="ac-badge ac-badge--<?= $h($src['badge']) ?>"><?= $h($src['badge_label']) ?></span><?php if ($src['next_retry_at'] !== null): ?><small>retry <?= $h(date('H:i', (int)strtotime($src['next_retry_at'] . ' UTC'))) ?> UTC</small><?php endif; ?></td>
                        <td><?= $src['last_successful_fetch'] !== null
                            ? $h(date('d M Y H:i', (int)strtotime($src['last_successful_fetch'] . ' UTC'))) . ' UTC'
                            : '<span class="ac-muted">awaiting first run</span>' ?></td>
                        <td><?= number_format((int)$src['records_received']) ?></td>
                      </tr>
                      <?php if ($src['failure'] !== null): ?>
                        <tr class="ac-source-issue"><td colspan="4"><span><?= $h($clip((string)$src['failure'], 200)) ?></span><?php if ($src['remediation'] !== null): ?><small><?= $h($src['remediation']) ?></small><?php endif; ?></td></tr>
                      <?php endif; ?>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              <?php else: ?>
                <p class="ac-empty">No active external sources are configured.</p>
              <?php endif; ?>
              <?php if ($communityDiag['disabled_sources']): ?>
                <details class="ac-disclosure">
                  <summary>Disabled sources (<?= count($communityDiag['disabled_sources']) ?>)</summary>
                  <ul class="ac-disabled-list">
                    <?php foreach ($communityDiag['disabled_sources'] as $src): ?>
                      <li><strong><?= $h($src['name']) ?></strong><span class="ac-badge ac-badge--disabled">Disabled</span>
                        <small><?= $h($clip((string)($src['disabled_reason'] ?? 'Disabled in scripts/community_seed_pipeline/sources.json.'), 220)) ?></small>
                        <small>Enable it through a reviewed commit to sources.json — there is deliberately no web toggle.</small></li>
                    <?php endforeach; ?>
                  </ul>
                </details>
              <?php endif; ?>
              <small class="ac-sources-foot"><?= $h($communityDiag['note']) ?> Live per-source detail: <code>health.php?check=community</code>.</small>
            <?php endif; ?>
          </div>
          <a class="ac-panel-link" href="community.php">Open Community <span>→</span></a>
        </article>      </section>
      <!-- Recent staff accounts & registrations -->
      <section class="ac-section-head"><div><p class="ac-eyebrow">RECENT ACTIVITY</p><h2>New accounts &amp; recent staff</h2></div><span class="ac-update-note">Last 7 days · staff accounts with onboarding data</span></section>
      <section class="ac-ops-grid">
        <article class="ac-panel ac-panel--staff">
          <div class="ac-panel-heading"><div><p class="ac-eyebrow">NEW REGISTRATIONS</p><h2>Last 7 days</h2><p>Newly created accounts across all roles.</p></div><a class="ac-icon-link" href="staff_accounts.php?kind=self" aria-label="View all self-registered accounts">↗</a></div>
          <div class="ac-list">
            <?php if (!$recentRegistrations): ?>
              <p class="ac-empty">No new registrations in the last 7 days.</p>
            <?php else: ?>
              <?php foreach ($recentRegistrations as $reg): ?>
                <div class="ac-list-row">
                  <span class="ac-list-avatar"><?= $h(strtoupper(substr((string)($reg['full_name'] ?? 'U'), 0, 1))) ?></span>
                  <span class="ac-list-copy"><strong><?= $h($reg['full_name'] ?? 'User') ?></strong><small><?= $h($reg['email'] ?? 'no email') ?> · <?= $h(vayuma_account_role_label($reg['role'] ?? '')) ?></small></span>
                  <span class="ac-status ac-status--<?= $reg['role'] === 'farmer' ? 'guide' : 'blue' ?>"><?= ucfirst(str_replace('_', ' ', $reg['role'] ?? '')) ?></span>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </article>
        <article class="ac-panel ac-panel--staff">
          <div class="ac-panel-heading"><div><p class="ac-eyebrow">STAFF ACCOUNTS</p><h2>With onboarding data</h2><p>Staff who have claimed onboarding records and created farms.</p></div><a class="ac-icon-link" href="staff_accounts.php?kind=staff" aria-label="View all staff accounts">↗</a></div>
          <div class="ac-list">
            <?php if (!$staffAccounts): ?>
              <p class="ac-empty">No staff accounts with onboarding data found.</p>
            <?php else: ?>
              <?php foreach ($staffAccounts as $sa): ?>
                <div class="ac-list-row">
                  <span class="ac-list-avatar ac-list-avatar--blue"><?= $h(strtoupper(substr((string)($sa['full_name'] ?? 'S'), 0, 1))) ?></span>
                  <span class="ac-list-copy"><strong><?= $h($sa['full_name'] ?? 'Staff') ?></strong><small><?= $h($sa['email'] ?? 'no email') ?> · <?= $h($sa['onboarded_role'] ?? $sa['role'] ?? 'staff') ?></small></span>
                  <span class="ac-status ac-status--<?= $sa['sub_status'] === 'free_account' || $sa['sub_status'] === 'negotiated_plan' ? 'guide' : 'blue' ?>"><?= ucfirst(str_replace('_', ' ', $sa['sub_status'] ?? 'none')) ?></span>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </article>
      </section>

      <section class="ac-section-head"><div><p class="ac-eyebrow">ADMIN TOOLKIT</p><h2>Platform controls</h2></div><span class="ac-update-note">All destinations are protected by the same Admin access</span></section>
      <section class="ac-tool-grid"><?php foreach ($adminLinks as $link): if ($link['href'] === 'admin_dashboard.php') continue; ?><a class="ac-tool-card" href="<?= $h($link['href']) ?>"><span class="ac-tool-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons[$link['icon']] ?? '' ?></svg></span><span><small><?= $h($link['group']) ?></small><strong><?= $h($link['label']) ?></strong></span><span class="ac-arrow">↗</span></a><?php endforeach; ?></section>
<?php require __DIR__ . '/includes/admin_console_panels.php'; ?>

      <footer class="ac-footer"><span>VAYUMA TRIX · ADMIN CONTROL ROOM</span><a href="onboarding.php">Staff Access</a><a href="auth/logout.php">Sign out</a></footer>
    </div>
  </main>
</div>
<nav class="ac-mobile-nav" aria-label="Quick admin navigation"><a href="admin_dashboard.php" aria-current="page"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-6v-7h-4v7H4a1 1 0 0 1-1-1V10Z"/></svg><small>Home</small></a><a href="admin_marketplace.php"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons['market'] ?></svg><small>Market</small></a><a href="community.php"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons['chat'] ?></svg><small>Community</small></a><a href="staff_accounts.php"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons['users'] ?></svg><small>Accounts</small></a></nav>
<script>
// Community feed sync (2026-12-22): one guarded control, one human sentence.
// The retired handler serialised the endpoint payload into a <pre> element, so an
// expired session or an unset ingestion secret showed an administrator raw status
// codes and error keys instead of an instruction.
// Responses now carry a ready-made `message` + `tone`, and nothing from the
// payload is echoed as data.
(function () {
  var form = document.querySelector('.community-sync-form');
  var status = document.getElementById('community-sync-status');
  if (!form || !status) return;
  var button = form.querySelector('[data-community-sync]');
  var setStatus = function (tone, text) {
    status.hidden = false;
    status.className = 'ac-sync-status is-' + (tone || 'info');
    status.textContent = text;
  };
  form.addEventListener('submit', async function (event) {
    event.preventDefault();
    if (!button || button.disabled) {
      setStatus('warning', (button && button.title) || 'Feed synchronisation is unavailable from this screen.');
      return;
    }
    var controller = new AbortController();
    var timer = setTimeout(function () { controller.abort(); }, 900000);
    form.classList.add('is-running');
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    setStatus('pending', 'Refreshing external feeds on the application host… publisher responses can take a minute.');
    try {
      var response = await fetch(form.action, { method: 'POST', body: new FormData(form),
        credentials: 'same-origin', headers: { 'Accept': 'application/json' }, signal: controller.signal });
      var data = null;
      try { data = await response.json(); } catch (parseError) { data = null; }
      var message = data && typeof data.message === 'string' ? data.message
        : (response.ok ? 'Feed refresh finished.' : 'The feed refresh could not be completed. No feed content was changed.');
      var tone = data && typeof data.tone === 'string' ? data.tone : (response.ok ? 'success' : 'error');
      setStatus(tone, message);
      if (response.ok && data && data.ok) {
        var reload = document.createElement('button');
        reload.type = 'button';
        reload.className = 'ac-mini-action';
        reload.textContent = 'Reload the view';
        reload.addEventListener('click', function () { window.location.reload(); });
        status.appendChild(document.createTextNode(' '));
        status.appendChild(reload);
      }
    } catch (error) {
      setStatus('error', error && error.name === 'AbortError'
        ? 'Stopped waiting after 15 minutes. The refresh may still be running server-side; reload to check the source table.'
        : 'The refresh request did not reach the server. Check the connection and try again.');
    } finally {
      clearTimeout(timer);
      form.classList.remove('is-running');
      if (button) { button.disabled = false; button.removeAttribute('aria-busy'); }
    }
  });
})();
// Community feed engine — publish the due VAYUMA desk prompts immediately.
(function () {
  var form = document.querySelector('.community-heartbeat-form');
  var status = document.getElementById('community-sync-status');
  if (!form || !status) return;
  var button = form.querySelector('[data-community-heartbeat]');
  form.addEventListener('submit', async function (event) {
    event.preventDefault();
    if (!button || button.disabled) return;
    button.disabled = true; button.setAttribute('aria-busy', 'true');
    status.hidden = false; status.className = 'ac-sync-status is-pending';
    status.textContent = 'Publishing the due community prompts…';
    try {
      var response = await fetch(form.action, { method: 'POST', body: new FormData(form),
        credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
      var data = null;
      try { data = await response.json(); } catch (parseError) { data = null; }
      var payload = data && data.data ? data.data : null;
      var count = payload && Array.isArray(payload.published) ? payload.published.length : 0;
      var message = payload && count > 0
        ? 'Published ' + count + ' VAYUMA desk prompt' + (count === 1 ? '' : 's') + ' into the quiet circles. Reload to see them in the feed.'
        : (payload && payload.reason === 'daily_cap'
          ? "Today's cap is already reached (6 prompts). The engine will publish again tomorrow, or reload the feed to let the next tick run."
          : (data && data.ok ? 'Nothing was due: every circle already has recent content.'
            : ((data && data.error && data.error.message)
              ? data.error.message + (data.error.detail ? ' — ' + data.error.detail : '') + (data.error.where ? ' (' + data.error.where + ')' : '')
              : (data && data.data && data.data.reason ? 'Stopped before publishing: ' + data.data.reason : 'The heartbeat could not run. No posts were changed.')));
      status.className = 'ac-sync-status ' + (data && data.ok ? 'is-success' : 'is-error');
      status.textContent = message;
    } catch (error) {
      status.className = 'ac-sync-status is-error';
      status.textContent = 'The request did not reach the server. Check the connection and try again.';
    } finally {
      button.disabled = false; button.removeAttribute('aria-busy');
    }
  });
})();
// CONTROL ROOM TABS (2026-12-22). Panels are rendered server-side from ?tab=, so every tab
// is reachable with JavaScript off; this only switches them in place. The URL is kept in
// sync because each tab's forms post back to admin_dashboard.php?tab=…&account=… .
(function () {
  var tabs = Array.prototype.slice.call(document.querySelectorAll('.ac-tab'));
  var panels = Array.prototype.slice.call(document.querySelectorAll('.ac-tab-panel'));
  if (!tabs.length || !panels.length) return;
  function show(key) {
    tabs.forEach(function (tab) {
      var on = tab.getAttribute('data-ac-tab') === key;
      tab.classList.toggle('is-active', on);
      tab.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    panels.forEach(function (panel) {
      panel.classList.toggle('is-active', panel.getAttribute('data-ac-panel') === key);
    });
  }
  tabs.forEach(function (tab) {
    tab.addEventListener('click', function () {
      var key = tab.getAttribute('data-ac-tab');
      show(key);
      try { history.replaceState(null, '', 'admin_dashboard.php?tab=' + encodeURIComponent(key)); } catch (e) {}
    });
  });
  var active = document.querySelector('.ac-tab.is-active');
  show(active ? active.getAttribute('data-ac-tab') : 'overview');
})();
// Console confirmations: a destructive or irreversible action asks once, in plain words.
(function () {
  document.addEventListener('submit', function (event) {
    var trigger = event.submitter;
    var text = trigger && trigger.getAttribute('data-ac-confirm');
    if (!text && trigger) text = '';
    if (!text) {
      var form = event.target;
      var btn = form.querySelector('[data-ac-confirm]');
      text = btn ? btn.getAttribute('data-ac-confirm') : '';
    }
    if (text && !window.confirm(text)) event.preventDefault();
  }, true);
})();
// Heartbeat button inside the Community tab: same contract as the Overview control, but
// reporting into its own line so the two can never overwrite each other.
(function () {
  document.querySelectorAll('.ac-heartbeat-form').forEach(function (form) {
    var out = form.querySelector('.ac-heartbeat-status');
    var button = form.querySelector('[data-ac-heartbeat]');
    form.addEventListener('submit', async function (event) {
      event.preventDefault();
      if (!out) return;
      out.hidden = false; out.textContent = 'Publishing the due prompts…';
      if (button) { button.disabled = true; button.setAttribute('aria-busy', 'true'); }
      try {
        var response = await fetch(form.action, { method: 'POST', body: new FormData(form),
          credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
        var data = null;
        try { data = await response.json(); } catch (parseError) { data = null; }
        var payload = data && data.data ? data.data : null;
        var count = payload && Array.isArray(payload.published) ? payload.published.length : 0;
        out.textContent = count > 0
          ? 'Published ' + count + ' prompt' + (count === 1 ? '' : 's') + '. Reload to see them in the feed.'
          : (data && data.ok ? 'Nothing was due — every circle already has recent content.'
            : ((data && data.error && data.error.message) ? data.error.message
              : 'The heartbeat could not run. Reload and try once more.'));
      } catch (error) {
        out.textContent = 'The request did not reach the server. Check the connection and try again.';
      } finally {
        if (button) { button.disabled = false; button.removeAttribute('aria-busy'); }
      }
    });
  });
})();
</script>
<script src="frontend/js/vayuma-ui.js?v=2" defer></script>
<script src="assets/js/admin-control.js?v=1" defer></script>
</body></html>
