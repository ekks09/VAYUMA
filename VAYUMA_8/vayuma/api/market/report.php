<?php
/** POST: report a listing (spec §14). Auto-hides at 3 open reports. */
session_start();
require_once __DIR__ . '/../../lib/market_api.php';
vayuma_mp_method('POST');
vayuma_mp_require_csrf();
$uid = vayuma_mp_require_user();
$input = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($input)) $input = $_POST;
$listingId = (int)($input['listing_id'] ?? 0);
$reason = mb_substr(trim((string)($input['reason'] ?? '')), 0, 60);
$details = mb_substr(trim((string)($input['details'] ?? '')), 0, 300);
$reasons = ['scam', 'wrong_price', 'prohibited', 'duplicate', 'inappropriate', 'other'];
if ($listingId < 1 || !in_array($reason, $reasons, true)) vayuma_mp_fail('validation', 'Choose a valid reason.', 422);
$stmt = $conn->prepare('INSERT INTO mp_reports (listing_id, reporter_id, reason, details) VALUES (?,?,?,?)');
$stmt->bind_param('iiss', $listingId, $uid, $reason, $details);
$stmt->execute();
$stmt->close();
$count = $conn->prepare("SELECT COUNT(*) AS n FROM mp_reports WHERE listing_id = ? AND status = 'open'");
$count->bind_param('i', $listingId);
$count->execute();
$n = (int)($count->get_result()->fetch_assoc()['n'] ?? 0);
$count->close();
$hidden = false;
if ($n >= 3) {
    // Auto-hide until reviewed (spec §14).
    $hide = $conn->prepare("UPDATE produce_listings SET status = 'removed' WHERE id = ? AND status = 'available'");
    $hide->bind_param('i', $listingId);
    $hide->execute();
    $hidden = $hide->affected_rows === 1;
    $hide->close();
}
vayuma_mp_json(true, ['reported' => true, 'auto_hidden' => $hidden]);
