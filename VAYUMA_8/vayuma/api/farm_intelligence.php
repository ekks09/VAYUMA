<?php
/**
 * VAYUMA — Proactive Farm Intelligence endpoint (farmer dashboard).
 *
 * POST csrf_token + action:
 *   todo_status    todo_id, status=pending|completed|snoozed
 *   nudge_dismiss  nudge_id
 *   nudge_click    nudge_id
 *   set_experience farm_id, level=beginner|intermediate|experienced
 *   render         farm_id
 * → JSON { ok, todos_html?, strip_html?, message? } or { ok:false, error }
 *
 * Same access rules as api/daily_plan.php: signed-in farmer, accessible
 * plan, CSRF, ownership by user_id on every row.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../lib/farm_intelligence.php';
require_once __DIR__ . '/../includes/sync_idempotency.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function vayuma_intel_json(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    vayuma_intel_json(405, ['ok' => false, 'error' => 'Method not allowed.']);
}
$denied = vayuma_agro_api_denied($conn);
if ($denied) vayuma_intel_json($denied[0], ['ok' => false, 'error' => $denied[1]]);
if (!vayuma_csrf_valid()) vayuma_intel_json(403, ['ok' => false, 'error' => vayuma_ui_t('agro_session_expired', 'Your session expired. Refresh the page and try again.')]);

$userId = (int)$_SESSION['user_id'];
$action = (string)($_POST['action'] ?? '');
if (!in_array($action, ['todo_status', 'nudge_dismiss', 'nudge_click', 'set_experience', 'render', 'notify'], true)) {
    vayuma_intel_json(400, ['ok' => false, 'error' => vayuma_intel_tr('intel_err_invalid')]);
}

/** Render both intelligence fragments for a farm after a change. */
function vayuma_intel_fragments($conn, int $userId, int $farmId): array
{
    $lang = vayuma_intel_lang();
    $csrf = (string)($_SESSION['vayuma_csrf_token'] ?? '');
    $farm = null;
    foreach (vayuma_farmer_farms($conn, $userId) ?? [] as $f) {
        if ((int)$f['id'] === $farmId) {
            $farm = $f;
            break;
        }
    }
    if (!$farm) return ['todos_html' => '', 'strip_html' => ''];
    $date = vayuma_intel_today();
    try {
        $crops = vayuma_farm_crops($conn, $farmId);
    } catch (Throwable $e) {
        $crops = [];
    }
    $profile = vayuma_intel_profile($conn, $userId);
    $wx = vayuma_intel_weather_day($conn, $farm, $date);
    $planKeys = vayuma_intel_plan_keys($conn, $userId, $farmId, $date);
    $planOpen = 0;
    try {
        // Open checklist items (legacy planting-date rows excluded, as on the page).
        $planStmt = $conn->prepare("SELECT COUNT(*) AS n FROM farm_daily_plan_items WHERE user_id=? AND farm_id=? AND plan_date=? AND removed_at IS NULL AND done_at IS NULL AND msg_key<>'dp_crop_nodate'");
        if ($planStmt) {
            $planStmt->bind_param('iis', $userId, $farmId, $date);
            $planStmt->execute();
            $planRow = $planStmt->get_result()->fetch_assoc();
            $planStmt->close();
            $planOpen += (int)($planRow['n'] ?? 0);
        }
        // Open scheduled rows in the dashboard's overdue + 7-day window.
        $calStmt = $conn->prepare("SELECT COUNT(*) AS n FROM farm_calendar_activities WHERE farm_id=? AND user_id=? AND status NOT IN ('completed','skipped','cancelled') AND scheduled_date<=DATE_ADD(?, INTERVAL 7 DAY)");
        if ($calStmt) {
            $calStmt->bind_param('iis', $farmId, $userId, $date);
            $calStmt->execute();
            $calRow = $calStmt->get_result()->fetch_assoc();
            $calStmt->close();
            $planOpen += (int)($calRow['n'] ?? 0);
        }
    } catch (Throwable $e) {
        $planOpen = 0;
    }
    $todoState = vayuma_intel_ensure_todos($conn, $userId, $farmId, [
        'farm' => $farm, 'crops' => $crops, 'weather' => $wx, 'date' => $date,
        'profile' => $profile, 'plan_keys' => $planKeys, 'lang' => $lang,
    ]);
    $nudgeState = vayuma_intel_ensure_nudges($conn, $userId, $farmId, [
        'farm' => $farm, 'crops' => $crops, 'weather' => $wx, 'date' => $date,
        'profile' => $profile, 'lang' => $lang,
    ]);
    $todosHtml = '';
    if ($todoState['ok'] && ($todoState['todos'] || $nudgeState['explore'])) {
        $todosHtml = vayuma_intel_render_todos($todoState['todos'], [
            'csrf' => $csrf, 'farm_id' => $farmId, 'lang' => $lang,
            'experience' => $profile['experience_level'], 'persisted' => $todoState['persisted'],
            'explore' => $nudgeState['explore'], 'plan_open' => $planOpen,
        ]);
    }
    $stripHtml = '';
    if ($nudgeState['ok'] && $nudgeState['check_out']) {
        $stripHtml = vayuma_intel_render_strip($nudgeState['check_out'], [
            'csrf' => $csrf, 'farm_id' => $farmId, 'lang' => $lang, 'persisted' => $nudgeState['persisted'],
        ]);
    }
    return ['todos_html' => $todosHtml, 'strip_html' => $stripHtml];
}

