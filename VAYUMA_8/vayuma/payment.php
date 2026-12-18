<?php
/**
 * VAYUMA — Paystack-only order payment page.
 *
 * All marketplace order checkouts route through Paystack hosted checkout.
 * Non-Paystack payment methods (M-Pesa PayBill, bank transfer, manual "mark
 * as paid") are retired. Staff/exempt accounts (is_staff=1 or
 * user_subscriptions.status IN ('free_account','negotiated_plan')) are not
 * charged for subscriptions through this page; this page is for marketplace
 * orders only.
 */
session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . "/config/db.php";
require_once __DIR__ . '/includes/payment_feedback.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/payment_navigation.php';
require_once __DIR__ . '/lib/paystack_client.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header("Location: login.php");
    exit;
}

$user_id = (int)$_SESSION['user_id'];

$order_id = isset($_GET['order_id']) ? intval($_GET['order_id']) : 0;

if ($order_id <= 0) {
    vayuma_payment_feedback('Invalid order', 'Choose an order from My Orders before continuing.', 400);
}

$sql = "
    SELECT
        o.id,
        o.buyer_id,
        o.seller_id,
        o.quantity,
        o.unit,
        o.price_per_unit,
        o.total_amount,
        o.status,
        o.payment_status,
        o.payment_method,
        p.produce_name,
        p.image
    FROM orders o
    INNER JOIN produce_listings p
        ON o.produce_listing_id = p.id
    WHERE o.id = ?
      AND o.buyer_id = ?
";

try {
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new mysqli_sql_exception('Unable to prepare order lookup.');
    }
    $stmt->bind_param("ii", $order_id, $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $order = $result->fetch_assoc();
    $stmt->close();
} catch (mysqli_sql_exception $exception) {
    error_log('Payment order lookup failed: ' . $exception->getMessage());
    vayuma_payment_feedback('Payment unavailable', 'We could not load this order. Please try again from My Orders.', 500);
}

if (!$order) {
    vayuma_payment_feedback('Order not found', 'This order is unavailable or does not belong to your account.', 404);
}

if ($order['status'] !== 'accepted') {
    vayuma_payment_feedback('Payment not available', 'This order is not ready for payment. Check its current status in My Orders.', 409);
}

