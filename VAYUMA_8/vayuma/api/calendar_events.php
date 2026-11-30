<?php
/**
 * VAYUMA — Personal calendar events for the dashboard date strip and drawer.
 *
 * POST csrf_token, action:
 *   list    from, to (YYYY-MM-DD, ≤ 62 days)  → { events[], farm[], counts{} }
 *   create  title, event_date, event_time?, category?, location_label?, notes?
 *                                              → { event }
 *   toggle  id, done (1|0)                     → { event }
 *   delete  id                                 → { id }
 * → JSON { ok, … } or { ok:false, error, code, field? }
 *
 * Any signed-in member (401), POST only (405), valid CSRF (403). Every query is
 * scoped to the session user; foreign ids answer 404. Before the migration
 * runs: list answers empty with code "migrate", writes answer 503 "migrate".
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../lib/today_hub.php';

function vayuma_ce_json(int $code, array $payload): void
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

$lang = vayuma_td_lang();
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    vayuma_ce_json(401, ['ok' => false, 'code' => 'session', 'error' => vayuma_td_tr('td_err_session', $lang)]);
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    if (!headers_sent()) header('Allow: POST');
    vayuma_ce_json(405, ['ok' => false, 'code' => 'method', 'error' => 'Method not allowed.']);
}
require_once __DIR__ . '/../includes/csrf.php';
if (!vayuma_csrf_valid()) {
    vayuma_ce_json(403, ['ok' => false, 'code' => 'session', 'error' => vayuma_td_tr('td_err_session', $lang)]);
}

$userId = (int)$_SESSION['user_id'];
$action = (string)($_POST['action'] ?? 'list');
if (!in_array($action, ['list', 'create', 'toggle', 'delete'], true)) {
    vayuma_ce_json(400, ['ok' => false, 'code' => 'invalid', 'error' => 'Invalid request.']);
}
// Nothing below writes to the session: release its lock so other tabs never wait.
session_write_close();

$fail = static function (string $code) use ($lang): void {
    $status = ['notfound' => 404, 'limit' => 422, 'migrate' => 503][$code] ?? 500;
    vayuma_ce_json($status, ['ok' => false, 'code' => $code, 'error' => vayuma_td_error_message($code, $lang)]);
};

if ($action === 'list') {
    $from = (string)($_POST['from'] ?? '');
    $to = (string)($_POST['to'] ?? '');
    if (!vayuma_td_valid_date($from) || !vayuma_td_valid_date($to) || $to < $from
        || (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > VAYUMA_TD_MAX_RANGE_DAYS) {
        vayuma_ce_json(400, ['ok' => false, 'code' => 'invalid', 'error' => vayuma_td_tr('td_err_date', $lang)]);
    }
    $events = vayuma_td_events_range($conn, $userId, $from, $to);
    if (!$events['ok'] && $events['error'] !== 'migrate') $fail('db');
    $farm = vayuma_td_farm_tasks($conn, $userId, $from, $to);
    vayuma_ce_json(200, [
        'ok' => true, 'from' => $from, 'to' => $to,
        'events' => $events['events'], 'farm' => $farm,
        'counts' => vayuma_td_counts($events['events'], $farm),
        'code' => $events['ok'] ? null : 'migrate',
    ]);
}

if ($action === 'create') {
    $today = vayuma_td_now()->format('Y-m-d');
    $input = vayuma_td_event_input($_POST, $today);
    if (!$input['ok']) {
        $field = (string)array_key_first($input['errors']);
        vayuma_ce_json(422, ['ok' => false, 'code' => 'invalid', 'field' => $field, 'error' => vayuma_td_tr($input['errors'][$field], $lang)]);
    }
    $res = vayuma_td_event_create($conn, $userId, $input['data']);
    if (!$res['ok']) $fail($res['error']);
    vayuma_ce_json(201, ['ok' => true, 'event' => $res['event'], 'message' => vayuma_td_tr('td_ev_saved', $lang)]);
}

$id = (int)($_POST['id'] ?? 0);
if ($id < 1) vayuma_ce_json(400, ['ok' => false, 'code' => 'invalid', 'error' => 'Invalid request.']);

if ($action === 'toggle') {
    $done = (string)($_POST['done'] ?? '') === '1';
    $res = vayuma_td_event_set_done($conn, $userId, $id, $done);
    if (!$res['ok']) $fail($res['error']);
    vayuma_ce_json(200, ['ok' => true, 'event' => $res['event'], 'message' => vayuma_td_tr($done ? 'td_ev_done' : 'td_ev_reopened', $lang)]);
}

$res = vayuma_td_event_delete($conn, $userId, $id);
if (!$res['ok']) $fail($res['error']);
vayuma_ce_json(200, ['ok' => true, 'id' => $id, 'message' => vayuma_td_tr('td_ev_deleted', $lang)]);
