<?php
session_start();
require_once __DIR__ . '/includes/language.php';require_once __DIR__.'/includes/csrf.php';require_once __DIR__.'/config/db.php';require_once __DIR__.'/lib/market_orders.php';if(!isset($_SESSION['user_id'])||($_SESSION['logged_in']??false)!==true){header('Location: login.php');exit;}if(strtolower(trim($_SESSION['role']??''))!=='farmer'){header('Location: dashboard.php');exit;}$userId=(int)$_SESSION['user_id'];/* The STORE ORDERS table above reads mp_orders; this one is the classic produce-request history.
 * It used to prepare its `orders` query unguarded, so on a host created by the marketplace
 * migrations - where no migration ever creates a table called orders - prepare() returned false and
 * the very next line fataled with "Call to a member function bind_param() on false", taking the
 * farmer's whole order screen down with it. The compat layer is asked for the legacy table only
 * ($onlySource), because the marketplace rows are already rendered above and must not be listed
 * twice. A host with neither table now shows the empty state instead of a white screen. */
$orders=vayuma_mo_seller_orders($conn,$userId,100,[],'orders');$sellerOrderNotice=(string)($_SESSION['seller_order_notice']??'');$sellerOrderNoticeType=(string)($_SESSION['seller_order_notice_type']??'error');unset($_SESSION['seller_order_notice'],$_SESSION['seller_order_notice_type']);if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string)($_POST['mkt_mark_notifications'] ?? '') === '1' && vayuma_csrf_valid()) { vayuma_mo_mark_notifications_read($conn, $userId); }?>
<!doctype html><html><head><?php require __DIR__ . '/includes/pwa.php'; ?><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content"><title>Produce Requests | VAYUMA TRIX</title><link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="frontend/css/components.css">
<link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
<link rel="stylesheet" href="frontend/css/layout.css">
<link rel="stylesheet" href="frontend/css/pages.css">
<style>
.va-profile-page { max-width: 950px; margin: 0 auto; padding: var(--va-space-6); }
.va-profile-brand { text-align: center; margin-bottom: var(--va-space-6); }
.va-profile-brand h1 { color: var(--va-primary); font-size: var(--va-font-size-3xl); letter-spacing: 0.05em; margin: 0; }
.va-profile-brand p { color: var(--va-text-muted); font-size: var(--va-font-size-xs); letter-spacing: 0.05em; margin-top: var(--va-space-1); }
.va-profile-card { background: var(--va-surface); border-radius: var(--va-radius-lg); padding: var(--va-space-6); box-shadow: var(--va-shadow-sm); border: 1px solid var(--va-border); }
.va-profile-heading { margin-bottom: var(--va-space-5); }
.va-profile-label { color: var(--va-primary); font-size: var(--va-font-size-xs); font-weight: var(--va-font-weight-bold); text-transform: uppercase; letter-spacing: 0.1em; margin-bottom: var(--va-space-2); }
.va-profile-heading h2 { font-size: var(--va-font-size-2xl); margin-bottom: var(--va-space-2); color: var(--va-text-primary); }
.va-profile-heading p { color: var(--va-text-secondary); line-height: var(--va-line-height-relaxed); }
.va-profile-welcome { background: var(--va-primary-light); border-radius: var(--va-radius-md); padding: var(--va-space-4); margin: var(--va-space-6) 0; color: #17663a; line-height: var(--va-line-height-relaxed); }
.va-profile-form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: var(--va-space-4); }
.va-profile-form-group { display: flex; flex-direction: column; }
.va-profile-full { grid-column: 1 / -1; }
.va-profile-label-field { font-size: var(--va-font-size-sm); font-weight: var(--va-font-weight-bold); margin-bottom: var(--va-space-2); color: var(--va-text-secondary); }
.va-profile-input { width: 100%; padding: 0.75rem 1rem; font-size: var(--va-font-size-base); font-family: inherit; border: 1px solid var(--va-border); border-radius: var(--va-radius); background: var(--va-surface); color: var(--va-text-primary); }
.va-profile-input:focus { outline: none; border-color: var(--va-border-focus); box-shadow: 0 0 0 3px rgba(10, 138, 73, 0.1); }
.va-profile-hint { font-size: var(--va-font-size-xs); color: var(--va-text-muted); margin-top: var(--va-space-1); }
.va-profile-button-area { margin-top: var(--va-space-6); }
.va-profile-btn { width: 100%; border: none; padding: var(--va-space-4); background: var(--va-primary); color: #fff; border-radius: var(--va-radius); font-size: var(--va-font-size-base); font-weight: var(--va-font-weight-bold); cursor: pointer; }
.va-profile-btn:hover { background: var(--va-primary-hover); }
.va-profile-back { display: inline-block; margin-top: var(--va-space-4); color: var(--va-primary); text-decoration: none; font-weight: var(--va-font-weight-bold); }
.va-profile-error { background: #fde7e7; color: #a32121; padding: var(--va-space-3); border-radius: var(--va-radius-md); margin-bottom: var(--va-space-4); }
@media (max-width: 700px) {
  .va-profile-page { padding: var(--va-space-4); }
  .va-profile-card { padding: var(--va-space-4); }
  .va-profile-form-grid { grid-template-columns: 1fr; }
  .va-profile-full { grid-column: auto; }
}
</style></head><body>
<?php vayuma_language_selector(); ?><header class="top"><div class="va-profile-brand">VAYUMA TRIX<small>AGRITECH INNOVATIONS KENYA</small></div><a class="va-profile-back" href="farmer_dashboard.php"><svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>Dashboard</a></header><main class="container"><?php require __DIR__ . '/includes/workspace_back.php'; ?><div class="eyebrow">FARM BUSINESS</div><h1 class="title"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg> Produce Requests</h1><p class="muted">Requests from buyers and other farmers interested in your produce.</p><?php if($sellerOrderNotice!==''):?><p class="<?= $sellerOrderNoticeType==='success'?'va-profile-welcome':'va-profile-error' ?>" role="<?= $sellerOrderNoticeType==='success'?'status':'alert' ?>"><?=htmlspecialchars($sellerOrderNotice,ENT_QUOTES,'UTF-8')?></p><?php endif;?><?php
$mpOrders = [];
$mpSt = $conn->prepare("SELECT o.*, pl.produce_name, pl.location, u.full_name AS buyer_name, u.phone AS buyer_phone,
        pp.status AS paystack_attempt_status, pp.seller_amount AS paystack_seller_amount
    FROM mp_orders o LEFT JOIN produce_listings pl ON pl.id = o.listing_id LEFT JOIN users u ON u.id = o.buyer_id
    LEFT JOIN mp_paystack_payments pp ON pp.id=(SELECT MAX(p2.id) FROM mp_paystack_payments p2 WHERE p2.order_id=o.id)
    WHERE o.seller_id = ? ORDER BY o.created_at DESC LIMIT 40");
if ($mpSt) {
    $mpSt->bind_param('i', $userId);
    $mpSt->execute();
    $mpRes = $mpSt->get_result();
    while ($mpRes && ($mpRow = $mpRes->fetch_assoc())) $mpOrders[] = $mpRow;
    $mpSt->close();
}
?>
<?php echo vayuma_mo_notifications_html($conn, $userId, false); ?><div class="va-profile-card" style="margin-bottom:var(--va-space-6);"><div class="va-profile-label">STORE ORDERS</div><h2>Request to Buy</h2><p class="muted">Orders from the Soko store. Accepting one decrements your stock automatically — no overselling.</p>
<?php if (!$mpOrders): ?><div class="empty"><h3>No store orders yet</h3><p>When buyers tap Request to Buy on your produce, the orders appear here.</p></div>
<?php else: ?><div class="table-wrap"><table class="orders"><thead><tr><th>Code</th><th>Produce</th><th>Buyer</th><th>Qty</th><th>Total</th><th>Status</th><th>Payment / split</th><th>Action</th></tr></thead><tbody>
<?php foreach ($mpOrders as $o): ?><tr>
  <td><?= htmlspecialchars((string)$o['order_code'], ENT_QUOTES, 'UTF-8') ?></td>
  <td><strong><?= htmlspecialchars((string)($o['produce_name'] ?? 'Produce'), ENT_QUOTES, 'UTF-8') ?></strong><br><?= htmlspecialchars((string)($o['location'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
  <td><?= htmlspecialchars((string)($o['buyer_name'] ?? 'Buyer'), ENT_QUOTES, 'UTF-8') ?><br><small><?= htmlspecialchars((string)($o['buyer_phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?></small></td>
  <td><?= htmlspecialchars((string)$o['quantity'], ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string)($o['unit'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
  <td>KES <span class="tnum"><?= number_format((float)$o['total_amount'], 2) ?></span></td>
  <td><span class="badge"><?= htmlspecialchars(ucfirst((string)$o['status']), ENT_QUOTES, 'UTF-8') ?></span></td>
  <td>
    <?= htmlspecialchars(ucfirst(str_replace('_', ' ', (string)($o['payment_status'] ?? 'unpaid'))), ENT_QUOTES, 'UTF-8') ?>
    <?php if (($o['payment_method'] ?? '') === 'paystack' && ($o['paystack_attempt_status'] ?? '') === 'paid'): ?>
      <br><small>Split amount: KES <?= number_format((float)($o['paystack_seller_amount'] ?? 0), 2) ?>. Bank payout completion is not tracked in VAYUMA.</small>
    <?php elseif (($o['payment_method'] ?? '') === 'paystack' && ($o['payment_status'] ?? '') === 'pending'): ?>
      <br><small>Waiting for server-verified payment.</small>
    <?php endif; ?>
  </td>
  <td>
    <?php if ((string)$o['status'] === 'pending'): ?>
      <button class="btn" data-order-action="<?= (int)$o['id'] ?>" data-order-verb="accept" data-busy-label="Accepting…">Accept</button>
      <button class="btn danger" data-order-action="<?= (int)$o['id'] ?>" data-order-verb="decline" data-busy-label="Declining…">Decline</button>
    <?php elseif ((string)$o['status'] === 'accepted'): ?>
      <button class="btn" data-order-action="<?= (int)$o['id'] ?>" data-order-verb="complete" data-busy-label="Completing…">Mark Complete</button>
    <?php else: ?>—<?php endif; ?>
  </td>
</tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
</div>
<div class="va-profile-card"><div class="table-wrap"><?php if($orders): ?><table class="orders"><thead><tr><th>Order</th><th>Produce</th><th>Buyer</th><th>Quantity</th><th>Total</th><th>Status</th><th>Action</th></tr></thead><tbody><?php foreach($orders as $o): ?><tr><td>#<?= (int)$o['id'] ?></td><td><strong><?= htmlspecialchars($o['produce_name']??'Produce') ?></strong><br><?= htmlspecialchars($o['location']??'') ?></td><td><?= htmlspecialchars($o['buyer_name']??'Buyer') ?><br><small><?= htmlspecialchars($o['buyer_phone']??'') ?></small></td><td><?= htmlspecialchars($o['quantity']) ?> <?= htmlspecialchars($o['unit']) ?></td><td>KES <span class="tnum"><?= number_format((float)$o['total_amount'],2) ?></span></td><td><span class="badge"><?= htmlspecialchars(ucfirst($o['status_bucket'] ?? $o['status'])) ?></span></td><td><?php if($o['status']==='pending'): ?><form method="post" action="update_order_status.php"><?=vayuma_csrf_field()?><input class="va-profile-input" type="hidden" name="order_id" value="<?= (int)$o['id'] ?>"><button class="btn" name="status" value="accepted" data-busy-label="Accepting…">Accept</button> <button class="btn danger" name="status" value="rejected" data-busy-label="Declining…">Reject</button></form><?php else:?>—<?php endif;?></td></tr><?php endforeach;?></tbody></table><?php else:?><div class="empty"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg><h3>No incoming requests</h3><p>When buyers or other farmers request your produce, they will appear here.</p></div><?php endif;?></div></div></main><script src="assets/js/market-orders.js?v=3" defer></script><script src="assets/js/vayuma-language.js?v=language-5" defer></script>
</body></html>