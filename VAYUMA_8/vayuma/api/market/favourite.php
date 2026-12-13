<?php
/** POST: toggle favourite on a listing (saved_items table). */
session_start();
require_once __DIR__ . '/../../lib/market_api.php';
vayuma_mp_method('POST');
vayuma_mp_require_csrf();
$uid = vayuma_mp_require_user();
$input = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($input)) $input = $_POST;
$listingId = (int)($input['listing_id'] ?? 0);
if ($listingId < 1) vayuma_mp_fail('validation', 'Missing listing.', 422);
$check = $conn->prepare("SELECT id FROM produce_listings WHERE id = ? AND status != 'removed' LIMIT 1");
$check->bind_param('i', $listingId);
$check->execute();
if (!$check->get_result()->fetch_assoc()) { $check->close(); vayuma_mp_fail('not_found', 'Listing not found.', 404); }
$check->close();
$stmt = $conn->prepare('SELECT id FROM saved_items WHERE user_id = ? AND produce_listing_id = ? LIMIT 1');
$stmt->bind_param('ii', $uid, $listingId);
$stmt->execute();
$existing = $stmt->get_result()->fetch_assoc();
$stmt->close();
if ($existing) {
    $del = $conn->prepare('DELETE FROM saved_items WHERE user_id = ? AND produce_listing_id = ?');
    $del->bind_param('ii', $uid, $listingId);
    $del->execute();
    $del->close();
    vayuma_mp_json(true, ['favourite' => false]);
}
$ins = $conn->prepare('INSERT IGNORE INTO saved_items (user_id, produce_listing_id) VALUES (?,?)');
$ins->bind_param('ii', $uid, $listingId);
$ins->execute();
$ins->close();
vayuma_mp_json(true, ['favourite' => true]);
