<?php
/** VAYUMA Community rebuild — circles (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('GET');
$conn->set_charset('utf8mb4');
$profile = vayuma_cm_profile($conn);
$pid = (int)($profile['id'] ?? 0);
$res = $conn->query('SELECT c.slug, c.name, c.description, c.accent, c.member_count,
    m.muted
  FROM community_circles c
  LEFT JOIN community_circle_members m ON m.circle_slug = c.slug AND m.profile_id = ' . $pid . '
  ORDER BY c.sort_order');
$out = [];
while ($res && ($r = $res->fetch_assoc())) {
    $out[] = [
        'slug' => (string)$r['slug'],
        'name' => (string)$r['name'],
        'description' => (string)$r['description'],
        'accent' => (string)$r['accent'],
        'members' => (int)$r['member_count'],
        'joined' => $r['muted'] !== null && (int)$r['muted'] === 0,
        'muted' => $r['muted'] !== null && (int)$r['muted'] === 1,
    ];
}
vayuma_cm_json(true, ['circles' => $out]);
