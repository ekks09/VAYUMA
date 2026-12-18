<?php
/**
 * VAYUMA — Order Payment Status Polling Endpoint (Paystack-only).
 *
 * AJAX endpoint for checking order payment status after Paystack checkout
 * initialization. Returns JSON with the current payment status.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/payment_gate.php';

header('Content-Type: application/json');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Not logged in']);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$orderId = (int)($_GET['order_id'] ?? 0);

if ($orderId < 1) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid order']);
    exit;
}

// Verify the payment belongs to this user via Paystack record
$stmt = $conn->prepare(
    'SELECT p.id, p.status, p.gross_amount, p.reference, p.transaction_id, p.channel
     FROM mp_paystack_payments p
     WHERE p.order_id = ? AND p.buyer_id = ?
     ORDER BY p.id DESC
     LIMIT 1'
);
$stmt->bind_param('ii', $orderId, $userId);
$stmt->execute();
$payment = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$payment) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Payment not found']);
    exit;
}

$status = (string)$payment['status'];
$paymentId = (int)$payment['id'];

// If still pending, optionally verify with Paystack server-side
$queriedAt = $_SESSION['paystack_order_query_at'][$paymentId] ?? 0;
if (vayuma_payment_configuration_ready() && $status === 'pending' && (time() - (int)$queriedAt) >= 15) {
    $_SESSION['paystack_order_query_at'][$paymentId] = time();
    try {
        require_once __DIR__ . '/../lib/paystack_client.php';
        $verified = paystack_client_verify((string)$payment['reference']);
        if (($verified['status'] ?? '') === 'success') {
            require_once __DIR__ . '/../lib/paystack_marketplace.php';
            vayuma_mp_paystack_settle($conn, (string)$payment['reference'], $verified);
            $confirmed = $conn->prepare('SELECT status FROM mp_paystack_payments WHERE id=? AND buyer_id=? LIMIT 1');
            $confirmed->bind_param('ii', $paymentId, $userId);
            $confirmed->execute();
            $confirmedRow = $confirmed->get_result()->fetch_assoc();
            $confirmed->close();
            $status = (string)($confirmedRow['status'] ?? $status);
        }
    } catch (Throwable $e) {
        // Verification may be in progress; keep current status.
        error_log('VAYUMA Paystack order status verification deferred; details withheld.');
    }
}

echo json_encode([
    'ok' => true,
    'status' => $status,
    'paid' => $status === 'paid',
    'order_id' => $orderId,
    'amount' => (float)($payment['gross_amount'] ?? 0),
    'reference' => (string)($payment['reference'] ?? ''),
    'transaction_id' => (int)($payment['transaction_id'] ?? 0),
    'channel' => (string)($payment['channel'] ?? ''),
]);
