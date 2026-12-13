<?php
/** VAYUMA Community rebuild — notifications_read (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('POST');
vayuma_cm_require_csrf();
$conn->set_charset('utf8mb4');
$profile = vayuma_cm_profile($conn, true);
$pid = (int)$profile['id'];
$in = array_merge($_POST, vayuma_cm_body_json());
if (!empty($in['all'])) {
    $conn->query("UPDATE community_notifications SET is_read = 1 WHERE profile_id = {$pid}");
} else {
    $ids = array_values(array_filter(array_map('intval', (array)($in['ids'] ?? []))));
    if ($ids) {
        $conn->query('UPDATE community_notifications SET is_read = 1 WHERE profile_id = ' . $pid .
            ' AND id IN (' . implode(',', $ids) . ')');
    }
}
$res = $conn->query("SELECT COUNT(*) AS n FROM community_notifications WHERE profile_id = {$pid} AND is_read = 0");
$row = $res ? $res->fetch_assoc() : null;
vayuma_cm_json(true, ['unread' => (int)($row['n'] ?? 0)]);
