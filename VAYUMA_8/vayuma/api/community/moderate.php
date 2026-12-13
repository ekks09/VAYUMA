<?php
/** VAYUMA Community rebuild — moderation actions (spec §10.4, admin only). */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('POST');
vayuma_cm_require_csrf();
$conn->set_charset('utf8mb4');

$isAdmin = (int)($_SESSION['role_id'] ?? 0) === 1 || !empty($_SESSION['is_admin']);
if (!$isAdmin) {
    vayuma_cm_fail('auth_required', 'Moderators only.', 403);
}

$in = array_merge($_POST, vayuma_cm_body_json());
$action = vayuma_cm_str($in, 'action', 16);
$targetType = vayuma_cm_str($in, 'target_type', 12);
$targetId = (int)($in['target_id'] ?? 0);
$reason = vayuma_cm_str($in, 'reason', 120);
if ($targetId < 1 || !in_array($targetType, ['post','comment','profile'], true)) {
    vayuma_cm_fail('validation', 'Bad payload.', 422);
}

switch ($action) {
    case 'approve':
    case 'hide':
    case 'remove':
        if ($targetType === 'profile') {
            vayuma_cm_fail('validation', 'Use ban for profiles.', 422);
        }
        $table = $targetType === 'post' ? 'community_posts' : 'community_comments';
        $status = $action === 'approve' ? 'published' : ($action === 'hide' ? 'hidden' : 'removed');
        $conn->query("UPDATE {$table} SET status = '{$status}' WHERE id = {$targetId}");
        break;
    case 'ban':
        $conn->query('UPDATE community_profiles SET is_banned = 1 WHERE id = ' . $targetId);
        break;
    case 'dismiss':
        $conn->query("UPDATE community_reports SET status = 'dismissed' WHERE target_id = {$targetId}");
        break;
    default:
        vayuma_cm_fail('validation', 'Unknown action.', 422);
}

// Author notification with the reason (spec §10.4).
$authorId = 0;
if ($targetType === 'post') {
    $res = $conn->query('SELECT author_id FROM community_posts WHERE id = ' . $targetId . ' LIMIT 1');
    $row = $res ? $res->fetch_assoc() : null;
    $authorId = (int)($row['author_id'] ?? 0);
} elseif ($targetType === 'comment') {
    $res = $conn->query('SELECT author_id FROM community_comments WHERE id = ' . $targetId . ' LIMIT 1');
    $row = $res ? $res->fetch_assoc() : null;
    $authorId = (int)($row['author_id'] ?? 0);
}
if ($authorId > 0 && $action !== 'dismiss') {
    $meta = mb_substr(ucfirst($action) . ($reason !== '' ? ': ' . $reason : ''), 0, 255);
    $stmt = $conn->prepare("INSERT INTO community_notifications (profile_id, type, meta) VALUES (?, 'mod_action', ?)");
    $stmt->bind_param('is', $authorId, $meta);
    $stmt->execute();
    $stmt->close();
}
vayuma_cm_json(true, ['ok' => true]);
