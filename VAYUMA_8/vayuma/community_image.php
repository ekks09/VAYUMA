<?php
/** Serve durable TiDB Community media and legacy first-party upload files. */
if (isset($_GET['id'])) {
    session_start();
    require_once __DIR__ . '/config/db.php';
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=86400');
    if (($_SESSION['logged_in'] ?? false) !== true || (int)($_SESSION['user_id'] ?? 0) < 1) { http_response_code(401); exit; }
    $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
    if (!$id || $id < 1) { http_response_code(404); exit; }
    $stmt = $conn->prepare("SELECT m.blob_bytes,m.mime,m.content_sha256,p.status,cp.user_id FROM community_post_media m JOIN community_posts p ON p.id=m.post_id JOIN community_profiles cp ON cp.id=p.author_id WHERE m.id=? AND m.storage_driver='tidb_blob' LIMIT 1");
    if (!$stmt) { http_response_code(503); exit; }
    $stmt->bind_param('i', $id); $stmt->execute(); $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
    if (!$row || ($row['status'] !== 'published' && (int)$row['user_id'] !== (int)$_SESSION['user_id'])) { http_response_code(404); exit; }
    $allowed = ['image/jpeg','image/png','image/webp']; $mime = (string)$row['mime']; $bytes = (string)$row['blob_bytes'];
    if (!in_array($mime, $allowed, true) || $bytes === ''
        || ($row['content_sha256'] !== null
            && (!is_string($row['content_sha256'])
                || !hash_equals((string)$row['content_sha256'], hash('sha256', $bytes))))) {
        http_response_code(404); exit;
    }
    $etag = '"' . (string)($row['content_sha256'] ?: hash('sha256', $bytes)) . '"';
    header('ETag: ' . $etag);
    header('Content-Type: ' . $mime); header('Content-Length: ' . strlen($bytes));
    if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim((string)$_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
        http_response_code(304); header_remove('Content-Length'); exit;
    }
    echo $bytes; exit;
}
// Existing legacy static-upload fallback remains supported while old records are migrated.
$cmImgPath = ltrim((string)($_GET['f'] ?? ''), '/');
$cmImgPath = preg_replace('#\\.\\./#', '', $cmImgPath);
if (!preg_match('#^uploads(?:/u)?/\\d{4}/\\d{2}/[a-f0-9]{40}\\.(webp|jpg|jpeg|png)$#i', $cmImgPath)) { http_response_code(404); exit; }
$cmImgAbs = __DIR__ . '/' . $cmImgPath;
if (!is_file($cmImgAbs) || !is_readable($cmImgAbs)) { http_response_code(404); exit; }
$cmImgExt = strtolower(pathinfo($cmImgAbs, PATHINFO_EXTENSION));
$cmImgType = $cmImgExt === 'png' ? 'image/png' : (($cmImgExt === 'jpg' || $cmImgExt === 'jpeg') ? 'image/jpeg' : 'image/webp');
header('Content-Type: ' . $cmImgType); header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *'); header('Access-Control-Allow-Methods: GET');
header('Cache-Control: public, max-age=31536000, immutable'); readfile($cmImgAbs);
