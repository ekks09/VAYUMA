<?php
/**
 * VAYUMA — Daily checklist + agenda reminder tick (CLI).
 *
 * Builds today's checklist for every active farm of a farmer account and
 * sends one in-app notification per farm per day:
 *   • "Today's checklist is ready" when there are open tasks;
 *   • "Plan your farm day" (agenda reminder) when the checklist is empty,
 *     inviting the farmer to add their own agenda.
 * Safe to rerun: notifications are deduplicated per farm and date, and the
 * checklist keeps ticked items. Weather comes from the shared cache unless
 * --network is passed (then each farm gets a 3-second live budget).
 *
 * Cron (see VAYUMA_MASTER_INSTALL.md), early morning East Africa Time:
 *   30 5 * * * /usr/bin/php /path/to/vayuma/cron/daily_plan_tick.php --network >> logs/daily_plan_tick.log 2>&1
 * Notifications respect each member's quiet hours and daily cap
 * (lib/farm_notifications.php); SMS/email are not claimed.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}
date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Africa/Nairobi');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/farm_daily_plan.php';

$limit = 300;
$network = false;
foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) $limit = max(1, min(2000, (int)$m[1]));
    if ($arg === '--network') $network = true;
}

$today = date('Y-m-d');
$summary = ['farms' => 0, 'plans' => 0, 'checklist_notices' => 0, 'agenda_reminders' => 0, 'skipped' => 0];

try {
    $stmt = $conn->prepare('SELECT f.id, f.user_id, f.farm_name,
            (SELECT p.lang FROM farm_daily_plans p WHERE p.farm_id=f.id ORDER BY p.plan_date DESC LIMIT 1) AS last_lang
        FROM farms f INNER JOIN users u ON u.id=f.user_id
        WHERE f.status="active" AND u.role="farmer"
        ORDER BY f.id ASC LIMIT ?');
    $stmt->bind_param('i', $limit);
    $stmt->execute();
    $farms = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} catch (Throwable $e) {
    fwrite(STDERR, 'daily_plan_tick: farm list unavailable (' . get_class($e) . ")\n");
    exit(1);
}

foreach ($farms as $row) {
    $summary['farms']++;
    $farmId = (int)$row['id'];
    $userId = (int)$row['user_id'];
    $lang = vayuma_dp_lang($row['last_lang'] ?: 'en');
    try {
        $state = vayuma_daily_plan_ensure($conn, $userId, $farmId, ['network' => $network, 'lang' => $lang]);
        if (!$state['ok']) { $summary['skipped']++; continue; }
        $summary['plans']++;
        $name = (string)$row['farm_name'];
        $open = vayuma_dp_open_count($state['items']);
        // Only the habit nudge left (or nothing at all): ask for an agenda.
        $meaningful = 0;
        foreach ($state['items'] as $item) {
            if (empty($item['done']) && $item['source'] !== 'routine') $meaningful++;
        }
        if ($meaningful > 0) {
            if (vayuma_daily_plan_notify_ready($conn, $userId, $farmId, $name, $open, $today, $lang)) $summary['checklist_notices']++;
        } else {
            $sent = vayuma_dp_notify($conn, $userId, $farmId, 'agenda_reminder', 'schedule_change',
                mb_substr(vayuma_dp_tr('agenda_reminder_title', $lang), 0, 180),
                mb_substr(vayuma_dp_tr('agenda_reminder_body', $lang), 0, 500),
                'agenda:' . $farmId . ':' . $today);
            if ($sent) $summary['agenda_reminders']++;
        }
    } catch (Throwable $e) {
        $summary['skipped']++;
        fwrite(STDERR, 'daily_plan_tick: farm ' . $farmId . ' skipped (' . get_class($e) . ")\n");
    }
}

echo date('c') . ' daily_plan_tick ' . json_encode($summary) . "\n";
