<?php
/** VAYUMA Community rebuild — bookmark (spec §8). Envelope: {ok,data|error}. */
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
$postId = (int)($in['post_id'] ?? 0);
$saved = !empty($in['saved']);
if ($postId < 1) { vayuma_cm_fail('validation', 'Missing post.', 422); }
if ($saved) {
    $stmt = $conn->prepare('INSERT IGNORE INTO community_bookmarks (profile_id, post_id) VALUES (?,?)');
} else {
    $stmt = $conn->prepare('DELETE FROM community_bookmarks WHERE profile_id = ? AND post_id = ?');
}
$stmt->bind_param('ii', $pid, $postId);
$stmt->execute();
$stmt->close();
vayuma_cm_json(true, ['saved' => $saved]);
