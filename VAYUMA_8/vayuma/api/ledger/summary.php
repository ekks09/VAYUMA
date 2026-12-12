<?php
/** VAYUMA — Ledger summary (money UI spec §2.1, 2026-12-12). GET, ETag/304. */
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/api_response.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'status' => 'error', 'message' => 'method']);
    exit;
}
if ((int)($_SESSION['user_id'] ?? 0) < 1 || ($_SESSION['logged_in'] ?? false) !== true) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'status' => 'error', 'message' => 'auth']);
    exit;
}
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../lib/ledger.php';

$userId = (int)$_SESSION['user_id'];
$farmId = isset($_GET['farm_id']) && (int)$_GET['farm_id'] > 0 ? (int)$_GET['farm_id'] : null;
$period = (string)($_GET['period'] ?? 'all');
$sum = vayuma_ledger_summary($conn, $userId, $farmId, $period);

header('Cache-Control: private, no-cache');
header('ETag: ' . $sum['etag']);
if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $sum['etag']) {
    http_response_code(304);
    exit;
}
echo json_encode(['ok' => true, 'status' => 'success'] + $sum);
