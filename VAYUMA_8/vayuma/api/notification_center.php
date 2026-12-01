<?php
/**
 * VAYUMA — Notification centre API for the header bell and pop-up alerts.
 *
 * POST csrf_token, action:
 *   feed        (default) unread counts + newest unread items
 *   read        id   mark one of the member's notifications as read
 *   dismiss     id   dismiss one (leaves bell, pop-ups and default list)
 *   read_all         mark every notification as read
 * → JSON { ok, counts{total,ai,marketplace,setup,…,tone}, label, items[] }
 *
 * Any signed-in member (401), POST only (405), valid CSRF (403). Every
 * query is scoped to the session user; foreign ids answer 404. No plan
 * gate: billing reminders must reach members whose plan has lapsed.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../lib/notification_center.php';

function vayuma_nc_json(int $code, array $payload): void
{
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    vayuma_nc_json(401, ['ok' => false, 'error' => vayuma_nc_tr('nc_session')]);
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    if (!headers_sent()) header('Allow: POST');
    vayuma_nc_json(405, ['ok' => false, 'error' => 'Method not allowed.']);
}
require_once __DIR__ . '/../includes/csrf.php';
if (!vayuma_csrf_valid()) {
    vayuma_nc_json(403, ['ok' => false, 'error' => vayuma_nc_tr('nc_session')]);
}

$userId = (int)$_SESSION['user_id'];
$role = (string)($_SESSION['role'] ?? '');
$action = (string)($_POST['action'] ?? 'feed');
if (!in_array($action, ['feed', 'read', 'dismiss', 'read_all'], true)) {
    vayuma_nc_json(400, ['ok' => false, 'error' => 'Invalid request.']);
}
try {
    if ($action === 'read' || $action === 'dismiss') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id < 1) vayuma_nc_json(400, ['ok' => false, 'error' => 'Invalid request.']);
        if (!vayuma_nc_owned($conn, $userId, $id)) {
            vayuma_nc_json(404, ['ok' => false, 'error' => vayuma_nc_tr('nc_err')]);
        }
        if ($action === 'dismiss') {
            vayuma_nc_dismiss($conn, $userId, $id);
        } else {
            vayuma_notifications_mark_read($conn, $userId, $id);
        }
    } elseif ($action === 'read_all') {
        vayuma_notifications_mark_read($conn, $userId, null);
    }

    if ($action === 'feed') {
        // Also runs the throttled smart setup check (its timestamp lives in the
        // session). setup_push=0 comes from a page that shows its own setup
        // card (farmer dashboard): finished steps still resolve, nothing is written.
        if (($_POST['setup_push'] ?? '') === '0') $GLOBALS['vayumaNcSetupPush'] = false;
        $state = vayuma_nc_state($conn, $userId, $role);
    } else {
        $counts = vayuma_nc_counts($conn, $userId);
        $state = ['counts' => $counts, 'items' => $counts['total'] > 0 ? vayuma_nc_feed($conn, $userId, 5) : []];
    }
    // Release the session lock before answering so polling never blocks navigation.
    session_write_close();
    vayuma_nc_json(200, [
        'ok' => true,
        'counts' => $state['counts'],
        'label' => vayuma_nc_bell_label($state['counts']),
        'items' => array_map('vayuma_nc_client_item', $state['items']),
        'message' => $action === 'dismiss' ? vayuma_nc_tr('nc_dismissed_ok') : null,
    ]);
} catch (Throwable $e) {
    error_log('VAYUMA notification centre API failed: ' . get_class($e));
    vayuma_nc_json(503, ['ok' => false, 'error' => vayuma_nc_tr('nc_err')]);
}
