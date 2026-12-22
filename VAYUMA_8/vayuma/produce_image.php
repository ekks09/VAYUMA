<?php
/**
 * VAYUMA — serve a marketplace produce photo stored in TiDB (2026-12-22).
 *
 * Why not a file path: the Control Room's produce photos must survive a Render free-tier
 * spin-down, and the host's disk does not survive one. The bytes live in produce_media
 * (the same driver Community media uses) and this route is the only way to read them.
 *
 * Public by design — a market listing is public content — but nothing is leaked:
 * only an integer id resolves, the sha256 stored with the row is re-checked before the
 * body leaves, and a listing that was removed stops serving its photo.
 */
require_once __DIR__ . '/config/db.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=604800, stale-while-revalidate=2592000');

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id < 1) { http_response_code(404); exit; }

try {
    $stmt = $conn->prepare('SELECT m.blob_bytes, m.mime, m.content_sha256, m.alt_text, l.status
        FROM produce_media m LEFT JOIN produce_listings l ON l.id = m.listing_id
        WHERE m.id = ? AND m.storage_driver = "tidb_blob" LIMIT 1');
    if (!$stmt) { http_response_code(503); exit; }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
} catch (Throwable $e) {
    error_log('VAYUMA produce media read failed: ' . $e->getMessage());
    http_response_code(503);
    exit;
}

$allowed = ['image/jpeg' => 'jpeg', 'image/png' => 'png', 'image/webp' => 'webp'];
$mime = (string)($row['mime'] ?? '');
$bytes = (string)($row['blob_bytes'] ?? '');
$removed = (($row['status'] ?? '') === 'removed');
if (!$row || $bytes === '' || !isset($allowed[$mime]) || $removed
    || ($row['content_sha256'] !== null && !hash_equals((string)$row['content_sha256'], hash('sha256', $bytes)))) {
    // A missing photo must never break a market card: 1×1 transparent pixels, cheap to cache.
    if ($removed) { http_response_code(410); exit; }
    header('Content-Type: image/png');
    echo base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    exit;
}

$etag = '"' . (string)($row['content_sha256'] ?: hash('sha256', $bytes)) . '"';
header('ETag: ' . $etag);
if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim((string)$_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
    http_response_code(304);
    exit;
}
header('Content-Type: ' . $mime);
header('Content-Length: ' . strlen($bytes));
if (($row['alt_text'] ?? '') !== '') {
    header('X-Image-Alt: ' . rawurlencode((string)$row['alt_text']));
}
echo $bytes;
