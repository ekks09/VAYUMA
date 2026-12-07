<?php
session_start();
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../lib/value_chain_community.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function vayuma_reaction_json(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    vayuma_reaction_json(405, ['ok' => false, 'error' => 'Method not allowed.']);
}
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    vayuma_reaction_json(401, ['ok' => false, 'error' => 'Please sign in again.']);
}
if (!vayuma_csrf_valid()) {
    vayuma_reaction_json(403, ['ok' => false, 'error' => 'Your session expired. Refresh the page and try again.']);
}

$userId = (int)$_SESSION['user_id'];
if (!vayuma_vc_setup_complete($conn, $userId)) {
    vayuma_reaction_json(403, ['ok' => false, 'error' => 'setup_incomplete']);
}
$postId = (int)($_POST['post_id'] ?? 0);
$reactionType = trim((string)($_POST['reaction_type'] ?? ''));
$activeRaw = (string)($_POST['active'] ?? '');
$scope = (string)($_POST['feed_scope'] ?? 'local');
if ($postId < 1 || !in_array($reactionType, ['like', 'support', 'insightful'], true)
    || !in_array($activeRaw, ['0', '1'], true)
    || !in_array($scope, ['local', 'all', 'following'], true)) {
    vayuma_reaction_json(422, ['ok' => false, 'error' => 'That reaction is not valid.']);
}
if (!vayuma_vc_can_view_post($conn, $userId, $postId, $scope)) {
    vayuma_reaction_json(403, ['ok' => false, 'error' => 'You cannot react to this post.']);
}

$active = $activeRaw === '1';
$count = vayuma_vc_set_reaction($conn, $userId, $postId, $reactionType, $active, $scope);
if ($count === null) {
    error_log('VAYUMA community reaction update failed.');
    vayuma_reaction_json(503, ['ok' => false, 'error' => 'Reactions are unavailable right now.']);
}
vayuma_reaction_json(200, [
    'ok' => true,
    'reaction_type' => $reactionType,
    'active' => $active,
    'count' => $count,
]);
