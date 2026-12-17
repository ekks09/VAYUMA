<?php
/**
 * VAYUMA Agri Store — checkout (2026-12-13 online-store build).
 * POST {items:[{listing_id,quantity}], fulfilment:'pickup'|'delivery', address, note}
 * Creates one mp_orders row per cart line through the T36 order engine
 * (vayuma_mo_create): VM-XXXXXX order codes, stock safety, seller notified.
 * Money is DECIMAL KES end to end; nothing is charged here (cash / M-Pesa on
 * delivery per the marketplace spec — no escrow in the MVP).
 * Envelope: {ok:true,data:{orders:[{order_code,total_amount,listing_id}],
 * failed:[{listing_id,message}]}} or {ok:false,error:{code,message}}.
 */
declare(strict_types=1);
require __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/payment_gate.php';
require_once __DIR__ . '/../../lib/market_api.php';
require_once __DIR__ . '/../../lib/market_orders.php';

vayuma_mp_method('POST');
vayuma_mp_require_csrf();
$buyerId = vayuma_mp_require_user();

$input = json_decode(file_get_contents('php://input') ?: '[]', true);
if (!is_array($input)) vayuma_mp_fail('validation', 'Send a JSON body.', 422);
$items = $input['items'] ?? [];
$fulfilment = (string)($input['fulfilment'] ?? 'pickup');
$address = (string)($input['address'] ?? '');
$note = (string)($input['note'] ?? '');
if (!is_array($items) || count($items) < 1 || count($items) > 20) {
    vayuma_mp_fail('validation', 'Your cart needs between 1 and 20 items.', 422);
}
$paymentMethod = (string)($input['payment_method'] ?? 'cash');
if (!in_array($paymentMethod, ['cash', 'paystack'], true)) {
    vayuma_mp_fail('validation', 'Choose a supported marketplace payment method.', 422);
}
if ($paymentMethod === 'paystack') {
    if (!vayuma_payment_processing_enabled()) {
        vayuma_mp_fail('payments_unavailable', 'Paystack marketplace checkout is not enabled.', 503);
    }
    foreach ($items as $item) {
        $listingId = (int)($item['listing_id'] ?? 0);
        $readyStmt = $conn->prepare("SELECT pl.id FROM produce_listings pl INNER JOIN mp_seller_profiles sp ON sp.user_id=pl.farmer_id WHERE pl.id=? AND pl.status='available' AND sp.paystack_subaccount_status='verified' AND sp.paystack_subaccount_code IS NOT NULL AND sp.paystack_subaccount_code<>'' LIMIT 1");
        if (!$readyStmt) vayuma_mp_fail('payment_setup', 'Seller payment accounts are not configured.', 503);
        $readyStmt->bind_param('i', $listingId);
        $readyStmt->execute();
        $ready = $readyStmt->get_result()->fetch_assoc();
        $readyStmt->close();
        if (!$ready) vayuma_mp_fail('seller_not_ready', 'Every seller in this cart must have a verified Paystack settlement account before checkout.', 409);
    }
}

$orders = [];
$failed = [];
foreach ($items as $item) {
    $listingId = (int)($item['listing_id'] ?? 0);
    $qty = (float)($item['quantity'] ?? 0);
    if ($listingId <= 0 || $qty <= 0) {
        $failed[] = ['listing_id' => $listingId, 'message' => 'Invalid cart line.'];
        continue;
    }
    try {
        $created = vayuma_mo_create($conn, $listingId, $buyerId, $qty, $fulfilment, $address, $note);
        $orders[] = [
            'id' => (int)$created['id'],
            'order_code' => (string)$created['order_code'],
            'listing_id' => $listingId,
            'total_amount' => round((float)$created['total_amount'], 2),
            'status' => (string)$created['status'],
        ];
    } catch (DomainException $e) {
        $failed[] = ['listing_id' => $listingId, 'message' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('VAYUMA checkout failed for listing ' . $listingId . ': ' . $e->getMessage());
        $failed[] = ['listing_id' => $listingId, 'message' => 'Could not place this order right now.'];
    }
}
if (!$orders && $failed) {
    vayuma_mp_fail('validation', (string)($failed[0]['message'] ?? 'Could not place the order.'), 422);
}
vayuma_mp_json(true, ['orders' => $orders, 'failed' => $failed]);
