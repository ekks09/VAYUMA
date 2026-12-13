<?php
/** POST: seller accept/decline/complete, buyer or seller cancel (spec §8.3). */
session_start();
require_once __DIR__ . '/../../lib/market_api.php';
vayuma_mp_method('POST');
vayuma_mp_require_csrf();
$uid = vayuma_mp_require_user();
$input = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($input)) $input = $_POST;
$orderId = (int)($input['order_id'] ?? 0);
$action = (string)($input['action'] ?? '');
try {
    $order = vayuma_mo_transition($conn, $orderId, $uid, $action);
    vayuma_mp_json(true, ['order' => $order]);
} catch (DomainException $e) {
    vayuma_mp_fail('validation', $e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('VAYUMA mp order_update unavailable.');
    vayuma_mp_fail('server', 'Could not update the order right now. Please try again.', 503);
}
