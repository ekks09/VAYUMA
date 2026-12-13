<?php
/** POST: buyer places a Request-to-Buy order (spec §7.5/§8.2). Envelope JSON. */
session_start();
require_once __DIR__ . '/../../lib/market_api.php';
vayuma_mp_method('POST');
vayuma_mp_require_csrf();
$uid = vayuma_mp_require_user();
$input = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($input)) $input = $_POST;
$listingId = (int)($input['listing_id'] ?? 0);
$qty = (float)($input['quantity'] ?? 0);
$fulfilment = (string)($input['fulfilment'] ?? 'pickup');
$address = (string)($input['delivery_address'] ?? '');
$note = (string)($input['buyer_note'] ?? '');
try {
    $order = vayuma_mo_create($conn, $listingId, $uid, $qty, $fulfilment, $address, $note);
    vayuma_mp_json(true, ['order' => $order]);
} catch (DomainException $e) {
    vayuma_mp_fail('validation', $e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('VAYUMA mp order_create unavailable.');
    vayuma_mp_fail('server', 'Could not place the order right now. Please try again.', 503);
}
