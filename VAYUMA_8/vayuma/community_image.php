<?php
/** Serve durable TiDB Community media and legacy first-party upload files. */

/**
 * A 16:9 SVG placeholder derived from the lost file's hash, so the same post always
 * gets the same tint (no flicker between loads) and the feed keeps its visual rhythm.
 * Returns null for anything that is not a recognised legacy community upload path.
 */
function vayuma_cm_media_ghost(string $rawPath): ?string
{
    $path = ltrim(str_replace('\\', '/', $rawPath), '/');
    if (!preg_match('#^uploads(?:/u)?/\d{4}/\d{2}/([a-f0-9]{40})\.(webp|jpg|jpeg|png)$#i', $path, $m)) {
        return null;
    }
    $seed = (string)$m[1];
    // Tints stay inside the product palette: deep green-charcoal grounds, soft accents.
    $palettes = [
        ['#0E1A14', '#1B3A2B', '#34D399'],
        ['#12181C', '#1F3A44', '#38BDF8'],
        ['#1A160F', '#3B2E17', '#F59E0B'],
        ['#141A11', '#2C3A1E', '#A3E635'],
        ['#171420', '#2E2745', '#C4B5FD'],
        ['#0F1A19', '#1D3A37', '#2DD4BF'],
    ];
    [$bg1, $bg2, $accent] = $palettes[hexdec(substr($seed, 0, 2)) % count($palettes)];
    $leafX = 300 + (hexdec(substr($seed, 2, 3)) % 300);
    $leafR = 90 + (hexdec(substr($seed, 5, 2)) % 70);
    $safe = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 800 450" width="800" height="450" role="img"'
        . ' aria-label="' . $safe('This photo is no longer stored on VAYUMA servers.') . '">'
        . '<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1">'
        . '<stop offset="0" stop-color="' . $bg1 . '"/><stop offset="1" stop-color="' . $bg2 . '"/>'
        . '</linearGradient></defs>'
        . '<rect width="800" height="450" fill="url(#g)"/>'
        . '<circle cx="' . $leafX . '" cy="200" r="' . $leafR . '" fill="' . $accent . '" opacity="0.12"/>'
        . '<g transform="translate(352,168)" fill="none" stroke="' . $accent . '" stroke-width="5"'
        . ' stroke-linecap="round" stroke-linejoin="round" opacity="0.75">'
        . '<path d="M48 96V40"/><path d="M48 62c0-22 14-38 36-42 2 24-12 42-36 42Z"/>'
        . '<path d="M48 74c0-18-12-32-30-36-2 20 10 36 30 36Z"/></g>'
        . '<text x="400" y="336" text-anchor="middle" font-family="ui-sans-serif, system-ui, sans-serif"'
        . ' font-size="26" fill="' . $accent . '" opacity="0.85">' . $safe('Photo no longer available') . '</text>'
        . '<text x="400" y="372" text-anchor="middle" font-family="ui-sans-serif, system-ui, sans-serif"'
        . ' font-size="18" fill="#8FA79A">' . $safe('This post was published before media moved to durable storage.') . '</text>'
        . '</svg>';
}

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
// 2026-12-22: the legacy uploads/ tree lived on Render's EPHEMERAL filesystem, so every
// pre-TiDB photo eventually vanished (404) and the card rendered as a broken image — the
// "my post fails to fetch the image completely" report. Serve a deterministic stand-in
// instead: same aspect, circle-derived tint, honest label. Never a 404 in the middle of
// someone's feed, and never a lie about what the photo showed.
if (!is_file($cmImgAbs) || !is_readable($cmImgAbs)) {
    $cmGhost = vayuma_cm_media_ghost((string)($_GET['f'] ?? ''));
    if ($cmGhost !== null) {
        header('Content-Type: image/svg+xml; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=86400, stale-while-revalidate=604800');
        echo $cmGhost;
        exit;
    }
    http_response_code(404); exit;
}
$cmImgExt = strtolower(pathinfo($cmImgAbs, PATHINFO_EXTENSION));
$cmImgType = $cmImgExt === 'png' ? 'image/png' : (($cmImgExt === 'jpg' || $cmImgExt === 'jpeg') ? 'image/jpeg' : 'image/webp');
header('Content-Type: ' . $cmImgType); header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *'); header('Access-Control-Allow-Methods: GET');
header('Cache-Control: public, max-age=31536000, immutable'); readfile($cmImgAbs);
