<?php
/** VAYUMA Community rebuild — follow (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('POST');
vayuma_cm_require_csrf();
$conn->set_charset('utf8mb4');
$profile = vayuma_cm_profile($conn, true);
$pid = (int)$profile['id'];
vayuma_cm_rate_or_fail($conn, $pid, 'follow', 100, 86400);
$in = array_merge($_POST, vayuma_cm_body_json());
$handle = strtolower(vayuma_cm_str($in, 'handle', 20));
$follow = !empty($in['follow']);
$res = $conn->query("SELECT id FROM community_profiles WHERE handle_lc = '" . $conn->real_escape_string($handle) . "' LIMIT 1");
$target = $res ? $res->fetch_assoc() : null;
if (!$target) { vayuma_cm_fail('not_found', 'Farmer not found.', 404); }
$tid = (int)$target['id'];
if ($tid === $pid) { vayuma_cm_fail('validation', 'You cannot follow yourself.', 422); }
if ($follow) {
    $stmt = $conn->prepare('INSERT IGNORE INTO community_follows (follower_id, following_id) VALUES (?,?)');
    $stmt->bind_param('ii', $pid, $tid);
    $stmt->execute();
    $inserted = $stmt->affected_rows === 1;
    $stmt->close();
    if ($inserted) {
        $conn->query('UPDATE community_profiles SET followers_count = followers_count + 1 WHERE id = ' . $tid);
        $conn->query('UPDATE community_profiles SET following_count = following_count + 1 WHERE id = ' . $pid);
    }
    // Emit one notification only for a genuinely new follow. INSERT IGNORE
    // keeps repeat POSTs idempotent, and the notification is recipient-scoped.
    if ($inserted) {
        $stmt = $conn->prepare("INSERT INTO community_notifications (profile_id, type, actor_id) VALUES (?, 'follow', ?)");
        $stmt->bind_param('ii', $tid, $pid);
        $stmt->execute();
        $stmt->close();
    }
} else {
    $stmt = $conn->prepare('DELETE FROM community_follows WHERE follower_id = ? AND following_id = ?');
    $stmt->bind_param('ii', $pid, $tid);
    $stmt->execute();
    if ($stmt->affected_rows > 0) {
        $conn->query('UPDATE community_profiles SET followers_count = GREATEST(0, followers_count - 1) WHERE id = ' . $tid);
        $conn->query('UPDATE community_profiles SET following_count = GREATEST(0, following_count - 1) WHERE id = ' . $pid);
    }
    $stmt->close();
}
$res = $conn->query('SELECT followers_count FROM community_profiles WHERE id = ' . $tid . ' LIMIT 1');
$row = $res ? $res->fetch_assoc() : null;
vayuma_cm_json(true, ['following' => $follow, 'followers_count' => (int)($row['followers_count'] ?? 0)]);
