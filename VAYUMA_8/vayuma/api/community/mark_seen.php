<?php
/** VAYUMA Community rebuild — mark_seen (spec §8). Envelope: {ok,data|error}. */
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
$ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['ids'] ?? [])))));
if (count($ids) > 50) { $ids = array_slice($ids, 0, 50); }
if ($ids) {
    $marks = [];
    foreach ($ids as $id) { $marks[] = "({$pid}, {$id})"; }
    $recap = !empty($in['recap']);
    if ($recap) {
        $conn->query('INSERT INTO community_post_views (profile_id, post_id) VALUES ' . implode(',', $marks) .
            ' ON DUPLICATE KEY UPDATE viewed_at = NOW()');
    } else {
        $conn->query('INSERT IGNORE INTO community_post_views (profile_id, post_id) VALUES ' . implode(',', $marks));
    }
}
http_response_code(204);
exit;
