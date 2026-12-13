<?php
/** VAYUMA Community rebuild — circle_join (spec §8). Envelope: {ok,data|error}. */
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
$slug = strtolower(vayuma_cm_str($in, 'slug', 32));
$action = vayuma_cm_str($in, 'action', 8);
if (!in_array($action, ['join','leave','mute','unmute'], true)) { vayuma_cm_fail('validation', 'Bad action.', 422); }
$res = $conn->query("SELECT slug FROM community_circles WHERE slug = '" . $conn->real_escape_string($slug) . "' LIMIT 1");
if (!$res || !$res->fetch_assoc()) { vayuma_cm_fail('not_found', 'Circle not found.', 404); }
switch ($action) {
    case 'join':
        $stmt = $conn->prepare('INSERT INTO community_circle_members (profile_id, circle_slug, muted) VALUES (?,?,0)
          ON DUPLICATE KEY UPDATE muted = 0');
        $stmt->bind_param('is', $pid, $slug);
        $stmt->execute();
        $newRow = $stmt->affected_rows === 1;
        $stmt->close();
        if ($newRow) { $conn->query("UPDATE community_circles SET member_count = member_count + 1 WHERE slug = '" . $conn->real_escape_string($slug) . "'"); }
        break;
    case 'leave':
        $stmt = $conn->prepare('DELETE FROM community_circle_members WHERE profile_id = ? AND circle_slug = ?');
        $stmt->bind_param('is', $pid, $slug);
        $stmt->execute();
        $gone = $stmt->affected_rows > 0;
        $stmt->close();
        if ($gone) { $conn->query("UPDATE community_circles SET member_count = GREATEST(0, member_count - 1) WHERE slug = '" . $conn->real_escape_string($slug) . "'"); }
        break;
    case 'mute':
    case 'unmute':
        $m = $action === 'mute' ? 1 : 0;
        $stmt = $conn->prepare('INSERT INTO community_circle_members (profile_id, circle_slug, muted) VALUES (?,?,?)
          ON DUPLICATE KEY UPDATE muted = ?');
        $stmt->bind_param('isii', $pid, $slug, $m, $m);
        $stmt->execute();
        $stmt->close();
        break;
}
unset($_SESSION['cm_snap']);
$res = $conn->query("SELECT member_count FROM community_circles WHERE slug = '" . $conn->real_escape_string($slug) . "' LIMIT 1");
$row = $res ? $res->fetch_assoc() : null;
vayuma_cm_json(true, [
    'joined' => in_array($action, ['join','unmute'], true),
    'muted' => $action === 'mute',
    'members' => (int)($row['member_count'] ?? 0),
]);
