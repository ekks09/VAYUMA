<?php
/**
 * VAYUMA Admin — Staff operations (Control Room console, 2026-12-22).
 *
 * GET  → {ok,data:{staff:[…], online:{…}, community:{…}, actions:[…]}}
 * POST action=staff {id, is_staff:0|1, staff_note}
 *
 * What the operator could not see before: which accounts are staff at all, who is online
 * right now, and — per individual staff account — how many farmers they enrolled, how many
 * of those have claimed their account, and when they last worked. That is onboarding
 * progress per person, which lives only in onboarding_records today.
 */
require_once __DIR__ . '/../../../includes/admin_console_api.php';
require_once __DIR__ . '/../../lib/community/heartbeat.php';

vayuma_ac_api_headers();
$conn->set_charset('utf8mb4');
$in = vayuma_ac_input();

$next = '';
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $actor = vayuma_ac_api_require_read();
        $staff = vayuma_ac_staff_ops($conn, (int)($in['limit'] ?? 60));
        $presence = vayuma_ac_presence($conn, 5, 40);
        $online = $presence['people'];
        $community = function_exists('vayuma_cm_heartbeat_health') ? vayuma_cm_heartbeat_health($conn) : ['available' => false];
        // Members who posted recently — the short list an operator actually wants when
        // asking "who is using Community".
        $recentPosters = [];
        $res = $conn->query("SELECT cp.user_id, cp.display_name, cp.handle, COUNT(*) AS posts, MAX(p.created_at) AS last_post
            FROM community_posts p JOIN community_profiles cp ON cp.id = p.author_id
            WHERE p.created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 14 DAY)
            GROUP BY cp.id ORDER BY last_post DESC LIMIT 12");
        while ($res && ($r = $res->fetch_assoc())) $recentPosters[] = $r;
        vayuma_ac_api_out(200, ['ok' => true, 'data' => [
            'staff' => $staff,
            'staff_total' => count($staff),
            'staff_online' => count(array_filter($staff, static fn(array $r): bool => !empty($r['online']))),
            'staff_flagged' => count(array_filter($staff, static fn(array $r): bool => (int)$r['is_staff'] === 1)),
            'online' => $presence['online'],
            'online_people' => $online,
            'community' => $community,
            'recent_posters' => $recentPosters,
            'actions' => vayuma_ac_recent_actions($conn, 12),
            'actor' => $actor,
        ]]);
    }

    $actor = vayuma_ac_api_require_post();
$next = vayuma_ac_api_next($in);
    $action = (string)($in['action'] ?? '');
    if ($action === 'staff') {
        $out = vayuma_ac_staff_set($conn, $actor, (int)($in['id'] ?? 0), !empty($in['is_staff']), (string)($in['staff_note'] ?? ''));
        vayuma_ac_api_finish(200, ['ok' => true, 'data' => $out + ['message' => $out['is_staff']
            ? 'Staff access granted to that account.' : 'Staff access revoked.']], $next);

    }
    throw new VayumaAdminActionException('Unknown action: ' . $action, 400, 'unknown_action');
} catch (Throwable $e) {
    vayuma_ac_api_fail($e, $next);
}
