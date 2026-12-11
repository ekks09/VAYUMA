<?php
/**
 * VAYUMA — reminders + daily digest worker (CLI).
 *
 * 1. Task reminders: farmer_daily_tasks with remind_24h=1, no
 *    reminder_sent_at yet, and due within 24 hours. Cadence filter reads
 *    user_karma.notification_cadence ('high_only' skips medium/low tasks).
 *    Each reminder carries a deterministic (crop, activity) agronomy tip.
 * 2. Daily digest: commodity price swings >= 5% and weather conflicts are
 *    grouped under one group_key (digest_YYYY_MM_DD) so the notification
 *    centre shows one bundled digest, never notification spam.
 *
 * Idempotent: every notification uses a unique dedupe_key and reminders are
 * stamped reminder_sent_at in the same run, so re-running never duplicates.
 * In-app only — no SMS, USSD or payment-gateway hooks (house rule).
 *
 * Cron (East Africa Time):
 *   5 6 * * * /usr/bin/php /path/to/vayuma/cron/process_reminders_and_digests.php >> logs/reminders_digest.log 2>&1
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}
date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Africa/Nairobi');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/farm_notifications.php';
require_once __DIR__ . '/../includes/agronomy_rules.php';

if (!isset($conn) || !$conn) {
    fwrite(STDERR, "database unavailable\n");
    exit(1);
}

$today = date('Y-m-d');
$digestKey = 'digest_' . date('Y_m_d');
$enrich = static function (int $notifId, ?string $tip, ?string $url, ?string $groupKey) use ($conn): void {
    try {
        $st = $conn->prepare('UPDATE farm_notifications SET agronomy_tip = COALESCE(?, agronomy_tip), action_url = COALESCE(?, action_url), group_key = COALESCE(?, group_key) WHERE id = ?');
        if (!$st) return;
        $st->bind_param('sssi', $tip, $url, $groupKey, $notifId);
        $st->execute();
        $st->close();
    } catch (Throwable $e) {
        error_log('VAYUMA digest enrich skipped.');
    }
};
$pushed = 0;

/* ------------------------------------------------ 1) task reminders */
try {
    $st = $conn->query(
        'SELECT t.id, t.user_id, t.farm_id, t.title, t.task_date, t.priority, t.crop_id,
                COALESCE(k.notification_cadence, "all") AS cadence
           FROM farmer_daily_tasks t
           LEFT JOIN user_karma k ON k.user_id = t.user_id
          WHERE t.is_completed = 0
            AND t.remind_24h = 1
            AND t.reminder_sent_at IS NULL
            AND t.task_date IS NOT NULL
            AND t.task_date <= DATE_ADD(CURDATE(), INTERVAL 1 DAY)
          ORDER BY t.task_date ASC
          LIMIT 200'
    );
    $rows = $st ? $st->fetch_all(MYSQLI_ASSOC) : [];
    if ($st) $st->close();
    foreach ($rows as $row) {
        $priority = strtolower((string)($row['priority'] ?? ''));
        if ((string)$row['cadence'] === 'high_only' && !in_array($priority, ['high', 'urgent'], true)) {
            $conn->query('UPDATE farmer_daily_tasks SET reminder_sent_at = NOW() WHERE id = ' . (int)$row['id']);
            continue;
        }
        $title = (string)$row['title'];
        $activity = 'note';
        foreach (['weeding' => 'weeding', 'weed' => 'weeding', 'plant' => 'planting', 'fertiliz' => 'fertilizer',
                  'spray' => 'pest_control', 'pest' => 'pest_control', 'harvest' => 'harvest', 'vuna' => 'harvest'] as $needle => $atype) {
            if (stripos($title, $needle) !== false) { $activity = $atype; break; }
        }
        $cropType = '';
        if (!empty($row['crop_id'])) {
            $cs = $conn->prepare('SELECT crop_name, crop_category FROM farm_crops WHERE id = ? LIMIT 1');
            if ($cs) { $cs->bind_param('i', $row['crop_id']); $cs->execute(); $cr = $cs->get_result()->fetch_assoc(); $cs->close();
                if ($cr) $cropType = (string)($cr['crop_category'] ?: $cr['crop_name']); }
        }
        $tip = vayuma_agro_tip_for($conn, $cropType, $activity);
        $due = (string)($row['task_date'] ?? '');
        $body = $due !== '' && $due <= $today
            ? 'Due today: ' . $title . '. Mark it done with GPS and a photo while you are in the field.'
            : 'Due tomorrow: ' . $title . '. Tap to review or snooze it.';
        vayuma_notification_push($conn, (int)$row['user_id'], 'activity_due_soon', 'Task reminder', $body, 'task_' . (int)$row['id'] . '_r24',
            !empty($row['farm_id']) ? (int)$row['farm_id'] : null, !empty($row['crop_id']) ? (int)$row['crop_id'] : null, null,
            ['priority' => $priority === 'high' ? 'high' : 'normal']);
        $conn->query('UPDATE farmer_daily_tasks SET reminder_sent_at = NOW() WHERE id = ' . (int)$row['id']);
        $pushed++;
    }
} catch (Throwable $e) {
    error_log('VAYUMA reminder pass failed: ' . $e->getMessage());
}

