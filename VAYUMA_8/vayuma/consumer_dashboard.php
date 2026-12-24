<?php
/**
 * VAYUMA — Consumer Dashboard (clean design).
 */
session_start();
require_once __DIR__ . '/includes/language.php';
$simpleShellOnly = true;
$showSidebarMenu = true;
$dashboardShell = true;
$showNav = false;
$mobileNav = true; // Step 5A: shared role-aware mobile navigation
require_once __DIR__ . '/includes/workspace_components.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/subscription_guard.php';
require_once __DIR__ . '/includes/subscription_banner.php';
require_once __DIR__ . '/includes/activation_checklist.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'consumer') {
    header("Location: dashboard.php");
    exit;
}

$user_id = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'] ?? 'Consumer';
$userRole = (string)$_SESSION['role'];
$activePage = basename($_SERVER['PHP_SELF']);

$navLinks = [
    'Dashboard' => 'consumer_dashboard.php',
    'Marketplace' => 'market_connect.php',
    'My Orders' => 'my_orders.php',
    'VAYUMA TRIX AI' => 'feature_access.php?feature=ai',
    'My Profile' => 'consumer_profile.php?from=consumer_dashboard.php',
    'Profile & Settings' => 'profile.php?return_to=consumer_dashboard.php',
];

require_once __DIR__ . '/includes/role_dashboard.php';
require_once __DIR__ . '/includes/components/ui_kit.php';
// KPI counts: each is independent and reads null ("—") when its table is unavailable.
// Order counts come from lib/market_orders.php, which resolves whether this host's order
// rows live in mp_orders (where api/market/checkout writes) or the bootstrapped `orders`
// table. A host that can answer nothing yields null, and the strip renders "—" instead of
// telling a member they have no orders.
require_once __DIR__ . '/lib/market_orders.php';
$consumerOrders = vayuma_mo_buyer_counts($conn, (int)$user_id);
$consumerKpi = [
    'pending' => $consumerOrders['pending'],
    'accepted' => $consumerOrders['accepted'],
    'orders' => $consumerOrders['orders'],
    'saved' => vayuma_rd_count($conn, 'SELECT COUNT(*) AS n FROM saved_items WHERE user_id = ?', 'i', $user_id),
];
$consumerUnread = vayuma_rd_unread($conn, $user_id);

require_once __DIR__ . '/includes/ui_simple.php';
?>

<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php if ($user_id > 0): ?>
    <?php $dashboardIconPartial = 'dashboard_consumer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <?php endif; ?>

    <div class="va-main--content">
      <?= vayuma_rd_assets() ?>
      <div class="vy-rd" data-rd-role="consumer">
      <?= vayuma_rd_header([
          'kicker' => vayuma_rd_t('k_consumer'),
          'title' => vayuma_greeting() . ', ' . $full_name,
          'sub' => vayuma_rd_t('sub_consumer'),
          'unread' => $consumerUnread,
          'quick' => vayuma_rd_quick('consumer'),
      ]) ?>

      <?php
      echo render_subscription_banner($conn, $user_id);
      $vayumaActivation = vayuma_activation_steps($conn, (int)$user_id, (string)($_SESSION['role'] ?? ''));
      if ($vayumaActivation && !$vayumaActivation['all_done']) {
          echo vayuma_activation_checklist_render($vayumaActivation['steps']);
      }
      require_once __DIR__ . '/lib/next_steps.php';
      echo vayuma_ns_render(vayuma_ns_steps($conn, (int)$user_id, 'consumer', [
          'skip' => $vayumaActivation && !$vayumaActivation['all_done'] ? VAYUMA_NS_CHECKLIST_KEYS : [],
          'current_page' => 'consumer_dashboard.php',
      ]));

      echo vayuma_stat_grid([
          ['icon' => 'orders', 'label' => vayuma_rd_t('sec_open_t'), 'value' => $consumerKpi['pending'], 'hint' => vayuma_rd_t('sec_open_s'), 'href' => 'my_orders.php', 'tone' => (int)($consumerKpi['pending'] ?? 0) > 0 ? 'warn' : ''],
          ['icon' => 'transport', 'label' => vayuma_rd_t('st_accepted'), 'value' => $consumerKpi['accepted'], 'hint' => 'Accepted orders to receive', 'href' => 'deliveries.php'],
          ['icon' => 'checkmark', 'label' => vayuma_rd_t('q_orders'), 'value' => $consumerKpi['orders'], 'hint' => 'All orders you have placed', 'href' => 'my_orders.php'],
          ['icon' => 'tag', 'label' => vayuma_rd_t('sec_saved_t'), 'value' => $consumerKpi['saved'], 'hint' => vayuma_rd_t('sec_saved_s'), 'href' => '#rd-saved'],
      ], 'Consumer summary');

      echo vayuma_rd_role_groups($conn, (int)$user_id, 'consumer');

      require_once __DIR__ . '/lib/role_intelligence.php';
      $pulseHtml = vayuma_rd_card('rd-pulse', vayuma_rd_t('sec_ins_t'), static fn(): string => vayuma_market_pulse_render($conn, (int)$user_id));
      echo vayuma_rd_group('rd-market', vayuma_rd_t('grp_market'), vayuma_rd_card_listings($conn) . $pulseHtml);
      ?>

      <div class="dashboard-quick-links vy-rd-tools">
      <section class="fw-section vy-rd-section" id="consumer-tools" aria-labelledby="consumer-tools-h">
        <div class="fw-section--head"><div><h2 id="consumer-tools-h"><?= h(vayuma_rd_t('sec_tools_t')) ?></h2><p><?= h(vayuma_rd_t('sec_tools_s')) ?></p></div></div>
        <?= vayuma_workspace_quick_actions(array_merge(vayuma_role_quick_actions('consumer'), [
            ['ai', vayuma_rd_t('tool_ai'), 'feature_access.php?feature=ai'],
            ['profile', vayuma_rd_t('tool_settings'), 'profile.php?return_to=consumer_dashboard.php'],
        ])) ?>
      </section>
      </div>
      </div>
    </div>
  </div>
</main>

<?php require_once __DIR__ . '/includes/mobile_bottom_nav.php'; ?>

<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>

<?php
function h($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}
