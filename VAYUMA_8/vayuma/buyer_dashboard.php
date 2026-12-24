<?php
/**
 * VAYUMA — Buyer Dashboard (clean design).
 */
session_start();
require_once __DIR__ . '/includes/language.php';
$simpleShellOnly = true;
$showSidebarMenu = true;
$dashboardShell = true;
$showNav = false;
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/subscription_guard.php';
require_once __DIR__ . '/includes/subscription_banner.php';
require_once __DIR__ . '/includes/activation_checklist.php';
require_once __DIR__ . '/lib/trial_reminders.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'buyer') {
    header("Location: dashboard.php");
    exit;
}

$user_id = (int)($_SESSION['user_id'] ?? 0);
$full_name = $_SESSION['full_name'] ?? 'Buyer';
$userRole = (string)$_SESSION['role'];
$activePage = basename($_SERVER['PHP_SELF']);

$navLinks = [
    'Dashboard' => 'buyer_dashboard.php',
    'Marketplace' => 'market_connect.php',
    'My Orders' => 'my_orders.php',
    'Deliveries' => 'deliveries.php',
    'Agricultural Products' => 'market_connect.php',
    'Recommended' => 'recommended.php',
    'VAYUMA TRIX AI' => 'feature_access.php?feature=ai',
    'My Profile' => 'buyer_profile.php?from=buyer_dashboard.php',
    'Profile & Settings' => 'profile.php?return_to=buyer_dashboard.php',
];

// ── Saved items ──
$savedItems = [];
$savedAvailable = true;
try {
$stmt = $conn->prepare(
    'SELECT si.id, si.created_at, pl.id AS listing_id, pl.produce_name, pl.category,
            pl.price_per_unit, pl.unit, pl.location, pl.image, u.full_name AS farmer_name
     FROM saved_items si
     INNER JOIN produce_listings pl ON pl.id = si.produce_listing_id
     LEFT JOIN users u ON pl.farmer_id = u.id
     WHERE si.user_id = ?
     ORDER BY si.created_at DESC
     LIMIT 6'
);
if (!$stmt) throw new RuntimeException('Dashboard query prepare failed');
$stmt->bind_param('i', $user_id);
if (!$stmt->execute()) throw new RuntimeException('Dashboard query failed');
$savedResult = $stmt->get_result();
if (!$savedResult) throw new RuntimeException('Saved items unavailable');
while ($row = $savedResult->fetch_assoc()) {
    $savedItems[] = $row;
}
$stmt->close();
} catch (Throwable $e) { error_log('Buyer saved items unavailable: '.$e->getMessage()); $savedItems=[]; $savedAvailable=false; }
$savedCount = $savedAvailable ? count($savedItems) : null;

// ── Recent orders with timeline ──
// Read through lib/market_orders.php rather than a table name: the checkout writes
// mp_orders while the bootstrapped schema only ever had `orders`, and a buyer must see
// the orders they actually placed. An empty list and an unreadable host are different
// states — the first gets the market CTA, the second says so.
require_once __DIR__ . '/lib/market_orders.php';
$ordersSource = vayuma_mo_orders_table($conn);
$ordersAvailable = $ordersSource !== null;
$recentOrders = $ordersAvailable ? vayuma_mo_buyer_recent_orders($conn, (int)$user_id, 5) : [];
if (!$ordersAvailable) {
    error_log('VAYUMA buyer dashboard: no orders table is readable on this host.');
}
$ordersHref = $ordersSource === 'mp_orders' ? 'marketplace_orders.php' : 'my_orders.php';

require_once __DIR__ . '/includes/workspace_components.php';
$buyerSummary = vayuma_buyer_summary($conn, $user_id);
require_once __DIR__ . '/includes/role_dashboard.php';
require_once __DIR__ . '/includes/components/ui_kit.php';
$buyerUnread = vayuma_rd_unread($conn, $user_id);

$mobileNav = true;
require_once __DIR__ . '/includes/ui_simple.php';
?>

