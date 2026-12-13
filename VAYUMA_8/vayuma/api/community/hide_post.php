<?php
/** VAYUMA Community rebuild — hide_post (spec §8). Envelope: {ok,data|error}. */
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
$hide = !empty($in['hide']);
if ($postId < 1) { vayuma_cm_fail('validation', 'Missing post.', 422); }
if ($hide) {
    $stmt = $conn->prepare('INSERT IGNORE INTO community_hidden_posts (profile_id, post_id) VALUES (?,?)');
    $stmt->bind_param('ii', $pid, $postId);
} else {
    $stmt = $conn->prepare('DELETE FROM community_hidden_posts WHERE profile_id = ? AND post_id = ?');
    $stmt->bind_param('ii', $pid, $postId);
}
$stmt->execute();
$stmt->close();
vayuma_cm_json(true, ['ok' => true]);
