<?php
/**
 * VAYUMA — Backend AI trigger tick (CLI).
 *
 * For every farmer who saved AI preferences with notifications on, builds the
 * BackendAiContext from the REGISTERED farm location (never live GPS), checks
 * the free forecast and crop stages against the farmer's own thresholds, and
 * records new triggers (deduplicated by context_hash within the 6–12 h
 * cooldown). When the farmer's cadence allows (on_trigger / daily /
 * twice_daily; urgent always), one acknowledged suggestion is generated and a
 * deep-linked in-app notification is pushed (quiet hours and daily caps from
 * lib/farm_notifications.php still apply). Safe to rerun.
 *
 * Cron (see VAYUMA_MASTER_INSTALL.md), hourly, East Africa Time:
 *   15 * * * * /usr/bin/php /path/to/vayuma/cron/ai_triggers_tick.php --network >> /path/to/logs/ai_triggers_tick.log 2>&1
 * Options: --network  allow live Open-Meteo lookups (≤ 4 s each; farms in the
 *                     same grid share one cached forecast for 45 minutes)
 *          --limit=N  farmers per run (default 200, max 2000)
 *          --no-ai    rule-based advice only (no provider calls)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}
date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Africa/Nairobi');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/ai_trigger_engine.php';

$limit = 200;
$network = false;
$useAi = true;
foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) $limit = max(1, min(2000, (int)$m[1]));
    if ($arg === '--network') $network = true;
    if ($arg === '--no-ai') $useAi = false;
}

$summary = ['farmers' => 0, 'triggers' => 0, 'suppressed' => 0, 'notifications' => 0, 'skipped' => 0];
$due = date('Y-m-d H:i:s', time() - 55 * 60);

try {
    $role = 'farmer';
    $stmt = $conn->prepare('SELECT p.user_id FROM farmer_ai_preferences p INNER JOIN users u ON u.id = p.user_id
        WHERE p.notifications_enabled = 1 AND u.role = ? AND (p.last_check_at IS NULL OR p.last_check_at < ?)
        ORDER BY p.last_check_at IS NULL DESC, p.last_check_at ASC LIMIT ?');
    $stmt->bind_param('ssi', $role, $due, $limit);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} catch (Throwable $e) {
    fwrite(STDERR, 'ai_triggers_tick: preferences unavailable (' . get_class($e) . "). Run database/migrations/2026_11_ai_preferences_weather_triggers.sql.\n");
    exit(1);
}

foreach ($rows as $row) {
    $userId = (int)$row['user_id'];
    $summary['farmers']++;
    try {
        $run = vayuma_ate_run($conn, $userId, ['network' => $network, 'manual' => false, 'use_ai' => $useAi]);
        $summary['triggers'] += $run['created'];
        $summary['suppressed'] += $run['suppressed'];
        $summary['notifications'] += $run['dispatched'];
    } catch (Throwable $e) {
        $summary['skipped']++;
        fwrite(STDERR, 'ai_triggers_tick: farmer ' . $userId . ' skipped (' . get_class($e) . ")\n");
    }
}

echo date('c') . ' ai_triggers_tick ' . json_encode($summary) . "\n";
