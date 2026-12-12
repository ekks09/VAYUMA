<?php
/** VAYUMA — Ledger entries (money UI spec §2.2). Cursor paging, no OFFSET. */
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
$filters = [
    'type' => (string)($_GET['type'] ?? ''),
    'category' => (string)($_GET['category'] ?? ''),
    'crop_id' => (int)($_GET['crop_id'] ?? 0),
    'q' => (string)($_GET['q'] ?? ''),
    'from' => (string)($_GET['from'] ?? ''),
    'to' => (string)($_GET['to'] ?? ''),
];
$cursor = (string)($_GET['cursor'] ?? '');
$limit = (int)($_GET['limit'] ?? 30);
$page = vayuma_ledger_entries($conn, $userId, $farmId, $filters, $cursor !== '' ? $cursor : null, $limit);
$totals = vayuma_ledger_filtered_totals($conn, $userId, $farmId, $filters);
echo json_encode([
    'ok' => true,
    'status' => 'success',
    'items' => $page['items'],
    'next_cursor' => $page['next_cursor'],
    'filtered_totals' => [
        'sales' => number_format($totals['sales_cents'] / 100, 2, '.', ''),
        'expenses' => number_format($totals['expenses_cents'] / 100, 2, '.', ''),
        'net' => number_format(($totals['sales_cents'] - $totals['expenses_cents']) / 100, 2, '.', ''),
        'count' => $totals['count'],
    ],
]);
