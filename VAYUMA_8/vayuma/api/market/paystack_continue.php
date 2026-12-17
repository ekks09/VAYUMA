<?php
/** Continue the same-user sequential checkout for a multi-seller cart. */
require_once __DIR__ . '/../../includes/payment_gate.php';
vayuma_require_payment_processing();
session_start();
header('Cache-Control: private, no-store, max-age=0');
$batch = (string)($_GET['batch'] ?? '');
$reference = (string)($_GET['reference'] ?? '');
$items = $_SESSION['mp_paystack_batches'][$batch] ?? null;
if (!preg_match('/^[a-f0-9]{32}$/', $batch) || !is_array($items) || !$items) {
    $_SESSION['market_payment_notice'] = 'Checkout is complete. Review each order to confirm its payment status.';
    header('Location: ../../marketplace_orders.php');
    exit;
}
$index = null;
foreach ($items as $i => $item) {
    if (is_array($item) && hash_equals((string)($item['reference'] ?? ''), $reference)) {
        $index = (int)$i;
        break;
    }
}
if ($index === null) {
    http_response_code(400);
    $_SESSION['market_payment_notice'] = 'The checkout session could not be verified. Review your orders before retrying.';
    unset($_SESSION['mp_paystack_batches'][$batch]);
    header('Location: ../../marketplace_orders.php');
    exit;
}
$next = $items[$index + 1] ?? null;
if (is_array($next) && preg_match('~^https://checkout\.paystack\.com/~i', (string)($next['authorization_url'] ?? ''))) {
    header('Location: ' . $next['authorization_url'], true, 303);
    exit;
}
unset($_SESSION['mp_paystack_batches'][$batch]);
$_SESSION['market_payment_notice'] = 'Checkout steps are complete. Review the status of each order before arranging fulfilment.';
header('Location: ../../marketplace_orders.php');
exit;
