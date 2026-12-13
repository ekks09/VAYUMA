<?php
/** VAYUMA Community rebuild — bootstrap (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('GET');
$conn->set_charset('utf8mb4');
$light = ((string)($_GET['unread'] ?? '')) === '1';
$uid = vayuma_cm_user_id();
$profile = null;
if ($uid > 0) {
    $profile = vayuma_cm_profile($conn);
}
if ($light) {
    $unread = 0;
    if ($profile && vayuma_cm_table_exists($conn, 'community_notifications')) {
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM community_notifications WHERE profile_id = ? AND is_read = 0');
        if ($stmt) {
            $pid = (int)$profile['id'];
            $stmt->bind_param('i', $pid);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $unread = (int)($row['n'] ?? 0);
        }
    }
    vayuma_cm_json(true, ['unread' => $unread]);
}
$joined = [];
$muted = [];
if ($profile) {
    $pid = (int)$profile['id'];
    $res = $conn->query('SELECT circle_slug, muted FROM community_circle_members WHERE profile_id = ' . $pid);
    while ($res && ($r = $res->fetch_assoc())) {
        if ((int)$r['muted'] === 1) { $muted[] = (string)$r['circle_slug']; }
        else { $joined[] = (string)$r['circle_slug']; }
    }
}
$res = $conn->query('SELECT slug, name, description, accent, member_count FROM community_circles ORDER BY sort_order');
$circles = [];
while ($res && ($r = $res->fetch_assoc())) { $circles[] = $r; }
vayuma_cm_json(true, [
    'profile' => $profile,
    'circles' => $circles,
    'joined' => $joined,
    'muted' => $muted,
    'unread' => 0,
    'flags' => ['guest' => $uid < 1],
    'csrf' => vayuma_cm_csrf_token(),
]);
