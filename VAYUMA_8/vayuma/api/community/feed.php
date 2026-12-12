<?php
/** VAYUMA Community rebuild — feed (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';

vayuma_cm_method('GET');
$conn->set_charset('utf8mb4');
$uid = vayuma_cm_user_id();
$profile = vayuma_cm_profile($conn);
if (!$profile) {
    // Guest / no handle yet: serve the VC pool (read-only is allowed).
    $profile = ['id' => 0, 'county' => null];
}
$tab = (string)($_GET['tab'] ?? 'foryou');
$sort = (string)($_GET['sort'] ?? 'best');
$range = (string)($_GET['range'] ?? 'all');
$circle = strtolower((string)($_GET['circle'] ?? ''));
$cursor = (string)($_GET['cursor'] ?? '');
$limit = max(1, min(VAYUMA_CM_PAGE_MAX, (int)($_GET['limit'] ?? VAYUMA_CM_PAGE_DEFAULT)));

if ($tab === 'following') {
    $out = vayuma_cf_following($conn, $profile, $cursor, $limit);
} elseif ($tab === 'circle' && $circle !== '') {
    $out = vayuma_cf_circle($conn, $profile, $circle, $sort, $range, $cursor, $limit);
} else {
    $out = vayuma_cf_foryou($conn, $profile, $cursor, $limit, $sort);
}
vayuma_cm_json(true, $out);
