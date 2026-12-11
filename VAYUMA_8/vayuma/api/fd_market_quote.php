<?php
/** VAYUMA — in-app buyer quote flow: Request Quote -> Accept / Counter /
 *  Decline / Withdraw. No SMS, no external payment redirects. */
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/api_response.php';

function fdj(string $msg = 'forbidden'): void { echo json_encode(['ok' => false, 'status' => 'error', 'message' => $msg, 'retryable' => true, 'error' => $msg]); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fdj('method');
if ((int)($_SESSION['user_id'] ?? 0) < 1 || ($_SESSION['logged_in'] ?? false) !== true) fdj('auth');
if (!vayuma_csrf_valid()) fdj('csrf');
$userId = (int)$_SESSION['user_id'];
$action = (string)($_POST['action'] ?? '');

require_once __DIR__ . '/../config/db.php';
if (!isset($conn) || !$conn) fdj('database unavailable');

if ($action === 'request') {
    $listingId = (int)($_POST['listing_id'] ?? 0);
    $price = is_numeric($_POST['quote_price'] ?? null) ? (float)$_POST['quote_price'] : 0.0;
    $qty = is_numeric($_POST['quantity'] ?? null) ? (float)$_POST['quantity'] : null;
    $message = mb_substr(trim((string)($_POST['message'] ?? '')), 0, 255);
    if ($listingId < 1 || $price <= 0) fdj('listing and price required');
    $st = $conn->prepare('SELECT id, farmer_id FROM produce_listings WHERE id = ? AND status = "available" LIMIT 1');
    if (!$st) fdj('marketplace unavailable');
    $st->bind_param('i', $listingId); $st->execute();
    $listing = $st->get_result()->fetch_assoc(); $st->close();
    if (!$listing) fdj('listing not found');
    if ((int)$listing['farmer_id'] === $userId) fdj('this is your own listing');
    $sellerId = (int)$listing['farmer_id'];
    $st = $conn->prepare('INSERT INTO market_quotes (listing_id, buyer_user_id, seller_user_id, quantity, quote_price, message) VALUES (?,?,?,?,?,?)');
    if (!$st) fdj('quotes unavailable');
    $msgOrNull = $message !== '' ? $message : null;
    $st->bind_param('iiidds', $listingId, $userId, $sellerId, $qty, $price, $msgOrNull);
    $ok = false; try { $ok = $st->execute(); } catch (Throwable $e) { $ok = false; }
    $st->close();
    if (!$ok) fdj('could not send quote');
    echo json_encode(['ok' => true]);
    exit;
}

$quoteId = (int)($_POST['quote_id'] ?? 0);
if ($quoteId < 1) fdj('quote required');

// Ownership gate: buyer may withdraw; seller may accept / counter / decline.
$st = $conn->prepare('SELECT id, buyer_user_id, seller_user_id, status FROM market_quotes WHERE id = ? LIMIT 1');
if (!$st) fdj('quotes unavailable');
$st->bind_param('i', $quoteId); $st->execute();
$quote = $st->get_result()->fetch_assoc(); $st->close();
if (!$quote) fdj('quote not found');

if ($action === 'withdraw') {
    if ((int)$quote['buyer_user_id'] !== $userId) fdj('not your quote');
    if ((string)$quote['status'] !== 'pending') fdj('quote already handled');
    $st = $conn->prepare('UPDATE market_quotes SET status = "withdrawn", responded_at = NOW() WHERE id = ?');
} elseif ($action === 'accept') {
    if ((int)$quote['seller_user_id'] !== $userId) fdj('not your listing');
    if (!in_array((string)$quote['status'], ['pending', 'countered'], true)) fdj('quote already handled');
    $st = $conn->prepare('UPDATE market_quotes SET status = "accepted", responded_at = NOW() WHERE id = ?');
} elseif ($action === 'decline') {
    if ((int)$quote['seller_user_id'] !== $userId) fdj('not your listing');
    if (!in_array((string)$quote['status'], ['pending', 'countered'], true)) fdj('quote already handled');
    $st = $conn->prepare('UPDATE market_quotes SET status = "declined", responded_at = NOW() WHERE id = ?');
} elseif ($action === 'counter') {
    if ((int)$quote['seller_user_id'] !== $userId) fdj('not your listing');
    if (!in_array((string)$quote['status'], ['pending', 'countered'], true)) fdj('quote already handled');
    $counter = is_numeric($_POST['counter_price'] ?? null) ? (float)$_POST['counter_price'] : 0.0;
    if ($counter <= 0) fdj('counter price required');
    $st = $conn->prepare('UPDATE market_quotes SET status = "countered", counter_price = ?, responded_at = NOW() WHERE id = ?');
    if ($st) $st->bind_param('di', $counter, $quoteId);
} else {
    fdj('unknown action');
}
if (!$st) fdj('quotes unavailable');
if ($action !== 'counter') $st->bind_param('i', $quoteId);
$ok = false; try { $ok = $st->execute(); } catch (Throwable $e) { $ok = false; }
$st->close();
if (!$ok) fdj('could not update quote');
$extra = [];
if ($action === 'accept') {
    /* Trade settle: move the accepted quantity out of the listing and tell
       the buyer in-app (never SMS). Non-fatal on old schemas. */
    try {
        $qty = is_numeric($_POST['quantity'] ?? null) ? (float)$_POST['quantity'] : (float)($quote['quantity'] ?? 0);
        $lrow = null;
        $lId = (int)($quote['listing_id'] ?? 0);
        $lst = $conn->prepare('SELECT quantity, unit, produce_name FROM produce_listings WHERE id = ?');
        if ($lst) { $lst->bind_param('i', $lId); $lst->execute(); $lrow = $lst->get_result()->fetch_assoc(); $lst->close(); }
        if ($lrow) {
            $remaining = (float)$lrow['quantity'] - ($qty > 0 ? $qty : (float)$lrow['quantity']);
            if ($remaining <= 0) {
                $u = $conn->prepare('UPDATE produce_listings SET quantity = 0, status = "sold" WHERE id = ?');
                if ($u) { $u->bind_param('i', $lId); $u->execute(); $u->close(); }
            } else {
                $u = $conn->prepare('UPDATE produce_listings SET quantity = ?, status = "reserved" WHERE id = ?');
                if ($u) { $u->bind_param('di', $remaining, $lId); $u->execute(); $u->close(); }
            }
        }
        require_once __DIR__ . '/../lib/farm_notifications.php';
        vayuma_notification_push(
            $conn, (int)$quote['buyer_user_id'], 'market_quote',
            'Your quote was accepted',
            'The seller accepted your offer on listing #' . (int)$quote['id'] . '. Arrange pickup or delivery in the marketplace.',
            'quote_' . (int)$quote['id'] . '_accepted'
        );
        try {
            $u = $conn->prepare('UPDATE farm_notifications SET action_url = ? WHERE dedupe_key = ?');
            if ($u) { $url = 'market_connect.php#request-produce'; $dk = 'quote_' . (int)$quote['id'] . '_accepted'; $u->bind_param('ss', $url, $dk); $u->execute(); $u->close(); }
        } catch (Throwable $ignored) {}
    } catch (Throwable $settleError) {
        error_log('VAYUMA quote settle skipped: ' . $settleError->getMessage());
    }
}
echo json_encode(['ok' => true, 'status' => 'success', 'message' => 'Quote updated.', 'retryable' => false] + $extra);
