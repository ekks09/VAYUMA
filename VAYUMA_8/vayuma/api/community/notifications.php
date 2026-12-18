<?php
/** VAYUMA Community rebuild — notifications (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('GET');
$conn->set_charset('utf8mb4');
$profile = vayuma_cm_profile($conn, true);
$pid = (int)$profile['id'];
$res = $conn->query("SELECT n.*, a.handle AS actor_handle, a.display_name AS actor_display
  FROM community_notifications n
  LEFT JOIN community_profiles a ON a.id = n.actor_id
  WHERE n.profile_id = {$pid} ORDER BY n.id DESC LIMIT 30");
$items = [];
while ($res && ($r = $res->fetch_assoc())) {
    $items[] = [
        'id' => (int)$r['id'],
        'type' => (string)$r['type'],
        'actor' => $r['actor_handle'] ?? null,
        'post_id' => $r['post_id'] !== null ? (int)$r['post_id'] : null,
        'post_key' => isset($r['post_key']) && $r['post_key'] !== null ? (string)$r['post_key'] : null,
        'comment_id' => $r['comment_id'] !== null ? (int)$r['comment_id'] : null,
        'meta' => $r['meta'],
        'is_read' => (int)$r['is_read'] === 1,
        'created_at' => (string)$r['created_at'],
    ];
}
$res = $conn->query("SELECT COUNT(*) AS n FROM community_notifications WHERE profile_id = {$pid} AND is_read = 0");
$row = $res ? $res->fetch_assoc() : null;
vayuma_cm_json(true, ['items' => $items, 'unread' => (int)($row['n'] ?? 0)]);
