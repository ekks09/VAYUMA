<?php
/**
 * Legacy cash-style produce-order endpoint retired in favour of the gated
 * Paystack marketplace checkout. Keep this endpoint non-mutating so old forms
 * or direct POSTs cannot create unpaid orders outside the payment flow.
 */
session_start();
$listingId = filter_var($_POST['produce_listing_id'] ?? $_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$_SESSION['order_error'] = 'Produce orders must use Paystack checkout. Checkout is temporarily unavailable; no order was created.';
header('Location: ' . ($listingId ? 'produce_details.php?id=' . $listingId : 'market_connect.php'));
exit;