// Existing Paystack payment check — idempotent
try {
    $check = $conn->prepare("
        SELECT id, status, paystack_reference, transaction_id
        FROM mp_paystack_payments
        WHERE order_id = ?
        ORDER BY id DESC
        LIMIT 1
    ");
    if (!$check) {
        throw new mysqli_sql_exception('Unable to prepare payment lookup.');
    }
    $check->bind_param("i", $order_id);
    $check->execute();
    $payment_result = $check->get_result();
    $existing_payment = $payment_result->fetch_assoc();
    $check->close();
} catch (mysqli_sql_exception $exception) {
    error_log('Existing payment lookup failed: ' . $exception->getMessage());
    vayuma_payment_feedback('Payment unavailable', 'We could not verify the current payment state. Please check My Orders before trying again.', 500);
}

if ($existing_payment && $existing_payment['status'] === 'paid') {
    header("Location: payment_success.php?order_id=" . $order_id);
    exit;
}

// Initialize Paystack checkout for this order
$email = '';
try {
    $phoneStmt = $conn->prepare('SELECT email FROM users WHERE id=? LIMIT 1');
    if ($phoneStmt) {
        $phoneStmt->bind_param('i', $user_id);
        $phoneStmt->execute();
        $phoneRow = $phoneStmt->get_result()->fetch_assoc();
        $phoneStmt->close();
        $email = trim((string)($phoneRow['email'] ?? ''));
    }
} catch (Throwable $exception) {
    $email = '';
}

$total = number_format((float)$order['total_amount'], 2);
$image = !empty($order['image']) ? htmlspecialchars($order['image']) : '';

// Start Paystack checkout
$paystackUrl = '';
$paystackReference = '';
try {
    require_once __DIR__ . '/lib/paystack_marketplace.php';
    $checkout = vayuma_mp_paystack_start($conn, $user_id, $order_id, $email);
    $paystackUrl = $checkout['authorization_url'];
    $paystackReference = $checkout['reference'];
} catch (Throwable $e) {
    error_log('VAYUMA Paystack checkout initialization failed: ' . $e->getMessage());
    vayuma_payment_feedback('Payment unavailable', 'We could not start Paystack checkout. Check the order status before trying again.', 503);
}
?>
<!DOCTYPE html>
<html lang="en">
<head><?php require __DIR__ . '/includes/pwa.php'; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">

<title>Payment | VAYUMA TRIX</title>

<link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="frontend/css/components.css">
<link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
<link rel="stylesheet" href="frontend/css/layout.css">
<link rel="stylesheet" href="frontend/css/pages.css">
<style>
.va-payment-page { max-width: 900px; margin: 45px auto; padding: 20px; }
.va-payment-card { background: #fff; border-radius: var(--va-radius-lg); padding: 30px; box-shadow: var(--va-shadow-sm); }
.va-payment-header { display: flex; justify-content: space-between; align-items: center; padding-bottom: 1rem; border-bottom: 1px solid var(--va-border); margin-bottom: 1.5rem; }
.va-payment-logo { font-size: 1.75rem; font-weight: var(--va-font-weight-bold); color: var(--va-primary); letter-spacing: 0.05em; }
.va-payment-back { color: var(--va-primary); text-decoration: none; font-weight: var(--va-font-weight-bold); }
.va-product-row { display: flex; gap: 1.5rem; align-items: center; padding: 1rem 0; border-bottom: 1px solid var(--va-border-light); }
.va-product-image { width: 110px; height: 90px; object-fit: cover; border-radius: var(--va-radius-md); background: #e9f5ec; display: flex; align-items: center; justify-content: center; font-size: 2rem; color: var(--va-text-muted); }
.va-product-details { flex: 1; }
.va-summary { margin-top: 1.5rem; }
.va-summary-row { display: flex; justify-content: space-between; margin: 0.75rem 0; }
.va-summary-total { font-size: 1.25rem; font-weight: var(--va-font-weight-bold); color: var(--va-primary); border-top: 1px solid var(--va-border); padding-top: 1rem; }
.va-pay-note { margin-top: 0.75rem; color: var(--va-text-muted); font-size: 0.875rem; }
</style>
</head>

<body>
<?php vayuma_language_selector(); ?>
<?php require __DIR__ . '/includes/workspace_back.php'; ?>

<?php vayuma_payment_navigation('my_orders.php', 'My Orders'); ?>
<div class="va-payment-page">
<div class="va-payment-card">

<h1 class="va-section-title">Complete Payment — Paystack</h1>
<p class="va-section-subtitle">Review your order and pay securely through Paystack.</p>

<div class="va-product-row">
<?php if ($image): ?>
<img src="<?= $image ?>" alt="Produce" class="va-product-image">
<?php else: ?>
<div class="va-product-image"><svg class="va-icon-lg" width="40" height="40"><use href="frontend/images/icons.svg?v=20261202#va-icon-crops"/></svg></div>
<?php endif; ?>
<div class="va-product-details">
<h2><?= htmlspecialchars($order['produce_name']) ?></h2>
<p><?= htmlspecialchars($order['quantity']) ?> <?= htmlspecialchars($order['unit']) ?></p>
<p>KSh <?= number_format((float)$order['price_per_unit'], 2) ?> per <?= htmlspecialchars($order['unit']) ?></p>
</div>
</div>

<div class="va-summary">
<div class="va-summary-row"><span>Order</span><strong>#<?= $order['id'] ?></strong></div>
<div class="va-summary-row"><span>Quantity</span><strong><?= htmlspecialchars($order['quantity']) ?> <?= htmlspecialchars($order['unit']) ?></strong></div>
<div class="va-summary-row va-summary-total"><span>Total</span><span>KSh <?= $total ?></span></div>
</div>

<div class="va-pay-note">
<strong>Paystack checkout:</strong> You will be redirected to Paystack's secure hosted page to complete payment using M-Pesa, card, or bank transfer. VAYUMA never sees your card details.
</div>

<?php if ($paystackUrl): ?>
<div style="margin-top:1.5rem;">
<a href="<?= htmlspecialchars($paystackUrl) ?>" class="va-btn va-btn--primary" style="display:inline-block;padding:1rem 2rem;font-size:1.1rem;">Pay with Paystack (KSh <?= $total ?>)</a>
</div>
<p class="va-pay-note">Reference: <code><?= htmlspecialchars($paystackReference) ?></code> — save this for support inquiries.</p>
<?php else: ?>
<p class="va-pay-note" style="color:#a32121;">Paystack checkout could not be initialized. Please try again or contact support.</p>
<?php endif; ?>

<p><a href="marketplace_shop.php">Return to the marketplace</a></p>

</div>
</div>

<script src="assets/js/vayuma-language.js" defer></script>
</body>
</html>
