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
$farmId = null;
if (isset($_GET['farm_id']) && $_GET['farm_id'] !== '') {
    $rawFarmId = (string)$_GET['farm_id'];
    if (!preg_match('/^[1-9][0-9]{0,9}$/D', $rawFarmId)) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'status' => 'error', 'code' => 'invalid_farm_id', 'message' => 'Invalid farm selection.']);
        exit;
    }
    $farmId = (int)$rawFarmId;
    try {
        $owner = $conn->prepare("SELECT id FROM farms WHERE id=? AND user_id=? AND status='active' LIMIT 1");
        if (!$owner) throw new RuntimeException('ownership query unavailable');
        $owner->bind_param('ii', $farmId, $userId);
        if (!$owner->execute()) { $owner->close(); throw new RuntimeException('ownership query failed'); }
        $owned = $owner->get_result()->fetch_assoc();
        $owner->close();
        if (!$owned) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'status' => 'error', 'code' => 'farm_access_denied', 'message' => 'This farm is not available to your account.']);
            exit;
        }
    } catch (Throwable $e) {
        error_log('VAYUMA ledger summary ownership check failed: ' . get_class($e));
        http_response_code(503);
        echo json_encode(['ok' => false, 'status' => 'error', 'code' => 'ledger_unavailable', 'message' => 'Ledger summary is temporarily unavailable. Please try again.']);
        exit;
    }
}
$period = (string)($_GET['period'] ?? 'all');
$sum = vayuma_ledger_summary($conn, $userId, $farmId, $period);
if (empty($sum['available'])) {
    http_response_code(503);
    header('Cache-Control: private, no-store');
    echo json_encode(['ok' => false, 'status' => 'error', 'code' => 'ledger_summary_unavailable', 'message' => 'Ledger summary is temporarily unavailable. Please try again.']);
    exit;
}

header('Cache-Control: private, no-cache');
header('ETag: ' . $sum['etag']);
if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $sum['etag']) {
    http_response_code(304);
    exit;
}
echo json_encode(['ok' => true, 'status' => 'success'] + $sum);
