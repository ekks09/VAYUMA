<?php
/**
 * VAYUMA — Farm calendar lifecycle tick (CLI, Step 4).
 *
 * The reliable backend processor for the farm calendar: persists due-soon /
 * due-today / overdue transitions, creates deduplicated notifications, and
 * evaluates configurable weather rules into recommendations. Safe to rerun;
 * every write is guarded by a unique dedupe key or an existing-status check.
 *
 * Cron configuration (see VAYUMA_MASTER_INSTALL.md):
 *   # every 15 minutes
 *   star/15 * * * * /usr/bin/php /path/to/vayuma/cron/farm_calendar_tick.php >> logs/farm_calendar_tick.log 2>&1
 * (replace "star" with * when installing)
 *
 * Notifications are in-app only. SMS/email channels are intentionally NOT
 * claimed: no provider is configured. Weather alerts respect the farmer's
 * recorded agronomic consent (farmer_onboarding_progress.agronomic_consent_at).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/agronomy_scheduler.php';
require_once __DIR__ . '/../lib/weather_service.php';
require_once __DIR__ . '/../lib/farm_notifications.php';

$limit = 150;
foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) $limit = max(1, min(500, (int)$m[1]));
}

$today = date('Y-m-d');
$summary = ['statuses' => 0, 'notifications' => 0, 'weather_alerts' => 0, 'expired_recommendations' => 0];
$summary['event_reminders'] = vayuma_calendar_reminders_sweep($conn, null, 200);

try {
    /* 1. Persist derived statuses for all pending activities. */
    $rows = $conn->prepare('SELECT id, user_id, status, scheduled_date FROM farm_calendar_activities WHERE status IN ("scheduled","due_soon","due_today","overdue","rescheduled") AND scheduled_date BETWEEN ? AND ? LIMIT ?');
    $from = date('Y-m-d', strtotime($today . ' -60 days'));
    $to = date('Y-m-d', strtotime($today . ' +30 days'));
    $rows->bind_param('ssi', $from, $to, $limit);
    $rows->execute();
    $result = $rows->get_result();
    $update = $conn->prepare('UPDATE farm_calendar_activities SET status=? WHERE id=? AND status NOT IN ("completed","skipped","cancelled")');
    while ($row = $result->fetch_assoc()) {
        $new = vayuma_activity_effective_status($row['status'], $row['scheduled_date'], $today);
        if ($new !== $row['status'] && $update) {
            $update->bind_param('si', $new, $row['id']);
            $update->execute();
            $summary['statuses']++;
            $labels = ['due_soon' => 'Due soon: ', 'due_today' => 'Due today: ', 'overdue' => 'Overdue: '];
            $dedupe = strtolower((string)$new) . ':' . $row['id'] . ':' . $today;
            if (isset($labels[$new]) && vayuma_notification_push($conn, (int)$row['user_id'], $new === 'overdue' ? 'activity_overdue' : ($new === 'due_today' ? 'activity_due_today' : 'activity_due_soon'), $labels[$new] . 'farm activity', 'A farm activity needs attention today. Open your farm calendar for details.', $dedupe, null, (int)$row['id'], null)) {
                $summary['notifications']++;
            }
        }
    }
    if ($update) $update->close();
    $rows->close();

    /* 2. Weather-aware alerts for farms with coordinates + consent + relevant
     *    pending activities. The weather cache rate-limits upstream requests. */
    $farms = $conn->prepare('SELECT f.id, f.user_id, f.farm_name FROM farms f INNER JOIN farmer_onboarding_progress p ON p.user_id=f.user_id AND p.agronomic_consent_at IS NOT NULL WHERE f.status="active" ORDER BY f.updated_at ASC LIMIT ?');
    $farms->bind_param('i', $limit);
    $farms->execute();
    $farmResult = $farms->get_result();
    $rulesResult = $conn->query('SELECT * FROM agro_weather_rules WHERE is_active=1');
    $weatherRules = $rulesResult ? $rulesResult->fetch_all(MYSQLI_ASSOC) : [];
    while ($farm = $farmResult->fetch_assoc()) {
        // Only farms with something scheduled in a weather-sensitive category.
        $rel = $conn->prepare('SELECT COUNT(*) AS n FROM farm_calendar_activities WHERE farm_id=? AND status IN ("scheduled","due_soon","due_today","overdue","rescheduled") AND activity_category IN ("pest_disease","fertilisation","planting","irrigation")');
        $rel->bind_param('i', $farm['id']);
        $rel->execute();
        $relevant = (int)($rel->get_result()->fetch_assoc()['n'] ?? 0);
        $rel->close();
        if ($relevant === 0) continue;
        $farmRow = ['id' => (int)$farm['id']];
        $weather = vayuma_weather_for_farm($conn, $farmRow);
        if ($weather['status'] === 'unavailable') continue;
        $alerts = vayuma_weather_evaluate_rules($weatherRules, $weather, $today);
        foreach ($alerts as $alert) {
            $dedupe = 'weather:' . $alert['rule_key'] . ':' . $farm['id'] . ':' . $today;
            $stmt = $conn->prepare('INSERT IGNORE INTO farm_recommendations (farm_id, user_id, recommendation_type, basis, title, body, trigger_condition, forecast_period, confidence, data_freshness, dedupe_key, weather_fetched_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
            if (!$stmt) continue;
            $type = 'weather_alert';
            $basis = 'weather_rule';
            $trigger = $alert['rule_key'] . ' (' . $alert['value'] . ' ' . $alert['unit'] . ')';
            $period = $alert['period'];
            $confidence = $alert['confidence'];
            $freshness = 'Forecast ' . ($weather['status'] === 'stale' ? '(stale cache) ' : '') . 'retrieved ' . ($weather['fetched_at'] ?? 'unknown') . '; ' . ($weather['approximate_location'] ? 'approximate location' : 'farm coordinates');
            $now = date('Y-m-d H:i:s');
            $stmt->bind_param('iissssssssss', $farm['id'], $farm['user_id'], $type, $basis, $alert['title'], $alert['message'], $trigger, $period, $confidence, $freshness, $dedupe, $now);
            $stmt->execute();
            $created = $stmt->affected_rows === 1;
            $recommendationId = $stmt->insert_id;
            $stmt->close();
            if ($created) {
                $summary['weather_alerts']++;
                vayuma_notification_push($conn, (int)$farm['user_id'], 'weather_warning', $alert['title'], 'A weather-aware check flagged one of your planned activities. Open the farm calendar to review it.', $dedupe, (int)$farm['id'], null, (int)$recommendationId);
                $summary['notifications']++;
            }
        }
    }
    $farms->close();

    /* 3. Expire stale pending recommendations (14 days). */
    $expire = $conn->prepare('UPDATE farm_recommendations SET status="expired" WHERE status="pending" AND created_at < (NOW() - INTERVAL 14 DAY)');
    $expire->execute();
    $summary['expired_recommendations'] = $expire->affected_rows;
    $expire->close();

    echo date('c'), ' statuses=', $summary['statuses'], ' notifications=', $summary['notifications'],
         ' weather_alerts=', $summary['weather_alerts'], ' expired=', $summary['expired_recommendations'], PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    error_log('VAYUMA farm calendar tick failed: ' . $e->getMessage());
    echo date('c'), ' tick failed', PHP_EOL;
    exit(1);
}
