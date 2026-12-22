<?php
/**
 * VAYUMA Admin — community liveness read (2026-12-22).
 *
 * GET → {ok,data:{published,pending,members,quiet_circles,starved_circles,last_run,
 *                 published_today,corpus,unseen_risk}}
 *
 * Numbers a human can act on, instead of external-source plumbing that cannot run on
 * this deployment. Same explicit gate + 500-on-missing-gate rule as every admin endpoint.
 */
session_start();
require_once __DIR__ . '/../../../config/admin.php';
require_once __DIR__ . '/../../../includes/account_admin.php';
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
if ((int)($_SESSION['user_id'] ?? 0) < 1 || !vayuma_admin_panel_access()) {
    http_response_code(403);
    $notice = vayuma_community_ingest_notice('admin_required');
    echo json_encode(['ok' => false, 'error' => ['code' => 'admin_required',
        'message' => $notice['message'], 'tone' => $notice['tone']]]);
    exit;
}
echo json_encode(['ok' => true, 'data' => vayuma_cm_heartbeat_health($conn)]);
