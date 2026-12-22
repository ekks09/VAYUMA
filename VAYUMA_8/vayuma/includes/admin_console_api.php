<?php
/**
 * VAYUMA Control Room — shared endpoint bootstrap (2026-12-22).
 *
 * Every console endpoint (people, subscriptions, marketplace, staff ops, community)
 * starts the same way, and the last time those steps drifted between files an operator
 * was told to "sign in again" for a missing server-side require. Centralised here:
 *
 *   - session bootstrap identical to the endpoints that already work (guard first)
 *   - JSON only, never an HTML error page in an API response
 *   - a missing gate function is a 500 (server fault), not a 401/403
 *   - one exception handler that reports the reason code, the human message and — for
 *     an unexpected failure — the real error text, because an admin is debugging their
 *     own server and a blind "it could not run" wastes the whole round trip.
 */

require_once __DIR__ . '/auth_session_guard.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
require_once __DIR__ . '/../config/admin.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/admin/console.php';

function vayuma_ac_api_headers(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
}

/** Emit JSON and stop. Shapes: {ok,data} or {ok,error:{code,message,...}}. */
function vayuma_ac_api_out(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Gate + CSRF + POST check for a mutation endpoint.
 * @return int the acting admin's user id
 */
/** The safe return target a form posted, if any. */
function vayuma_ac_api_next(array $in = []): string
{
    $in = $in ?: vayuma_ac_input();
    $next = (string)($in['next'] ?? '');
    return preg_match('/^admin_[a-z0-9_]+\.php(#[a-z0-9_-]{1,32})?$/D', $next) === 1 ? $next : '';
}

function vayuma_ac_api_require_post(bool $requireCsrf = true): int
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        header('Allow: POST');
        vayuma_ac_api_out(405, ['ok' => false, 'error' => ['code' => 'method_not_allowed', 'message' => 'Use POST for this action.']]);
    }
    $gate = vayuma_ac_gate($requireCsrf);
    if (!$gate['ok']) {
        vayuma_ac_api_out($gate['status'], ['ok' => false, 'error' => ['code' => $gate['code'], 'message' => $gate['message']]]);
    }
    return (int)$gate['actor'];
}

/** Gate for a read endpoint (no CSRF needed). @return int actor id */
function vayuma_ac_api_require_read(): int
{
    $gate = vayuma_ac_gate(false);
    if (!$gate['ok']) {
        vayuma_ac_api_out($gate['status'], ['ok' => false, 'error' => ['code' => $gate['code'], 'message' => $gate['message']]]);
    }
    return (int)$gate['actor'];
}

/**
 * Finish a mutation. HTML forms in the Control Room post to these endpoints directly, so
 * a POST may carry next=admin_dashboard.php#people: when it does, the result is written to
 * the dashboard's flash slot and the operator is sent back to the tab they acted from —
 * the console keeps working with JavaScript switched off. JSON clients get the payload.
 */
function vayuma_ac_api_finish(int $status, array $payload, string $next = ''): never
{
    $safe = preg_match('/^admin_[a-z0-9_]+\.php(#[a-z0-9_-]{1,32})?$/D', $next) === 1;
    if (!$safe) {
        vayuma_ac_api_out($status, $payload);
    }
    $ok = $status >= 200 && $status < 300;
    $message = (string)($ok
        ? ($payload['data']['message'] ?? 'Done.')
        : ($payload['error']['message'] ?? 'That action failed.'));
    if (!$ok) {
        $detail = (string)($payload['error']['detail'] ?? '');
        $message .= $detail !== '' ? ' — ' . $detail : '';
    }
    $_SESSION['admin_dashboard_flash'] = ['tone' => $ok ? 'success' : 'error', 'message' => $message];
    header('Cache-Control: no-store');
    header('Location: ' . $next);
    exit;
}

/** Report a failure from a VayumaAdminActionException or any unexpected Throwable. */
function vayuma_ac_api_fail(Throwable $e, string $next = ''): never
{
    if ($e instanceof VayumaAdminActionException) {
        $payload = ['ok' => false, 'error' => ['code' => $e->reasonCode, 'message' => $e->getMessage()]];
        if ($next !== '') vayuma_ac_api_finish($e->status, $payload, $next);
        vayuma_ac_api_out($e->status, $payload);
    }
    error_log('VAYUMA admin console failure: ' . $e->getMessage());
    // An unexpected failure still has to reach the operator as text, never as a blank
    // screen: 2026-12-22 taught us that a swallowed cause reads as "the tool does nothing".
    $payload = ['ok' => false, 'error' => [
        'code' => 'internal',
        'message' => 'This failed inside the Control Room, not in your session.',
        'detail' => $e->getMessage(),
        'where' => basename($e->getFile()) . ':' . $e->getLine(),
    ]];
    if ($next !== '') vayuma_ac_api_finish(503, $payload, $next);
    vayuma_ac_api_out(503, $payload);
}
