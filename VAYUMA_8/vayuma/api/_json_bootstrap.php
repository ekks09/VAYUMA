<?php
declare(strict_types=1);

/**
 * Shared JSON response, authentication, CSRF, and JSON-body helper for
 * `api/weather/*` and `api/calendar/*` endpoints.
 */

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/../includes/csrf.php';

/**
 * Emit uniform JSON envelope `{ "ok": bool, "data": ..., "error": ... }` and exit.
 *
 * @param array<string, mixed>|null $data
 */
function vayuma_api_respond(int $httpCode, bool $ok, ?array $data = null, ?string $error = null, ?string $code = null): never
{
    if (!headers_sent()) {
        http_response_code($httpCode);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
    }
    $envelope = [
        'ok' => $ok,
        'data' => $data,
        'error' => $error,
    ];
    if ($code !== null) {
        $envelope['code'] = $code;
    }
    echo json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/**
 * Require authenticated user session and return integer user_id.
 */
function vayuma_api_require_auth(): int
{
    if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true || (int)$_SESSION['user_id'] < 1) {
        vayuma_api_respond(401, false, null, 'Authentication required.', 'unauthorized');
    }
    return (int)$_SESSION['user_id'];
}

/**
 * Enforce allowed HTTP method(s).
 *
 * @param list<string> $allowed
 */
function vayuma_api_require_methods(array $allowed): string
{
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($method, $allowed, true)) {
        if (!headers_sent()) {
            header('Allow: ' . implode(', ', $allowed));
        }
        vayuma_api_respond(405, false, null, 'Method not allowed.', 'method_not_allowed');
    }
    return $method;
}

/**
 * Parse request input from either JSON body (`application/json`) or `$_POST`.
 *
 * @return array<string, mixed>
 */
function vayuma_api_input(): array
{
    static $parsed = null;
    if ($parsed !== null) {
        return $parsed;
    }
    $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
    if (str_contains($contentType, 'application/json')) {
        $raw = file_get_contents('php://input');
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $parsed = $decoded;
                return $parsed;
            }
        }
    }
    $parsed = $_POST;
    return $parsed;
}

/**
 * Validate CSRF token from `X-CSRF-Token` header, JSON `csrf_token`, or `$_POST['csrf_token']`.
 */
function vayuma_api_require_csrf(): void
{
    $saved = (string)($_SESSION['vayuma_csrf_token'] ?? '');
    $input = vayuma_api_input();
    $sent = (string)(
        $_SERVER['HTTP_X_CSRF_TOKEN']
        ?? $input['csrf_token']
        ?? $_POST['csrf_token']
        ?? ''
    );
    if ($saved === '' || $sent === '' || !hash_equals($saved, $sent)) {
        vayuma_api_respond(403, false, null, 'Invalid or expired security token.', 'csrf_invalid');
    }
}
