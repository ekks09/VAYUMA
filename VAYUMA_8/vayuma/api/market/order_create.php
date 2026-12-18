<?php
/** POST: confirm a current listing quote, create one idempotent order, start Paystack. */
declare(strict_types=1);
session_start();
require_once __DIR__ . '/../../includes/payment_gate.php';
if (!vayuma_payment_processing_enabled()) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => false, 'error' => ['code' => 'payments_unavailable', 'message' => 'Paystack checkout is temporarily unavailable.']]);
    exit;
}
require_once __DIR__ . '/../../lib/market_api.php';
require_once __DIR__ . '/../../lib/paystack_marketplace.php';
vayuma_mp_method('POST');
vayuma_mp_require_csrf();
$buyerId = vayuma_mp_require_user();
$input = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($input)) $input = $_POST;
$quoteToken = strtolower(trim((string)($input['quote_token'] ?? '')));
$email = trim((string)($input['email'] ?? ''));
$fulfilment = (string)($input['fulfilment'] ?? 'pickup');
$address = trim((string)($input['delivery_address'] ?? ''));
$note = trim((string)($input['buyer_note'] ?? ''));
if (!preg_match('/^[a-f0-9]{32}$/', $quoteToken) || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
    vayuma_mp_fail('validation', 'Review the current price and enter a valid receipt email.', 422);
}
$record = $_SESSION['mp_paystack_quotes'][$quoteToken] ?? null;
if (!is_array($record) || (int)($record['buyer_id'] ?? 0) !== $buyerId) {
    vayuma_mp_fail('quote_expired', 'Review the current price and confirm again.', 409);
}
try {
    $current = vayuma_mo_quote($conn, $record['items'] ?? [], $buyerId, $fulfilment, $address);
    $stored = is_array($record['quote'] ?? null) ? $record['quote'] : [];
    $oldLine = is_array($stored['items'][0] ?? null) ? $stored['items'][0] : [];
    $line = is_array($current['items'][0] ?? null) ? $current['items'][0] : [];
    $isSame = count($current['items']) === 1
        && (int)($record['expires_at'] ?? 0) >= time()
        && (string)($record['fulfilment'] ?? '') === $fulfilment
        && (string)($record['address'] ?? '') === $address
        && (int)($oldLine['listing_id'] ?? 0) === (int)($line['listing_id'] ?? 0)
        && (string)($oldLine['quantity'] ?? '') === (string)($line['quantity'] ?? '')
        && (string)($oldLine['unit_price'] ?? '') === (string)($line['unit_price'] ?? '')
        && (string)($stored['total'] ?? '') === (string)$current['total'];
    if (!$isSame) {
        $newToken = bin2hex(random_bytes(16));
        $_SESSION['mp_paystack_quotes'][$newToken] = [
            'buyer_id' => $buyerId,
            'quote' => $current,
            'items' => array_map(static fn($item) => ['listing_id' => (int)$item['listing_id'], 'quantity' => (string)$item['quantity']], $current['items']),
            'fulfilment' => $fulfilment,
            'address' => $address,
            'expires_at' => time() + 600,
        ];
        vayuma_mp_json(false, ['code' => 'quote_changed', 'message' => 'The price or availability changed. Review the updated total before paying.', 'quote' => $current, 'quote_token' => $newToken], 409);
    }
    if (mb_strlen($note) > 300) vayuma_mp_fail('validation', 'Keep your note under 300 characters.', 422);
    $line = $current['items'][0];
    $order = vayuma_mo_create(
        $conn,
        (int)$line['listing_id'],
        $buyerId,
        (float)$line['quantity'],
        $fulfilment,
        $address,
        $note,
        'paystack',
        $quoteToken,
        (string)$line['unit_price']
    );
    $batchToken = bin2hex(random_bytes(16));
    $checkout = vayuma_mp_paystack_start($conn, $buyerId, (int)$order['id'], $email, $batchToken);
    $_SESSION['mp_paystack_batches'][$batchToken] = [[
        'reference' => $checkout['reference'],
        'authorization_url' => $checkout['authorization_url'],
        'order_id' => (int)$order['id'],
    ]];
    vayuma_mp_json(true, ['order' => $order, 'checkout' => $checkout, 'quote' => $current]);
} catch (DomainException $e) {
    vayuma_mp_fail('checkout_unavailable', $e->getMessage(), 409);
} catch (Throwable $e) {
    error_log('VAYUMA marketplace product checkout unavailable.');
    vayuma_mp_fail('payment_unavailable', 'Could not start secure checkout. Check My Orders before retrying.', 503);
}
