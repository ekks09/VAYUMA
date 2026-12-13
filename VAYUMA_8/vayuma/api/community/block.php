<?php
/** VAYUMA Community rebuild — block (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('POST');
vayuma_cm_require_csrf();
$conn->set_charset('utf8mb4');
$profile = vayuma_cm_profile($conn, true);
$pid = (int)$profile['id'];
$in = array_merge($_POST, vayuma_cm_body_json());
$handle = strtolower(vayuma_cm_str($in, 'handle', 20));
$block = !empty($in['block']);
$res = $conn->query("SELECT id FROM community_profiles WHERE handle_lc = '" . $conn->real_escape_string($handle) . "' LIMIT 1");
$target = $res ? $res->fetch_assoc() : null;
if (!$target) { vayuma_cm_fail('not_found', 'Farmer not found.', 404); }
$tid = (int)$target['id'];
if ($block) {
    $stmt = $conn->prepare('INSERT IGNORE INTO community_blocks (blocker_id, blocked_id) VALUES (?,?)');
    $stmt->bind_param('ii', $pid, $tid);
} else {
    $stmt = $conn->prepare('DELETE FROM community_blocks WHERE blocker_id = ? AND blocked_id = ?');
    $stmt->bind_param('ii', $pid, $tid);
}
$stmt->execute();
$stmt->close();
unset($_SESSION['cm_snap']);
vayuma_cm_json(true, ['ok' => true]);