try {
    if ($action === 'todo_status') {
        $todoId = (int)($_POST['todo_id'] ?? 0);
        if ($todoId < 1) vayuma_intel_json(400, ['ok' => false, 'error' => vayuma_intel_tr('intel_err_invalid')]);
        $syncKey = vayuma_sync_key($_POST);
        if (vayuma_sync_seen($conn, $userId, $syncKey)) {
            vayuma_intel_json(200, ['ok' => true, 'deduped' => true, 'message' => vayuma_intel_tr('intel_saved')]);
        }
        $result = vayuma_intel_set_todo_status($conn, $userId, $todoId, (string)($_POST['status'] ?? ''));
        if (!$result['ok']) vayuma_intel_json((int)$result['code'], ['ok' => false, 'error' => $result['error']]);
        vayuma_sync_record($conn, $userId, $syncKey, 'farm_intelligence.todo_status');
        vayuma_intel_json(200, ['ok' => true, 'message' => vayuma_intel_tr('intel_saved')] + vayuma_intel_fragments($conn, $userId, (int)$result['farm_id']));
    }
    if ($action === 'nudge_dismiss' || $action === 'nudge_click') {
        $nudgeId = (int)($_POST['nudge_id'] ?? 0);
        if ($nudgeId < 1) vayuma_intel_json(400, ['ok' => false, 'error' => vayuma_intel_tr('intel_err_invalid')]);
        $result = vayuma_intel_nudge_act($conn, $userId, $nudgeId, $action === 'nudge_click' ? 'click' : 'dismiss');
        if (!$result['ok']) vayuma_intel_json((int)$result['code'], ['ok' => false, 'error' => $result['error']]);
        vayuma_intel_json(200, ['ok' => true] + vayuma_intel_fragments($conn, $userId, (int)$result['farm_id']));
    }

    $farmId = (int)($_POST['farm_id'] ?? 0);
    $owned = false;
    foreach (vayuma_farmer_farms($conn, $userId) ?? [] as $f) {
        if ((int)$f['id'] === $farmId) {
            $owned = true;
            break;
        }
    }
    if (!$owned) vayuma_intel_json(404, ['ok' => false, 'error' => vayuma_intel_tr('intel_err_not_found')]);

    if ($action === 'set_experience') {
        $level = (string)($_POST['level'] ?? '');
        if (!vayuma_intel_set_experience($conn, $userId, $level)) {
            vayuma_intel_json(400, ['ok' => false, 'error' => vayuma_intel_tr('intel_err_invalid')]);
        }
        vayuma_intel_json(200, ['ok' => true, 'message' => vayuma_intel_tr('intel_saved')] + vayuma_intel_fragments($conn, $userId, $farmId));
    }
    if ($action === 'notify') {
        $farm = null;
        foreach (vayuma_farmer_farms($conn, $userId) ?? [] as $f) {
            if ((int)$f['id'] === $farmId) {
                $farm = $f;
                break;
            }
        }
        if (!$farm) vayuma_intel_json(404, ['ok' => false, 'error' => vayuma_intel_tr('intel_err_not_found')]);

        $date = vayuma_intel_today();
        try {
            $crops = vayuma_farm_crops($conn, $farmId);
        } catch (Throwable $e) {
            $crops = [];
        }
        $wx = vayuma_intel_weather_day($conn, $farm, $date);
        $profile = vayuma_intel_profile($conn, $userId);
        $stageRows = vayuma_intel_stage_rows($conn, $farmId);
        $built = vayuma_intel_build_nudges($conn, $userId, $farm, $crops, $wx, $date, $profile, vayuma_intel_lang());

        $todoState = vayuma_intel_ensure_todos($conn, $userId, $farmId, [
            'farm' => $farm, 'crops' => $crops, 'weather' => $wx,
            'date' => $date, 'profile' => $profile, 'plan_keys' => [],
            'lang' => vayuma_intel_lang(),
        ]);
        $pushed = vayuma_intel_push_daily(
            $conn,
            $userId,
            $farmId,
            array_merge($built['check_out'], $built['explore']),
            !empty($todoState['ok']) ? (array)($todoState['todos'] ?? []) : [],
            $date
        );

        vayuma_intel_json(200, ['ok' => true, 'pushed' => $pushed]);
    }
    vayuma_intel_json(200, ['ok' => true] + vayuma_intel_fragments($conn, $userId, $farmId));
} catch (Throwable $e) {
    error_log('VAYUMA farm_intelligence API failed: ' . get_class($e));
    vayuma_intel_json(503, ['ok' => false, 'error' => vayuma_intel_tr('intel_err_unavailable')]);
}
