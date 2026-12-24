<?php
/** VAYUMA Community rebuild — comment_delete (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('POST');
vayuma_cm_require_csrf();
$conn->set_charset('utf8mb4');
$profile = vayuma_cm_profile($conn, true);
$in = array_merge($_POST, vayuma_cm_body_json());
$id = (int)($in['id'] ?? 0);
$res = $conn->query('SELECT author_id, post_id FROM community_comments WHERE id = ' . $id . ' LIMIT 1');
$row = $res ? $res->fetch_assoc() : null;
if (!$row) { vayuma_cm_fail('not_found', 'Comment not found.', 404); }
$isAdmin = (int)($_SESSION['role_id'] ?? 0) === 1 || !empty($_SESSION['is_admin']);
if ((int)$row['author_id'] !== (int)$profile['id'] && !$isAdmin) {
    vayuma_cm_fail('auth_required', 'Only the author or a moderator can delete.', 403);
}
$stmt = $conn->prepare("UPDATE community_comments SET status = 'deleted', body = '[deleted]' WHERE id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$stmt->close();
$conn->query('UPDATE community_posts SET comment_count = GREATEST(0, comment_count - 1) WHERE id = ' . (int)$row['post_id']);
// Keep the authoritative metrics counter in step (see comment_create.php);
// Feed reads COALESCE(metrics.comment_count, posts.comment_count).
if (vayuma_cm_table_exists($conn, 'community_post_metrics')) {
    $mk = $conn->prepare("UPDATE community_post_metrics SET comment_count = GREATEST(0, comment_count - 1), updated_at = UTC_TIMESTAMP() WHERE post_key = ?");
    if ($mk) {
        $mkKey = sprintf('%016x', (int)$row['post_id']);
        $mk->bind_param('s', $mkKey);
        $mk->execute();
        $mk->close();
    }
}
vayuma_cm_json(true, ['ok' => true]);
