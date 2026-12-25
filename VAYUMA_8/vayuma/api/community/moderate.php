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
$currentProfile = vayuma_cm_profile($conn, false);
$actorId = (int)($currentProfile['id'] ?? 0);
$changed = false;
if ($targetId < 1 || !in_array($targetType, ['post','comment','profile'], true)) {
    vayuma_cm_fail('validation', 'Bad payload.', 422);
}

// Allowlist tables and statuses — never interpolate user input into SQL identifiers.
$allowedTables = ['post' => 'community_posts', 'comment' => 'community_comments'];
$allowedStatuses = ['approve' => 'published', 'hide' => 'hidden', 'remove' => 'removed'];
$table = $allowedTables[$targetType] ?? null;
$status = $allowedStatuses[$action] ?? null;
if (!$table || !$status) {
    vayuma_cm_fail('validation', 'Bad payload.', 422);
}

switch ($action) {
    case 'approve':
    case 'hide':
    case 'remove':
        if ($targetType === 'profile') {
            vayuma_cm_fail('validation', 'Use ban for profiles.', 422);
        }
        $stmt = $conn->prepare("UPDATE $table SET status = ? WHERE id = ?");
        if (!$stmt) vayuma_cm_fail('server', 'Community moderation is temporarily unavailable.', 503);
        $stmt->bind_param('si', $status, $targetId);
        $changed = $stmt->execute() && $stmt->affected_rows > 0;
        $stmt->close();
        break;
    case 'ban':
        $changed = $conn->query('UPDATE community_profiles SET is_banned = 1 WHERE id = ' . $targetId) && $conn->affected_rows > 0;
        break;
    case 'dismiss':
        $conn->query("UPDATE community_reports SET status = 'dismissed' WHERE target_id = {$targetId}");
        break;
    default:
        vayuma_cm_fail('validation', 'Unknown action.', 422);
}

// Author notification with the reason (spec §10.4).
$authorId = 0;
$linkedPostId = null;
if ($targetType === 'post') {
    $res = $conn->query('SELECT author_id FROM community_posts WHERE id = ' . $targetId . ' LIMIT 1');
    $row = $res ? $res->fetch_assoc() : null;
    $authorId = (int)($row['author_id'] ?? 0);
    $linkedPostId = $targetId;
} elseif ($targetType === 'comment') {
    $res = $conn->query('SELECT author_id, post_id FROM community_comments WHERE id = ' . $targetId . ' LIMIT 1');
    $row = $res ? $res->fetch_assoc() : null;
    $authorId = (int)($row['author_id'] ?? 0);
    $linkedPostId = (int)($row['post_id'] ?? 0) ?: null;
} elseif ($targetType === 'profile') {
    $authorId = $targetId;
}
if ($changed && $authorId > 0 && $authorId !== $actorId && $action !== 'dismiss') {
    $meta = mb_substr(ucfirst($action) . ($reason !== '' ? ': ' . $reason : ''), 0, 255);
    $stmt = $conn->prepare("INSERT INTO community_notifications (profile_id, type, actor_id, post_id, meta)
        VALUES (?, 'mod_action', ?, ?, ?)");
    $stmt->bind_param('iiis', $authorId, $actorId, $linkedPostId, $meta);
    $stmt->execute();
    $stmt->close();
}
vayuma_cm_json(true, ['ok' => true]);
