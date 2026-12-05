<?php
/**
 * VAYUMA — POST api/next_steps/telemetry.php
 *
 * Lightweight beacon recording module visits and unfinished-workflow
 * checkpoints. Strict URL allowlist prevents open redirects. JSON envelope.
 */
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../lib/next_steps.php';

$respond = function ($ok, $data = null, $error = null, $code = 200) use (&$respond) {
    http_response_code($code);
    echo json_encode(['ok' => $ok, 'data' => $data, 'error' => $error], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    exit;
};

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    $respond(false, null, 'authentication required', 401);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !vayuma_csrf_valid()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'data' => null, 'error' => 'Request could not be verified.']);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$role = (string)($_SESSION['role'] ?? '');
$module = (string)($_POST['module'] ?? '');
$url = (string)($_POST['url'] ?? '');
$label = (string)($_POST['label'] ?? '');

$allowed = ['weather','calendar','market_connect','subscribe','add_produce','my_orders','seller_orders','profile_setup','farm_setup','crops_enterprises','intelligence'];
if ($module === '' || !in_array($module, $allowed, true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'data' => null, 'error' => 'Module not allowed.']);
    exit;
}
if ($url !== '' && !preg_match('#^[a-z0-9_./?=&-]{0,200}$#', $url)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'data' => null, 'error' => 'URL not allowed.']);
    exit;
}
if ($label !== '' && !preg_match('#^[A-Za-z0-9 .,_-]{0,120}$#', $label)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'data' => null, 'error' => 'Label not allowed.']);
    exit;
}

try {
    $stmt = $conn->prepare(
        'INSERT INTO user_behavior_signals (user_id, role_code, last_module, last_unfinished_url, last_unfinished_label, updated_at)
         VALUES (?,?,?,?,?,CURRENT_TIMESTAMP)
         ON DUPLICATE KEY UPDATE last_module=VALUES(last_module), last_unfinished_url=VALUES(last_unfinished_url),
             last_unfinished_label=VALUES(last_unfinished_label), updated_at=CURRENT_TIMESTAMP');
    if (!$stmt) throw new RuntimeException('Telemetry unavailable');
    $roleNorm = vayuma_ns_role($role);
    $stmt->bind_param('issss', $userId, $roleNorm, $module, $url ?: null, $label ?: null);
    if (!$stmt->execute()) throw new RuntimeException('Telemetry save failed');
    $stmt->close();
    $respond(true, ['module' => $module]);
} catch (Throwable $e) {
    error_log('VAYUMA api/next_steps/telemetry.php failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'data' => null, 'error' => 'Telemetry unavailable.']);
}
