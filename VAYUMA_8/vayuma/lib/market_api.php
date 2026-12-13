<?php
/** VAYUMA Marketplace — shared API plumbing (envelope + auth + CSRF). */
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/market_orders.php';

function vayuma_mp_json(bool $ok, $dataOrError, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($ok ? ['ok' => true, 'data' => $dataOrError] : ['ok' => false, 'error' => $dataOrError], JSON_UNESCAPED_UNICODE);
    exit;
}

function vayuma_mp_fail(string $code, string $message, int $status): void
{
    vayuma_mp_json(false, ['code' => $code, 'message' => $message], $status);
}

function vayuma_mp_user(): int
{
    return (int)($_SESSION['user_id'] ?? 0);
}

function vayuma_mp_require_user(): int
{
    $uid = vayuma_mp_user();
    if ($uid < 1 || empty($_SESSION['logged_in'])) vayuma_mp_fail('auth_required', 'Sign in first.', 401);
    return $uid;
}

function vayuma_mp_require_csrf(): void
{
    // JSON fetches carry the token in X-CSRF-Token (spec §12); form posts use
    // the hidden field. Bridge the header so the shared validator covers both.
    $header = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($header !== '' && empty($_POST['csrf_token'])) $_POST['csrf_token'] = $header;
    if (!vayuma_csrf_valid()) vayuma_mp_fail('csrf', 'Your session expired. Refresh and try again.', 403);
}

function vayuma_mp_method(string $m): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $m) vayuma_mp_fail('method', 'Method not allowed.', 405);
}
