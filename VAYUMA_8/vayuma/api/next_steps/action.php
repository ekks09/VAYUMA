<?php
/**
 * VAYUMA — POST api/next_steps/action.php
 *
 * Handles snooze_24h, complete, dismiss and toggle_audio_pref with CSRF
 * validation (hash_equals) and idempotent DB updates. JSON envelope:
 *   { "ok": true, "data": {...}, "error": null }
 *
 * Idempotent: repeating the same action for the same step is a no-op success.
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
$action = (string)($_POST['action'] ?? '');
$stepKey = (string)($_POST['step_key'] ?? '');
$return = vayuma_ns_safe_return((string)($_POST['return'] ?? 'farmer_dashboard.php'));

if (!in_array($action, ['snooze_24h', 'complete', 'dismiss', 'toggle_audio_pref'], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'data' => null, 'error' => 'Unknown action.']);
    exit;
}

try {
    if ($action === 'toggle_audio_pref') {
        $enabled = (string)($_POST['enabled'] ?? '') === '1';
        $stmt = $conn->prepare(
            'INSERT INTO user_behavior_signals (user_id, role_code, preferred_audio_guidance, updated_at)
             VALUES (?,?,?,CURRENT_TIMESTAMP)
             ON DUPLICATE KEY UPDATE preferred_audio_guidance=VALUES(preferred_audio_guidance), updated_at=CURRENT_TIMESTAMP');
        if (!$stmt) throw new RuntimeException('Preferences unavailable');
        $roleNorm = vayuma_ns_role($role);
        $stmt->bind_param('isi', $userId, $roleNorm, $enabled ? 1 : 0);
        if (!$stmt->execute()) throw new RuntimeException('Preference save failed');
        $stmt->close();
        $_SESSION['vayuma_audio_guidance'] = $enabled ? 1 : 0;
        $respond(true, ['action' => 'toggle_audio_pref', 'enabled' => $enabled, 'return' => $return]);
    }

    if ($stepKey === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'data' => null, 'error' => 'step_key is required.']);
        exit;
    }
    $ok = vayuma_ns_db_action($conn, $userId, $role, $stepKey, $action);
    if (!$ok) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'data' => null, 'error' => 'Action could not be persisted.']);
        exit;
    }
    $_SESSION['vayuma_csrf_token'] = bin2hex(random_bytes(32)); // rotate token after mutation
    $respond(true, ['action' => $action, 'step_key' => $stepKey, 'return' => $return]);
} catch (Throwable $e) {
    error_log('VAYUMA api/next_steps/action.php failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'data' => null, 'error' => 'Action unavailable.']);
}
