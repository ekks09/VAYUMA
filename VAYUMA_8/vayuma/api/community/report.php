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
$reason = vayuma_cm_str($in, 'reason', 24);
$note = vayuma_cm_str($in, 'note', 255);
if (!in_array($targetType, ['post','comment','profile'], true) || $targetId < 1) {
    vayuma_cm_fail('validation', 'Bad report payload.', 422);
}
if (!in_array($reason, ['spam','scam','harmful_advice','abuse','wrong_info','other'], true)) { $reason = 'other'; }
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
    if ((int)($row['n'] ?? 0) >= 3) {
        $conn->query("UPDATE {$table} SET status = 'hidden' WHERE id = {$targetId}");
        $res = $conn->query("SELECT author_id FROM {$table} WHERE id = {$targetId} LIMIT 1");
        $t = $res ? $res->fetch_assoc() : null;
        if ($t) {
            $stmt = $conn->prepare("INSERT INTO community_notifications (profile_id, type, meta) VALUES (?, 'mod_action', 'Your content is under review')");
            $aid = (int)$t['author_id'];
            $stmt->bind_param('i', $aid);
            $stmt->execute();
            $stmt->close();
        }
    }
}
vayuma_cm_json(true, ['ok' => true]);
