<?php
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}

function vayuma_fail_order_request(string $message, ?int $listingId = null): void
{
    $_SESSION['order_error'] = $message;
    header('Location: ' . ($listingId ? 'produce_details.php?id=' . $listingId : 'market_connect.php'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: market_connect.php');
    exit;
}

$buyerId = (int)$_SESSION['user_id'];
$role = strtolower(trim((string)($_SESSION['role'] ?? '')));
$allowedRoles = ['buyer', 'farmer', 'consumer', 'cooperative', 'manufacturer', 'retailer', 'agribusiness', 'input_supplier'];
if (!in_array($role, $allowedRoles, true)) {
    vayuma_fail_order_request('Your account is not allowed to place produce requests.');
}

$listingId = filter_var($_POST['produce_listing_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$listingId = ($listingId === false || $listingId === null) ? null : $listingId;
if (!vayuma_csrf_valid()) {
    vayuma_fail_order_request('Your session expired. Refresh the listing and try again.', $listingId);
}

$quantityInput = $_POST['quantity'] ?? '';
if (!is_string($quantityInput) || !preg_match('/^\d+(?:\.\d{1,2})?$/', $quantityInput) || (float)$quantityInput <= 0) {
    vayuma_fail_order_request('Enter a quantity greater than zero with no more than two decimal places.', $listingId);
}
if ($listingId === null) {
    vayuma_fail_order_request('Choose a valid produce listing.');
}

$quantity = (float)$quantityInput;
$transactionStarted = false;
try {
    $conn->begin_transaction();
    $transactionStarted = true;
    $stmt = $conn->prepare(
        'SELECT id,farmer_id,quantity,unit,price_per_unit,status
         FROM produce_listings WHERE id=? LIMIT 1 FOR UPDATE'
    );
    $stmt->bind_param('i', $listingId);
    $stmt->execute();
    $listing = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$listing) {
        throw new DomainException('Produce listing not found.');
    }
    if ((int)$listing['farmer_id'] === $buyerId) {
        throw new DomainException('You cannot purchase your own listing.');
    }
    if ($listing['status'] !== 'available') {
        throw new DomainException('This produce is no longer available.');
    }
    if ($quantity > (float)$listing['quantity']) {
        throw new DomainException('Requested quantity is greater than the available quantity.');
    }

    /* Step 5C: concurrency-safe demand control. The listing row is locked
       (FOR UPDATE) so simultaneous requests serialise here:
       1. one open request per buyer per listing;
       2. pending requests from ALL buyers combined may never exceed the
          available quantity — two buyers cannot both claim the last stock. */
    $dupStmt = $conn->prepare("SELECT COUNT(*) AS n FROM orders WHERE produce_listing_id = ? AND buyer_id = ? AND status = 'pending'");
    $dupStmt->bind_param('ii', $listingId, $buyerId);
    $dupStmt->execute();
    $dupRow = $dupStmt->get_result()->fetch_assoc();
    $dupStmt->close();
    if ((int)($dupRow['n'] ?? 0) > 0) {
        throw new DomainException('You already have a pending request for this produce. Wait for the farmer to respond or cancel it from My Orders first.');
    }

    $sumStmt = $conn->prepare("SELECT COALESCE(SUM(quantity),0) AS pending_total FROM orders WHERE produce_listing_id = ? AND status = 'pending'");
    $sumStmt->bind_param('i', $listingId);
    $sumStmt->execute();
    $sumRow = $sumStmt->get_result()->fetch_assoc();
    $sumStmt->close();
    if (((float)($sumRow['pending_total'] ?? 0)) + $quantity > (float)$listing['quantity'] + 0.000001) {
        throw new DomainException('Most of this produce is already covered by pending requests. Try a smaller quantity or check back later.');
    }

    $total = $quantity * (float)$listing['price_per_unit'];
    $status = 'pending';
    $stmt = $conn->prepare(
        'INSERT INTO orders
            (produce_listing_id,buyer_id,seller_id,quantity,unit,price_per_unit,total_amount,status)
         VALUES (?,?,?,?,?,?,?,?)'
    );
    $stmt->bind_param(
        'iiidsdds',
        $listingId,
        $buyerId,
        $listing['farmer_id'],
        $quantity,
        $listing['unit'],
        $listing['price_per_unit'],
        $total,
        $status
    );
    $stmt->execute();
    $orderId = (int)$stmt->insert_id;
    $stmt->close();
    $farmerId = (int)$listing['farmer_id'];
    $conn->commit();
    $transactionStarted = false;
    require_once __DIR__ . '/lib/ai/events.php';
    vayuma_ai_event_publish($conn, 'order_requested', $buyerId, 'orders', $orderId, ['listing_id' => $listingId]);
} catch (Throwable $exception) {
    error_log('VAYUMA produce order request unavailable.');
    if ($transactionStarted) {
        try {
            $conn->rollback();
        } catch (Throwable $rollbackException) {
            error_log('VAYUMA produce order rollback unavailable.');
        }
    }
    $message = $exception instanceof DomainException
        ? $exception->getMessage()
        : 'Your produce request could not be submitted right now. Please try again.';
    vayuma_fail_order_request($message, $listingId);
}

// In-app notice for the seller (amber in the header bell). Never blocks the order.
try {
    require_once __DIR__ . '/lib/farm_notifications.php';
    vayuma_notification_push(
        $conn,
        $farmerId,
        'order_new',
        'New produce request #' . $orderId,
        'A buyer requested your produce. Review it and accept or decline in Produce Requests.',
        'order_new_' . $orderId,
        null,
        null,
        null,
        ['priority' => 'high', 'action_url' => 'seller_orders.php']
    );
} catch (Throwable $notifyException) {
    error_log('Seller order notification unavailable: ' . get_class($notifyException));
}

if (is_file(__DIR__ . '/lib/VayumaSms.php')) {
    require_once __DIR__ . '/lib/VayumaSms.php';
    try {
        (new VayumaSms($conn))->sendToUser(
            $farmerId,
            'VAYUMA: You have a new produce order (#' . $orderId . '). Log in to review it.',
            'order_created'
        );
    } catch (Throwable $exception) {
        error_log('Order SMS notification failed: ' . $exception->getMessage());
    }
}

$_SESSION['order_created'] = true;
header('Location: my_orders.php');
exit;
