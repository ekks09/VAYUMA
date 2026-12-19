<?php
/**
 * VAYUMA — Calendar task completion endpoint (farmer dashboard checklist).
 *
 * POST csrf_token, activity_id, action=complete|reopen  →  JSON
 *   { ok: true, activity_id, done, reopenable, label }  or  { ok: false, error }
 *
 * Same rules as calendar.php (activity_complete): CSRF, ownership through
 * user_id, only open activities can be completed, an audit row in
 * farm_activity_events and an `activity_completed` AI event. "reopen" is the
 * tactile undo for a mis-tap: only for activities completed in the last
 * 24 hours, recorded as a `status_changed` audit event.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/sync_idempotency.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../lib/farm_agro.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function vayuma_task_json(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    vayuma_task_json(405, ['ok' => false, 'error' => 'Method not allowed.']);
}
$denied = vayuma_agro_api_denied($conn);
if ($denied) vayuma_task_json($denied[0], ['ok' => false, 'error' => $denied[1]]);
if (!vayuma_csrf_valid()) vayuma_task_json(403, ['ok' => false, 'error' => vayuma_ui_t('agro_session_expired', 'Your session expired. Refresh the page and try again.')]);

$userId = (int)$_SESSION['user_id'];
$activityId = (int)($_POST['activity_id'] ?? 0);
$action = (string)($_POST['action'] ?? 'complete');
$syncKey = vayuma_sync_key($_POST);
if ($activityId < 1 || !in_array($action, ['complete', 'reopen'], true)) vayuma_task_json(400, ['ok' => false, 'error' => 'Invalid request.']);
if (vayuma_sync_seen($conn, $userId, $syncKey)) {
    $done = $action === 'complete';
    vayuma_task_json(200, ['ok' => true, 'activity_id' => $activityId, 'done' => $done,
        'reopenable' => $done, 'replayed' => true,
        'label' => vayuma_ui_t($done ? 'agro_mark_open' : 'agro_mark_done', $done ? 'Mark as not done' : 'Mark as done')]);
}

try {
    $stmt = $conn->prepare('SELECT a.id, a.farm_id, a.status, a.completed_at FROM farm_calendar_activities a INNER JOIN farms f ON f.id=a.farm_id WHERE a.id=? AND a.user_id=? LIMIT 1');
    $stmt->bind_param('ii', $activityId, $userId);
    $stmt->execute();
    $activity = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$activity) vayuma_task_json(404, ['ok' => false, 'error' => vayuma_ui_t('agro_not_open', 'That activity is not open for changes.')]);

    if ($action === 'complete') {
        // A reconnect retry may arrive after the first request committed but
        // before its reply reached the phone. Treat the already-completed state
        // as confirmation and avoid writing duplicate activity events.
        if ($activity['status'] === 'completed') {
            vayuma_task_json(200, ['ok' => true, 'activity_id' => $activityId, 'done' => true, 'reopenable' => true,
                'replayed' => true, 'label' => vayuma_ui_t('agro_mark_open', 'Mark as not done')]);
        }
        if (in_array($activity['status'], ['skipped', 'cancelled'], true)) {
            vayuma_task_json(409, ['ok' => false, 'error' => vayuma_ui_t('agro_not_open', 'That activity is not open for changes.')]);
        }
        $notes = '';
        $upd = $conn->prepare('UPDATE farm_calendar_activities SET status="completed", completed_at=NOW(), completion_notes=? WHERE id=? AND user_id=?');
        $upd->bind_param('sii', $notes, $activityId, $userId);
        $upd->execute();
        $upd->close();
        $evt = $conn->prepare('INSERT INTO farm_activity_events (activity_id, action, detail, actor_user_id) VALUES (?,"completed",?,?)');
        $detail = 'Completed from the dashboard checklist.';
        $evt->bind_param('isi', $activityId, $detail, $userId);
        $evt->execute();
        $evt->close();
        vayuma_sync_record($conn, $userId, $syncKey, 'calendar_task:' . $action);
        try {
            require_once __DIR__ . '/../lib/ai/events.php';
            vayuma_ai_event_publish($conn, 'activity_completed', $userId, 'calendar_activity', $activityId, ['farm_id' => (int)$activity['farm_id']]);
        } catch (Throwable $e) {
            error_log('VAYUMA calendar_task: AI event not published.');
        }
        vayuma_task_json(200, ['ok' => true, 'activity_id' => $activityId, 'done' => true, 'reopenable' => true,
            'label' => vayuma_ui_t('agro_mark_open', 'Mark as not done')]);
    }

    // Idempotent replay of a successful reopen after its response was lost.
    if ($activity['status'] === 'scheduled') {
        vayuma_task_json(200, ['ok' => true, 'activity_id' => $activityId, 'done' => false, 'reopenable' => false,
            'replayed' => true, 'label' => vayuma_ui_t('agro_mark_done', 'Mark as done')]);
    }
    // reopen (undo)
    $completedAt = !empty($activity['completed_at']) ? strtotime((string)$activity['completed_at']) : false;
    if ($activity['status'] !== 'completed' || !$completedAt || (time() - $completedAt) >= 86400) {
        vayuma_task_json(409, ['ok' => false, 'error' => vayuma_ui_t('agro_not_open', 'That activity is not open for changes.')]);
    }
    $upd = $conn->prepare('UPDATE farm_calendar_activities SET status="scheduled", completed_at=NULL, completion_notes=NULL WHERE id=? AND user_id=?');
    $upd->bind_param('ii', $activityId, $userId);
    $upd->execute();
    $upd->close();
    $evt = $conn->prepare('INSERT INTO farm_activity_events (activity_id, action, detail, actor_user_id) VALUES (?,"status_changed",?,?)');
    $detail = 'Reopened from the dashboard checklist (undo).';
    $evt->bind_param('isi', $activityId, $detail, $userId);
    $evt->execute();
    $evt->close();
    vayuma_sync_record($conn, $userId, $syncKey, 'calendar_task:' . $action);
    vayuma_task_json(200, ['ok' => true, 'activity_id' => $activityId, 'done' => false, 'reopenable' => false,
        'label' => vayuma_ui_t('agro_mark_done', 'Mark as done')]);
} catch (Throwable $e) {
    error_log('VAYUMA calendar_task failed: ' . get_class($e));
    vayuma_task_json(503, ['ok' => false, 'error' => vayuma_ui_t('agro_save_failed', 'Could not save. Check your connection and try again.')]);
}
