<?php
/** Authenticated POST to resume a pending hosted payment or start a retry. */
require_once __DIR__ . '/../../includes/payment_gate.php';
vayuma_require_payment_processing();
session_start();
header('Cache-Control: private, no-store, max-age=0');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../lib/paystack_marketplace.php';

if (empty($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: ../../login.php'); exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !vayuma_csrf_valid()) {
    http_response_code(403); exit('Request expired.');
}
$userId = (int)$_SESSION['user_id'];
$orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$email = trim((string)($_POST['email'] ?? ''));
if ($orderId === false || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $_SESSION['market_payment_notice'] = 'Enter a valid receipt email to pay this order.';
    header('Location: ../../marketplace_orders.php'); exit;
}
try {
    $stmt = $conn->prepare('SELECT o.status AS order_status, o.payment_status, p.reference, p.authorization_url, p.status AS attempt_status FROM mp_orders o LEFT JOIN mp_paystack_payments p ON p.id=(SELECT MAX(p2.id) FROM mp_paystack_payments p2 WHERE p2.order_id=o.id) WHERE o.id=? AND o.buyer_id=? LIMIT 1');
    $stmt->bind_param('ii', $orderId, $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) throw new DomainException('Order not found.');
    if ($row['order_status'] !== 'pending') throw new DomainException('Only a pending order can be paid.');
    if ($row['payment_status'] === 'pending' && $row['attempt_status'] === 'pending'
        && preg_match('~^https://checkout\.paystack\.com/~i', (string)($row['authorization_url'] ?? ''))) {
        $batchToken = bin2hex(random_bytes(16));
        $_SESSION['mp_paystack_batches'][$batchToken] = [[
            'reference' => (string)$row['reference'],
            'authorization_url' => (string)$row['authorization_url'],
            'order_id' => (int)$orderId,
        ]];
        header('Location: ' . $row['authorization_url'], true, 303); exit;
    }
    $batchToken = bin2hex(random_bytes(16));
    $checkout = vayuma_mp_paystack_start($conn, $userId, (int)$orderId, $email, $batchToken);
    $_SESSION['mp_paystack_batches'][$batchToken] = [[
        'reference' => $checkout['reference'],
        'authorization_url' => $checkout['authorization_url'],
        'order_id' => (int)$orderId,
    ]];
    header('Location: ' . $checkout['authorization_url'], true, 303); exit;
} catch (Throwable $e) {
    error_log('VAYUMA marketplace payment resume unavailable.');
    $_SESSION['market_payment_notice'] = 'Could not resume payment. Check the order status before trying again.';
    header('Location: ../../marketplace_orders.php'); exit;
}
