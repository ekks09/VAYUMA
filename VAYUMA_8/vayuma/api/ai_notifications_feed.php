<?php
/**
 * VAYUMA — AI suggestions & alerts feed for the dashboard card.
 *
 * POST csrf_token, action:
 *   list         (default) latest suggestion, active triggers, unread count;
 *                cache-only weather — never waits on the provider
 *   refresh      after-paint refresh: live weather within the 4 s budget and,
 *                at most every 30 minutes per session, a backend trigger check
 *   acknowledged trigger_id   farmer marks an alert as seen
 *   dismissed    trigger_id   farmer dismisses an alert
 *   surface=dashboard|prefs
 * → JSON { ok, unread, triggers[], latest, html, message? }
 *
 * Signed-in farmer only (401/403), accessible plan (402), CSRF (403).
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../lib/ai_preferences.php';

$userId = vayuma_aip_api_guard($conn);
require_once __DIR__ . '/../lib/ai_trigger_engine.php';
require_once __DIR__ . '/../lib/ai_suggestion_service.php';
require_once __DIR__ . '/../lib/farm_notifications.php';
require_once __DIR__ . '/../includes/ai_dashboard_cards.php';

$action = (string)($_POST['action'] ?? 'list');
if (!in_array($action, ['list', 'refresh', 'acknowledged', 'dismissed'], true)) {
    vayuma_aip_json(400, ['ok' => false, 'error' => 'Invalid request.']);
}
$onPrefs = ($_POST['surface'] ?? '') === 'prefs';

try {
    $message = null;
    if ($action === 'acknowledged' || $action === 'dismissed') {
        $triggerId = (int)($_POST['trigger_id'] ?? 0);
        if ($triggerId < 1) vayuma_aip_json(400, ['ok' => false, 'error' => 'Invalid request.']);
        if (!vayuma_ate_set_status($conn, $userId, $triggerId, $action)) {
            vayuma_aip_json(404, ['ok' => false, 'error' => 'Alert not found.']);
        }
        $state = vayuma_aic_state($conn, $userId, ['on_prefs_page' => $onPrefs]);
    } elseif ($action === 'refresh') {
        $last = (int)($_SESSION['vy_aic_last_check'] ?? 0);
        if ($last < time() - 1800) {
            $run = vayuma_ate_run($conn, $userId, ['network' => true, 'manual' => false]);
            $_SESSION['vy_aic_last_check'] = time();
            $state = vayuma_aic_state_from_run($conn, $userId, $run, $onPrefs);
            if ($run['created'] > 0) $message = vayuma_aip_tr('aip_checked', null, $run['created']);
        } else {
            $state = vayuma_aic_state($conn, $userId, ['network' => true, 'on_prefs_page' => $onPrefs]);
        }
        $state['refresh'] = false;
    } else {
        $state = vayuma_aic_state($conn, $userId, ['on_prefs_page' => $onPrefs]);
    }
    // Deliver any due calendar event reminders before reporting unread counts,
    // so the Notifications screen and dashboard bell are always up to date.
    vayuma_calendar_reminders_sweep($conn, $userId);
    vayuma_aip_json(200, [
        'ok' => true,
        'unread' => vayuma_notifications_unread_count($conn, $userId),
        'triggers' => array_map(static fn($t) => ['id' => (int)$t['id'], 'type' => $t['trigger_type'], 'severity' => $t['severity'], 'summary' => $t['trigger_summary'], 'status' => $t['status'], 'created_at' => $t['created_at']], $state['triggers']),
        'latest' => $state['latest'],
        'weather_source' => $state['ctx']['weather']['source'],
        'message' => $message,
        'html' => vayuma_aic_render($state),
    ]);
} catch (Throwable $e) {
    error_log('VAYUMA AI notifications feed failed: ' . get_class($e));
    vayuma_aip_json(503, ['ok' => false, 'error' => vayuma_aip_tr('aip_err_generic')]);
}
