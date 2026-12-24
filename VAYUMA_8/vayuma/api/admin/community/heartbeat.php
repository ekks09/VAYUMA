<?php
/**
 * VAYUMA Admin — run the community heartbeat now (2026-12-22).
 *
 * POST {force?:bool, cap?:int}  →  {ok,data:{ran,reason,published,skipped,circles,corpus}}
 *
 * This is the control that actually keeps the Community alive on a host that has no
 * cron, no CI secret and no persistent disk: it publishes the due VAYUMA desk prompts
 * straight into TiDB. It does NOT depend on external ingestion at all.
 *
 * Gating follows the same rule as every other admin endpoint: the gate predicate is
 * required explicitly, and a missing predicate is reported as a SERVER fault (500) —
 * never as "sign in again".
 */
session_start();
require_once __DIR__ . '/../../../config/admin.php';
require_once __DIR__ . '/../../../includes/account_admin.php';
require_once __DIR__ . '/../../../includes/csrf.php';
require_once __DIR__ . '/../../../config/db.php';
require_once __DIR__ . '/../../../lib/community/heartbeat.php';
require_once __DIR__ . '/../../../includes/community_ingest_messages.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (!function_exists('vayuma_admin_panel_access')) {
    http_response_code(500);
    $notice = vayuma_community_ingest_notice('admin_gate_unavailable');
    echo json_encode(['ok' => false, 'error' => ['code' => 'admin_gate_unavailable',
        'message' => $notice['message'], 'tone' => $notice['tone']]]);
    exit;
}
$uid = (int)($_SESSION['user_id'] ?? 0);
if ($uid < 1 || !vayuma_admin_panel_access()) {
    http_response_code(403);
    $notice = vayuma_community_ingest_notice('admin_required');
    echo json_encode(['ok' => false, 'error' => ['code' => 'admin_required',
        'message' => $notice['message'], 'tone' => $notice['tone']]]);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => ['code' => 'method_not_allowed', 'message' => 'Use POST.']]);
    exit;
}
if (!vayuma_csrf_valid()) {
    http_response_code(403);
    $notice = vayuma_community_ingest_notice('csrf_invalid');
    echo json_encode(['ok' => false, 'error' => ['code' => 'csrf_invalid',
        'message' => $notice['message'], 'tone' => $notice['tone']]]);
    exit;
}

$body = json_decode((string)file_get_contents('php://input'), true);
$in = is_array($body) ? $body : $_POST;
// cap is optional: omitting it lets the engine pick by corpus size (an empty
// community publishes faster than a stocked one). A number here is respected exactly.
$cap = (int)($in['cap'] ?? 0);
$cap = $cap > 0 ? max(1, min(24, $cap)) : 0;
try {
    $opts = ['force' => true];
    if ($cap > 0) $opts['daily_cap'] = $cap;
    $report = vayuma_cm_heartbeat_run($conn, $opts);
} catch (Throwable $error) {
    // 2026-12-22 live defect: this swallowed the real cause and told the operator nothing.
    // An admin is allowed to see the actual database error — it is their own server.
    error_log('VAYUMA admin heartbeat failed: ' . $error->getMessage());
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => ['code' => 'heartbeat_failed',
        'message' => 'The community heartbeat could not run. No posts were changed.',
        'reason' => strtolower(substr(preg_replace('/[^a-z0-9]+/i', '_', $error->getMessage()), 0, 90)),
        'detail' => $error->getMessage(),
        'where' => basename($error->getFile()) . ':' . $error->getLine()]]);
    exit;
}
if (empty($report['ran'])) {
    // Not an exception, but not a publish either: say which guard stopped it.
    error_log('VAYUMA admin heartbeat idle: ' . (string)($report['reason'] ?? 'unknown'));
}
$notice = vayuma_community_ingest_notice(null, ['artifact_posts' => count($report['published'])]);
$report['cap_label'] = (int)($report['cap'] ?? 0) . ' per day (' . (string)($report['cap_source'] ?? 'automatic') . ')';
echo json_encode(['ok' => true, 'data' => $report + ['actor' => $uid,
    'message' => empty($report['published'])
        ? 'Nothing was due (' . (string)($report['reason'] ?? 'unknown') . '): every circle already has recent content, or today\'s cap is reached.'
        : 'Published ' . count($report['published']) . ' VAYUMA desk prompt(s) into the quiet circles.'],
    'notice' => $notice]);
