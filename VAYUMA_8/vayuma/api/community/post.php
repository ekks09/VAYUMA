<?php
/** VAYUMA Community rebuild — post (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
require_once __DIR__ . '/../../lib/community/feed_artifact.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('GET');
$conn->set_charset('utf8mb4');
$id = (int)($_GET['id'] ?? 0);
$postKey = strtolower(trim((string)($_GET['post_key'] ?? '')));
if ($postKey !== '') {
    if (!preg_match('/^[a-f0-9]{16,64}$/', $postKey)) { vayuma_cm_fail('validation', 'Invalid post key.', 422); }
    $artifactResult = vayuma_cm_load_feed_artifact();
    if (empty($artifactResult['ok'])) { vayuma_cm_fail((string)($artifactResult['code'] ?? 'server'), (string)($artifactResult['message'] ?? 'Post unavailable.'), 503); }
    $source = null;
    foreach ($artifactResult['artifact']['posts'] as $candidate) {
        if (is_array($candidate) && hash_equals($postKey, (string)($candidate['post_key'] ?? ''))) { $source = $candidate; break; }
    }
    if (!$source) { vayuma_cm_fail('not_found', 'Post not found.', 404); }
    $body = strip_external_links_php((string)($source['summary'] ?? $source['body'] ?? ''));
    $paragraphs = [];
    foreach (($source['body_paragraphs'] ?? []) as $paragraph) {
        if (is_string($paragraph) && ($clean = strip_external_links_php($paragraph)) !== '') $paragraphs[] = $clean;
    }
    $imagePath = vayuma_cm_is_local_image_path((string)($source['image_url'] ?? '')) ? (string)$source['image_url'] : '';
    $metrics = ['upvotes' => 0, 'downvotes' => 0, 'score' => 0, 'comment_count' => 0];
    $stmt = $conn->prepare('SELECT upvotes, downvotes, score, comment_count FROM community_post_metrics WHERE post_key = ? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('s', $postKey);
        $stmt->execute();
        $metricRow = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($metricRow) foreach ($metrics as $field => $_) $metrics[$field] = (int)($metricRow[$field] ?? 0);
    }
    $viewerUserId = vayuma_cm_user_id();
    $userVote = 0;
    $bookmarked = 0;
    if ($viewerUserId > 0) {
        $viewerStmt = $conn->prepare('SELECT vote FROM community_post_votes WHERE user_id=? AND post_key=? LIMIT 1');
        if ($viewerStmt) {
            $viewerStmt->bind_param('is', $viewerUserId, $postKey);
            $viewerStmt->execute();
            $userVote = (int)($viewerStmt->get_result()->fetch_assoc()['vote'] ?? 0);
            $viewerStmt->close();
        }
        $savedStmt = $conn->prepare('SELECT 1 FROM community_post_bookmarks WHERE user_id=? AND post_key=? LIMIT 1');
        if ($savedStmt) {
            $savedStmt->bind_param('is', $viewerUserId, $postKey);
            $savedStmt->execute();
            $bookmarked = $savedStmt->get_result()->fetch_assoc() ? 1 : 0;
            $savedStmt->close();
        }
    }
    $postType = strtolower(trim((string)($source['post_type'] ?? 'vc_guide')));
    if (!in_array($postType, ['vc_guide', 'vc_alert', 'vc_market', 'farmer_live'], true)) $postType = 'vc_guide';
    $sourceName = strip_external_links_php((string)($source['source_name'] ?? ($source['desk_label'] ?? '')));
    $sourceTitle = strip_external_links_php((string)($source['source_title'] ?? ($source['title'] ?? '')));
    $licenseTier = strip_external_links_php((string)($source['source_license_tier'] ?? ''));
    $sourceLicense = $licenseTier === 'cc_by_4_0_attribution_required' ? 'CC BY 4.0 (attribution required)' : $licenseTier;
    $createdAt = strip_external_links_php((string)($source['created_at'] ?? ''));
    $artifactPost = [
        'id' => $postKey, 'post_key' => $postKey, 'type' => $postType,
        'flair' => strip_external_links_php((string)($source['flair'] ?? 'guide')),
        'circle_slug' => strip_external_links_php((string)($source['circle_slug'] ?? '')),
        'title' => strip_external_links_php((string)($source['title'] ?? 'Community post')),
        'body' => $body, 'body_paragraphs' => $paragraphs, 'image_path' => $imagePath,
        'desk_label' => strip_external_links_php((string)($source['desk_label'] ?? 'VAYUMA Desk')),
        'source_name' => $sourceName, 'source_title' => $sourceTitle,
        'source_license_tier' => $licenseTier,
        'source' => ['name' => $sourceName, 'title' => $sourceTitle, 'url' => '', 'license' => $sourceLicense, 'year' => null],
        'county' => strip_external_links_php((string)($source['county_tag'] ?? $source['county'] ?? '')),
        'risk_tier' => strip_external_links_php((string)($source['risk_tier'] ?? 'A')),
        'created_at' => $createdAt, 'display_time' => vayuma_cm_display_time($postType, $createdAt),
        'badges' => [], 'score' => $metrics['score'], 'comment_count' => $metrics['comment_count'],
        'upvotes' => $metrics['upvotes'], 'downvotes' => $metrics['downvotes'],
        'user_vote' => $userVote, 'bookmarked' => $bookmarked,
    ];
    if (vayuma_cm_contains_prohibited_reference($artifactPost)) { vayuma_cm_fail('server', 'Post failed safety check.', 500); }
    vayuma_cm_json(true, ['post' => $artifactPost]);
}
if ($id < 1) { vayuma_cm_fail('validation', 'Missing post id.', 422); }
$profile = vayuma_cm_profile($conn);
$pid = (int)($profile['id'] ?? 0);
$viewerUid = (int)($profile['user_id'] ?? 0);
$decoupledVoteJoin = ($viewerUid > 0 && vayuma_cm_table_exists($conn, 'community_post_votes'))
    ? " LEFT JOIN community_post_votes pv ON pv.post_key = LPAD(HEX(p.id), 16, '0') AND pv.user_id = {$viewerUid}" : '';
$decoupledBmJoin = ($viewerUid > 0 && vayuma_cm_table_exists($conn, 'community_post_bookmarks'))
    ? " LEFT JOIN community_post_bookmarks pb ON pb.post_key = LPAD(HEX(p.id), 16, '0') AND pb.user_id = {$viewerUid}" : '';
// Legacy profile-keyed joins are optional, exactly as in Feed.php's
// hydration: on a database where 020 (or the 12-14 rebuild) has not created
// community_votes / community_bookmarks / community_follows, an unguarded
// JOIN made the whole query fail and every post read as a false 404.
$legacyVoteJoin = vayuma_cm_table_exists($conn, 'community_votes')
    ? " LEFT JOIN community_votes v ON v.profile_id = {$pid} AND v.target_type = 'post' AND v.target_id = p.id" : '';
$legacyBmJoin = vayuma_cm_table_exists($conn, 'community_bookmarks')
    ? " LEFT JOIN community_bookmarks bm ON bm.profile_id = {$pid} AND bm.post_id = p.id" : '';
$followJoin = vayuma_cm_table_exists($conn, 'community_follows')
    ? " LEFT JOIN community_follows f ON f.follower_id = {$pid} AND f.following_id = p.author_id" : '';
$voteExprs = [];
if ($decoupledVoteJoin !== '') { $voteExprs[] = 'pv.vote'; }
if ($legacyVoteJoin !== '') { $voteExprs[] = 'v.vote'; }
$voteExprs[] = '0';
if ($decoupledBmJoin !== '' && $legacyBmJoin !== '') {
    $savedExpr = 'CASE WHEN COALESCE(pb.post_key, bm.post_id) IS NULL THEN 0 ELSE 1 END';
} elseif ($decoupledBmJoin !== '') {
    $savedExpr = 'CASE WHEN pb.post_key IS NULL THEN 0 ELSE 1 END';
} elseif ($legacyBmJoin !== '') {
    $savedExpr = 'CASE WHEN bm.post_id IS NULL THEN 0 ELSE 1 END';
} else {
    $savedExpr = '0';
}
$followExpr = $followJoin !== '' ? 'CASE WHEN f.following_id IS NULL THEN 0 ELSE 1 END' : '0';
$res = $conn->query('SELECT p.*, a.handle AS author_handle, a.display_name AS author_display, a.is_official,
    COALESCE(' . implode(', ', $voteExprs) . ') AS my_vote,
    ' . $savedExpr . ' AS i_saved,
    ' . $followExpr . ' AS i_follow
  FROM community_posts p
  JOIN community_profiles a ON a.id = p.author_id'
  . $legacyVoteJoin . $legacyBmJoin . $followJoin
  . $decoupledVoteJoin . $decoupledBmJoin . '
  WHERE p.id = ' . $id . " LIMIT 1");
$row = $res ? $res->fetch_assoc() : null;
if (!$row) { vayuma_cm_fail('not_found', 'Post not found.', 404); }
$own = $pid > 0 && (int)$row['author_id'] === $pid;
if ($row['status'] !== 'published' && !$own) {
    vayuma_cm_fail('not_found', 'Post not found.', 404);
}
[$names, $accents] = vayuma_cm_circle_maps($conn);
vayuma_cm_json(true, ['post' => vayuma_cm_post_object($row, $names, $accents)]);
