<?php
/**
 * VAYUMA — Today's checklist endpoint (farmer dashboard).
 *
 * POST csrf_token + action:
 *   toggle      item_id, done=1|0     tick / untick (calendar items complete the activity)
 *   add         farm_id, title         add the farmer's own agenda item
 *   remove      item_id                remove a non-calendar item
 *   ai_refresh  farm_id                ask VAYUMA TRIX AI for grounded extra tasks
 *   render      farm_id                re-render the widget
 * → JSON { ok, html?, message? } or { ok:false, error }
 *
 * Same access rules as api/calendar_task.php: signed-in farmer, accessible
 * plan, CSRF, ownership by user_id on every row.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../lib/farm_daily_plan.php';
require_once __DIR__ . '/../includes/sync_idempotency.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function vayuma_plan_json(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    vayuma_plan_json(405, ['ok' => false, 'error' => 'Method not allowed.']);
}
$denied = vayuma_agro_api_denied($conn);
if ($denied) vayuma_plan_json($denied[0], ['ok' => false, 'error' => $denied[1]]);
if (!vayuma_csrf_valid()) vayuma_plan_json(403, ['ok' => false, 'error' => vayuma_ui_t('agro_session_expired', 'Your session expired. Refresh the page and try again.')]);

$userId = (int)$_SESSION['user_id'];
$action = (string)($_POST['action'] ?? '');
if (!in_array($action, ['toggle', 'add', 'remove', 'ai_refresh', 'render'], true)) {
    vayuma_plan_json(400, ['ok' => false, 'error' => 'Invalid request.']);
}

/** Render the widget for a farm after a change. */
function vayuma_plan_html(mysqli $conn, int $userId, int $farmId): string
{
    $state = vayuma_daily_plan_ensure($conn, $userId, $farmId);
    if (!$state['ok']) return '';
    $ai = vayuma_dp_ai_available() && vayuma_dp_has_consent($conn, $userId);
    return vayuma_daily_plan_render($state, [
        'csrf' => (string)($_SESSION['vayuma_csrf_token'] ?? ''),
        'ai' => $ai,
        'fragment' => true,
        'crops' => vayuma_farm_crops($conn, $farmId),
    ]);
}

try {
    if ($action === 'toggle') {
        $itemId = (int)($_POST['item_id'] ?? 0);
        if ($itemId < 1) vayuma_plan_json(400, ['ok' => false, 'error' => 'Invalid request.']);
        $syncKey = vayuma_sync_key($_POST);
        if (vayuma_sync_seen($conn, $userId, $syncKey)) {
            vayuma_plan_json(200, ['ok' => true, 'deduped' => true]);
        }
        $result = vayuma_daily_plan_toggle($conn, $userId, $itemId, (string)($_POST['done'] ?? '1') === '1');
        if (!$result['ok']) vayuma_plan_json((int)$result['code'], ['ok' => false, 'error' => $result['error']]);
        vayuma_sync_record($conn, $userId, $syncKey, 'daily_plan.toggle');
        vayuma_plan_json(200, ['ok' => true, 'html' => vayuma_plan_html($conn, $userId, (int)$result['farm_id'])]);
    }
    if ($action === 'remove') {
        $itemId = (int)($_POST['item_id'] ?? 0);
        if ($itemId < 1) vayuma_plan_json(400, ['ok' => false, 'error' => 'Invalid request.']);
        $result = vayuma_daily_plan_remove($conn, $userId, $itemId);
        if (!$result['ok']) vayuma_plan_json((int)$result['code'], ['ok' => false, 'error' => $result['error']]);
        vayuma_plan_json(200, ['ok' => true, 'html' => vayuma_plan_html($conn, $userId, (int)$result['farm_id'])]);
    }

    $farmId = (int)($_POST['farm_id'] ?? 0);
    if (!vayuma_dp_owned_farm($conn, $userId, $farmId)) vayuma_plan_json(404, ['ok' => false, 'error' => vayuma_dp_tr('plan_not_found')]);

    if ($action === 'add') {
        $result = vayuma_daily_plan_add_own($conn, $userId, $farmId, (string)($_POST['title'] ?? ''));
        if (!$result['ok']) vayuma_plan_json((int)$result['code'], ['ok' => false, 'error' => $result['error']]);
        vayuma_plan_json(200, ['ok' => true, 'html' => vayuma_plan_html($conn, $userId, $farmId)]);
    }
    if ($action === 'ai_refresh') {
        $result = vayuma_daily_plan_ai_refresh($conn, $userId, $farmId, vayuma_dp_lang());
        // The checklist is still valid when AI fails: always return it.
        vayuma_plan_json(200, ['ok' => (bool)$result['ok'], 'added' => (int)$result['added'], 'message' => $result['message'],
            'html' => vayuma_plan_html($conn, $userId, $farmId)]);
    }
    vayuma_plan_json(200, ['ok' => true, 'html' => vayuma_plan_html($conn, $userId, $farmId)]);
} catch (Throwable $e) {
    error_log('VAYUMA daily_plan API failed: ' . get_class($e));
    vayuma_plan_json(503, ['ok' => false, 'error' => vayuma_dp_tr('plan_saved_offline')]);
}
