<?php
/**
 * VAYUMA — Community post votes (Reddit-style up / down).
 * POST: post_id, value (1 | -1 | 0 = retract), csrf_token.
 * JSON: { ok, score, mine }. Requires sign-in + completed setup.
 */
session_start();
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../lib/value_chain_community.php';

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
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    vayuma_vote_json(401, ['ok' => false, 'error' => 'Please sign in again.']);
}
if (!vayuma_csrf_valid()) {
    vayuma_vote_json(403, ['ok' => false, 'error' => 'Your session expired. Refresh the page and try again.']);
}

$userId = (int)$_SESSION['user_id'];
if (!vayuma_vc_setup_complete($conn, $userId)) {
    vayuma_vote_json(403, ['ok' => false, 'error' => 'setup_incomplete']);
}

$postId = (int)($_POST['post_id'] ?? 0);
$value = (int)($_POST['value'] ?? 99);
if ($postId < 1 || !in_array($value, [-1, 0, 1], true)) {
    vayuma_vote_json(422, ['ok' => false, 'error' => 'That vote is not valid.']);
}
if (!vayuma_vc_can_view_post($conn, $userId, $postId, (string)($_POST['feed_scope'] ?? 'local'))) {
    vayuma_vote_json(404, ['ok' => false, 'error' => 'Post not found.']);
}

$score = vayuma_vc_set_vote($conn, $userId, $postId, $value);
if ($score === null) {
    vayuma_vote_json(200, ['ok' => true, 'unavailable' => true, 'score' => 0, 'mine' => null, 'message' => 'Voting needs the community_post_votes table (SQL provided with the release).']);
}
vayuma_vote_json(200, ['ok' => true, 'score' => $score, 'mine' => $value === 0 ? null : $value]);
