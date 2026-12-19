<?php
/** VAYUMA Community rebuild — profile (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('GET');
$conn->set_charset('utf8mb4');
$handle = strtolower(trim((string)($_GET['handle'] ?? '')));
$tab = (string)($_GET['tab'] ?? 'posts');
$res = $conn->query("SELECT * FROM community_profiles WHERE handle_lc = '" . $conn->real_escape_string($handle) . "' LIMIT 1");
$prof = $res ? $res->fetch_assoc() : null;
if (!$prof) { vayuma_cm_fail('not_found', 'Farmer not found.', 404); }
$me = vayuma_cm_profile($conn);
$viewerPid = (int)($me['id'] ?? 0);
$targetPid = (int)$prof['id'];
$items = [];
if ($tab === 'comments') {
    $res = $conn->query("SELECT c.*, p.title AS post_title FROM community_comments c
      JOIN community_posts p ON p.id = c.post_id
      WHERE c.author_id = {$targetPid} AND c.status = 'published' ORDER BY c.id DESC LIMIT 20");
    while ($res && ($r = $res->fetch_assoc())) { $items[] = vayuma_cm_comment_object($r); }
} elseif ($tab === 'saved' && $viewerPid === $targetPid) {
    $savedSql = 'SELECT p.*, a.handle AS author_handle, a.display_name AS author_display, a.is_official,
        0 AS my_vote, 1 AS i_saved, 0 AS i_follow, bm.created_at AS saved_at
      FROM community_bookmarks bm
      JOIN community_posts p ON p.id = bm.post_id
      JOIN community_profiles a ON a.id = p.author_id
      WHERE bm.profile_id = ' . $targetPid;
    if (vayuma_cm_table_exists($conn, 'community_post_bookmarks')) {
        // Decoupled saves key on users.id with the 16-hex farmer post key.
        $savedSql .= ' UNION ALL
        SELECT p.*, a.handle AS author_handle, a.display_name AS author_display, a.is_official,
        0 AS my_vote, 1 AS i_saved, 0 AS i_follow, pb.created_at AS saved_at
      FROM community_post_bookmarks pb
      JOIN community_posts p ON p.id = CAST(CONV(pb.post_key, 16, 10) AS UNSIGNED)
      JOIN community_profiles a ON a.id = p.author_id
      WHERE pb.user_id = ' . (int)($prof['user_id'] ?? 0) . ' AND LENGTH(pb.post_key) = 16';
    }
    $savedSql .= ' ORDER BY saved_at DESC LIMIT 20';
    $res = $conn->query($savedSql);
    [$names, $accents] = vayuma_cm_circle_maps($conn);
    while ($res && ($r = $res->fetch_assoc())) { $items[] = vayuma_cm_post_object($r, $names, $accents); }
} else {
    $res = $conn->query('SELECT p.*, a.handle AS author_handle, a.display_name AS author_display, a.is_official,
        0 AS my_vote, 0 AS i_saved, 0 AS i_follow
      FROM community_posts p JOIN community_profiles a ON a.id = p.author_id
      WHERE p.author_id = ' . $targetPid . " AND (p.status = 'published' OR (p.status = 'pending_review' AND p.author_id = " . $viewerPid . ")) ORDER BY p.id DESC LIMIT 20");
    [$names, $accents] = vayuma_cm_circle_maps($conn);
    while ($res && ($r = $res->fetch_assoc())) { $items[] = vayuma_cm_post_object($r, $names, $accents); }
}
$isFollowing = false;
if ($viewerPid > 0 && $viewerPid !== $targetPid) {
    $res = $conn->query("SELECT 1 FROM community_follows WHERE follower_id = {$viewerPid} AND following_id = {$targetPid} LIMIT 1");
    $isFollowing = (bool)($res && $res->fetch_assoc());
}
vayuma_cm_json(true, [
    'profile' => [
        'handle' => (string)$prof['handle'],
        'display_name' => (string)$prof['display_name'],
        'bio' => (string)$prof['bio'],
        'county' => $prof['county'],
        'is_official' => (int)$prof['is_official'] === 1,
        'post_karma' => (int)$prof['post_karma'],
        'comment_karma' => (int)$prof['comment_karma'],
        'followers_count' => (int)$prof['followers_count'],
        'following_count' => (int)$prof['following_count'],
        'is_following' => $isFollowing,
        'is_me' => $viewerPid === $targetPid,
    ],
    'items' => $items,
    'next_cursor' => null,
]);
