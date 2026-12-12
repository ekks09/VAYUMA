<?php
/** Orphan check (spec §13.3) — run after waves. Expect 0 everywhere. */
if (PHP_SAPI !== 'cli') { exit(1); }
require_once __DIR__ . '/../vayuma/config/db.php';
$checks = [
  'comments without posts' => "SELECT COUNT(*) n FROM community_comments c LEFT JOIN community_posts p ON p.id = c.post_id WHERE p.id IS NULL",
  'votes without targets (posts)' => "SELECT COUNT(*) n FROM community_votes v LEFT JOIN community_posts p ON p.id = v.target_id AND v.target_type='post' WHERE v.target_type='post' AND p.id IS NULL",
  'follows to missing profiles' => "SELECT COUNT(*) n FROM community_follows f LEFT JOIN community_profiles p ON p.id = f.following_id WHERE p.id IS NULL",
  'views for missing posts' => "SELECT COUNT(*) n FROM community_post_views x LEFT JOIN community_posts p ON p.id = x.post_id WHERE p.id IS NULL",
];
foreach ($checks as $label => $sql) {
    $res = $conn->query($sql);
    $row = $res ? $res->fetch_assoc() : null;
    echo $label . ': ' . (int)($row['n'] ?? -1) . "\n";
}
