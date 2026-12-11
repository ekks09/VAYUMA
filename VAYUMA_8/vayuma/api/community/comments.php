<?php
/**
 * VAYUMA — community comment thread (AJAX).
 *
 * GET  ?post_id=N          -> JSON { ok, html, count } — nested thread.
 * POST csrf_token + post_id + parent_comment_id + body
 *                          -> JSON { ok, html, count } — adds one comment
 *                             (parent_comment_id creates a nested reply).
 */
session_start();
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/svg_glyphs.php';
require_once __DIR__ . '/../../lib/community_reddit.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function vayuma_cr_comment_json(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$postId = (int)($_REQUEST['post_id'] ?? 0);
if ($postId < 1) {
    vayuma_cr_comment_json(400, ['ok' => false, 'error' => 'Missing post_id.']);
}

if ($method === 'GET') {
    $comments = vayuma_cr_fetch_comments($conn, $postId);
    vayuma_cr_comment_json(200, [
        'ok' => true,
        'html' => vayuma_cr_render_thread($comments, 'en'),
        'count' => count($comments),
    ]);
}

if ($method !== 'POST') {
    header('Allow: GET, POST');
    vayuma_cr_comment_json(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

if (!vayuma_csrf_valid()) {
    vayuma_cr_comment_json(403, ['ok' => false, 'error' => 'Invalid security token.']);
}
if (empty($_SESSION['user_id'])) {
    vayuma_cr_comment_json(401, ['ok' => false, 'error' => 'Sign in to comment.']);
}

$body = mb_substr(trim((string)($_POST['body'] ?? '')), 0, 2000);
if ($body === '') {
    vayuma_cr_comment_json(422, ['ok' => false, 'error' => 'Write a comment first.']);
}
$parent = isset($_POST['parent_comment_id']) && (int)$_POST['parent_comment_id'] > 0
    ? (int)$_POST['parent_comment_id']
    : null;

if (vayuma_cr_insert_comment($conn, $postId, (int)$_SESSION['user_id'], $parent, $body) < 1) {
    vayuma_cr_comment_json(500, ['ok' => false, 'error' => 'Comment could not be saved.']);
}

$comments = vayuma_cr_fetch_comments($conn, $postId);
vayuma_cr_comment_json(200, [
    'ok' => true,
    'html' => vayuma_cr_render_thread($comments, 'en'),
    'count' => count($comments),
]);
