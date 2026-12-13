<?php
/** VAYUMA Community rebuild — check_handle (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('GET');
$conn->set_charset('utf8mb4');
vayuma_cm_require_user();
$profile = vayuma_cm_profile($conn);
$h = strtolower(trim((string)($_GET['h'] ?? '')));
if ($profile) {
    vayuma_cm_rate_or_fail($conn, (int)$profile['id'], 'check_handle', 30, 60);
} else {
    // pre-profile checks are cheap and bounded per session
    $n = (int)($_SESSION['cm_check_n'] ?? 0);
    if ($n >= 30) { vayuma_cm_fail('rate_limited', 'Too many checks. Try again in a minute.', 429, ['retry_after' => 60]); }
    $_SESSION['cm_check_n'] = $n + 1;
}
$reason = vayuma_cm_handle_validate($h);
if ($reason !== null) { vayuma_cm_json(true, ['available' => false, 'reason' => $reason]); }
$res = $conn->query("SELECT id, user_id, is_official FROM community_profiles WHERE handle_lc = '" . $conn->real_escape_string($h) . "' LIMIT 1");
$row = $res ? $res->fetch_assoc() : null;
/* 2026-12-13 (user: "Users can Join Using their registered Community
 * Usernames"): a registered username is joinable when it is the user's own,
 * or when no account is linked to it yet (official accounts excepted). */
$uid = vayuma_cm_user_id();
if (!$row) {
    vayuma_cm_json(true, ['available' => true, 'reason' => null]);
}
$takenUser = ($row['user_id'] === null) ? 0 : (int)$row['user_id'];
$official = (int)($row['is_official'] ?? 0) === 1;
if ($uid > 0 && !$official && $takenUser === $uid) {
    vayuma_cm_json(true, ['available' => true, 'reason' => null]);
}
if ($uid > 0 && !$official && $takenUser === 0) {
    vayuma_cm_json(true, ['available' => true, 'reason' => 'Registered name — join with it.']);
}
vayuma_cm_json(true, ['available' => false, 'reason' => 'Already taken.']);
