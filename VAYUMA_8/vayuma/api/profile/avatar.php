<?php
/**
 * VAYUMA — Avatar upload endpoint (spec §1).
 *
 * POST multipart: csrf_token + avatar (JPEG/PNG/WebP, <= 5 MB).
 * Server-side: finfo_file() true-MIME validation (spoofed extensions and
 * executables rejected), GD square centre-crop to 400x400 JPEG, then the
 * environment storage adapter (STORAGE_DRIVER=s3|supabase|local_disk).
 * users.avatar_url is updated so the new photo replaces the initials on
 * the sidebar badge, profile page, directory cards and feed comments.
 * → JSON { ok, url } or { ok:false, error }.
 */
session_start();
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../lib/media_storage.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function vayuma_avatar_json(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    vayuma_avatar_json(405, ['ok' => false, 'error' => 'Method not allowed.']);
}
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    vayuma_avatar_json(401, ['ok' => false, 'error' => 'Please sign in again.']);
}
if (!vayuma_csrf_valid()) {
    vayuma_avatar_json(403, ['ok' => false, 'error' => 'Your session expired. Refresh the page and try again.']);
}

$userId = (int)$_SESSION['user_id'];

try {
    $validated = vayuma_media_validate_file($_FILES['avatar'] ?? []);
    $jpeg = vayuma_media_resize_avatar($validated['bytes']);
    $stored = vayuma_media_store($jpeg, 'avatars', $userId);

    $stmt = $conn->prepare('UPDATE users SET avatar_url = ? WHERE id = ?');
    if (!$stmt) {
        vayuma_media_delete($stored['driver'], $stored['key']);
        vayuma_avatar_json(500, ['ok' => false, 'error' => 'Photo storage is unavailable yet.']);
    }
    $stmt->bind_param('si', $stored['url'], $userId);
    $ok = $stmt->execute();
    $stmt->close();
    if (!$ok) {
        vayuma_media_delete($stored['driver'], $stored['key']);
        vayuma_avatar_json(500, ['ok' => false, 'error' => 'The photo could not be saved.']);
    }
    vayuma_avatar_json(200, ['ok' => true, 'url' => $stored['url'], 'driver' => $stored['driver']]);
} catch (InvalidArgumentException $e) {
    vayuma_avatar_json(422, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('VAYUMA avatar upload failed: ' . get_class($e) . ' ' . $e->getMessage());
    vayuma_avatar_json(500, ['ok' => false, 'error' => 'Photo upload is unavailable right now.']);
}
