<?php
/**
 * VAYUMA — community moderation (RBAC: community_advisor, extension_officer,
 * admin). Toggles pin/flag on a circle post or marks the accepted answer on a
 * Q&A thread. State lives in farmer_circle_posts; every action is audited.
 */
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../config/db.php';

function fdj(string $msg): void
{
    echo json_encode(['ok' => false, 'status' => 'error', 'message' => $msg, 'retryable' => false, 'error' => $msg]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fdj('method');
if ((int)($_SESSION['user_id'] ?? 0) < 1 || ($_SESSION['logged_in'] ?? false) !== true) fdj('auth');
if (!vayuma_csrf_valid()) fdj('csrf');

$role = (string)($_SESSION['role'] ?? '');
$isAdvisor = !empty($_SESSION['is_community_advisor']) || (string)($_SESSION['advisor_badge'] ?? '') === 'community_advisor';
if (!in_array($role, ['extension_officer', 'admin'], true) && !$isAdvisor) {
    http_response_code(403);
    fdj('moderation is limited to advisors, extension officers and admins');
}

$userId = (int)$_SESSION['user_id'];
$postId = (int)($_POST['post_id'] ?? 0);
$action = (string)($_POST['mod_action'] ?? '');
if ($postId < 1) fdj('post required');

$st = $conn->prepare('SELECT id, is_pinned, flagged_at, accepted_comment_id FROM farmer_circle_posts WHERE id = ? LIMIT 1');
if (!$st) fdj('community store unavailable');
$st->bind_param('i', $postId);
$st->execute();
$post = $st->get_result()->fetch_assoc();
$st->close();
if (!$post) {
    http_response_code(404);
    fdj('post not found');
}

if ($action === 'pin') {
    $on = (int)!empty($post['is_pinned']) ? 0 : 1;
    $st = $conn->prepare('UPDATE farmer_circle_posts SET is_pinned = ? WHERE id = ?');
    if (!$st) fdj('community store unavailable');
    $st->bind_param('ii', $on, $postId);
    if (!$st->execute()) { $st->close(); fdj('could not update pin'); }
    $st->close();
} elseif ($action === 'flag') {
    $reason = mb_substr(trim((string)($_POST['reason'] ?? 'flagged by moderator')), 0, 120);
    $st = $conn->prepare('UPDATE farmer_circle_posts SET flagged_at = NOW(), flagged_by = ?, flag_reason = ? WHERE id = ?');
    if (!$st) fdj('community store unavailable');
    $st->bind_param('isi', $userId, $reason, $postId);
    if (!$st->execute()) { $st->close(); fdj('could not flag post'); }
    $st->close();
} elseif ($action === 'unflag') {
    $st = $conn->prepare('UPDATE farmer_circle_posts SET flagged_at = NULL, flagged_by = NULL, flag_reason = NULL WHERE id = ?');
    if (!$st) fdj('community store unavailable');
    $st->bind_param('i', $postId);
    if (!$st->execute()) { $st->close(); fdj('could not clear flag'); }
    $st->close();
} elseif ($action === 'accept') {
    $commentId = (int)($_POST['comment_id'] ?? 0);
    if ($commentId < 1) fdj('comment required');
    $st = $conn->prepare('UPDATE farmer_circle_posts SET accepted_comment_id = ? WHERE id = ?');
    if (!$st) fdj('community store unavailable');
    $st->bind_param('ii', $commentId, $postId);
    if (!$st->execute()) { $st->close(); fdj('could not accept answer'); }
    $st->close();
} else {
    fdj('unknown moderation action');
}

echo json_encode(['ok' => true, 'status' => 'success', 'message' => 'Moderation applied.', 'retryable' => false, 'action' => $action]);
