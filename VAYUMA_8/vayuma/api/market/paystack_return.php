<?php
/** Paystack browser return. This return is not authoritative until API verification succeeds. */
require_once __DIR__ . '/../../includes/payment_gate.php';
vayuma_require_payment_verification();
session_start();
header('Cache-Control: private, no-store, max-age=0');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../lib/paystack_client.php';
require_once __DIR__ . '/../../lib/paystack_marketplace.php';

if (empty($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: ../../login.php?next=marketplace_orders.php');
    exit;
}
$reference = trim((string)($_GET['reference'] ?? ''));
$userId = (int)$_SESSION['user_id'];
$paymentConfirmed = false;
if ($reference === '' || strlen($reference) > 100) {
    $_SESSION['market_payment_notice'] = 'reference_missing';
    header('Location: ../../marketplace_orders.php');
    exit;
}
try {
    $stmt = $conn->prepare('SELECT order_id, status FROM mp_paystack_payments WHERE reference=? AND buyer_id=? LIMIT 1');
    $stmt->bind_param('si', $reference, $userId);
    $stmt->execute();
    $payment = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$payment) {
        http_response_code(404);
        $_SESSION['market_payment_notice'] = 'reference_unmatched';
    } elseif ((string)$payment['status'] !== 'paid' && (string)$payment['status'] !== 'refunded') {
        $verified = paystack_client_verify($reference);
        $providerStatus = strtolower(trim((string)($verified['status'] ?? '')));
        if ($providerStatus === 'success') {
            vayuma_mp_paystack_settle($conn, $reference, $verified);
            $stateStmt = $conn->prepare('SELECT status FROM mp_paystack_payments WHERE reference=? AND buyer_id=? LIMIT 1');
            $stateStmt->bind_param('si', $reference, $userId);
            $stateStmt->execute();
            $settled = $stateStmt->get_result()->fetch_assoc();
            $stateStmt->close();
            $paymentConfirmed = (string)($settled['status'] ?? '') === 'paid';
            $_SESSION['market_payment_notice'] = $paymentConfirmed
                ? 'payment_confirmed'
                : 'refund_pending';
        } elseif (in_array($providerStatus, ['failed', 'abandoned', 'cancelled'], true)) {
            vayuma_mp_paystack_fail($conn, $reference, 'Provider verified payment was not completed');
            $_SESSION['market_payment_notice'] = 'payment_failed';
        } else {
            // Keep the checkout and stock reservation pending. A browser return
            // is not enough to classify an unknown or delayed provider state.
            $_SESSION['market_payment_notice'] = 'payment_not_verified';
        }
    } else {
        $paymentConfirmed = (string)$payment['status'] === 'paid';
        $_SESSION['market_payment_notice'] = (string)$payment['status'] === 'refunded'
            ? 'payment_refunded' : 'payment_already_confirmed';
    }
} catch (Throwable $e) {
    error_log('VAYUMA marketplace Paystack return verification failed.');
    $_SESSION['market_payment_notice'] = 'verification_unavailable';
}
$batchToken = (string)($_GET['batch'] ?? '');
if (preg_match('/^[a-f0-9]{32}$/', $batchToken)
    && isset($_SESSION['mp_paystack_batches'][$batchToken])
    && is_array($_SESSION['mp_paystack_batches'][$batchToken])) {
    if ($paymentConfirmed && vayuma_payment_processing_enabled()) {
        header('Location: paystack_continue.php?batch=' . rawurlencode($batchToken) . '&reference=' . rawurlencode($reference));
        exit;
    }
    unset($_SESSION['mp_paystack_batches'][$batchToken]);
}
header('Location: ../../marketplace_orders.php');
exit;
