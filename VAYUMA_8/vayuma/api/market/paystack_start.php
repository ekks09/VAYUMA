<?php
/** POST {order_id,email}; creates a Paystack split checkout for one marketplace order. */
session_start();
require_once __DIR__ . '/../../includes/payment_gate.php';
if (!vayuma_payment_processing_enabled()) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => false, 'error' => ['code' => 'payments_unavailable', 'message' => 'Paystack marketplace checkout is not enabled.']]);
    exit;
}
require_once __DIR__ . '/../../lib/market_api.php';
vayuma_mp_method('POST');
vayuma_mp_require_csrf();
$buyerId = vayuma_mp_require_user();
$input = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($input)) $input = $_POST;
$orderId = filter_var($input['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$email = $input['email'] ?? '';
$batchToken = (string)($input['batch_id'] ?? '');
if ($orderId === false || !is_string($email) || !preg_match('/^[a-f0-9]{32}$/', $batchToken)) vayuma_mp_fail('validation', 'Enter a valid order, receipt email, and checkout batch.', 422);
try {
    $checkout = vayuma_mp_paystack_start($conn, $buyerId, (int)$orderId, trim($email), $batchToken);
    if (!isset($_SESSION['mp_paystack_batches'][$batchToken])) $_SESSION['mp_paystack_batches'][$batchToken] = [];
    $_SESSION['mp_paystack_batches'][$batchToken][] = [
        'reference' => $checkout['reference'],
        'authorization_url' => $checkout['authorization_url'],
        'order_id' => $checkout['order_id'],
    ];
    vayuma_mp_json(true, ['checkout' => $checkout]);
} catch (DomainException $e) {
    vayuma_mp_fail('payment_unavailable', $e->getMessage(), 409);
} catch (InvalidArgumentException $e) {
    vayuma_mp_fail('validation', $e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('VAYUMA marketplace Paystack initialization unavailable.');
    vayuma_mp_fail('payment_unavailable', 'Payment could not be started. Check the order status before retrying.', 503);
}
