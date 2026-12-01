<?php
/**
 * VAYUMA — "Later" for a next step (lib/next_steps.php).
 *
 * POST csrf_token, key, return?
 *   Hides one non-urgent step for 24 hours (session + cookie). Urgent steps
 *   (waiting buyers, overdue or weather-conflicted tasks…) cannot be hidden.
 *   Nothing is written to the database and no notification is sent.
 * → JSON { ok, key, until } for fetch() callers (Accept: application/json),
 *   otherwise 303 back to `return` (a same-site page, cleaned) or the dashboard.
 *
 * Any signed-in member (401), POST only (405), valid CSRF (403), known
 * snoozable key (422).
 */
session_start();
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../lib/next_steps.php';

$wantsJson = str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');

function vayuma_nsl_reply(bool $json, int $code, array $payload, string $return = 'dashboard.php'): void
{
    if (!headers_sent()) {
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
    }
    if ($json || $code >= 400) {
        if (!headers_sent()) {
            http_response_code($code);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!headers_sent()) header('Location: ../' . $return, true, 303);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    if (!headers_sent()) header('Allow: POST');
    vayuma_nsl_reply(true, 405, ['ok' => false, 'error' => 'POST only.']);
}
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    vayuma_nsl_reply(true, 401, ['ok' => false, 'error' => 'Sign in again to continue.']);
}
if (!vayuma_csrf_valid()) {
    vayuma_nsl_reply(true, 403, ['ok' => false, 'error' => 'Your session expired. Refresh the page and try again.']);
}

$key = is_string($_POST['key'] ?? null) ? (string)$_POST['key'] : '';
$until = vayuma_ns_snooze_store($key);
if ($until === 0) {
    vayuma_nsl_reply(true, 422, ['ok' => false, 'error' => 'This step cannot be hidden.']);
}
$return = vayuma_ns_safe_return(is_string($_POST['return'] ?? null) ? (string)$_POST['return'] : '');
vayuma_nsl_reply($wantsJson, 200, ['ok' => true, 'key' => $key, 'until' => $until], $return);
