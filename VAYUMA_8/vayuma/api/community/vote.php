<?php
/**
 * VAYUMA — community post vote (AJAX).
 *
 * POST csrf_token + post_id + value (1 = upvote, -1 = downvote).
 * One vote per member per post — voting again replaces the previous vote.
 * No page reload: the feed widget posts here with fetch() and updates the
 * score pill in place. -> JSON { ok, score, up, down } or { ok:false, error }.
 */
session_start();
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/svg_glyphs.php';
require_once __DIR__ . '/../../lib/community_reddit.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function vayuma_vote_json(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    vayuma_vote_json(405, ['ok' => false, 'error' => 'Method not allowed.']);
}
if (!vayuma_csrf_valid()) {
    vayuma_vote_json(403, ['ok' => false, 'error' => 'Invalid security token.']);
}
if (empty($_SESSION['user_id'])) {
    vayuma_vote_json(401, ['ok' => false, 'error' => 'Sign in to vote.']);
}

$postId = (int)($_POST['post_id'] ?? 0);
$value = (int)($_POST['value'] ?? 0);
if ($postId < 1 || !in_array($value, [-1, 1], true)) {
    vayuma_vote_json(422, ['ok' => false, 'error' => 'A valid post_id and value are required.']);
}

$score = vayuma_cr_set_vote($conn, (int)$_SESSION['user_id'], $postId, $value);
vayuma_vote_json(200, ['ok' => true] + $score);