<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php if ($user_id > 0): ?>
    <?php $dashboardIconPartial = 'dashboard_buyer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <?php endif; ?>

    <div class="va-main--content">
      <?= vayuma_rd_assets() ?>
      <div class="vy-rd" data-rd-role="buyer">
      <?= vayuma_rd_header([
          'kicker' => vayuma_rd_t('k_buyer'),
          'title' => vayuma_greeting() . ', ' . $full_name,
          'sub' => vayuma_rd_t('sub_buyer'),
          'unread' => $buyerUnread,
          'quick' => vayuma_rd_quick('buyer'),
      ]) ?>

      <?php
      echo render_subscription_banner($conn, $user_id);
      $vayumaActivation = vayuma_activation_steps($conn, (int)$user_id, (string)($_SESSION['role'] ?? ''));
      if ($vayumaActivation && !$vayumaActivation['all_done']) {
          echo vayuma_activation_checklist_render($vayumaActivation['steps']);
      }
      require_once __DIR__ . '/lib/next_steps.php';
      echo vayuma_ns_render(vayuma_ns_steps($conn, (int)$user_id, 'buyer', [
          'skip' => $vayumaActivation && !$vayumaActivation['all_done'] ? VAYUMA_NS_CHECKLIST_KEYS : [],
          'current_page' => 'buyer_dashboard.php',
      ]));
      try { vayuma_trial_reminders_sync($conn, (int)$user_id); } catch (Throwable $e) { error_log('Buyer trial reminders skipped: ' . get_class($e)); }

      echo vayuma_stat_grid([
          ['icon' => 'orders', 'label' => 'My Orders', 'value' => $buyerSummary['pending'] !== null ? (int)$buyerSummary['pending'] : null, 'hint' => 'Orders awaiting seller response', 'href' => 'my_orders.php', 'tone' => (int)($buyerSummary['pending'] ?? 0) > 0 ? 'warn' : ''],
          ['icon' => 'transport', 'label' => 'Deliveries', 'value' => $buyerSummary['deliveries'] !== null ? (int)$buyerSummary['deliveries'] : null, 'hint' => 'Accepted orders to receive; live tracking unavailable', 'href' => 'deliveries.php'],
          ['icon' => 'checkmark', 'label' => 'Saved Items', 'value' => $savedCount === null ? 'Unavailable' : (int)$savedCount, 'hint' => 'Recent saved listings shown (up to 6)', 'href' => '#buyer-saved-items'],
          ['icon' => 'money', 'label' => 'Payments', 'value' => 'Unavailable', 'hint' => 'Online payment processing is paused'],
      ], 'Buyer summary');

      // Recent orders with status (buyer timeline). One card: a failure here never blanks the page.
      $recentOrdersHtml = vayuma_rd_card('rd-recent-orders', vayuma_rd_t('sec_orders_t'), static function () use ($ordersAvailable, $recentOrders, $ordersHref): string {
          if (!$ordersAvailable) {
              $body = '<p class="fw-errorbox" role="status">' . vayuma_rd_h(vayuma_rd_t('orders_unavailable')) . '</p>';
          } elseif (empty($recentOrders)) {
              $body = vayuma_rd_empty(vayuma_rd_t('sec_orders_et'), vayuma_rd_t('sec_orders_eb'), vayuma_rd_t('cta_market'), 'market_connect.php');
          } else {
              $body = vayuma_rd_list(array_map(static function (array $order): array {
                  // The bucket, not the raw enum: mp_orders and the legacy table disagree on
                // 'rejected' vs 'declined', and only mp_orders keeps money state apart.
                $status = (string)($order['status_bucket'] ?? $order['status'] ?? '');
                  return [
                      'title' => vayuma_rd_t('order_n', (int)($order['id'] ?? 0)) . ((string)($order['produce_name'] ?? '') !== '' ? ' · ' . $order['produce_name'] : ''),
                      'meta' => [
                          trim(($order['quantity'] ?? '') . ' ' . ($order['unit'] ?? '')),
                          'KES ' . number_format((float)($order['total_amount'] ?? 0), 2),
                          !empty($order['seller_name']) ? vayuma_rd_t('seller', $order['seller_name']) : '',
                          $status === 'accepted' ? vayuma_rd_t('review_payment') : '',
                      ],
                      // payment.php serves the legacy flow; mp_orders hosts pay through the
                      // marketplace order screen, which is where those rows are readable at all.
                      'href' => $status === 'accepted'
                          ? ($ordersHref === 'marketplace_orders.php'
                              ? 'marketplace_orders.php'
                              : 'payment.php?order_id=' . (int)($order['id'] ?? 0))
                          : $ordersHref,
                      'status' => $status,
                      'date' => $order['created_at'] ?? null,
                  ];
              }, $recentOrders), vayuma_rd_t('sec_orders_t'));
          }
          return vayuma_rd_section('rd-recent-orders', vayuma_rd_t('sec_orders_t'), vayuma_rd_t('sec_orders_s'), $body, !empty($recentOrders) ? $ordersHref : '');
      });
      echo vayuma_rd_group('rd-orders', vayuma_rd_t('grp_orders'), vayuma_rd_card_open_requests($conn, (int)$user_id)
          . '<div class="vy-rd-slot" id="buyer-recent-orders">' . $recentOrdersHtml . '</div>');

      // Saved produce (up to 6) with a CSRF-protected remove action.
      $savedHtml = vayuma_rd_card('buyer-saved-items', vayuma_rd_t('sec_saved_t'), static function () use ($savedAvailable, $savedCount, $savedItems): string {
          if (!$savedAvailable) {
              $body = '<p class="fw-errorbox" role="status">' . vayuma_rd_h(vayuma_rd_t('saved_unavailable')) . '</p>';
          } elseif ($savedCount < 1) {
              $body = vayuma_rd_empty(vayuma_rd_t('sec_saved_et'), vayuma_rd_t('sec_saved_eb'), vayuma_rd_t('cta_market'), 'market_connect.php');
          } else {
              require_once __DIR__ . '/includes/csrf.php';
              $body = '<ul class="vy-rd-list" aria-label="' . vayuma_rd_h(vayuma_rd_t('sec_saved_t')) . '">';
              foreach ($savedItems as $saved) {
                  $name = (string)($saved['produce_name'] ?? '');
                  $body .= '<li class="vy-rd-item"><div class="vy-rd-item__body">'
                      . '<a class="vy-rd-item__title" href="produce_details.php?id=' . (int)($saved['listing_id'] ?? 0) . '">' . vayuma_rd_h($name) . '</a>'
                      . '<span class="vy-rd-item__meta">' . vayuma_rd_h(implode(' · ', array_filter([
                          vayuma_rd_t('per_unit', number_format((float)($saved['price_per_unit'] ?? 0), 2), (string)($saved['unit'] ?? '')),
                          (string)($saved['location'] ?? ''),
                          !empty($saved['farmer_name']) ? vayuma_rd_t('farmer', $saved['farmer_name']) : '',
                      ]))) . '</span></div><div class="vy-rd-item__side">'
                      . '<form action="auth/toggle_saved_item.php" method="POST" onsubmit="return confirm(this.dataset.confirm)" data-confirm="' . vayuma_rd_h(vayuma_rd_t('remove_confirm')) . '">'
                      . vayuma_csrf_field()
                      . '<input type="hidden" name="produce_listing_id" value="' . (int)($saved['listing_id'] ?? 0) . '"><input type="hidden" name="action" value="remove">'
                      . '<button type="submit" class="va-btn va-btn--outline va-btn--sm" aria-label="' . vayuma_rd_h(vayuma_rd_t('remove_label', $name)) . '">' . vayuma_rd_h(vayuma_rd_t('remove')) . '</button>'
                      . '</form></div></li>';
              }
              $body .= '</ul>';
          }
          return vayuma_rd_section('buyer-saved-items', vayuma_rd_t('sec_saved_t'), vayuma_rd_t('sec_saved_s'), $body);
      });
      echo vayuma_rd_group('rd-saved-group', vayuma_rd_t('grp_saved'), $savedHtml);

      require_once __DIR__ . '/lib/role_intelligence.php';
      $pulseHtml = vayuma_rd_card('rd-pulse', vayuma_rd_t('sec_ins_t'), static fn(): string => vayuma_market_pulse_render($conn, (int)$user_id));
      echo vayuma_rd_group('rd-market', vayuma_rd_t('grp_market'), vayuma_rd_card_listings($conn) . $pulseHtml);

      // .dashboard-quick-links: shared shortcut block (profile + AI) used by the dashboard shell tests.
      echo '<div class="dashboard-quick-links vy-rd-tools">';
      echo vayuma_rd_tools(array_merge(vayuma_role_quick_actions('buyer'), [
          ['ai', vayuma_rd_t('tool_ai'), 'feature_access.php?feature=ai'],
          ['profile', vayuma_rd_t('tool_settings'), 'profile.php?return_to=buyer_dashboard.php'],
      ]), 'buyer-tools');
      echo '</div>';
      ?>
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
