<?php
/**
 * VAYUMA Community heartbeat — CLI entry point.
 *
 * On Render Free nothing schedules PHP, so the tick normally runs from
 * api/community/feed.php. This file exists for hosts that DO have cron, for
 * GitHub Actions, and for you: `php cron/community_heartbeat.php --force` fills
 * the feed immediately after a fresh database migration.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/community/heartbeat.php';

$force = in_array('--force', $argv, true);
$cap = 6;
foreach ($argv as $arg) {
    if (preg_match('/^--cap=(\d+)$/', (string)$arg, $m)) $cap = max(1, min(24, (int)$m[1]));
}
$report = vayuma_cm_heartbeat_run($conn, ['force' => $force, 'daily_cap' => $cap]);
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
