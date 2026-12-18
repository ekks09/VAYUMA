<?php
/** Confirm a current, buyer-bound server quote and create Paystack-only orders. */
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
vayuma_mp_method('POST');
vayuma_mp_require_csrf();
$buyerId = vayuma_mp_require_user();
$input = json_decode(file_get_contents('php://input') ?: '[]', true);
if (!is_array($input)) vayuma_mp_fail('validation', 'Refresh your cart and try again.', 422);
$quoteToken = strtolower(trim((string)($input['quote_token'] ?? '')));
$email = trim((string)($input['email'] ?? ''));
$paymentMethod = (string)($input['payment_method'] ?? '');
$fulfilment = (string)($input['fulfilment'] ?? 'pickup');
$address = trim((string)($input['address'] ?? ''));
$note = trim((string)($input['note'] ?? ''));
$items = $input['items'] ?? [];
if (!preg_match('/^[a-f0-9]{32}$/', $quoteToken) || !is_array($items)
    || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254 || $paymentMethod !== 'paystack') {
    vayuma_mp_fail('validation', 'Check your cart and receipt email before paying.', 422);
}
$quoteRecord = $_SESSION['mp_paystack_quotes'][$quoteToken] ?? null;
if (!is_array($quoteRecord) || (int)($quoteRecord['buyer_id'] ?? 0) !== $buyerId) {
    vayuma_mp_fail('quote_expired', 'Review your current prices and confirm again.', 409);
}
try {
    $currentQuote = vayuma_mo_quote($conn, $items, $buyerId, $fulfilment, $address);
    $lineKey = static function (array $quote): string {
        $lines = array_map(static fn($item) => [
            'listing_id' => (int)$item['listing_id'],
            'quantity' => (string)$item['quantity'],
            'unit_price' => (string)$item['unit_price'],
            'subtotal' => (string)$item['subtotal'],
        ], $quote['items'] ?? []);
        usort($lines, static fn($a, $b) => $a['listing_id'] <=> $b['listing_id']);
        return hash('sha256', json_encode([
            'lines' => $lines,
            'fulfilment' => (string)($quote['fulfilment'] ?? ''),
            'product_subtotal' => (string)($quote['product_subtotal'] ?? ''),
            'delivery' => (string)($quote['delivery'] ?? ''),
            'fees' => (string)($quote['fees'] ?? ''),
            'discount' => (string)($quote['discount'] ?? ''),
            'total' => (string)($quote['total'] ?? ''),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    };
    $storedQuote = is_array($quoteRecord['quote'] ?? null) ? $quoteRecord['quote'] : [];
    $contextMatches = (string)($quoteRecord['fulfilment'] ?? '') === $fulfilment
        && (string)($quoteRecord['address'] ?? '') === $address
        && $currentQuote['fulfilment'] === $fulfilment;
    if ((int)($quoteRecord['expires_at'] ?? 0) < time()
        || !$contextMatches
        || !hash_equals($lineKey($storedQuote), $lineKey($currentQuote))) {
        $newToken = bin2hex(random_bytes(16));
        $_SESSION['mp_paystack_quotes'][$newToken] = [
            'buyer_id' => $buyerId,
            'quote' => $currentQuote,
            'items' => array_map(static fn($item) => ['listing_id' => (int)$item['listing_id'], 'quantity' => (string)$item['quantity']], $currentQuote['items']),
            'fulfilment' => $fulfilment,
            'address' => $address,
            'expires_at' => time() + 600,
        ];
        vayuma_mp_json(false, [
            'code' => 'quote_changed',
            'message' => 'A price or availability changed. Review the updated breakdown and confirm before paying.',
            'quote' => $currentQuote,
            'quote_token' => $newToken,
        ], 409);
    }
    if (!in_array($fulfilment, ['pickup', 'delivery'], true) || mb_strlen($note) > 300) {
        vayuma_mp_fail('validation', 'Check your fulfilment choice and seller note.', 422);
    }
    $checkoutKey = $quoteToken;
    $orders = [];
    $failed = [];
    foreach ($currentQuote['items'] as $line) {
        try {
            $created = vayuma_mo_create(
                $conn,
                (int)$line['listing_id'],
                $buyerId,
                (float)$line['quantity'],
                $fulfilment,
                $address,
                $note,
                'paystack',
                $checkoutKey,
                (string)$line['unit_price']
            );
            $orders[] = [
                'id' => (int)$created['id'],
                'order_code' => (string)$created['order_code'],
                'listing_id' => (int)$line['listing_id'],
                'product_name' => (string)$line['product_name'],
                'seller_name' => (string)$line['seller_name'],
                'quantity' => (string)$line['quantity'],
                'unit_price' => (string)$line['unit_price'],
                'subtotal' => (string)$line['subtotal'],
                'total_amount' => (string)$created['total_amount'],
                'status' => (string)$created['status'],
            ];
        } catch (DomainException $e) {
            $failed[] = ['listing_id' => (int)$line['listing_id'], 'message' => $e->getMessage()];
        }
    }
    if (!$orders) vayuma_mp_fail('checkout_unavailable', (string)($failed[0]['message'] ?? 'Could not place this order.'), 409);
    $_SESSION['mp_paystack_checkout_orders'][$quoteToken] = array_column($orders, 'id');
    vayuma_mp_json(true, ['orders' => $orders, 'failed' => $failed, 'quote' => $currentQuote]);
} catch (DomainException $e) {
    vayuma_mp_fail('quote_unavailable', $e->getMessage(), 409);
} catch (Throwable $e) {
    error_log('VAYUMA marketplace checkout failed during price confirmation.');
    vayuma_mp_fail('checkout_unavailable', 'We could not place this order. Check My Orders before trying again.', 503);
}
