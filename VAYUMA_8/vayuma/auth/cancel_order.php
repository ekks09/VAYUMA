<?php
/**
 * VAYUMA — Buyer order cancellation (Step 5C).
 * The buyer may cancel their OWN pending request. Pending requests hold no
 * inventory (stock is reserved only when the farmer accepts), so this is a
 * single guarded status transition. POST-only with CSRF; ownership enforced
 * in SQL (buyer_id = ?); status transitions limited to pending -> cancelled.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: ../login.php');
    exit;
}

$role = strtolower(trim((string)($_SESSION['role'] ?? '')));
$allowedRoles = ['buyer', 'farmer', 'consumer', 'cooperative', 'manufacturer', 'retailer', 'agribusiness', 'input_supplier'];
if (!in_array($role, $allowedRoles, true)) {
    $_SESSION['order_error'] = 'Your account cannot manage produce requests.';
    header('Location: ../market_connect.php');
    exit;
}

function vayuma_cancel_fail(string $message, ?int $listingId = null): void
{
    $_SESSION['order_error'] = $message;
    header('Location: ' . ($listingId ? '../produce_details.php?id=' . $listingId : '../my_orders.php'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !vayuma_csrf_valid()) {
    vayuma_cancel_fail('Your session expired. Refresh and try again.');
}

$buyerId = (int)$_SESSION['user_id'];
$orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($orderId === false || $orderId === null) {
    vayuma_cancel_fail('Choose a valid request to cancel.');
}

try {
    $stmt = $conn->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ? AND buyer_id = ? AND status = 'pending'");
    $stmt->bind_param('ii', $orderId, $buyerId);
    $stmt->execute();
    $cancelled = $stmt->affected_rows === 1;
    $stmt->close();
    if ($cancelled) {
        require_once __DIR__ . '/../lib/ai/events.php';
        vayuma_ai_event_publish($conn, 'order_cancelled', $buyerId, 'orders', $orderId, []);
        $_SESSION['order_notice'] = 'Request #' . $orderId . ' was cancelled. It no longer counts against the listing availability.';
        header('Location: ../my_orders.php');
    } else {
        $_SESSION['order_error'] = 'That request is no longer pending — the farmer may have already responded.';
        header('Location: ../my_orders.php');
    }
} catch (Throwable $exception) {
    error_log('VAYUMA order cancellation unavailable: ' . $exception->getMessage());
    vayuma_cancel_fail('The request could not be cancelled right now. Please try again.');
}
exit;
