<?php
/** Paystack browser return. This return is not authoritative until API verification succeeds. */
require_once __DIR__ . '/../../includes/payment_gate.php';
vayuma_require_payment_processing();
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
    $_SESSION['market_payment_notice'] = 'The payment reference is missing. Check your order status before retrying.';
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
        $_SESSION['market_payment_notice'] = 'This payment reference does not belong to your account.';
    } elseif ((string)$payment['status'] !== 'paid' && (string)$payment['status'] !== 'refunded') {
        $verified = paystack_client_verify($reference);
        if (($verified['status'] ?? '') === 'success') {
            vayuma_mp_paystack_settle($conn, $reference, $verified);
            $paymentConfirmed = true;
            $_SESSION['market_payment_notice'] = 'Paystack confirmed your order payment.';
        } else {
            $_SESSION['market_payment_notice'] = 'Paystack has not confirmed this payment yet. Do not pay again; your order will update after verification.';
        }
    } else {
        $paymentConfirmed = (string)$payment['status'] === 'paid';
        $_SESSION['market_payment_notice'] = (string)$payment['status'] === 'refunded'
            ? 'This payment has been refunded.' : 'Payment already confirmed.';
    }
} catch (Throwable $e) {
    error_log('VAYUMA marketplace Paystack return verification failed.');
    $_SESSION['market_payment_notice'] = 'We could not confirm this payment yet. Check the order status before trying again.';
}
$batchToken = (string)($_GET['batch'] ?? '');
if (preg_match('/^[a-f0-9]{32}$/', $batchToken)
    && isset($_SESSION['mp_paystack_batches'][$batchToken])
    && is_array($_SESSION['mp_paystack_batches'][$batchToken])) {
    if ($paymentConfirmed) {
        header('Location: paystack_continue.php?batch=' . rawurlencode($batchToken) . '&reference=' . rawurlencode($reference));
        exit;
    }
    unset($_SESSION['mp_paystack_batches'][$batchToken]);
}
header('Location: ../../marketplace_orders.php');
exit;
