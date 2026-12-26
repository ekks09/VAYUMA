<?php
/** VAYUMA Community rebuild — comment_create (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('POST');
vayuma_cm_require_csrf();
$conn->set_charset('utf8mb4');
$profile = vayuma_cm_profile($conn, true);
$pid = (int)$profile['id'];
if ((int)$profile['is_banned'] === 1) { vayuma_cm_fail('banned', 'This account is banned.', 403); }
vayuma_cm_rate_or_fail($conn, $pid, 'comment_create', 8, 60);
vayuma_cm_rate_or_fail($conn, $pid, 'comment_hour', 60, 3600);
$in = array_merge($_POST, vayuma_cm_body_json());
$postId = (int)($in['post_id'] ?? 0);
$parentId = (int)($in['parent_id'] ?? 0) ?: null;
$body = vayuma_cm_str($in, 'body', 1000);
$requestId = vayuma_cm_str($in, 'request_id', 26);
if ($postId < 1 || $body === '') { vayuma_cm_fail('validation', 'Empty comment.', 422); }
$guard = vayuma_cm_link_guard($conn, $pid, $body);
if ($guard !== null) { vayuma_cm_fail('validation', $guard, 422); }
$depth = 0;
$authorId = 0;
if ($parentId) {
    $res = $conn->query('SELECT depth, author_id, post_id FROM community_comments WHERE id = ' . (int)$parentId . ' LIMIT 1');
    $p = $res ? $res->fetch_assoc() : null;
    if (!$p) { vayuma_cm_fail('not_found', 'Parent comment not found.', 404); }
    if ((int)$p['post_id'] !== $postId) { vayuma_cm_fail('validation', 'Parent comment belongs to another post.', 422); }
    $depth = (int)$p['depth'] + 1;
    if ($depth > 6) { vayuma_cm_fail('validation', 'Reply thread is too deep — start a new comment.', 422); }
    $authorId = (int)$p['author_id'];
}
$res = $conn->query('SELECT author_id FROM community_posts WHERE id = ' . $postId . ' LIMIT 1');
$post = $res ? $res->fetch_assoc() : null;
if (!$post) { vayuma_cm_fail('not_found', 'Post not found.', 404); }
if (!$authorId) { $authorId = (int)$post['author_id']; }

$req = $requestId !== '' ? $requestId : null;
$stmt = $conn->prepare('INSERT IGNORE INTO community_comments (post_id, author_id, parent_id, depth, body, request_id)
  VALUES (?,?,?,?,?,?)');
$stmt->bind_param('iiiiss', $postId, $pid, $parentId, $depth, $body, $req);
$stmt->execute();
$newId = (int)$conn->insert_id;
$stmt->close();
if ($newId > 0) {
    $conn->query('UPDATE community_posts SET comment_count = comment_count + 1 WHERE id = ' . $postId);
    // Feed hydration prefers community_post_metrics.comment_count over the
    // denormalized column, so a metrics row (materialized by the first
    // vote) would otherwise hide new comments forever. Keep both in step;
    // failures here never fail the comment itself.
    if (vayuma_cm_table_exists($conn, 'community_post_metrics')) {
        $mk = $conn->prepare("INSERT INTO community_post_metrics (post_key, upvotes, downvotes, score, comment_count) VALUES (?,0,0,0,1) ON DUPLICATE KEY UPDATE comment_count = comment_count + 1, updated_at = UTC_TIMESTAMP()");
        if ($mk) {
            $mkKey = sprintf('%016x', $postId);
            $mk->bind_param('s', $mkKey);
            $mk->execute();
            $mk->close();
        }
    }
    if ($parentId) {
        $conn->query('UPDATE community_comments SET reply_count = reply_count + 1 WHERE id = ' . (int)$parentId);
    }
    if ($authorId !== $pid) {
        $type = $parentId ? 'reply_comment' : 'reply_post';
        $stmt = $conn->prepare('INSERT INTO community_notifications (profile_id, type, actor_id, post_id, comment_id)
          VALUES (?, ?, ?, ?, ?)');
        $stmt->bind_param('isiii', $authorId, $type, $pid, $postId, $newId);
        $stmt->execute();
        $stmt->close();
    }
} else {
    $res = $conn->query('SELECT id FROM community_comments WHERE author_id = ' . $pid . " AND request_id = '" . $conn->real_escape_string((string)$req) . "' LIMIT 1");
    $dup = $res ? $res->fetch_assoc() : null;
    $newId = (int)($dup['id'] ?? 0);
}
$res = $conn->query('SELECT c.*, a.handle AS author_handle, a.display_name AS author_display, a.is_official, 0 AS my_vote
  FROM community_comments c JOIN community_profiles a ON a.id = c.author_id WHERE c.id = ' . $newId . ' LIMIT 1');
$row = $res ? $res->fetch_assoc() : [];
vayuma_cm_json(true, ['comment' => vayuma_cm_comment_object($row ?: [])], 201);
