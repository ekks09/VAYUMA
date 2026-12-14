<?php
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/admin.php';
require_once __DIR__ . '/includes/account_admin.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/admin_console.php';
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true || !(is_vayuma_admin((int)$_SESSION['user_id']) || vayuma_staff_admin_active((int)$_SESSION['user_id']))) {
    http_response_code(403); exit('Administrator access is not enabled for this account. Configure config/admin.local.php first.');
}
function ad_h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
$counts = ['pending'=>0,'verified'=>0,'rejected'=>0,'government'=>0];
$res = $conn->query("SELECT verification_status, COUNT(*) AS total FROM stakeholder_profiles GROUP BY verification_status");
if ($res) while ($r=$res->fetch_assoc()) { $key=$r['verification_status']; if(isset($counts[$key])) $counts[$key]=(int)$r['total']; }
$res = $conn->query("SELECT COUNT(*) AS total FROM stakeholder_profiles WHERE role='government_officer' AND verification_status='pending'");
if($res) $counts['government']=(int)$res->fetch_assoc()['total'];
/* Operations queues: real counts from the Step 4 knowledge base and Step 3
   negotiated approvals, so staff see outstanding review work at a glance. */
$queueKnowledge = 0;
$res = $conn->query("SELECT COUNT(*) AS total FROM agro_knowledge_records WHERE verification_status='pending_review' AND is_active=1");
if ($res) $queueKnowledge = (int)$res->fetch_assoc()['total'];
$queueNegotiated = 0;
$res = $conn->query("SELECT COUNT(*) AS total FROM user_subscriptions s INNER JOIN subscription_plans p ON p.id=s.plan_id WHERE p.plan_type='negotiated' AND s.negotiated_approved=0 AND s.status='negotiated_plan'");
if ($res) $queueNegotiated = (int)$res->fetch_assoc()['total'];

$adminName = 'Administrator';
$stmt=$conn->prepare('SELECT full_name FROM users WHERE id=? LIMIT 1');
$adminId=(int)$_SESSION['user_id']; $stmt->bind_param('i',$adminId); $stmt->execute(); $adminName=$stmt->get_result()->fetch_assoc()['full_name'] ?? $adminName; $stmt->close();

/* One-tap admin actions (2026-12-15 rebuild): every button on this page runs a
   real privileged operation server-side — CSRF-checked, audited, idempotent. */
