<?php
/** VAYUMA — command deck: 3-second quick activity log (GPS + field photo). */
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/api_response.php';

function fdj(string $key, string $msg = 'forbidden'): void { echo json_encode(['ok' => false, 'status' => 'error', 'message' => $msg, 'retryable' => true, 'error' => $msg]); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fdj('method', 'method');
if ((int)($_SESSION['user_id'] ?? 0) < 1 || ($_SESSION['logged_in'] ?? false) !== true) fdj('auth');
if (!vayuma_csrf_valid()) fdj('csrf');
$userId = (int)$_SESSION['user_id'];
$clientUuid = trim((string)($_POST['client_request_uuid'] ?? ''));
$idem = vayuma_idempotency_begin($conn, $clientUuid, 'fd_activity_quick', $userId);
if ($idem === 'duplicate') {
    echo json_encode(['ok' => true, 'status' => 'success', 'message' => 'Already saved earlier.', 'retryable' => false, 'duplicate' => true]);
    exit;
}
$farmId = (int)($_POST['farm_id'] ?? 0);
$cropId = (int)($_POST['crop_id'] ?? 0);
$type = mb_substr(trim((string)($_POST['activity_type'] ?? '')), 0, 60);
$note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255);
$priority = (string)($_POST['priority'] ?? 'normal');
if (!in_array($priority, ['high', 'normal', 'low'], true)) $priority = 'normal';
if ($type === '') fdj('type', 'activity type required');

require_once __DIR__ . '/../config/db.php';
if (!isset($conn) || !$conn) fdj('db', 'database unavailable');

// Ownership: farm must belong to the user (default: primary active farm).
if ($farmId < 1) {
    $st = $conn->prepare('SELECT id FROM farms WHERE user_id = ? AND status = "active" ORDER BY id LIMIT 1');
    $st->bind_param('i', $userId); $st->execute();
    $row = $st->get_result()->fetch_assoc(); $st->close();
    $farmId = (int)($row['id'] ?? 0);
} else {
    $st = $conn->prepare('SELECT id FROM farms WHERE id = ? AND user_id = ? LIMIT 1');
    $st->bind_param('ii', $farmId, $userId); $st->execute();
    if (!$st->get_result()->fetch_assoc()) { $st->close(); fdj('farm', 'farm not found'); }
    $st->close();
}
if ($farmId < 1) fdj('farm', 'no active farm');

// GPS (optional, decimal degrees).
$lat = is_numeric($_POST['gps_lat'] ?? null) ? round((float)$_POST['gps_lat'], 7) : null;
$lng = is_numeric($_POST['gps_lng'] ?? null) ? round((float)$_POST['gps_lng'], 7) : null;
if ($lat !== null && (abs($lat) > 90)) $lat = null;
if ($lng !== null && (abs($lng) > 180)) $lng = null;

// Field photo (optional): jpeg/png/webp, <= 5 MB, re-named server-side.
$photoPath = null;
if (!empty($_FILES['photo']['tmp_name']) && is_uploaded_file($_FILES['photo']['tmp_name'])) {
    if ($_FILES['photo']['size'] > 5 * 1024 * 1024) fdj('photo', 'photo too large (max 5 MB)');
    $mime = (function_exists('finfo_open') ? (finfo_open(FILEINFO_MIME_TYPE) ?: null) : null);
    $detected = $mime ? finfo_file($mime, $_FILES['photo']['tmp_name']) : (string)($_FILES['photo']['type'] ?? '');
    if ($mime) finfo_close($mime);
    $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extMap[$detected])) fdj('photo', 'photo must be a JPEG, PNG or WebP image');
    $dir = __DIR__ . '/../assets/uploads/field-photos';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $name = 'fp_' . $userId . '_' . bin2hex(random_bytes(8)) . '.' . $extMap[$detected];
    if (!@move_uploaded_file($_FILES['photo']['tmp_name'], $dir . '/' . $name)) fdj('photo', 'photo upload failed');
    $photoPath = 'assets/uploads/field-photos/' . $name;
}

// Crop must belong to the user's farm when given.
if ($cropId > 0) {
    $st = $conn->prepare('SELECT fc.id FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE fc.id = ? AND f.user_id = ? LIMIT 1');
    $st->bind_param('ii', $cropId, $userId); $st->execute();
    if (!$st->get_result()->fetch_assoc()) { $st->close(); $cropId = 0; }
    $st->close();
}

$st = $conn->prepare('INSERT INTO farm_activities (farm_id, user_id, activity_type, description, activity_date, gps_lat, gps_lng, photo_path, crop_id, priority, completed_at, client_request_uuid) VALUES (?,?,?,?,CURDATE(),?,?,?,?,?,NOW(),?)');
if (!$st) fdj('db', 'activity log unavailable');
$desc = $note !== '' ? $note : null;
$st->bind_param('iissddsiss', $farmId, $userId, $type, $desc, $lat, $lng, $photoPath, $cropId, $priority, $clientUuid);
$ok = false;
try { $ok = $st->execute(); } catch (Throwable $e) { $ok = false; }
$st->close();
if (!$ok) fdj('db', 'could not save activity');
echo json_encode(['ok' => true, 'status' => 'success', 'message' => 'Activity logged.', 'retryable' => false, 'gps' => $lat !== null && $lng !== null, 'photo' => $photoPath !== null, 'client_request_uuid' => $clientUuid]);
