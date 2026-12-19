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
$userId = (int)($profile['user_id'] ?? 0);
$in = array_merge($_POST, vayuma_cm_body_json());
$postKey = strtolower(trim((string)($in['post_key'] ?? '')));
$postId = (int)($in['post_id'] ?? 0);
$saved = !empty($in['saved']);
if ($postKey !== '') {
    if (!preg_match('/^[a-f0-9]{16,64}$/D', $postKey)) {
        vayuma_cm_fail('validation', 'Invalid post key.', 422);
    }
    if ($userId < 1) vayuma_cm_fail('auth', 'A signed-in community profile is required.', 403);
    $stmt = $saved
        ? $conn->prepare('INSERT IGNORE INTO community_post_bookmarks (post_key, user_id) VALUES (?,?)')
        : $conn->prepare('DELETE FROM community_post_bookmarks WHERE post_key = ? AND user_id = ?');
    if (!$stmt) vayuma_cm_fail('server', 'Could not update saved post.', 503);
    $stmt->bind_param('si', $postKey, $userId);
} else {
    if ($postId < 1) { vayuma_cm_fail('validation', 'Missing post.', 422); }
    $stmt = $saved
        ? $conn->prepare('INSERT IGNORE INTO community_bookmarks (profile_id, post_id) VALUES (?,?)')
        : $conn->prepare('DELETE FROM community_bookmarks WHERE profile_id = ? AND post_id = ?');
    if (!$stmt) vayuma_cm_fail('server', 'Could not update saved post.', 503);
    $stmt->bind_param('ii', $pid, $postId);
}
if (!$stmt->execute()) { $stmt->close(); vayuma_cm_fail('server', 'Could not update saved post.', 503); }
$stmt->close();
vayuma_cm_json(true, ['saved' => $saved]);
