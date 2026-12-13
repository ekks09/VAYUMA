<?php
/** VAYUMA Community rebuild — comments (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('GET');
$conn->set_charset('utf8mb4');
$postId = (int)($_GET['post_id'] ?? 0);
$sort = (string)($_GET['sort'] ?? 'best');
$parentFilter = isset($_GET['parent_id']) ? (int)$_GET['parent_id'] : null;
$limit = 20;
$profile = vayuma_cm_profile($conn);
$pid = (int)($profile['id'] ?? 0);
$order = $sort === 'new' ? 'c.id DESC' : ($sort === 'top' ? 'c.score DESC, c.id DESC' : 'c.score DESC, c.id ASC');
$where = "c.post_id = {$postId} AND c.status = 'published'";
if ($parentFilter !== null) {
    $where .= ' AND c.parent_id = ' . $parentFilter;
} else {
    $where .= ' AND c.parent_id IS NULL';
}
$res = $conn->query("SELECT c.*, a.handle AS author_handle, a.display_name AS author_display, a.is_official,
    COALESCE(v.vote,0) AS my_vote
  FROM community_comments c
  JOIN community_profiles a ON a.id = c.author_id
  LEFT JOIN community_votes v ON v.profile_id = {$pid} AND v.target_type = 'comment' AND v.target_id = c.id
  WHERE {$where} ORDER BY {$order} LIMIT {$limit}");
$tops = [];
while ($res && ($r = $res->fetch_assoc())) { $tops[] = $r; }
$items = [];
foreach ($tops as $t) {
    $kids = [];
    $res2 = $conn->query("SELECT c.*, a.handle AS author_handle, a.display_name AS author_display, a.is_official,
        COALESCE(v.vote,0) AS my_vote
      FROM community_comments c
      JOIN community_profiles a ON a.id = c.author_id
      LEFT JOIN community_votes v ON v.profile_id = {$pid} AND v.target_type = 'comment' AND v.target_id = c.id
      WHERE c.post_id = {$postId} AND c.parent_id = " . (int)$t['id'] . " AND c.status = 'published'
      ORDER BY c.id ASC LIMIT 2");
    while ($res2 && ($k = $res2->fetch_assoc())) { $kids[] = vayuma_cm_comment_object($k); }
    $obj = vayuma_cm_comment_object($t);
    $obj['children'] = $kids;
    $items[] = $obj;
}
vayuma_cm_json(true, ['comments' => $items, 'next_cursor' => null]);
