<?php
declare(strict_types=1);

/**
 * GET api/session_account.php — which account the server session belongs to.
 *
 * Used by the offline sync queue (assets/js/vayuma-offline-queue.js) before it
 * replays a queued change. The queue only sends an item when the account this
 * returns equals the account that created the item. It returns the numeric
 * account id only: no name, email, token or other session data.
 *
 * 200 {"ok":true,"account_id":N}  signed in
 * 401 {"ok":false,"error":"signed_out"}  no signed-in account
 *
 * Never cached. Read-only.
 */
require_once __DIR__ . '/../includes/csrf.php';

header('Cache-Control: no-store, max-age=0, must-revalidate');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

$signedIn = (($_SESSION['logged_in'] ?? false) === true);
$accountId = (int)($_SESSION['user_id'] ?? 0);

if (!$signedIn || $accountId < 1) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'signed_out']);
    exit;
}

http_response_code(200);
echo json_encode(['ok' => true, 'account_id' => $accountId]);
