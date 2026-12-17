<?php
/** POST: create and start a Paystack mobile-money marketplace order. */
session_start();
require_once __DIR__ . '/../../includes/payment_gate.php';
if (!vayuma_payment_processing_enabled()) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => false, 'error' => ['code' => 'payments_unavailable', 'message' => 'Paystack mobile-money checkout is temporarily unavailable.']]);
    exit;
}
require_once __DIR__ . '/../../lib/market_api.php';
require_once __DIR__ . '/../../lib/paystack_marketplace.php';
vayuma_mp_method('POST');
vayuma_mp_require_csrf();
$uid = vayuma_mp_require_user();
$input = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($input)) $input = $_POST;
$listingId = filter_var($input['listing_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$qty = (float)($input['quantity'] ?? 0);
$fulfilment = (string)($input['fulfilment'] ?? 'pickup');
$address = (string)($input['delivery_address'] ?? '');
$note = (string)($input['buyer_note'] ?? '');
$email = trim((string)($input['email'] ?? ''));
if ($listingId === false || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
    vayuma_mp_fail('validation', 'Enter a valid receipt email and listing.', 422);
}
try {
    // Do not create an order that cannot be settled to its seller.
    $readyStmt = $conn->prepare("SELECT pl.id FROM produce_listings pl INNER JOIN mp_seller_profiles sp ON sp.user_id=pl.farmer_id WHERE pl.id=? AND pl.farmer_id<>? AND pl.status='available' AND sp.paystack_subaccount_status='verified' AND sp.paystack_subaccount_code IS NOT NULL AND sp.paystack_subaccount_code<>'' LIMIT 1");
    if (!$readyStmt) vayuma_mp_fail('payment_setup', 'Seller Paystack settlement is not configured.', 503);
    $readyStmt->bind_param('ii', $listingId, $uid);
    $readyStmt->execute();
    $sellerReady = $readyStmt->get_result()->fetch_assoc();
    $readyStmt->close();
    if (!$sellerReady) vayuma_mp_fail('seller_not_ready', 'This seller is not yet verified for Paystack settlement.', 409);

    $order = vayuma_mo_create($conn, (int)$listingId, $uid, $qty, $fulfilment, $address, $note, 'paystack');
    $batchToken = bin2hex(random_bytes(16));
    $checkout = vayuma_mp_paystack_start($conn, $uid, (int)$order['id'], $email, $batchToken);
    $_SESSION['mp_paystack_batches'][$batchToken] = [[
        'reference' => $checkout['reference'],
        'authorization_url' => $checkout['authorization_url'],
        'order_id' => (int)$order['id'],
    ]];
    vayuma_mp_json(true, ['order' => $order, 'checkout' => $checkout]);
} catch (DomainException $e) {
    vayuma_mp_fail('validation', $e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('VAYUMA mp Paystack order checkout unavailable.');
    vayuma_mp_fail('payment_unavailable', 'Could not start Paystack checkout. Check My Orders before retrying.', 503);
}
