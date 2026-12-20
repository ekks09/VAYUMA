<?php
require_once __DIR__ . '/includes/auth_session_guard.php';
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/admin.php';
require_once __DIR__ . '/includes/account_admin.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/admin_console.php';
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
            if ($action === 'ad_seed') {
                $r = vayuma_ac_seed_starter($conn);
                $message = 'Community seed complete: ' . (int)($r['have'] ?? 0) . ' posts available.';
                if (!empty($r['errors'])) $message .= ' ' . implode('; ', array_slice($r['errors'], 0, 2));
                $tone = empty($r['errors']) ? 'success' : 'warning';
            } elseif ($action === 'ad_probe') {
                $_SESSION['admin_dashboard_probe'] = vayuma_ac_feed_probe($conn);
                $message = 'Community health check complete. Review the result below.';
                $tone = 'success';
            } elseif ($action === 'ad_post_moderate') {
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
$probe = is_array($_SESSION['admin_dashboard_probe'] ?? null) ? $_SESSION['admin_dashboard_probe'] : null;
unset($_SESSION['admin_dashboard_probe']);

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
    'community' => $scalar("SELECT COUNT(*) FROM community_posts WHERE status='published'"),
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
<link rel="stylesheet" href="assets/css/admin-control.css?v=1">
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
      <section class="ac-section-head"><div><p class="ac-eyebrow">AT A GLANCE</p><h2>Platform pulse</h2></div><span class="ac-update-note"><i aria-hidden="true"></i> Live database · Online = active in last 5 minutes</span></section>
      <section class="ac-metrics" aria-label="Platform metrics">
        <a class="ac-metric ac-metric--online" href="staff_accounts.php"><span class="ac-metric-top"><span>Online users</span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8 12h8M12 8v8"/></svg></span><strong><?= $stats['online'] === null ? '—' : number_format($stats['online']) ?></strong><small><?= $stats['users'] === null ? 'Presence setup required' : number_format($stats['users']) . ' registered accounts' ?></small></a>
        <a class="ac-metric" href="staff_accounts.php"><span class="ac-metric-top"><span>Staff online now</span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8 12h8M12 8v8"/></svg></span><strong><?= $stats['staffOnline'] === null ? '—' : number_format($stats['staffOnline']) ?></strong><small><?= number_format((int)$stats['staffTotal']) . ' total staff on record' ?></small></a>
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
          <div class="ac-panel-heading"><div><p class="ac-eyebrow">MEMBER EXPERIENCE</p><h2>Community</h2><p>Moderate content and monitor feed health.</p></div><a class="ac-icon-link" href="community.php" aria-label="Open community">↗</a></div>
          <div class="ac-panel-stats"><div><strong><?= $stats['community'] === null ? '—' : number_format($stats['community']) ?></strong><small>published posts</small></div><div><strong><?= $stats['communityPending'] === null ? '—' : number_format($stats['communityPending']) ?></strong><small>pending review</small></div></div>
          <div class="ac-panel-actions"><form class="community-ingest-trigger" method="post" action="api/admin/community/trigger_ingest.php"><input type="hidden" name="csrf_token" value="<?= $h($_SESSION['vayuma_csrf_token'] ?? '') ?>"><input type="hidden" name="dry_run" value="true"><button class="ac-button ac-button--soft" type="submit">Run Dry-Run Ingest</button></form><form class="community-ingest-trigger" method="post" action="api/admin/community/trigger_ingest.php" onsubmit="return confirm('Run live ingestion and write eligible metadata to staging?')"><input type="hidden" name="csrf_token" value="<?= $h($_SESSION['vayuma_csrf_token'] ?? '') ?>"><input type="hidden" name="dry_run" value="false"><button class="ac-button ac-button--soft" type="submit">Run Live Ingest</button></form><form method="post"><?= vayuma_csrf_field() ?><input type="hidden" name="ad_action" value="ad_probe"><button class="ac-button ac-button--soft" type="submit">Run feed health check</button></form><form method="post" onsubmit="return confirm('Seed community starter material? This is safe to repeat.');"><?= vayuma_csrf_field() ?><input type="hidden" name="ad_action" value="ad_seed"><button class="ac-button ac-button--soft" type="submit">Seed starter content</button></form><a class="ac-button ac-button--soft" href="community_inbox.php">Open community inbox</a></div>
          <pre id="community-ingest-result" class="ac-health" role="status" aria-live="polite" hidden></pre>
          <?php if ($probe): ?><div class="ac-health" role="status"><strong>Feed check · <?= (int)($probe['rows'] ?? 0) ?> posts returned</strong><p><?= $h($probe['error'] ?? 'Feed returned posts successfully.') ?></p><?php if (!empty($probe['facts'])): ?><small><?php foreach (array_slice($probe['facts'], 0, 4, true) as $fact => $value): ?><?= $h($fact) ?>: <?= (int)$value ?> · <?php endforeach; ?></small><?php endif; ?></div><?php endif; ?>
          <?php $srcDiag = vayuma_admin_source_diagnostics(); ?>
          <div class="ac-health" role="status">
            <strong>External source ingestion · <?= $h(strtoupper($srcDiag['overall'])) ?><?= $srcDiag['artifact_posts'] > 0 ? ' · ' . (int)$srcDiag['artifact_posts'] . ' external updates cached' : ' · no cached external updates' ?></strong>
            <p><?= $srcDiag['artifact_generated_at'] !== null
                ? 'Cache written ' . (int)($srcDiag['artifact_age_minutes'] ?? 0) . ' min ago (original publisher dates preserved; stale items are labelled in the feed).'
                : 'No runtime feed cache yet — the first scheduled ingestion run publishes it; farmer posts stay visible meanwhile.' ?>
               Scheduled trigger secret: <?= $srcDiag['trigger_configured'] ? 'configured' : 'not configured on this host' ?>.</p>
            <?php if (!$srcDiag['available']): ?>
              <small>Source manifest unavailable to this host — configuration cannot be read.</small>
            <?php else: ?>
              <small>
              <?php foreach ($srcDiag['sources'] as $src): ?>
                <div><?= $h($src['name']) ?> — <strong><?= $h($src['state']) ?></strong>
                  <?= $src['enabled'] ? '· HTTP ' . ($src['last_http_status'] !== null ? (int)$src['last_http_status'] : '—') : '' ?>
                  · received <?= (int)$src['records_received'] ?> · dup <?= (int)$src['duplicates_rejected'] ?>
                  · last success <?= $src['last_successful_fetch'] !== null ? $h(substr($src['last_successful_fetch'], 0, 16)) : 'never' ?>
                  <?= $src['next_retry_at'] !== null ? '· retry ' . $h(substr($src['next_retry_at'], 11, 5) . 'Z') : '' ?>
                  <?= $src['failure'] !== null ? '· ' . $h($src['failure']) : '' ?>
                  <?= !$src['enabled'] && $src['disabled_reason'] !== null ? '· ' . $h($src['disabled_reason']) : '' ?></div>
              <?php endforeach; ?>
              </small>
              <small><?= $h($srcDiag['note']) ?></small>
            <?php endif; ?>
          </div>
          <div class="ac-list"><h3>Pending posts</h3><?php if (!$pendingPosts): ?><p class="ac-empty">No posts awaiting moderation.</p><?php endif; ?><?php foreach ($pendingPosts as $post): ?><div class="ac-list-row"><span class="ac-list-avatar ac-list-avatar--blue">C</span><span class="ac-list-copy"><strong><?= $h($post['title'] ?? 'Community post') ?></strong><small><?= $h($post['circle_slug'] ?? 'Community') ?> · <?= $h($post['post_type'] ?? '') ?></small></span><form method="post"><?= vayuma_csrf_field() ?><input type="hidden" name="ad_action" value="ad_post_moderate"><input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>"><input type="hidden" name="mod_action" value="publish"><button class="ac-mini-action" type="submit">Publish</button></form><form method="post" onsubmit="return confirm('Reject this community post?');"><?= vayuma_csrf_field() ?><input type="hidden" name="ad_action" value="ad_post_moderate"><input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>"><input type="hidden" name="mod_action" value="reject"><button class="ac-mini-action ac-mini-action--danger" type="submit">Reject</button></form></div><?php endforeach; ?></div>
          <a class="ac-panel-link" href="community.php">Open Community <span>→</span></a>
        </article>
      </section>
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
      <footer class="ac-footer"><span>VAYUMA TRIX · ADMIN CONTROL ROOM</span><a href="onboarding.php">Staff Access</a><a href="auth/logout.php">Sign out</a></footer>
    </div>
  </main>
</div>
<nav class="ac-mobile-nav" aria-label="Quick admin navigation"><a href="admin_dashboard.php" aria-current="page"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-6v-7h-4v7H4a1 1 0 0 1-1-1V10Z"/></svg><small>Home</small></a><a href="admin_marketplace.php"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons['market'] ?></svg><small>Market</small></a><a href="community.php"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons['chat'] ?></svg><small>Community</small></a><a href="staff_accounts.php"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons['users'] ?></svg><small>Accounts</small></a></nav>
<script>
document.querySelectorAll('.community-ingest-trigger').forEach(function(form){form.addEventListener('submit',async function(event){event.preventDefault();var box=document.getElementById('community-ingest-result'),button=form.querySelector('button'),controller=new AbortController(),timer=setTimeout(function(){controller.abort()},900000);form.classList.add('is-running');button.disabled=true;button.setAttribute('aria-busy','true');box.hidden=false;box.textContent='Ingestion running… Diagnostics will appear here when the server responds.';try{var response=await fetch(form.action,{method:'POST',body:new FormData(form),credentials:'same-origin',headers:{'Accept':'application/json'},signal:controller.signal});var data=await response.json();var report={http_response:response.status,ok:data.ok,error:data.error,fetched_count:data.fetched_count,filtered_host_count:data.filtered_host_count,upserted_count:data.upserted_count,skipped_existing_count:data.skipped_existing_count,http_status:data.http_status,db_error:data.db_error,manifest_mismatches:data.manifest_mismatches};box.textContent=JSON.stringify(report,null,2);box.style.borderColor=response.ok?'rgba(16,185,129,.3)':'rgba(245,113,113,.45)'}catch(error){box.textContent=(error.name==='AbortError'?'Ingestion timed out. Retry when ready.':'Ingestion request failed: '+String(error));box.style.borderColor='rgba(245,113,113,.45)'}finally{clearTimeout(timer);form.classList.remove('is-running');button.disabled=false;button.removeAttribute('aria-busy')}})});
</script>
<script src="frontend/js/vayuma-ui.js?v=2" defer></script>
<script src="assets/js/admin-control.js?v=1" defer></script>
</body></html>
