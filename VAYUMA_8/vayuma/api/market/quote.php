<?php
/** POST: issue a short-lived, buyer-bound quote for current marketplace lines. */
declare(strict_types=1);
session_start();
require_once __DIR__ . '/../../lib/market_api.php';
vayuma_mp_method('POST');
vayuma_mp_require_csrf();
$buyerId = vayuma_mp_require_user();
$input = json_decode(file_get_contents('php://input') ?: '[]', true);
if (!is_array($input)) vayuma_mp_fail('validation', 'Refresh your cart and try again.', 422);
$items = $input['items'] ?? [];
$fulfilment = (string)($input['fulfilment'] ?? 'pickup');
$address = trim((string)($input['address'] ?? ''));
try {
    $quote = vayuma_mo_quote($conn, is_array($items) ? $items : [], $buyerId, $fulfilment, $address);
    $token = bin2hex(random_bytes(16));
    if (!isset($_SESSION['mp_paystack_quotes']) || !is_array($_SESSION['mp_paystack_quotes'])) $_SESSION['mp_paystack_quotes'] = [];
    // Keep only a small, short-lived set of quotes per signed-in browser.
    foreach ($_SESSION['mp_paystack_quotes'] as $oldToken => $oldQuote) {
        if (!is_array($oldQuote) || (int)($oldQuote['expires_at'] ?? 0) < time()) unset($_SESSION['mp_paystack_quotes'][$oldToken]);
    }
    if (count($_SESSION['mp_paystack_quotes']) > 4) array_shift($_SESSION['mp_paystack_quotes']);
    $_SESSION['mp_paystack_quotes'][$token] = [
        'buyer_id' => $buyerId,
        'quote' => $quote,
        'items' => array_map(static fn($item) => ['listing_id' => (int)$item['listing_id'], 'quantity' => (string)$item['quantity']], $quote['items']),
        'fulfilment' => $fulfilment,
        'address' => $address,
        'expires_at' => time() + 600,
    ];
    vayuma_mp_json(true, ['quote' => $quote, 'quote_token' => $token, 'expires_in' => 600]);
} catch (DomainException $e) {
    vayuma_mp_fail('quote_unavailable', $e->getMessage(), 409);
} catch (Throwable $e) {
    error_log('VAYUMA marketplace quote could not be calculated.');
    vayuma_mp_fail('quote_unavailable', 'We could not confirm current prices. Please try again.', 503);
}
