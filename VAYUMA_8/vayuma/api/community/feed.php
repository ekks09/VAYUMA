<?php
/**
 * VAYUMA Community — feed (decoupled, zero external links).
 *
 * Reads posts from artifacts/community_feed_current.json (produced by
 * scripts/community_seed_pipeline/refresh_feed.py) instead of community_posts.
 * Social metrics (upvotes/downvotes/score/comment_count) come from
 * community_post_metrics; caller's vote from community_post_votes.
 *
 * Returned fields are strictly allowlisted: post_key, circle_slug, title,
 * summary, body_paragraphs, image_path, image_alt, published_at, desk_label,
 * upvotes, downvotes, score, user_vote, comment_count. Zero http(s):// links.
 *
 * Envelope: { ok, data | error }.
 */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../config/db.php';

vayuma_cm_method('GET');
$conn->set_charset('utf8mb4');

$uid = vayuma_cm_user_id();
$profile = vayuma_cm_profile($conn);
$pid = (int)($profile['id'] ?? 0);

$circle = strtolower(trim((string)($_GET['circle'] ?? '')));
$cursor = (string)($_GET['cursor'] ?? '');
$limit = max(1, min(VAYUMA_CM_PAGE_MAX, (int)($_GET['limit'] ?? VAYUMA_CM_PAGE_DEFAULT)));

// --- Load artifact ---------------------------------------------------------
$artifactPath = __DIR__ . '/../../../scripts/community_seed_pipeline/artifacts/community_feed_current.json';
if (!is_file($artifactPath)) {
    vayuma_cm_fail('migrate', 'Community feed artifact not yet built. Run refresh_feed.py once.', 503);
}
$artifact = json_decode(file_get_contents($artifactPath), true);
if (!is_array($artifact) || !isset($artifact['posts']) || !is_array($artifact['posts'])) {
    vayuma_cm_fail('server', 'Community feed artifact is malformed.', 503);
}
$posts = $artifact['posts'];

// --- Filter by circle -------------------------------------------------------
if ($circle !== '') {
    $posts = array_values(array_filter($posts, fn($p) => (string)($p['circle_slug'] ?? '') === $circle));
}

// --- Cursor pagination (post_key based) ------------------------------------
if ($cursor !== '') {
    $found = false;
    foreach ($posts as $i => $p) {
        if ((string)($p['post_key'] ?? '') === $cursor) {
            $posts = array_slice($posts, $i + 1);
            $found = true;
            break;
        }
    }
    if (!$found) {
        $posts = [];
    }
}
$pagePosts = array_slice($posts, 0, $limit);
$nextCursor = count($posts) > $limit ? (string)($pagePosts[count($pagePosts) - 1]['post_key'] ?? '') : '';

// --- Batch metrics lookup (IN (...) to cut TiDB RU burn) -------------------
$postKeys = array_values(array_unique(array_map(fn($p) => (string)($p['post_key'] ?? ''), $pagePosts)));
$metrics = [];
$userVotes = [];

if ($postKeys !== []) {
    $keyList = implode(',', array_fill(0, count($postKeys), '?'));
    $stmt = $conn->prepare("SELECT post_key, upvotes, downvotes, score, comment_count FROM community_post_metrics WHERE post_key IN ($keyList)");
    $stmt->bind_param(str_repeat('s', count($postKeys)), ...$postKeys);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($res && ($r = $res->fetch_assoc())) {
        $metrics[(string)$r['post_key']] = [
            'upvotes' => (int)$r['upvotes'],
            'downvotes' => (int)$r['downvotes'],
            'score' => (int)$r['score'],
            'comment_count' => (int)$r['comment_count'],
        ];
    }
    $stmt->close();

    if ($uid > 0) {
        $stmt = $conn->prepare("SELECT post_key, vote FROM community_post_votes WHERE user_id = ? AND post_key IN ($keyList)");
        $stmt->bind_param('i' . str_repeat('s', count($postKeys)), $uid, ...$postKeys);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($res && ($r = $res->fetch_assoc())) {
            $userVotes[(string)$r['post_key']] = (int)$r['vote'];
        }
        $stmt->close();
    }
}

// --- Build allowlisted output ---------------------------------------------
$out = [];
foreach ($pagePosts as $p) {
    $pk = (string)($p['post_key'] ?? '');
    $m = $metrics[$pk] ?? ['upvotes' => 0, 'downvotes' => 0, 'score' => 0, 'comment_count' => 0];
    $body = strip_external_links_php((string)($p['body'] ?? ''));
    $paras = is_array($p['body_paragraphs'] ?? null) ? $p['body_paragraphs'] : [$body];
    $paras = array_values(array_filter(array_map('strip_external_links_php', $paras)));
    $out[] = [
        'post_key' => $pk,
        'circle_slug' => (string)($p['circle_slug'] ?? ''),
        'title' => strip_external_links_php((string)($p['title'] ?? '')),
        'summary' => strip_external_links_php((string)($p['body'] ?? '')),
        'body_paragraphs' => array_values($paras),
        'image_path' => (string)($p['image_url'] ?? ''),   // mirrored local path, never http(s)://
        'image_alt' => strip_external_links_php((string)($p['title'] ?? '')),
        'published_at' => (string)($p['created_at'] ?? ''),
        'desk_label' => strip_external_links_php((string)($p['desk_label'] ?? 'VAYUMA Desk')),
        'upvotes' => $m['upvotes'],
        'downvotes' => $m['downvotes'],
        'score' => $m['score'],
        'user_vote' => $userVotes[$pk] ?? 0,
        'comment_count' => $m['comment_count'],
    ];
}

// --- Zero-link security assertion (fails closed) ---------------------------
$serialized = json_encode($out, JSON_UNESCAPED_UNICODE);
if (str_contains($serialized, 'http://') || str_contains($serialized, 'https://')
    || str_contains($serialized, 'source_url') || str_contains($serialized, 'external_url')) {
    error_log('VAYUMA community feed zero-link violation detected');
    vayuma_cm_fail('server', 'Feed failed safety check.', 500);
}

// --- ETag + Cache-Control --------------------------------------------------
$etag = '"' . sha1($serialized . $circle . $cursor . $uid) . '"';
header('ETag: ' . $etag);
if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && $_SERVER['HTTP_IF_NONE_MATCH'] === $etag) {
    http_response_code(304);
    header('Cache-Control: public, max-age=300');
    exit;
}
header('Cache-Control: public, max-age=60, must-revalidate');

vayuma_cm_json(true, [
    'posts' => $out,
    'next_cursor' => $nextCursor,
    'circle' => $circle,
    'count' => count($out),
]);

/**
 * Strip raw URLs and anchor tags from a string (PHP mirror of the Python
 * strip_external_links used by curate_and_dedupe.py).
 */
function strip_external_links_php(string $text): string
{
    if ($text === '') {
        return $text;
    }
    $text = preg_replace('/<a\s+[^>]*href="[^"]*"[^>]*>(.*?)<\/a>/is', '$1', $text);
    $text = preg_replace('/https?:\/\/[^\s<>"\']+/i', '', $text);
    $text = preg_replace('/\s+/', ' ', $text);
    return trim($text);
}
