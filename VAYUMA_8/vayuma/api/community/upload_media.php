<?php
/**
 * VAYUMA — Community post media upload (spec §1/§3.2).
 *
 * POST multipart: csrf_token + media (JPEG/PNG/WebP, <= 5 MB).
 * Requires a completed account setup (same gate as posting). The photo is
 * MIME-validated with finfo_file(), resized to max 1280px, stored via the
 * STORAGE_DRIVER adapter, and registered in community_post_media with
 * post_id NULL; publishing the post links up to 3 media rows to it.
 * → JSON { ok, id, url, width, height } or { ok:false, error }.
 */
session_start();
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../lib/media_storage.php';
require_once __DIR__ . '/../../lib/value_chain_community.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function vayuma_upload_json(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    vayuma_upload_json(405, ['ok' => false, 'error' => 'Method not allowed.']);
}
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    vayuma_upload_json(401, ['ok' => false, 'error' => 'Please sign in again.']);
}
if (!vayuma_csrf_valid()) {
    vayuma_upload_json(403, ['ok' => false, 'error' => 'Your session expired. Refresh the page and try again.']);
}

$userId = (int)$_SESSION['user_id'];
if (!vayuma_vc_setup_complete($conn, $userId)) {
    vayuma_upload_json(403, ['ok' => false, 'error' => 'setup_incomplete']);
}

try {
    $validated = vayuma_media_validate_file($_FILES['media'] ?? []);
    $resized = vayuma_media_resize_feed($validated['bytes']);
    $stored = vayuma_media_store($resized['bytes'], 'community', $userId);

    $stmt = $conn->prepare('INSERT INTO community_post_media (user_id, storage_driver, storage_key, url, mime, width, height, file_size) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    if (!$stmt) {
        vayuma_media_delete($stored['driver'], $stored['key']);
        vayuma_upload_json(500, ['ok' => false, 'error' => 'Photo uploads are unavailable yet.']);
    }
    $mime = 'image/jpeg';
    $size = strlen($resized['bytes']);
    $stmt->bind_param('issssiii', $userId, $stored['driver'], $stored['key'], $stored['url'], $mime, $resized['width'], $resized['height'], $size);
    $ok = $stmt->execute();
    $mediaId = $ok ? (int)$conn->insert_id : 0;
    $stmt->close();
    if (!$ok || $mediaId < 1) {
        vayuma_media_delete($stored['driver'], $stored['key']);
        vayuma_upload_json(500, ['ok' => false, 'error' => 'The photo could not be saved.']);
    }
    vayuma_upload_json(200, [
        'ok' => true, 'id' => $mediaId, 'url' => $stored['url'],
        'width' => $resized['width'], 'height' => $resized['height'],
    ]);
} catch (InvalidArgumentException $e) {
    vayuma_upload_json(422, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('VAYUMA community media upload failed: ' . get_class($e) . ' ' . $e->getMessage());
    vayuma_upload_json(500, ['ok' => false, 'error' => 'Photo upload is unavailable right now.']);
}
