<?php
/**
 * VAYUMA — AI chat image upload (Phase 7 hardening+).
 * Stores a farmer's crop photo for vision-assisted advice. CSRF + session
 * gated; images validated by content (not extension); 5 MB cap; random
 * storage names; the upload row is user-scoped and single-use tracked by
 * the chat API. No other file types are accepted, ever.
 */
session_start();
header('Cache-Control: no-store');
require_once __DIR__ . '/config/db.php';

function upload_respond(int $status, array $data): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    upload_respond(401, ['success' => false, 'error' => 'Please sign in first.']);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    upload_respond(405, ['success' => false, 'error' => 'Only POST is allowed.']);
}
$token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
if ($token === '' || empty($_SESSION['vayuma_csrf_token']) || !hash_equals($_SESSION['vayuma_csrf_token'], $token)) {
    upload_respond(403, ['success' => false, 'error' => 'Your session expired. Refresh and try again.']);
}

if (!isset($_FILES['image']) || !is_array($_FILES['image']) || ($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    upload_respond(400, ['success' => false, 'error' => 'Choose a photo to attach.']);
}
$file = $_FILES['image'];
if ((int)$file['size'] < 1 || (int)$file['size'] > 5 * 1024 * 1024) {
    upload_respond(400, ['success' => false, 'error' => 'Photos must be between 1 byte and 5 MB.']);
}
$mimeMap = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
];
$detected = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
if ($detected === false || !isset($mimeMap[$detected])) {
    upload_respond(400, ['success' => false, 'error' => 'Only JPEG, PNG or WebP images are supported.']);
}
$dimensions = getimagesize($file['tmp_name']);
if ($dimensions === false) {
    upload_respond(400, ['success' => false, 'error' => 'That file is not a readable image.']);
}

$userId = (int)$_SESSION['user_id'];
$attachmentId = bin2hex(random_bytes(16));
$extension = $mimeMap[$detected];
$storedName = 'ai_' . $attachmentId . '.' . $extension;
$directory = __DIR__ . '/uploads/ai';
if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
    error_log('AI upload directory unavailable: ' . $directory);
    upload_respond(503, ['success' => false, 'error' => 'Uploads are temporarily unavailable. Please try again.']);
}
$target = $directory . '/' . $storedName;
if (!move_uploaded_file($file['tmp_name'], $target)) {
    error_log('AI upload move failed for user ' . $userId);
    upload_respond(503, ['success' => false, 'error' => 'The photo could not be saved. Please try again.']);
}
chmod($target, 0644);

try {
    $stmt = $conn->prepare('INSERT INTO ai_chat_uploads (attachment_id, user_id, stored_name, mime_type, size_bytes, width_px, height_px) VALUES (?,?,?,?,?,?,?)');
    if (!$stmt) throw new RuntimeException('prepare failed');
    $width = (int)$dimensions[0];
    $height = (int)$dimensions[1];
    $size = (int)$file['size'];
    $stmt->bind_param('sissiii', $attachmentId, $userId, $storedName, $detected, $size, $width, $height);
    $stmt->execute();
    $stmt->close();
} catch (Throwable $e) {
    error_log('AI upload storage unavailable: ' . $e->getMessage());
    unlink($target); // never keep an untracked file
    upload_respond(503, ['success' => false, 'error' => 'Uploads are not available yet — the AI uploads migration has not been applied on this server.']);
}
upload_respond(200, ['success' => true, 'attachment_id' => $attachmentId]);
