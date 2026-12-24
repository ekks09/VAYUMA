<?php
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true || strtolower(trim((string)($_SESSION['role'] ?? ''))) !== 'farmer') {
    header('Location: login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !vayuma_csrf_valid()) {
    $_SESSION['seller_order_notice'] = 'The order update request expired. Refresh and try again.';
    $_SESSION['seller_order_notice_type'] = 'error';
    header('Location: seller_orders.php');
    exit;
}

$orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$status = $_POST['status'] ?? '';
if ($orderId === false || $orderId === null || !is_string($status) || !in_array($status, ['accepted', 'rejected'], true)) {
    $_SESSION['seller_order_notice'] = 'Choose a valid order update.';
    $_SESSION['seller_order_notice_type'] = 'error';
    header('Location: seller_orders.php');
    exit;
}

$sellerId = (int)$_SESSION['user_id'];

/*
 * Marketplace orders are answered by the store's own transition engine.
 * api/market/checkout.php writes them to mp_orders, whose status enum is
 * pending/accepted/declined/completed/cancelled: it has no 'rejected' and no 'paid' status, money
 * lives in payment_status, and stock carries a stock_reserved marker. Reusing the statement below
 * against mp_orders would either fail the enum or decrement the listing a second time, so
 * vayuma_mo_transition() owns that path - it enforces the role matrix, moves stock atomically and
 * raises a Paystack refund when money has already moved.
 */
require_once __DIR__ . '/lib/market_orders.php';
if (vayuma_mo_order_table_for_id($conn) === 'mp_orders') {
    $mpOrder = null;
    try {
        $mpSt = $conn->prepare('SELECT buyer_id, listing_id FROM mp_orders WHERE id = ? AND seller_id = ? LIMIT 1');
        if ($mpSt) {
            $mpSt->bind_param('ii', $orderId, $sellerId);
            $mpSt->execute();
            $mpOrder = $mpSt->get_result()->fetch_assoc();
            $mpSt->close();
        }
    } catch (Throwable $mpLookup) {
        error_log('VAYUMA seller update: marketplace order lookup failed: ' . $mpLookup->getMessage());
    }
    $respond = vayuma_mo_seller_respond($conn, $orderId, $sellerId, $status);
    if ($respond['ok']) {
        $_SESSION['seller_order_notice'] = $status === 'accepted'
            ? 'The order was accepted and inventory was updated.'
            : 'The order request was declined.';
        $_SESSION['seller_order_notice_type'] = 'success';
        try {
            require_once __DIR__ . '/lib/ai/events.php';
            $mpBuyer = (int)($mpOrder['buyer_id'] ?? 0);
            vayuma_ai_event_publish(
                $conn,
                $status === 'accepted' ? 'order_accepted' : 'order_rejected',
                $sellerId,
                'mp_orders',
                $orderId,
                ['buyer_id' => $mpBuyer, 'listing_id' => (int)($mpOrder['listing_id'] ?? 0)]
            );
            if ($mpBuyer > 0) {
                require_once __DIR__ . '/lib/farm_notifications.php';
                if ($status === 'accepted') {
                    vayuma_notification_push(
                        $conn, $mpBuyer, 'order_accepted',
                        'Produce request #' . $orderId . ' accepted',
                        'The farmer accepted your request. Accepted orders and delivery details are in My Orders.',
                        'order_status_' . $orderId . '_accepted', null, null, null,
                        ['priority' => 'high', 'action_url' => 'my_orders.php']
                    );
                } else {
                    vayuma_notification_push(
                        $conn, $mpBuyer, 'order_rejected',
                        'Produce request #' . $orderId . ' declined',
                        'The farmer could not accept this request. You can request other produce on the marketplace.',
                        'order_status_' . $orderId . '_rejected', null, null, null,
                        ['action_url' => 'market_connect.php']
                    );
                }
            }
        } catch (Throwable $mpNotify) {
            error_log('Buyer order notification unavailable: ' . $mpNotify->getMessage());
        }
    } else {
        // Same honesty rule as everywhere else: a missing table or an unreadable driver is a server
        // fault, never a claim that the order had already been answered.
        $_SESSION['seller_order_notice'] = match ($respond['reason'] ?? '') {
            'not-allowed' => (string)($respond['message'] ?? 'That change is not allowed.'),
            'no-order-table' => 'This installation has no order table to update.',
            'unconfirmed' => 'The order could not be confirmed as updated. Try again.',
            default => 'The order could not be updated right now. Please try again.',
        };
        $_SESSION['seller_order_notice_type'] = 'error';
    }
    header('Location: seller_orders.php');
    exit;
}

$transactionStarted = false;
try {
    $conn->begin_transaction();
    $transactionStarted = true;
    $stmt = $conn->prepare(
        "SELECT o.id,o.status,o.quantity,o.buyer_id,o.produce_listing_id,
                pl.quantity AS available_quantity,pl.status AS listing_status
         FROM orders o
         INNER JOIN produce_listings pl ON o.produce_listing_id=pl.id
         WHERE o.id=? AND o.seller_id=? FOR UPDATE"
    );
    $stmt->bind_param('ii', $orderId, $sellerId);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$order) {
        throw new DomainException('Order not found.');
    }
    if ($order['status'] !== 'pending') {
        throw new DomainException('This order has already been processed.');
    }
    if ($status === 'accepted') {
        if ($order['listing_status'] !== 'available' || (float)$order['quantity'] > (float)$order['available_quantity']) {
            throw new DomainException('There is not enough produce available to accept this request.');
        }

        $stmt = $conn->prepare(
            "UPDATE produce_listings
             SET quantity=quantity-?,status=CASE WHEN quantity-? <= 0 THEN 'sold' ELSE status END
             WHERE id=? AND status='available' AND quantity>=?"
        );
        $stmt->bind_param('ddid', $order['quantity'], $order['quantity'], $order['produce_listing_id'], $order['quantity']);
        $stmt->execute();
        $listingUpdated = $stmt->affected_rows === 1;
        $stmt->close();
        if (!$listingUpdated) {
            throw new DomainException('There is not enough produce available to accept this request.');
        }
    }

    $stmt = $conn->prepare('UPDATE orders SET status=? WHERE id=? AND seller_id=? AND status=\'pending\'');
    $stmt->bind_param('sii', $status, $orderId, $sellerId);
    $stmt->execute();
    $orderUpdated = $stmt->affected_rows === 1;
    $stmt->close();
    if (!$orderUpdated) {
        throw new DomainException('This order has already been processed.');
    }

    $conn->commit();
    $transactionStarted = false;
    $_SESSION['seller_order_notice'] = $status === 'accepted'
        ? 'The order was accepted and inventory was updated.'
        : 'The order request was declined.';
    $_SESSION['seller_order_notice_type'] = 'success';

    /* Step 5C: the buyer learns the outcome in-app as well as the buyer's own
       order page; delivery is the database row only (no channel is claimed). */
    require_once __DIR__ . '/lib/ai/events.php';
    vayuma_ai_event_publish(
        $conn,
        $status === 'accepted' ? 'order_accepted' : 'order_rejected',
        $sellerId,
        'orders',
        $orderId,
        ['buyer_id' => (int)$order['buyer_id'], 'listing_id' => (int)$order['produce_listing_id']]
    );
    try {
        require_once __DIR__ . '/lib/farm_notifications.php';
        $buyerIdNotify = (int)$order['buyer_id'];
        if ($status === 'accepted') {
            vayuma_notification_push(
                $conn,
                $buyerIdNotify,
                'order_accepted',
                'Produce request #' . $orderId . ' accepted',
                'The farmer accepted your request. Accepted orders and delivery details are in My Orders.',
                'order_status_' . $orderId . '_accepted',
                null,
                null,
                null,
                ['priority' => 'high', 'action_url' => 'my_orders.php']
            );
        } else {
            vayuma_notification_push(
                $conn,
                $buyerIdNotify,
                'order_rejected',
                'Produce request #' . $orderId . ' declined',
                'The farmer could not accept this request. You can request other produce on the marketplace.',
                'order_status_' . $orderId . '_rejected',
                null,
                null,
                null,
                ['action_url' => 'market_connect.php']
            );
        }
    } catch (Throwable $notifyException) {
        error_log('Buyer order notification unavailable: ' . $notifyException->getMessage());
    }
} catch (Throwable $exception) {
    error_log('VAYUMA seller order update unavailable.');
    if ($transactionStarted) {
        try {
            $conn->rollback();
        } catch (Throwable $rollbackException) {
            error_log('VAYUMA seller order rollback unavailable.');
        }
    }
    $_SESSION['seller_order_notice'] = $exception instanceof DomainException
        ? $exception->getMessage()
        : 'The order could not be updated right now. Please try again.';
    $_SESSION['seller_order_notice_type'] = 'error';
}

header('Location: seller_orders.php');
exit;
