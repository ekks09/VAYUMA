<?php
/** VAYUMA Phase 4 — RFQ respond handler.
 * Farmer posts a quote (price + quantity + note) for a specific RFQ.
 * CSRF + authenticated farmer. Stores in rfq_responses table.
 */

session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ../rfq.php');
    exit;
}
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: ../login.php');
    exit;
}
if (strtolower(trim($_SESSION['role'] ?? '')) !== 'farmer') {
    header('Location: ../dashboard.php');
    exit;
}
if (!vayuma_csrf_valid()) {
    $_SESSION['rfq_error'] = 'Your session expired. Refresh and try again.';
    header('Location: ../rfq.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$rfqId = filter_var($_POST['rfq_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$rfqId = ($rfqId === false || $rfqId === null) ? null : $rfqId;
if ($rfqId === null) {
    $_SESSION['rfq_error'] = 'Invalid quote request.';
    header('Location: ../rfq.php');
    exit;
}

$quotedPrice = filter_var($_POST['quoted_price'] ?? null, FILTER_VALIDATE_FLOAT, ['options' => ['min_range' => 0.01]]);
$quotedPrice = ($quotedPrice === false) ? null : $quotedPrice;
$quotedQuantity = trim((string)($_POST['quoted_quantity'] ?? ''));
$note = trim((string)($_POST['note'] ?? ''));

if ($quotedPrice === null) {
    $_SESSION['rfq_error'] = 'Enter a valid quoted price.';
    header('Location: ../rfq.php');
    exit;
}
if ($quotedQuantity === '' || !preg_match('/^\d+(?:\.\d{1,2})?$/', $quotedQuantity) || (float)$quotedQuantity <= 0) {
    $_SESSION['rfq_error'] = 'Enter a valid quoted quantity.';
    header('Location: ../rfq.php');
    exit;
}
if ($note !== '' && mb_strlen($note, 'UTF-8') > 500) {
    $_SESSION['rfq_error'] = 'Note can be up to 500 characters.';
    header('Location: ../rfq.php');
    exit;
}

try {
    $conn->begin_transaction();
    /* Verify RFQ exists and is open */
    $stmt = $conn->prepare('SELECT id, buyer_id, status FROM rfq_requests WHERE id=? LIMIT 1 FOR UPDATE');
    $stmt->bind_param('i', $rfqId);
    $stmt->execute();
    $rfq = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$rfq) {
        throw new Exception('Quote request not found.');
    }
    if ((string)$rfq['status'] !== 'open') {
        throw new Exception('This quote request is no longer open.');
    }
    /* Prevent duplicate response from same farmer */
    $dup = $conn->prepare('SELECT COUNT(*) AS n FROM rfq_responses WHERE rfq_id=? AND farmer_id=?');
    $dup->bind_param('ii', $rfqId, $userId);
    $dup->execute();
    $dupRow = $dup->get_result()->fetch_assoc();
    $dup->close();
    if ((int)($dupRow['n'] ?? 0) > 0) {
        throw new Exception('You have already responded to this request.');
    }
    $stmt = $conn->prepare(
        'INSERT INTO rfq_responses (rfq_id, farmer_id, quoted_price, quoted_quantity, note, status)
         VALUES (?,?,?,?,?,"pending")'
    );
    $stmt->bind_param('iidss', $rfqId, $userId, $quotedPrice, $quotedQuantity, $note);
    $stmt->execute();
    $stmt->close();
    $conn->commit();
    $_SESSION['rfq_success'] = true;
    header('Location: ../rfq.php');
    exit;
} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $ignored) {}
    $_SESSION['rfq_error'] = $e instanceof Exception ? $e->getMessage() : 'Could not submit your quote. Try again.';
    header('Location: ../rfq.php');
    exit;
}
