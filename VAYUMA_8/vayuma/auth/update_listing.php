<?php
/**
 * VAYUMA — Listing management (Step 5C).
 * Owner-only actions on one produce listing:
 *   update   — change quantity and/or price (server-validated, integers/decimals only)
 *   pause    — available -> paused (stays visible to the owner, leaves the marketplace)
 *   activate — paused -> available (only with a positive quantity)
 * Ownership is enforced in SQL (farmer_id = ?); CSRF and POST-only; single-row
 * writes are wrapped in a transaction with safe, logged failure paths.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true || strtolower(trim((string)($_SESSION['role'] ?? ''))) !== 'farmer') {
    header('Location: ../login.php');
    exit;
}

function vayuma_listing_fail(string $message): void
{
    $_SESSION['produce_listing_notice'] = $message;
    header('Location: ../my_produce.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !vayuma_csrf_valid()) {
    vayuma_listing_fail('Your session expired. Refresh My Produce and try again.');
}

$farmerId = (int)$_SESSION['user_id'];
$listingId = filter_var($_POST['listing_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$action = $_POST['action'] ?? '';
if ($listingId === false || $listingId === null || !is_string($action) || !in_array($action, ['update', 'pause', 'activate'], true)) {
    vayuma_listing_fail('Choose a valid listing management action.');
}

$transactionStarted = false;
try {
    $conn->begin_transaction();
    $transactionStarted = true;

    $stmt = $conn->prepare('SELECT id, quantity, unit, price_per_unit, status FROM produce_listings WHERE id = ? AND farmer_id = ? LIMIT 1 FOR UPDATE');
    $stmt->bind_param('ii', $listingId, $farmerId);
    $stmt->execute();
    $listing = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$listing) {
        throw new DomainException('That listing was not found on your account.');
    }

    if ($action === 'pause') {
        if ($listing['status'] !== 'available') {
            throw new DomainException('Only available listings can be paused.');
        }
        $stmt = $conn->prepare("UPDATE produce_listings SET status = 'paused' WHERE id = ? AND farmer_id = ? AND status = 'available'");
        $stmt->bind_param('ii', $listingId, $farmerId);
        $stmt->execute();
        $ok = $stmt->affected_rows === 1;
        $stmt->close();
        if (!$ok) throw new DomainException('The listing could not be paused. It may have changed — refresh and try again.');
        require_once __DIR__ . '/../lib/ai/events.php';
        vayuma_ai_event_publish($conn, 'listing_paused', $farmerId, 'produce_listing', $listingId, []);
        $notice = 'Listing paused. It is hidden from the marketplace until you reactivate it.';
    } elseif ($action === 'activate') {
        if ($listing['status'] !== 'paused') {
            throw new DomainException('Only paused listings can be reactivated.');
        }
        if ((float)$listing['quantity'] <= 0) {
            throw new DomainException('Update the quantity first — a listing cannot return to the marketplace with zero quantity.');
        }
        $stmt = $conn->prepare("UPDATE produce_listings SET status = 'available' WHERE id = ? AND farmer_id = ? AND status = 'paused' AND quantity > 0");
        $stmt->bind_param('ii', $listingId, $farmerId);
        $stmt->execute();
        $ok = $stmt->affected_rows === 1;
        $stmt->close();
        if (!$ok) throw new DomainException('The listing could not be reactivated. Refresh and try again.');
        require_once __DIR__ . '/../lib/ai/events.php';
        vayuma_ai_event_publish($conn, 'listing_reactivated', $farmerId, 'produce_listing', $listingId, []);
        $notice = 'Listing is live on the marketplace again.';
    } else {
        // update: quantity and/or price. Both optional in the form, but at least one must be present.
        $quantityInput = $_POST['quantity'] ?? '';
        $priceInput = $_POST['price_per_unit'] ?? '';
        $hasQuantity = is_string($quantityInput) && $quantityInput !== '';
        $hasPrice = is_string($priceInput) && $priceInput !== '';
        if (!$hasQuantity && !$hasPrice) {
            throw new DomainException('Enter a new quantity, a new price, or both.');
        }
        if ($hasQuantity && (!preg_match('/^\d+(?:\.\d{1,2})?$/', $quantityInput))) {
            throw new DomainException('Quantity must be a number with up to two decimal places.');
        }
        if ($hasPrice && (!preg_match('/^\d+(?:\.\d{1,2})?$/', $priceInput) || (float)$priceInput <= 0)) {
            throw new DomainException('Price must be greater than zero with up to two decimal places.');
        }
        if ($hasQuantity && (float)$quantityInput < 0) {
            throw new DomainException('Quantity cannot be negative.');
        }
        $sets = [];
        $bindTypes = '';
        $bindValues = [];
        if ($hasQuantity) {
            $sets[] = 'quantity = ?';
            $bindTypes .= 'd';
            $bindValues[] = (float)$quantityInput;
        }
        if ($hasPrice) {
            $sets[] = 'price_per_unit = ?';
            $bindTypes .= 'd';
            $bindValues[] = (float)$priceInput;
        }
        $sql = 'UPDATE produce_listings SET ' . implode(', ', $sets) . ' WHERE id = ? AND farmer_id = ?';
        $bindTypes .= 'ii';
        $bindValues[] = $listingId;
        $bindValues[] = $farmerId;
        $stmt = $conn->prepare($sql);
        $stmt->bind_param($bindTypes, ...$bindValues);
        $stmt->execute();
        $ok = $stmt->affected_rows === 1;
        $stmt->close();
        if (!$ok) throw new DomainException('The listing could not be updated. Refresh and try again.');
        $notice = 'Listing updated.';
    }

    $conn->commit();
    $transactionStarted = false;
    $_SESSION['produce_listing_notice'] = $notice;
} catch (Throwable $exception) {
    error_log('VAYUMA listing management action unavailable: ' . $exception->getMessage());
    if ($transactionStarted) {
        try {
            $conn->rollback();
        } catch (Throwable $rollbackException) {
            error_log('VAYUMA listing management rollback unavailable.');
        }
    }
    $_SESSION['produce_listing_notice'] = $exception instanceof DomainException
        ? $exception->getMessage()
        : 'The listing could not be updated right now. Please try again.';
}

header('Location: ../my_produce.php');
exit;