$adFlash = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!vayuma_csrf_valid()) {
        $adFlash = 'That action failed: the security token was invalid. Try again.';
    } else {
        $adAction = (string)($_POST['ad_action'] ?? '');
        if ($adAction === 'ad_seed') {
            $r = vayuma_ac_seed_starter($conn);
            $adFlash = 'Starter content seeded from SQL: ' . $r['have'] . ' posts in the database.' . ($r['errors'] ? ' — ' . ad_h(implode('; ', array_slice($r['errors'], 0, 2))) : '');
        } elseif ($adAction === 'ad_probe') {
            $_SESSION['ad_probe'] = vayuma_ac_feed_probe($conn);
            $adFlash = 'Feed check complete — see the Feed health card below.';
        } elseif ($adAction === 'ad_post_moderate') {
            $r = vayuma_ac_moderate_post($conn, $adminId, (int)($_POST['post_id'] ?? 0), (string)($_POST['mod_action'] ?? ''));
            $adFlash = ad_h($r['message'] ?? 'Done.');
        } elseif ($adAction === 'ad_listing_state') {
            $r = vayuma_ac_listing_set_status($conn, $adminId, (int)($_POST['listing_id'] ?? 0), (string)($_POST['listing_status'] ?? 'removed'));
            $adFlash = ad_h($r['message'] ?? ($r['ok'] ?? false) ? 'Listing updated.' : 'That action failed.');
        }
    }
}
/* Live operational stats — every number below is read from the live database. */
$adStats = ['users' => 0, 'listings' => 0, 'orders' => 0, 'posts' => 0, 'postsPending' => 0, 'postsCircles' => 0];
if ($r = $conn->query("SELECT (SELECT COUNT(*) FROM users) AS users, (SELECT COUNT(*) FROM produce_listings WHERE status='available') AS listings, (SELECT COUNT(*) FROM market_orders) AS orders, (SELECT COUNT(*) FROM community_posts WHERE status='published') AS posts, (SELECT COUNT(*) FROM community_posts WHERE status='pending_review') AS postsPending, (SELECT COUNT(*) FROM community_circles) AS circles")) {
    $row = $r->fetch_assoc();
    $adStats['users'] = (int)($row['users'] ?? 0); $adStats['listings'] = (int)($row['listings'] ?? 0);
    $adStats['orders'] = (int)($row['orders'] ?? 0); $adStats['posts'] = (int)($row['posts'] ?? 0);
    $adStats['postsPending'] = (int)($row['postsPending'] ?? 0); $adStats['postsCircles'] = (int)($row['circles'] ?? 0);
    $r->free();
}
$adPending = vayuma_ac_pending_posts($conn, 6);
$adListings = vayuma_ac_listings($conn, 6);
$adProbe = $_SESSION['ad_probe'] ?? null;
?><!doctype html><html lang="<?= vayuma_html_lang() ?>" data-va-boot="staff"><head><?php require __DIR__ . '/includes/pwa.php'; ?><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content"><title>VAYUMA TRIX Administrator Dashboard</title><link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="frontend/css/components.css">
<link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
<link rel="stylesheet" href="frontend/css/layout.css">
<link rel="stylesheet" href="frontend/css/pages.css">
<style>
.va-dash-sidebar { width: 260px; background: var(--va-surface); border-right: 1px solid var(--va-border); position: fixed; left: 0; top: 0; bottom: 0; padding: var(--va-space-5); overflow-y: auto; z-index: 100; }
.va-dash-sidebar--logo { padding: 0 var(--va-space-4) var(--va-space-6); }
.va-dash-sidebar--logo h1 { color: var(--va-primary); font-size: var(--va-font-size-xl); font-weight: var(--va-font-weight-bold); letter-spacing: 0.05em; margin: 0; }
.va-dash-sidebar--logo p { color: var(--va-text-muted); font-size: var(--va-font-size-xs); letter-spacing: 0.05em; margin-top: var(--va-space-1); }
.va-dash-sidebar--section { font-size: var(--va-font-size-xs); font-weight: var(--va-font-weight-bold); text-transform: uppercase; letter-spacing: 0.1em; color: var(--va-text-muted); margin: var(--va-space-6) var(--va-space-4) var(--va-space-2); }
.va-dash-sidebar--nav-item { display: flex; align-items: center; gap: var(--va-space-3); padding: var(--va-space-3) var(--va-space-4); margin: var(--va-space-1) 0; border-radius: var(--va-radius-md); text-decoration: none; color: var(--va-text-secondary); font-size: var(--va-font-size-sm); transition: all var(--va-transition); }
.va-dash-sidebar--nav-item:hover, .va-dash-sidebar--nav-item--active { background: var(--va-primary-light); color: var(--va-primary); }
.va-dash-sidebar--nav-item--active { font-weight: var(--va-font-weight-semibold); }
.va-dash-sidebar--icon { width: 24px; height: 24px; display: flex; align-items: center; justify-content: center; font-size: var(--va-font-size-sm); flex-shrink: 0; }
.va-dash-main { margin-left: 260px; padding: var(--va-space-6); }
.va-dash-topbar { display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--va-space-6); }
.va-dash-search { width: 340px; background: var(--va-surface); border: 1px solid var(--va-border); border-radius: var(--va-radius-md); padding: var(--va-space-3) var(--va-space-4); color: var(--va-text-muted); font-size: var(--va-font-size-sm); }
.va-dash-profile { display: flex; align-items: center; gap: var(--va-space-3); }
.va-dash-profile-info { text-align: right; }
.va-dash-profile-info strong { display: block; font-size: var(--va-font-size-sm); color: var(--va-text-primary); }
.va-dash-profile-info small { color: var(--va-text-muted); font-size: var(--va-font-size-xs); }
.va-dash-avatar { width: 44px; height: 44px; border-radius: 50%; background: var(--va-primary); color: #fff; display: flex; align-items: center; justify-content: center; font-weight: var(--va-font-weight-bold); font-size: var(--va-font-size-sm); }
.va-dash-role-label { color: var(--va-primary); font-size: var(--va-font-size-xs); font-weight: var(--va-font-weight-bold); letter-spacing: 0.1em; text-transform: uppercase; margin-bottom: var(--va-space-2); }
.va-dash-page-title { font-size: var(--va-font-size-3xl); margin-bottom: var(--va-space-2); color: var(--va-text-primary); }
.va-dash-subtitle { color: var(--va-text-secondary); font-size: var(--va-font-size-base); line-height: var(--va-line-height-relaxed); margin-bottom: var(--va-space-6); }
.va-dash-stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: var(--va-space-4); margin-bottom: var(--va-space-6); }
.va-dash-stat { background: var(--va-surface); border: 1px solid var(--va-border); border-radius: var(--va-radius-lg); padding: var(--va-space-5); }
.va-dash-stat-icon { font-size: var(--va-font-size-xl); margin-bottom: var(--va-space-3); }
.va-dash-stat h3 { color: var(--va-text-muted); font-size: var(--va-font-size-xs); margin-bottom: var(--va-space-2); font-weight: var(--va-font-weight-semibold); text-transform: uppercase; letter-spacing: 0.05em; }
.va-dash-number { color: var(--va-primary); font-size: var(--va-font-size-2xl); font-weight: var(--va-font-weight-bold); }
.va-dash-description { color: var(--va-text-muted); font-size: var(--va-font-size-xs); margin-top: var(--va-space-1); }
.va-dash-content-grid { display: grid; grid-template-columns: 2fr 1fr; gap: var(--va-space-6); }
.va-dash-panel { background: var(--va-surface); border: 1px solid var(--va-border); border-radius: var(--va-radius-lg); padding: var(--va-space-5); }
.va-dash-panel h2 { font-size: var(--va-font-size-lg); margin-bottom: var(--va-space-4); color: var(--va-text-primary); }
.va-dash-feature { display: flex; align-items: center; gap: var(--va-space-3); padding: var(--va-space-3) 0; border-bottom: 1px solid var(--va-border-light); }
.va-dash-feature:last-child { border-bottom: none; }
.va-dash-feature-icon { width: 40px; height: 40px; border-radius: var(--va-radius-md); background: var(--va-primary-light); color: var(--va-primary); display: flex; align-items: center; justify-content: center; font-size: var(--va-font-size-sm); }
.va-dash-feature strong { display: block; margin-bottom: var(--va-space-1); color: var(--va-text-primary); font-size: var(--va-font-size-sm); }
.va-dash-feature span { color: var(--va-text-secondary); font-size: var(--va-font-size-xs); line-height: var(--va-line-height-relaxed); }
.va-dash-info { margin-top: var(--va-space-5); padding: var(--va-space-4); background: var(--va-primary-light); border-radius: var(--va-radius-md); }
.va-dash-info h3 { color: var(--va-primary); margin-bottom: var(--va-space-2); font-size: var(--va-font-size-sm); }
.va-dash-info p { color: var(--va-text-secondary); font-size: var(--va-font-size-xs); line-height: var(--va-line-height-relaxed); }
.va-dash-action { display: flex; align-items: center; gap: var(--va-space-3); padding: var(--va-space-3); margin-bottom: var(--va-space-2); border: 1px solid var(--va-border); border-radius: var(--va-radius-md); text-decoration: none; color: var(--va-text-secondary); font-size: var(--va-font-size-sm); transition: all var(--va-transition); }
.va-dash-action:hover { background: var(--va-primary-light); color: var(--va-primary); border-color: var(--va-primary); }
@media (max-width: 800px) { .va-dash-sidebar { width: 220px; } .va-dash-main { margin-left: 220px; } }
@media (max-width: 650px) { .va-dash-sidebar { position: fixed; left: -260px; transition: left 0.3s; box-shadow: var(--va-shadow-lg); z-index: 200; } .va-dash-sidebar--open { left: 0; } .va-dash-main { margin-left: 0; width: 100%; padding: var(--va-space-4); } .va-dash-stats { grid-template-columns: 1fr; } }
.va-dash-act { display:inline-flex; align-items:center; gap:6px; min-height:40px; padding:8px 14px; border:1px solid var(--va-primary); border-radius:10px; background: var(--va-primary); color:#fff; font-size:13px; font-weight:600; cursor:pointer; text-decoration:none; transition: transform .12s ease, filter .12s ease; }
.va-dash-act:hover { filter: brightness(1.08); }
.va-dash-act:active { transform: translateY(1px); }
.va-dash-act--ghost { background: transparent; color: var(--va-primary); }
.va-dash-act--danger { background: #b42318; border-color: #b42318; }
</style><link rel="stylesheet" href="assets/css/dashboard-layout.css?v=dashboard-ui-6"></head><body class="va-admin-surface"><div class="va-dash-layout"><?php
$dashboardLinks = ['Admin dashboard' => 'admin_dashboard.php', 'Verification centre' => 'admin_verification.php', 'Subscription and pricing' => 'admin_subscriptions.php', 'Knowledge base' => 'admin_agro_knowledge.php', 'Scheduling rules' => 'admin_agro_rules.php', 'Legacy admin centre' => 'admin.php', 'Main website dashboard' => 'dashboard.php'];
require __DIR__ . '/includes/dashboard_generic_sidebar.php'; ?><main class="wrap va-generic-main">
  <header class="top vy-user-menu__stakeholder-header">
    <button type="button" class="va-mobile-menu-btn" aria-controls="vaDashSidebar" aria-expanded="false" aria-label="Open navigation"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg></button>
    <div class="brand">VAYUMA <small style="display:block;font-size:9px;color:#7a8a80;letter-spacing:1px">ADMINISTRATION</small></div>
    <?php require __DIR__ . "/includes/header_user_menu.php"; ?>
  </header>
  <section class="hero">
    <h1>Administrator Dashboard</h1>
    <p>Welcome, <?=ad_h($adminName)?>. Every control on this page runs a real privileged action — one tap, recorded in the audit log.</p>
  </section>
  <?php if ($adFlash !== ''): ?><p class="va-dash-info" role="status" aria-live="polite"><strong>Action result</strong> — <?= $adFlash ?></p><?php endif; ?>
  <section class="va-dash-stats" aria-label="Live platform numbers">
    <div class="va-dash-stat"><h3>Registered users</h3><div class="va-dash-number"><?= number_format($adStats['users']) ?></div><p class="va-dash-description">accounts in TiDB</p></div>
    <div class="va-dash-stat"><h3>Live listings</h3><div class="va-dash-number"><?= number_format($adStats['listings']) ?></div><p class="va-dash-description">produce available now</p></div>
    <div class="va-dash-stat"><h3>Community posts</h3><div class="va-dash-number"><?= number_format($adStats['posts']) ?></div><p class="va-dash-description"><?= $adStats['postsCircles'] ?> circles · <?= $adStats['postsPending'] ?> pending review</p></div>
    <div class="va-dash-stat"><h3>Market orders</h3><div class="va-dash-number"><?= number_format($adStats['orders']) ?></div><p class="va-dash-description">on the sale queue</p></div>
    <div class="va-dash-stat"><h3>Verifications pending</h3><div class="va-dash-number"><?= number_format($counts['pending']) ?></div><p class="va-dash-description"><?= $counts['government'] ?> government officers</p></div>
    <div class="va-dash-stat"><h3>Knowledge reviews</h3><div class="va-dash-number"><?= number_format($queueKnowledge) ?></div><p class="va-dash-description">agro records awaiting review</p></div>
  </section>
  <section class="grid">
    <article class="card">
      <h2><svg class="va-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-checkmark"/></svg> Community control — real moderation</h2>
      <p>Content ships as TiDB SQL. Seed the starter field notes, run the feed diagnostic, and decide on pending posts here in one tap.</p>
      <div style="display:flex;flex-wrap:wrap;gap:8px;margin:10px 0">
        <form method="post"><?= vayuma_csrf_field() ?><input type="hidden" name="ad_action" value="ad_seed"><button type="submit" class="va-dash-act">Seed starter content (SQL)</button></form>
        <form method="post"><?= vayuma_csrf_field() ?><input type="hidden" name="ad_action" value="ad_probe"><button type="submit" class="va-dash-act">Check the feed</button></form>
        <a class="va-dash-act va-dash-act--ghost" href="staff_accounts.php#acc-admin-title">Staff accounts admin section</a>
      </div>
      <?php if (is_array($adProbe) && isset($adProbe['facts'])): ?>
        <p style="font-size:12px;opacity:.85"><strong>Feed health:</strong> <?php foreach (array_slice($adProbe['facts'], 0, 4) as $fact => $ok): ?><?= ad_h((string)$fact) ?> <?= $ok ? '✓' : '✗' ?> · <?php endforeach; ?></p>
      <?php endif; ?>
      <h3 style="margin-top:12px;font-size:13px">Pending posts (<?= count($adPending) ?> shown)</h3>
      <?php if (!$adPending): ?><p style="font-size:12px;opacity:.8">Nothing is waiting for review.</p><?php endif; ?>
      <?php foreach ($adPending as $pp): ?>
        <div class="va-dash-feature"><div class="va-dash-feature-icon" aria-hidden="true">P</div><div style="flex:1;min-width:0"><strong><?= ad_h($pp['title'] ?? 'Untitled') ?></strong><span><?= ad_h($pp['circle_slug'] ?? '') ?> · <?= ad_h($pp['status'] ?? '') ?></span></div>
          <form method="post"><?= vayuma_csrf_field() ?><input type="hidden" name="ad_action" value="ad_post_moderate"><input type="hidden" name="post_id" value="<?= (int)($pp['id'] ?? 0) ?>"><input type="hidden" name="mod_action" value="publish"><button type="submit" class="va-dash-act">Publish</button></form>
          <form method="post"><?= vayuma_csrf_field() ?><input type="hidden" name="ad_action" value="ad_post_moderate"><input type="hidden" name="post_id" value="<?= (int)($pp['id'] ?? 0) ?>"><input type="hidden" name="mod_action" value="reject"><button type="submit" class="va-dash-act va-dash-act--danger">Reject</button></form>
        </div>
      <?php endforeach; ?>
    </article>
    <article class="card">
      <h2><svg class="va-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-marketplace"/></svg> Marketplace control — listing state</h2>
      <p>Restore or remove listings directly from this dashboard. Every change is audited with your name.</p>
      <?php foreach ($adListings as $li): ?>
        <div class="va-dash-feature"><div class="va-dash-feature-icon" aria-hidden="true">M</div><div style="flex:1;min-width:0"><strong><?= ad_h($li['produce_name'] ?? 'Listing #' . (int)($li['id'] ?? 0)) ?></strong><span><?= ad_h($li['status'] ?? '') ?> · <?= ad_h($li['location'] ?? '') ?></span></div>
          <?php if (($li['status'] ?? '') !== 'available'): ?><form method="post"><?= vayuma_csrf_field() ?><input type="hidden" name="ad_action" value="ad_listing_state"><input type="hidden" name="listing_id" value="<?= (int)($li['id'] ?? 0) ?>"><input type="hidden" name="listing_status" value="available"><button type="submit" class="va-dash-act">Restore</button></form><?php endif; ?>
          <?php if (($li['status'] ?? '') !== 'removed'): ?><form method="post"><?= vayuma_csrf_field() ?><input type="hidden" name="ad_action" value="ad_listing_state"><input type="hidden" name="listing_id" value="<?= (int)($li['id'] ?? 0) ?>"><input type="hidden" name="listing_status" value="removed"><button type="submit" class="va-dash-act va-dash-act--danger">Remove</button></form><?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if (!$adListings): ?><p style="font-size:12px;opacity:.8">No listings yet.</p><?php endif; ?>
      <p style="margin-top:10px"><a class="va-dash-act va-dash-act--ghost" href="admin_marketplace.php">Open full marketplace review</a></p>
    </article>
  </section>
  <section class="grid" style="margin-top:18px">
    <article class="card"><h2>Government Officer Verification</h2><p>Review government officer organisations, registration details and contact information. Approve only after checking the submitted credentials.</p><a class="va-dash-act" href="admin_verification.php?role=government_officer&status=pending">Review government officers</a></article>
    <article class="card"><h2>All Stakeholder Verification</h2><p>Verification for extension, veterinary, finance, transport and partner organisations.</p><a class="va-dash-act" href="admin_verification.php">Open verification centre</a></article>
    <article class="card"><h2>Bank Transfer Reviews</h2><p>Review submitted bank transfer proof and payment status.</p><a class="va-dash-act" href="admin.php">Open payment and legacy admin centre</a></article>
    <article class="card"><h2>Knowledge Reviews Pending</h2><p><?= (int)$queueKnowledge ?> record(s) awaiting review before the advisor uses them.</p><a class="va-dash-act" href="admin_agro_knowledge.php?status=pending_review">Review knowledge records</a></article>
    <article class="card"><h2>Negotiated Approvals Waiting</h2><p><?= (int)$queueNegotiated ?> negotiated membership(s) awaiting an approval decision.</p><a class="va-dash-act" href="admin_subscriptions.php">Open subscriptions &amp; pricing</a></article>
    <article class="card"><h2>Verification Audit Trail</h2><p>Every verification decision is recorded with the administrator, previous status, new status and decision note.</p><a class="va-dash-act" href="admin_verification.php#decision-history">Open decision history</a></article>
  </section>
</main></div><?php
/* Administrators are an account flag (config/admin.php), not a session role,
   so the shared role map has no entry for them: the dock is declared here.
   Each destination re-checks is_vayuma_admin() server-side. */
require_once __DIR__ . '/includes/components/floating_nav.php';
echo vayuma_floating_nav([
    'primary' => [
        'Home' => ['admin_dashboard.php', 'dashboard'],
        'Verify' => ['admin_verification.php', 'checkmark'],
        'Billing' => ['admin_subscriptions.php', 'subscription'],
        'Library' => ['admin_agro_knowledge.php', 'education'],
        'Profile' => ['profile.php', 'profile'],
    ],
    'more' => [
        'Payments' => ['admin.php', 'money'],
        'Categories' => ['admin_categories.php', 'tag'],
        'Agronomy Rules' => ['admin_agro_rules.php', 'crops'],
        'Marketplace Review' => ['admin_marketplace.php', 'marketplace'],
        'AI Operations' => ['admin_ai_dashboard.php', 'ai'],
        'Database Setup' => ['admin_setup.php', 'flask-conical'],
        'Staff Access' => ['onboarding.php', 'users'],
        'Staff accounts' => ['staff_accounts.php', 'profile'],
        'Help & Support' => ['help_support.php', 'help'],
    ],
], 'admin_dashboard.php'); ?><script src="frontend/js/vayuma-ui.js?v=2" defer></script></body></html>
