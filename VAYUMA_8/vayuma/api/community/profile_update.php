<?php
/** VAYUMA Community rebuild — profile_update (spec §8). Envelope: {ok,data|error}. */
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
$display = vayuma_cm_str($in, 'display_name', 60);
$bio = vayuma_cm_str($in, 'bio', 160);
$county = vayuma_cm_str($in, 'county', 48);
$lang = vayuma_cm_str($in, 'lang', 2) === 'sw' ? 'sw' : 'en';
$dataSaver = empty($in['data_saver']) ? 0 : 1;
$stmt = $conn->prepare('UPDATE community_profiles SET display_name = ?, bio = ?, county = ?, lang = ?, data_saver = ? WHERE id = ?');
$stmt->bind_param('ssssii', $display, $bio, $county, $lang, $dataSaver, $pid);
$stmt->execute();
$stmt->close();
unset($_SESSION['cm_snap']);
$res = $conn->query('SELECT * FROM community_profiles WHERE id = ' . $pid . ' LIMIT 1');
vayuma_cm_json(true, ['profile' => $res ? $res->fetch_assoc() : []]);
