<?php
/**
 * VAYUMA Community — post personalisation signals (Interested / Show more like this).
 *
 * POST {post_key, signal: interested|more_like_this, active: 0|1}
 *  - Persisted per authenticated profile in community_post_signals (migration
 *    2026_12_29_community_post_signals.sql; applied manually to hosted TiDB, reported 29 Dec 2026;
 *    this code never runs migrations).
 *  - Idempotent: repeating an active=1 request inserts nothing new; active=0 removes the signal.
 *  - If the table is missing the endpoint answers feature_unavailable (503) and saves nothing.
 *    The UI reports this as "awaiting database activation", never as saved.
 *  - Decision logic: lib/community/post_signal_rules.php (pure, tested by
 *    tests/community_post_signal_tests.php).
 * Future ranking consumes this table; this endpoint does not change ranking.
 */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/post_signal_rules.php';

vayuma_cm_method('POST');
$conn->set_charset('utf8mb4');

$in = array_merge($_POST, vayuma_cm_body_json());
$uid = vayuma_cm_user_id();
$profile = $uid > 0 ? vayuma_cm_profile($conn, false) : null;
$csrfOk = vayuma_cm_post_signal_csrf_ok(
    (string)($_SESSION['vayuma_csrf'] ?? ''),
    (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''),
    $in['csrf'] ?? null
) || (function_exists('vayuma_csrf_valid') && vayuma_csrf_valid());

// The profile id is passed through as the exact decimal string from the row. It is never cast to an
// int: values above 2^31 (and above 2^63) must survive intact into the bound parameter.
$decision = vayuma_cm_post_signal_decide(
    $uid > 0,
    $csrfOk,
    $profile['id'] ?? null,
    vayuma_cm_table_exists($conn, 'community_post_signals'),
    $in
);
if (!$decision['ok']) {
    vayuma_cm_json(false, $decision['error'], (int)$decision['status']);
}
if (!vayuma_cm_post_signal_execute($conn, $decision['plan']['profile_id'], $decision['plan'])) {
    vayuma_cm_fail('server', 'Could not save this preference.', 503);
}
vayuma_cm_json(true, $decision['data']);
