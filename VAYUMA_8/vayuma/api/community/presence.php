<?php
session_start();
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../lib/value_chain_community.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function vayuma_presence_json(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    vayuma_presence_json(405, ['ok' => false, 'error' => 'Method not allowed.']);
}
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    vayuma_presence_json(401, ['ok' => false, 'error' => 'Please sign in again.']);
}
if (!vayuma_csrf_valid()) {
    vayuma_presence_json(403, ['ok' => false, 'error' => 'Your session expired. Refresh the page and try again.']);
}

$userId = (int)$_SESSION['user_id'];
if (!vayuma_vc_setup_complete($conn, $userId)) {
    vayuma_presence_json(403, ['ok' => false, 'error' => 'setup_incomplete']);
}
$visibleRaw = (string)($_POST['visible'] ?? '');
if (!in_array($visibleRaw, ['0', '1'], true)) {
    vayuma_presence_json(422, ['ok' => false, 'error' => 'Choose whether to share active status.']);
}

if (!vayuma_vc_presence_touch($conn, $userId, $visibleRaw === '1')) {
    error_log('VAYUMA community presence update failed.');
    vayuma_presence_json(503, ['ok' => false, 'error' => 'Activity status is unavailable right now.']);
}
vayuma_presence_json(200, ['ok' => true, 'visible' => $visibleRaw === '1']);
