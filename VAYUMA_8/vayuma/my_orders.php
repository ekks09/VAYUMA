<?php

session_start();
require_once __DIR__ . '/includes/role_routes.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/empty_state.php';


require_once __DIR__ . '/config/db.php';

if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['logged_in'] ?? false) !== true
) {
    header('Location: login.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];

$role = strtolower(trim($_SESSION['role'] ?? ''));
$bankNotice = (string)($_SESSION['bank_notice'] ?? '');
$bankError = (string)($_SESSION['bank_error'] ?? '');
$deliveryError = (string)($_SESSION['delivery_error'] ?? '');
$orderCreated = !empty($_SESSION['order_created']);
$orderNotice = (string)($_SESSION['order_notice'] ?? '');
$orderError = (string)($_SESSION['order_error'] ?? '');
unset($_SESSION['bank_notice'], $_SESSION['bank_error'], $_SESSION['delivery_error'], $_SESSION['order_created'], $_SESSION['order_notice'], $_SESSION['order_error']);

if (!vayuma_role_can_order($role)) {
    header('Location: dashboard.php');
    exit;
}


/*
|--------------------------------------------------------------------------
| GET USER ORDERS
|--------------------------------------------------------------------------
*/

/*
| Which order table this host has is not a constant.
|--------------------------------------------------------------------------
| api/market/checkout.php writes every new order into mp_orders, while installs
| bootstrapped from the older schema script keep their history in `orders`. This page is
| linked unconditionally from includes/ui-sidebar.php for every role that can order, so on a
| marketplace host the query below used to fail to prepare and the page hard-exited 500 text
| with "Your orders could not be loaded" — from the buyer's own sidebar.
|
| lib/market_orders.php resolves the table, aliases the legacy columns onto the marketplace
| names (produce_listing_id -> listing_id, price_per_unit -> unit_price) and maps the two status
| vocabularies onto one bucket, so the markup below reads one row shape either way.
*/
require_once __DIR__ . '/lib/market_orders.php';

$ordersSource = vayuma_mo_orders_table($conn);
$orders = $ordersSource === null ? [] : vayuma_mo_buyer_recent_orders($conn, $userId, 200);

?>

<!doctype html>

<html lang="en">

<head><?php require __DIR__ . '/includes/pwa.php'; ?>

<meta charset="utf-8">

<meta
    name="viewport"
    content="width=device-width,initial-scale=1, interactive-widget=resizes-content"
>

<title>My Orders | VAYUMA TRIX</title>

<link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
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
</style>

</head>

<body>
<?php vayuma_language_selector(); ?>


<header class="top">

    <div class="va-profile-brand">

        VAYUMA

        <small>
            AGRITECH INNOVATIONS KENYA
        </small>

    </div>


    <a
        class="back"
        href="<?= htmlspecialchars(vayuma_dashboard_return_route(), ENT_QUOTES, 'UTF-8') ?>""
    >
        <svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>Dashboard
    </a>

</header>


<main class="container"><?php require __DIR__ . '/includes/workspace_back.php'; ?>


<div class="eyebrow">
    MARKET CONNECT
</div>


<h1 class="title">
    <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-orders"/></svg> My Orders
</h1>


<p class="muted">
    Orders and produce requests you have made,
    including farmer-to-farmer purchases.
</p>

<?php if ($orderCreated): ?>
<p class="success" role="status">Your produce request was sent to the farmer.</p>
<?php endif; ?>
<?php if ($orderNotice !== ''): ?>
<p class="success" role="status"><?= htmlspecialchars($orderNotice, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php if ($orderError !== ''): ?>
<p class="va-profile-error" role="alert"><?= htmlspecialchars($orderError, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php if ($bankNotice !== ''): ?>
<p class="success" role="status"><?= htmlspecialchars($bankNotice, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php if ($bankError !== ''): ?>
<p class="va-profile-error" role="alert"><?= htmlspecialchars($bankError, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php if ($deliveryError !== ''): ?>
<p class="va-profile-error" role="alert"><?= htmlspecialchars($deliveryError, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>


<div class="va-profile-card">


<div class="table-wrap">


<?php if ($orders): ?>


<table class="orders">


<thead>

<tr>

<th>
    Order
</th>

<th>
    Produce
</th>

<th>
    Seller
</th>

<th>
    Quantity
</th>

<th>
    Total
</th>

<th>
    Status
</th>

<th>
    Date
</th>

<th>
    Action
</th>

</tr>

</thead>


<tbody>


<?php foreach ($orders as $o): ?>


<?php

// status_bucket is the one vocabulary: the legacy table spells a decline 'rejected' and stores
// money in status ('paid'), which mp_orders keeps in payment_status instead.
$status = strtolower(
    trim($o['status_bucket'] ?? $o['status'] ?? 'pending')
);
$legacyHost = $ordersSource !== 'mp_orders';
// payment.php and auth/cancel_order.php both read and write `orders` by id. On a marketplace
// host those ids belong to a table that is not in play, so the actions are offered by
// marketplace_orders.php instead (it owns the same timeline plus its own cancel action).
$payHref = $legacyHost ? 'payment.php?order_id=' . (int)$o['id'] : 'marketplace_orders.php';

?>


<tr>


<!-- ORDER -->

<td>

<strong>
    #<?= (int)$o['id'] ?>
</strong>

</td>



<!-- PRODUCE -->

<td>

<strong>

<?= htmlspecialchars(
    $o['produce_name'] ?? 'Produce'
) ?>

</strong>

<br>

<span style="color:#777">

<?= htmlspecialchars(
    $o['location'] ?? ''
) ?>

</span>

</td>



<!-- SELLER -->

<td>

<?= htmlspecialchars(
    $o['seller_name'] ?? 'Farmer'
) ?>

</td>



<!-- QUANTITY -->

<td>

<?= htmlspecialchars(
    $o['quantity'] ?? '0'
) ?>

<?= htmlspecialchars(
    $o['unit'] ?? ''
) ?>

</td>



<!-- TOTAL -->

<td>

<strong class="tnum">

KES
<?= number_format(
    (float)($o['total_amount'] ?? 0),
    2
) ?>

</strong>

</td>



<!-- STATUS -->

<td>

<span
    class="badge <?= htmlspecialchars($status) ?>"
>

<?= htmlspecialchars(
    ucfirst($status)
) ?>

</span>

</td>



<!-- DATE -->

<td>

<?= htmlspecialchars(
    $o['created_at'] ?? ''
) ?>

</td>



<!-- ACTION -->

<td>


<?php if ($status === 'accepted'): ?>


<a
    href="<?= $payHref ?>"
    class="btn payment"
>
    <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg> Pay Now
</a>


<?php elseif ($status === 'paid'): ?>


<span class="paid-btn">
    ✓ Paid
</span>


<?php elseif ($status === 'completed'): ?>


<span class="paid-btn">
    ✓ Completed
</span>


<?php elseif ($status === 'pending'): ?>


<span style="color:#946200;font-size:13px;">
    Waiting for seller
</span>

<?php if ($legacyHost): ?>
<form action="auth/cancel_order.php" method="POST" onsubmit="return confirm('Cancel this produce request? The farmer will no longer see it as pending.');">
    <?= vayuma_csrf_field() ?>
    <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
    <button type="submit" class="remove-button" data-busy-label="Cancelling…">Cancel request</button>
</form>
<?php else: ?>
    <a class="va-profile-back" href="marketplace_orders.php">Manage this order with your marketplace orders</a>
<?php endif; ?>


<?php elseif ($status === 'rejected' || $status === 'declined'): ?>


<span style="color:#a32121;font-size:13px;">
    Request rejected
</span>


<?php elseif ($status === 'cancelled'): ?>


<span style="color:#a32121;font-size:13px;">
    Cancelled
</span>


<?php endif; ?>


</td>


</tr>


<?php endforeach; ?>


</tbody>


</table>


<?php else: ?>


<?= vayuma_empty_state('orders', 'No orders yet', 'Orders you request through Market Connect appear here with their live status.', 'Browse Marketplace', 'market_connect.php') ?>


<?php endif; ?>


</div>

</div>


</main>


<script src="assets/js/vayuma-language.js?v=language-5" defer></script>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
</body>

</html>