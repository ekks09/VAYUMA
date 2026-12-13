<?php
/** VAYUMA Community rebuild — post (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('GET');
$conn->set_charset('utf8mb4');
$id = (int)($_GET['id'] ?? 0);
if ($id < 1) { vayuma_cm_fail('validation', 'Missing post id.', 422); }
$profile = vayuma_cm_profile($conn);
$pid = (int)($profile['id'] ?? 0);
$res = $conn->query('SELECT p.*, a.handle AS author_handle, a.display_name AS author_display, a.is_official,
    COALESCE(v.vote,0) AS my_vote,
    CASE WHEN bm.post_id IS NULL THEN 0 ELSE 1 END AS i_saved,
    CASE WHEN f.following_id IS NULL THEN 0 ELSE 1 END AS i_follow
  FROM community_posts p
  JOIN community_profiles a ON a.id = p.author_id
  LEFT JOIN community_votes v ON v.profile_id = ' . $pid . " AND v.target_type='post' AND v.target_id = p.id
  LEFT JOIN community_bookmarks bm ON bm.profile_id = " . $pid . ' AND bm.post_id = p.id
  LEFT JOIN community_follows f ON f.follower_id = ' . $pid . ' AND f.following_id = p.author_id
  WHERE p.id = ' . $id . " LIMIT 1");
$row = $res ? $res->fetch_assoc() : null;
if (!$row) { vayuma_cm_fail('not_found', 'Post not found.', 404); }
$own = $pid > 0 && (int)$row['author_id'] === $pid;
if ($row['status'] !== 'published' && !$own) {
    vayuma_cm_fail('not_found', 'Post not found.', 404);
}
[$names, $accents] = vayuma_cm_circle_maps($conn);
vayuma_cm_json(true, ['post' => vayuma_cm_post_object($row, $names, $accents)]);
