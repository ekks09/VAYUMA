<?php
/** VAYUMA Community rebuild — search (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('GET');
$conn->set_charset('utf8mb4');
$q = mb_strtolower(trim((string)($_GET['q'] ?? '')));
$type = (string)($_GET['type'] ?? 'posts');
if (mb_strlen($q) < 2) { vayuma_cm_json(true, ['items' => [], 'next_cursor' => null]); }
$tokens = array_slice(array_filter(preg_split('/\s+/', $q)), 0, 6);
$like = '%' . implode('%', array_map(function ($t) use ($conn) {
    return $conn->real_escape_string($t);
}, $tokens)) . '%';
if ($type === 'circles') {
    $res = $conn->query("SELECT slug, name, description, accent, member_count AS members FROM community_circles
      WHERE LOWER(name) LIKE '" . $conn->real_escape_string($like) . "' OR LOWER(description) LIKE '" . $conn->real_escape_string($like) . "' LIMIT 20");
} elseif ($type === 'people') {
    $res = $conn->query("SELECT id, handle, display_name, is_official FROM community_profiles
      WHERE (handle_lc LIKE '" . $conn->real_escape_string($like) . "' OR LOWER(display_name) LIKE '" . $conn->real_escape_string($like) . "') AND is_banned = 0 LIMIT 20");
} else {
    $res = $conn->query("SELECT p.*, a.handle AS author_handle, a.display_name AS author_display, a.is_official,
        0 AS my_vote, 0 AS i_saved, 0 AS i_follow
      FROM community_posts p JOIN community_profiles a ON a.id = p.author_id
      WHERE p.status = 'published' AND p.search_text LIKE '" . $conn->real_escape_string($like) . "'
      ORDER BY p.quality_score DESC, p.score DESC, p.id DESC LIMIT 20");
}
$items = [];
[$names, $accents] = vayuma_cm_circle_maps($conn);
while ($res && ($r = $res->fetch_assoc())) {
    // 2026-12-13 (user: community "then crashes"): raw circle/people rows used
    // to flow into the feed renderer as if they were posts and threw there.
    // They keep their shape but carry an explicit kind the client can skip.
    $items[] = isset($r['title'])
        ? vayuma_cm_post_object($r, $names, $accents)
        : ['kind' => $type === 'people' ? 'people' : 'circle'] + $r;
}
vayuma_cm_json(true, ['items' => $items, 'next_cursor' => null]);
