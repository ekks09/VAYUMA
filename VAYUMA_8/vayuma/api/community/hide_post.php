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
$postKey = strtolower(trim((string)($in['post_key'] ?? '')));
$postId = (int)($in['post_id'] ?? 0);
$hide = !empty($in['hide']);
if ($postKey !== '' && !preg_match('/^[a-f0-9]{16,64}$/D', $postKey)) {
    vayuma_cm_fail('validation', 'Invalid post key.', 422);
}
// 16-hex keys are farmer posts: resolve to the numeric id so the legacy
// id-keyed readers keep working. 64-hex keys are artifact-backed external
// posts and hide through the post_key column (migration 023).
if ($postKey !== '' && strlen($postKey) === 16) {
    $idStmt = $conn->prepare('SELECT id FROM community_posts WHERE id = CAST(CONV(?, 16, 10) AS UNSIGNED) LIMIT 1');
    $idStmt->bind_param('s', $postKey);
    $idStmt->execute();
    $idRow = $idStmt->get_result()->fetch_assoc();
    $idStmt->close();
    if ($idRow) { $postId = (int)$idRow['id']; $postKey = ''; }
}
if ($postKey !== '' && strlen($postKey) === 64) {
    require_once __DIR__ . '/../../includes/schema_guard.php';
    if (!vayuma_schema_has_column($conn, 'community_hidden_posts', 'post_key')) {
        vayuma_cm_fail('server', 'External post hiding requires the pending schema update.', 503);
    }
    $key = $postKey;
    $stmt = $hide
        ? $conn->prepare('INSERT IGNORE INTO community_hidden_posts (profile_id, post_key) VALUES (?,?)')
        : $conn->prepare('DELETE FROM community_hidden_posts WHERE profile_id = ? AND post_key = ?');
    if (!$stmt) { vayuma_cm_fail('server', 'Could not update hidden posts.', 503); }
    $stmt->bind_param('is', $pid, $key);
    if (!$stmt->execute()) { $stmt->close(); vayuma_cm_fail('server', 'Could not update hidden posts.', 503); }
    $stmt->close();
    vayuma_cm_json(true, ['ok' => true]);
}
if ($postId < 1) { vayuma_cm_fail('validation', 'Missing post.', 422); }
if ($hide) {
    $stmt = $conn->prepare('INSERT IGNORE INTO community_hidden_posts (profile_id, post_id) VALUES (?,?)');
    $stmt->bind_param('ii', $pid, $postId);
} else {
    $stmt = $conn->prepare('DELETE FROM community_hidden_posts WHERE profile_id = ? AND post_id = ?');
    $stmt->bind_param('ii', $pid, $postId);
}
if (!$stmt->execute()) { $stmt->close(); vayuma_cm_fail('server', 'Could not update hidden posts.', 503); }
$stmt->close();
vayuma_cm_json(true, ['ok' => true]);
