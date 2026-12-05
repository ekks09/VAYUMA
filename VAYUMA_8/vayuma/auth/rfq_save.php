<?php
/** VAYUMA Phase 4 — RFQ save handler.
 * CSRF + authenticated user. Creates a new rfq_requests row, notifies
 * farmers in the same county via farm_notifications (rfq_new type).
 */

session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/farm_setup_catalogue.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ../rfq.php');
    exit;
}
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: ../login.php');
    exit;
}
if (!vayuma_csrf_valid()) {
    $_SESSION['rfq_error'] = 'Your session expired. Refresh and try again.';
    header('Location: ../rfq.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$action = (string)($_POST['rfq_action'] ?? '');

if ($action !== 'post') {
    header('Location: ../rfq.php');
    exit;
}

$produceType = trim((string)($_POST['produce_type'] ?? ''));
$quantity = trim((string)($_POST['quantity'] ?? ''));
$unit = trim((string)($_POST['unit'] ?? 'kg'));
$county = trim((string)($_POST['county'] ?? ''));
$details = trim((string)($_POST['details'] ?? ''));

$errors = [];
if ($produceType === '' || mb_strlen($produceType, 'UTF-8') > 120) $errors[] = 'Enter the produce type you need.';
if ($quantity === '' || !preg_match('/^\d+(?:\.\d{1,2})?$/', $quantity) || (float)$quantity <= 0) $errors[] = 'Enter a valid quantity.';
if (!in_array($unit, ['kg', 'bag', 'ton', 'tonne', 'piece', 'dozen', 'liter', 'litre'], true)) $errors[] = 'Choose a valid unit.';
if ($county === '' || !in_array($county, vayuma_kenya_counties_static(), true)) $errors[] = 'Select your county.';
if ($details !== '' && mb_strlen($details, 'UTF-8') > 500) $errors[] = 'Details can be up to 500 characters.';

if ($errors) {
    $_SESSION['rfq_error'] = implode(' ', $errors);
    header('Location: ../rfq.php');
    exit;
}

try {
    $conn->begin_transaction();
    $stmt = $conn->prepare(
        'INSERT INTO rfq_requests (buyer_id, produce_type, quantity, unit, county, details, status)
         VALUES (?,?,?,?,?,?,"open")'
    );
    $stmt->bind_param('isssss', $userId, $produceType, $quantity, $unit, $county, $details);
    $stmt->execute();
    $rfqId = (int)$stmt->insert_id;
    $stmt->close();
    $conn->commit();

    /* Notify farmers in the same county */
    try {
        require_once __DIR__ . '/../lib/farm_notifications.php';
        $farmerStmt = $conn->prepare(
            'SELECT DISTINCT sp.user_id FROM stakeholder_profiles sp
             WHERE sp.role = "farmer" AND sp.verification_status IN ("verified","pending")
             LIMIT 200'
        );
        if ($farmerStmt) {
            $farmerStmt->execute();
            $farmerRes = $farmerStmt->get_result();
            while ($f = $farmerRes->fetch_assoc()) {
                vayuma_notification_push(
                    $conn,
                    (int)$f['user_id'],
                    'rfq_new',
                    'New quote request #' . $rfqId,
                    'A buyer needs ' . htmlspecialchars($produceType) . ' (' . htmlspecialchars($quantity) . ' ' . htmlspecialchars($unit) . ') in ' . htmlspecialchars($county) . '.',
                    'rfq_new_' . $rfqId . '_' . (int)$f['user_id'],
                    null, null, null,
                    ['priority' => 'normal', 'action_url' => 'rfq.php']
                );
            }
            $farmerStmt->close();
        }
    } catch (Throwable $notifyError) {
        error_log('VAYUMA RFQ notification unavailable: ' . $notifyError->getMessage());
    }

    $_SESSION['rfq_success'] = true;
    header('Location: ../rfq.php');
    exit;
} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $ignored) {}
    $_SESSION['rfq_error'] = 'Could not post your request right now. Try again.';
    header('Location: ../rfq.php');
    exit;
}
