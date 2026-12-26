<?php
/**
 * VAYUMA — store feed pagination (AJAX).
 *
 * GET ?q=&category_id=&sort=&location=&min_price=&max_price=&offset=N
 *   -> JSON { ok, html, hasMore } — one page of 20 compact product cards
 *      for the endless product grid.
 */
session_start();
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/language.php';
require_once __DIR__ . '/../../lib/market_store.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
    exit;
}

$filters = [
    'q' => trim((string)($_GET['q'] ?? '')),
    'category_id' => (int)($_GET['category_id'] ?? 0),
    'sort' => trim((string)($_GET['sort'] ?? '')),
    'location' => trim((string)($_GET['location'] ?? '')),
    'min_price' => (string)($_GET['min_price'] ?? ''),
    'max_price' => (string)($_GET['max_price'] ?? ''),
];
$offset = max(0, (int)($_GET['offset'] ?? 0));
$rows = vayuma_ms_fetch_feed($conn, $filters, $offset, VAYUMA_MS_PAGE_SIZE);

// Premium UX (2026-12-26): keep the saved-state on hearts for AJAX pages too.
// (feed.php loads market_store, not market_api — read the session directly.)
$feedViewerId = (int)($_SESSION['user_id'] ?? 0);
$feedSavedIds = [];
if ($feedViewerId > 0) {
    try {
        $feedSavedStmt = $conn->prepare('SELECT produce_listing_id FROM saved_items WHERE user_id = ?');
        if ($feedSavedStmt) {
            $feedSavedStmt->bind_param('i', $feedViewerId);
            $feedSavedStmt->execute();
            $feedSavedRes = $feedSavedStmt->get_result();
            while ($feedSavedRes && ($feedSavedRow = $feedSavedRes->fetch_row())) {
                $feedSavedIds[(int)$feedSavedRow[0]] = true;
            }
            $feedSavedStmt->close();
        }
    } catch (Throwable $e) { /* saved_items optional until setup runs */ }
}
foreach ($rows as $feedIndex => $feedRow) {
    $rows[$feedIndex]['viewer_fav'] = isset($feedSavedIds[(int)($feedRow['id'] ?? 0)]);
}

echo json_encode([
    'ok' => true,
    'html' => vayuma_ms_render_grid($rows),
    'hasMore' => count($rows) === VAYUMA_MS_PAGE_SIZE,
], JSON_UNESCAPED_UNICODE);
