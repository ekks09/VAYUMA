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
// community_profiles.id is BIGINT UNSIGNED: keep it a validated decimal string end-to-end (never (int)).
$pid = trim((string)($profile['id'] ?? ''));
if (!preg_match('/^[1-9][0-9]{0,19}$/D', $pid)) { vayuma_cm_fail('server', 'Could not update saved post.', 503); }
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
    $stmt->bind_param('si', $pid, $postId);
}
if (!$stmt->execute()) { $stmt->close(); vayuma_cm_fail('server', 'Could not update saved post.', 503); }
$stmt->close();
// Mirror the save into the legacy id-keyed table for farmer posts so every
// existing reader (profile Playbook list, post detail) sees one state.
if ($postKey !== '' && strlen($postKey) === 16) {
    $idStmt = $conn->prepare('SELECT id FROM community_posts WHERE id = CAST(CONV(?, 16, 10) AS UNSIGNED) LIMIT 1');
    $idStmt->bind_param('s', $postKey);
    $idStmt->execute();
    $idRow = $idStmt->get_result()->fetch_assoc();
    $idStmt->close();
    if ($idRow) {
        $legacyId = (int)$idRow['id'];
        $legacy = $saved
            ? $conn->prepare('INSERT IGNORE INTO community_bookmarks (profile_id, post_id) VALUES (?,?)')
            : $conn->prepare('DELETE FROM community_bookmarks WHERE profile_id = ? AND post_id = ?');
        if ($legacy) {
            $legacy->bind_param('si', $pid, $legacyId);
            $legacy->execute();
            $legacy->close();
        }
    }
}
vayuma_cm_json(true, ['saved' => $saved]);
