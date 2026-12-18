<?php
/**
 * VAYUMA — Subscription Payment Status Polling Endpoint
 * AJAX endpoint for checking payment status after M-Pesa/Paystack initiation.
 * Returns JSON with the current payment status.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/payment_gate.php';
require_once __DIR__ . '/../mpesa_lib.php';

header('Content-Type: application/json');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Not logged in']);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$paymentId = (int)($_GET['payment_id'] ?? 0);

if ($paymentId < 1) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid payment ID']);
    exit;
}

// Verify the payment belongs to this user
$stmt = $conn->prepare(
    'SELECT sp.id, sp.status, sp.user_id, sp.amount AS payment_amount, sp.currency AS payment_currency,
            sp.payment_method, sp.paystack_reference, sp.billing_interval AS payment_interval,
            s.id AS subscription_id, s.plan_id, s.status AS sub_status,
            p.stakeholder_name, p.monthly_price, p.billing_interval
     FROM subscription_payments sp
     INNER JOIN user_subscriptions s ON s.id = sp.subscription_id
     INNER JOIN subscription_plans p ON p.id = s.plan_id
     WHERE sp.id = ? AND sp.user_id = ?
     LIMIT 1'
);
$stmt->bind_param('ii', $paymentId, $userId);
$stmt->execute();
$payment = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$payment) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Payment not found']);
    exit;
}

$status = (string)($payment['status'] ?? 'pending');
$queriedAt = $_SESSION['subscription_payment_query_at'][$paymentId] ?? 0;
if ($status === 'pending' && (time() - (int)$queriedAt) >= 8) {
    $_SESSION['subscription_payment_query_at'][$paymentId] = time();
    if (($payment['payment_method'] ?? '') === 'paystack' && vayuma_payment_configuration_ready()) {
        try {
            require_once __DIR__ . '/../lib/paystack_client.php';
            require_once __DIR__ . '/../lib/paystack_subscription_payments.php';
            $reference = (string)($payment['paystack_reference'] ?? '');
            if ($reference !== '') {
                $verified = paystack_client_verify($reference);
                $providerStatus = strtolower(trim((string)($verified['status'] ?? '')));
                if ($providerStatus === 'success') {
                    paystack_apply_verified_subscription_payment($conn, $reference, $verified, null, 'status_poll');
                } elseif (in_array($providerStatus, ['failed', 'abandoned', 'cancelled'], true)) {
                    $localStatus = $providerStatus === 'failed' ? 'failed' : 'cancelled';
                    $stmt = $conn->prepare("UPDATE subscription_payments SET status=?, callback_received_at=NOW() WHERE id=? AND user_id=? AND payment_method='paystack' AND status='pending'");
                    $stmt->bind_param('sii', $localStatus, $paymentId, $userId);
                    $stmt->execute();
                    $stmt->close();
                }
                // Unknown or pending states deliberately preserve local pending.
                $stmt = $conn->prepare('SELECT status FROM subscription_payments WHERE id=? AND user_id=? LIMIT 1');
                $stmt->bind_param('ii', $paymentId, $userId);
                $stmt->execute();
                $statusRow = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $status = (string)($statusRow['status'] ?? $status);
            }
        } catch (Throwable $e) {
            error_log('VAYUMA Paystack subscription status verification deferred.');
        }
    } elseif (($payment['payment_method'] ?? '') === 'mpesa' && vayuma_payment_processing_enabled()) {
        $refreshed = mpesa_refresh_subscription_payment($conn, $paymentId);
        if ($refreshed !== 'missing') $status = $refreshed;
    }
}

echo json_encode([
    'ok' => true,
    'status' => $status,
    'saved' => $status === 'paid',
    'subscription_id' => (int)$payment['subscription_id'],
    'plan_name' => $payment['stakeholder_name'] ?? 'Unknown',
    'amount' => (float)($payment['payment_amount'] ?? 0),
    'currency' => strtoupper((string)($payment['payment_currency'] ?? 'KES')),
    'plan_type' => (float)($payment['monthly_price'] ?? 0) > 0 ? 'paid' : 'free',
    'billing_interval' => $payment['payment_interval'] ?: ($payment['billing_interval'] ?? 'monthly'),
]);
