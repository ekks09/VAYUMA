<?php
/**
 * VAYUMA Admin — Subscriptions (Control Room console, 2026-12-22).
 *
 * GET  → {ok,data:{queue:[…]}}                     accounts an operator must act on
 * POST action=activate {user_id, days, reason}    manual activation after a payment failure
 *
 * The case this exists for: the farmer paid (or the office agreed) but the Paystack or
 * M-Pesa callback never arrived, so user_subscriptions sits in 'payment_due' and paid
 * features stay locked. admin_subscriptions.php manages PLANS; nothing there could switch
 * one member back on, which is why the operator asked for it.
 */
require_once __DIR__ . '/../../../includes/admin_console_api.php';

vayuma_ac_api_headers();
$conn->set_charset('utf8mb4');
$in = vayuma_ac_input();

$next = '';
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        vayuma_ac_api_require_read();
        $queue = vayuma_ac_subscription_queue($conn, (int)($in['limit'] ?? 40));
        $counts = [];
        $res = $conn->query("SELECT status, COUNT(*) AS n FROM user_subscriptions GROUP BY status");
        while ($res && ($r = $res->fetch_assoc())) $counts[(string)$r['status']] = (int)$r['n'];
        $failed = 0;
        $res = $conn->query("SELECT COUNT(*) AS n FROM subscription_payments WHERE status IN ('failed','pending')
            AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)");
        if ($res && ($r = $res->fetch_assoc())) $failed = (int)$r['n'];
        vayuma_ac_api_out(200, ['ok' => true, 'data' => [
            'queue' => $queue, 'counts' => $counts, 'payments_needing_attention' => $failed,
        ]]);
    }

    $actor = vayuma_ac_api_require_post();
$next = vayuma_ac_api_next($in);
    $action = (string)($in['action'] ?? '');
    if ($action === 'activate') {
        $out = vayuma_ac_subscription_activate($conn, $actor,
            (int)($in['user_id'] ?? $in['id'] ?? 0), (int)($in['days'] ?? 30), (string)($in['reason'] ?? ''));
        vayuma_ac_api_finish(200, ['ok' => true, 'data' => $out + [
            'message' => 'Subscription active for ' . $out['days'] . ' days. The action and your reason are in the audit log.',
        ]], $next);

    }
    throw new VayumaAdminActionException('Unknown action: ' . $action, 400, 'unknown_action');
} catch (Throwable $e) {
    vayuma_ac_api_fail($e, $next);
}