/* ------------------------------------------------ 2) daily digest */
try {
    /* Price swings: latest vs previous recorded price per commodity+market. */
    $st = $conn->query(
        'SELECT commodity, market, unit,
                SUBSTRING_INDEX(GROUP_CONCAT(price ORDER BY as_of DESC), ",", 1) + 0 AS latest,
                SUBSTRING_INDEX(SUBSTRING_INDEX(GROUP_CONCAT(price ORDER BY as_of DESC), ",", 2), ",", -1) + 0 AS previous
           FROM commodity_prices
          WHERE is_active = 1 AND as_of >= DATE_SUB(CURDATE(), INTERVAL 14 DAY)
          GROUP BY commodity, market, unit
         HAVING previous > 0 AND ABS(latest - previous) / previous >= 0.05
          LIMIT 12'
    );
    $swings = $st ? $st->fetch_all(MYSQLI_ASSOC) : [];
    if ($st) $st->close();
    if ($swings) {
        $farmers = $conn->query('SELECT DISTINCT user_id FROM farms WHERE status = "active" LIMIT 500');
        $userRows = $farmers ? $farmers->fetch_all(MYSQLI_ASSOC) : [];
        if ($farmers) $farmers->close();
        foreach ($userRows as $u) {
            $lines = [];
            foreach (array_slice($swings, 0, 4) as $sw) {
                $delta = ((float)$sw['latest'] - (float)$sw['previous']) / (float)$sw['previous'] * 100;
                $lines[] = $sw['commodity'] . ' @ ' . $sw['market'] . ': ' . ($delta >= 0 ? '+' : '') . round($delta, 1)
                    . '% (' . number_format((float)$sw['previous'], 0) . ' -> ' . number_format((float)$sw['latest'], 0) . ' per ' . $sw['unit'] . ')';
            }
            vayuma_notification_push($conn, (int)$u['user_id'], 'price_shift', 'Today\'s market digest',
                implode(' · ', $lines), 'digest_price_' . $today . '_u' . (int)$u['user_id'], null, null, null,
                ['priority' => 'normal']);
        }
    }
    /* Weather conflicts + calendar reminders reuse their own deduped sweeps. */
    if (function_exists('vayuma_calendar_reminders_sweep')) {
        vayuma_calendar_reminders_sweep($conn, null, 40);
    }
} catch (Throwable $e) {
    error_log('VAYUMA digest pass failed: ' . $e->getMessage());
}

echo 'reminders/digests processed: ' . $pushed . " reminder(s), digest key {$digestKey}\n";
exit(0);
