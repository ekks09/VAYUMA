<?php
/**
 * VAYUMA — M-Pesa PayBill route retired.
 *
 * All marketplace payments route through Paystack hosted checkout (M-Pesa STK
 * push is available as a Paystack channel). Direct M-Pesa PayBill and manual
 * "mark as paid" flows are removed.
 */
session_start();

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}

$orderId = filter_var($_GET['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($orderId === false || $orderId === null) {
    header('Location: my_orders.php');
    exit;
}

// Redirect to Paystack checkout instead of M-Pesa PayBill.
header('Location: payment.php?order_id=' . $orderId);
exit;
