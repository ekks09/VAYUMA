<?php
/** VAYUMA Community rebuild — set_handle (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('POST');
vayuma_cm_require_csrf();
$conn->set_charset('utf8mb4');
$uid = vayuma_cm_user_id();
vayuma_cm_require_user();
$in = array_merge($_POST, vayuma_cm_body_json());
$handle = strtolower(vayuma_cm_str($in, 'handle', 20));
$county = vayuma_cm_str($in, 'county', 48);
$circles = array_values(array_filter(array_map('strtolower', (array)($in['circles'] ?? []))));
$reason = vayuma_cm_handle_validate($handle);
if ($reason !== null) { vayuma_cm_fail('validation', $reason, 422); }
$existing = vayuma_cm_profile($conn);
if ($existing && (int)$existing['handle_changes'] >= 1 && strtolower((string)$existing['handle_lc']) !== $handle) {
    vayuma_cm_fail('validation', 'You already changed your name once.', 422);
}
$res = $conn->query("SELECT id, user_id, is_official FROM community_profiles WHERE handle_lc = '" . $conn->real_escape_string($handle) . "' LIMIT 1");
$takenRow = $res ? $res->fetch_assoc() : null;
/* 2026-12-13 (user: "Users can Join Using their registered Community
 * Usernames"): a registered community username may be joined with — the
 * user's own row is adopted, and a row not linked to any account (registered
 * name, no sign-in yet) is claimed by the joining user. Official accounts
 * can never be claimed. Everything else stays "Already taken". */
$claimId = 0;
if ($takenRow) {
    $takenUser = ($takenRow['user_id'] === null) ? 0 : (int)$takenRow['user_id'];
    $official = (int)($takenRow['is_official'] ?? 0) === 1;
    if ($existing && $takenUser === (int)$uid && (int)$takenRow['id'] === (int)$existing['id']) {
        // Their own registered username — the update path below keeps it.
    } elseif (!$official && $takenUser === (int)$uid) {
        $claimId = (int)$takenRow['id'];
    } elseif (!$official && $takenUser === 0 && $existing === null) {
        $claimId = (int)$takenRow['id'];
    } else {
        vayuma_cm_fail('validation', 'Already taken.', 422);
    }
}
$fullName = (string)($_SESSION['full_name'] ?? '');
$display = mb_substr($fullName !== '' ? $fullName : $handle, 0, 60);
if ($existing) {
    $changes = (int)$existing['handle_changes'] + (strtolower((string)$existing['handle_lc']) !== $handle ? 1 : 0);
    $stmt = $conn->prepare('UPDATE community_profiles SET handle = ?, handle_lc = ?, county = ?, handle_changes = ?, onboarded_at = COALESCE(onboarded_at, NOW()) WHERE id = ?');
    $pid = (int)$existing['id'];
    $stmt->bind_param('sssii', $handle, $handle, $county, $changes, $pid);
    $stmt->execute();
    $stmt->close();
} elseif ($claimId > 0) {
    $stmt = $conn->prepare('UPDATE community_profiles SET user_id = ?, handle = ?, handle_lc = ?, county = ?, onboarded_at = COALESCE(onboarded_at, NOW()) WHERE id = ?');
    $stmt->bind_param('isssi', $uid, $handle, $handle, $county, $claimId);
    $stmt->execute();
    $stmt->close();
    $pid = $claimId;
} else {
    $stmt = $conn->prepare("INSERT INTO community_profiles (user_id, handle, handle_lc, display_name, county, onboarded_at)
      VALUES (?,?,?,?,?,NOW())");
    $stmt->bind_param('issss', $uid, $handle, $handle, $display, $county);
    $stmt->execute();
    $pid = (int)$conn->insert_id;
    $stmt->close();
}
$vcId = vayuma_cm_vc_profile_id($conn);
if ($vcId > 0) {
    $conn->query('INSERT IGNORE INTO community_follows (follower_id, following_id) VALUES (' . $pid . ',' . $vcId . ')');
    if ($conn->affected_rows === 1) {
        $conn->query('UPDATE community_profiles SET following_count = following_count + 1 WHERE id = ' . $pid);
        $conn->query('UPDATE community_profiles SET followers_count = followers_count + 1 WHERE id = ' . $vcId);
    }
}
foreach (array_slice($circles, 0, 15) as $slug) {
    $conn->query("INSERT IGNORE INTO community_circle_members (profile_id, circle_slug) VALUES ({$pid}, '" . $conn->real_escape_string($slug) . "')");
}
unset($_SESSION['cm_snap']);
$res = $conn->query('SELECT * FROM community_profiles WHERE id = ' . $pid . ' LIMIT 1');
$profile = $res ? $res->fetch_assoc() : [];
vayuma_cm_json(true, ['profile' => $profile, 'welcome' => 'Welcome, @' . $handle]);
