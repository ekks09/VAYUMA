<?php
/** VAYUMA Community rebuild — report (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('POST');
vayuma_cm_require_csrf();
$conn->set_charset('utf8mb4');
$profile = vayuma_cm_profile($conn, true);
$pid = (int)$profile['id'];
vayuma_cm_rate_or_fail($conn, $pid, 'report', 30, 86400);
$in = array_merge($_POST, vayuma_cm_body_json());
$targetType = (string)($in['target_type'] ?? 'post');
$targetId = (int)($in['target_id'] ?? 0);
$postKey = strtolower(trim((string)($in['post_key'] ?? '')));
$reason = vayuma_cm_str($in, 'reason', 24);
$note = vayuma_cm_str($in, 'note', 255);
if (!in_array($targetType, ['post','comment','profile'], true)) {
    vayuma_cm_fail('validation', 'Bad report payload.', 422);
}
if (!in_array($reason, ['spam','scam','harmful_advice','abuse','wrong_info','other'], true)) { $reason = 'other'; }

// Artifact-backed external post: no community_posts row exists, so the
// report is recorded against the served 64-hex post_key (migration 023)
// with target_id 0. No author exists to notify; moderation reads the key.
$artifactPostKey = '';
if ($targetType === 'post' && $targetId < 1 && $postKey !== '') {
    if (!preg_match('/^[a-f0-9]{64}$/D', $postKey)) {
        vayuma_cm_fail('validation', 'Bad report payload.', 422);
    }
    require_once __DIR__ . '/../../includes/schema_guard.php';
    if (!vayuma_schema_has_column($conn, 'community_reports', 'post_key')) {
        vayuma_cm_fail('server', 'Reporting external posts requires the pending schema update.', 503);
    }
    $artifactPostKey = $postKey;
}
if ($targetId < 1 && $artifactPostKey === '') {
    vayuma_cm_fail('validation', 'Bad report payload.', 422);
}
// Resolve the target and its author server-side before recording a report; a
// caller-supplied ID alone must never create a notification or moderation row.
$allowedTables = ['post' => 'community_posts', 'comment' => 'community_comments', 'profile' => 'community_profiles'];
$allowedFields = [
    'post' => 'id, author_id',
    'comment' => 'id, author_id, post_id',
    'profile' => 'id, id AS author_id'
];
$targetTable = $allowedTables[$targetType] ?? null;
$targetFields = $allowedFields[$targetType] ?? null;
if (!$targetTable || !$targetFields) {
    vayuma_cm_fail('validation', 'Bad report payload.', 422);
}
if ($artifactPostKey !== '') {
    $target = null;
    $targetId = 0;
    $stmt = $conn->prepare('INSERT IGNORE INTO community_reports (reporter_id, target_type, target_id, reason, note, post_key) VALUES (?,?,?,?,?,?)');
    $stmt->bind_param('sisiss', $pid, $targetType, $targetId, $reason, $note, $artifactPostKey);
    $stmt->execute();
    $isNew = $stmt->affected_rows === 1;
    $stmt->close();
    vayuma_cm_json(true, ['ok' => true, 'recorded' => $isNew]);
}
$targetRes = $conn->prepare('SELECT ' . $targetFields . ' FROM ' . $targetTable . ' WHERE id = ? LIMIT 1');
$targetRes->bind_param('i', $targetId);
$targetRes->execute();
$target = $targetRes->get_result()->fetch_assoc();
$targetRes->close();
if (!$target) { vayuma_cm_fail('not_found', 'Report target not found.', 404); }
if ((int)$target['author_id'] === $pid) { vayuma_cm_fail('validation', 'You cannot report your own content.', 422); }
$stmt = $conn->prepare('INSERT IGNORE INTO community_reports (reporter_id, target_type, target_id, reason, note) VALUES (?,?,?,?,?)');
$stmt->bind_param('isiss', $pid, $targetType, $targetId, $reason, $note);
$stmt->execute();
$isNew = $stmt->affected_rows === 1;
$stmt->close();
if ($isNew && $targetType !== 'profile') {
    $table = $targetType === 'post' ? 'community_posts' : 'community_comments';
    $conn->query("UPDATE {$table} SET report_count = report_count + 1 WHERE id = {$targetId}");
    $res = $conn->query("SELECT COUNT(DISTINCT reporter_id) AS n FROM community_reports
      WHERE target_type = '" . $conn->real_escape_string($targetType) . "' AND target_id = {$targetId} AND status = 'open'");
    $row = $res ? $res->fetch_assoc() : null;
    if ((int)($row['n'] ?? 0) === 3) {
        $conn->query("UPDATE {$table} SET status = 'hidden' WHERE id = {$targetId}");
        $aid = (int)$target['author_id'];
        if ($aid > 0 && $aid !== $pid) {
            $linkedPostId = $targetType === 'post' ? $targetId : (int)($target['post_id'] ?? 0);
            $linkedPostId = $linkedPostId > 0 ? $linkedPostId : null;
            $stmt = $conn->prepare("INSERT INTO community_notifications (profile_id, type, actor_id, post_id, meta)
                VALUES (?, 'mod_action', ?, ?, 'Your content is under review')");
            $stmt->bind_param('iii', $aid, $pid, $linkedPostId);
            $stmt->execute();
            $stmt->close();
        }
    }
}
vayuma_cm_json(true, ['ok' => true]);
