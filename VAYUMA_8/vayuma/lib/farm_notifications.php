<?php
/**
 * VAYUMA — In-app farm notifications (Step 4).
 * Deduplicated by design (unique dedupe_key) so processing is safe to rerun.
 * Architecture is ready for SMS/email/PWA channels, but nothing claims delivery
 * through a provider that is not configured — only in-app rows are written.
 */

function vayuma_notification_push($conn, int $userId, string $type, string $title, string $body, string $dedupeKey, ?int $farmId = null, ?int $activityId = null, ?int $recommendationId = null, array $options = []): bool
{
    // farm_notifications ships with farms_core.sql; never break a page if it is absent.
    try {
        // 'market_quote' and 'price_shift' are pushed by api/fd_market_quote.php and
        // cron/process_reminders_and_digests.php and have been part of the schema
        // ENUM since 002_core_workflows.sql, but were missing here: the guard below
        // returned false, so a buyer never saw a quote a farmer sent them and the
        // weekly price digest was dropped without an error. Types are declared in
        // database/migrations/zz_notification_type_parity.sql, and
        // tests/notification_type_parity.test.cjs fails if either side drifts.
        $allowed = ['activity_due_soon', 'activity_due_today', 'activity_overdue', 'weather_warning', 'recommendation_new', 'schedule_change', 'trial_ending', 'trial_ended', 'ai_insight', 'marketplace_opportunity', 'operational_reminder', 'marketplace_bulletin', 'setup_complete', 'daily_checklist', 'agenda_reminder', 'ai_alert', 'order_new', 'order_accepted', 'order_rejected', 'setup_reminder', 'rfq_new', 'community_inquiry', 'verification_approved', 'verification_rejected', 'market_quote', 'price_shift'];
        if (!in_array($type, $allowed, true) || $userId < 1 || $dedupeKey === '') return false;
        /* Optional intelligence options (Phase 7): priority affects ordering and
           bypasses quiet hours only when 'urgent'; expires_at stops stale rows
           from rendering. Existing callers are unaffected (defaults preserved). */
        $priority = 'normal';
        if (isset($options['priority']) && in_array($options['priority'], ['low', 'normal', 'high', 'urgent'], true)) {
            $priority = (string)$options['priority'];
        }
        $expiresAt = null;
        if (isset($options['expires_at']) && is_string($options['expires_at']) && $options['expires_at'] !== '') {
            $expiresAt = $options['expires_at'];
        }
        /* Phase 7: member preferences (quiet hours + daily cap). 'urgent'
           bypasses both, so safety-critical alerts are never suppressed.
           Missing migration/faults degrade to delivering normally. */
        if ($priority !== 'urgent') {
            try {
                $prefsStmt = $conn->prepare('SELECT quiet_hours_start, quiet_hours_end, max_per_day FROM ai_notification_prefs WHERE user_id = ? LIMIT 1');
                if ($prefsStmt) {
                    $prefsStmt->bind_param('i', $userId);
                    $prefsStmt->execute();
                    $prefs = $prefsStmt->get_result()->fetch_assoc();
                    $prefsStmt->close();
                    if ($prefs) {
                        $nowMinutes = (int)date('H') * 60 + (int)date('i');
                        $startRaw = (string)($prefs['quiet_hours_start'] ?? '');
                        $endRaw = (string)($prefs['quiet_hours_end'] ?? '');
                        if ($startRaw !== '' && $endRaw !== '') {
                            $startParts = array_map('intval', explode(':', $startRaw));
                            $endParts = array_map('intval', explode(':', $endRaw));
                            $startMinutes = ($startParts[0] ?? 0) * 60 + ($startParts[1] ?? 0);
                            $endMinutes = ($endParts[0] ?? 0) * 60 + ($endParts[1] ?? 0);
                            $inQuiet = $startMinutes <= $endMinutes
                                ? ($nowMinutes >= $startMinutes && $nowMinutes < $endMinutes)
                                : ($nowMinutes >= $startMinutes || $nowMinutes < $endMinutes);
                            if ($inQuiet) return false;
                        }
                        $maxPerDay = (int)($prefs['max_per_day'] ?? 0);
                        if ($maxPerDay > 0) {
                            $countStmt = $conn->prepare('SELECT COUNT(*) AS n FROM farm_notifications WHERE user_id = ? AND created_at >= CURDATE()');
                            if ($countStmt) {
                                $countStmt->bind_param('i', $userId);
                                $countStmt->execute();
                                $sentToday = (int)($countStmt->get_result()->fetch_assoc()['n'] ?? 0);
                                $countStmt->close();
                                if ($sentToday >= $maxPerDay) return false;
                            }
                        }
                    }
                }
            } catch (Throwable $prefsError) {
                // Preferences unavailable: deliver as before.
            }
        }
        /*
         * The farmer's own reminder hour (farmer_intelligence_profiles.daily_reminder_time,
         * collected on setup wizard step 2) schedules the once-a-day nudges.
         *
         * This is how "notify me at 06:00" is honoured on a host with no cron: the
         * smart-reminder tick runs on every farmer page load, so a nudge that is
         * declined here as "too early" is written by the next page the member opens
         * after their chosen time — no scheduler, no lost message. Types outside this
         * list (orders, quotes, verification, weather, setup completion) are events,
         * not digests, and are never delayed. 'urgent' bypasses, as elsewhere.
         */
        $scheduled = ['daily_checklist', 'agenda_reminder', 'setup_reminder', 'price_shift', 'marketplace_bulletin'];
        if ($priority !== 'urgent' && in_array($type, $scheduled, true)) {
            try {
                static $reminderTimes = [];
                if (!array_key_exists($userId, $reminderTimes)) {
                    $reminderTimes[$userId] = null;
                    $prefStmt = $conn->prepare('SELECT daily_reminder_time FROM farmer_intelligence_profiles WHERE user_id = ? LIMIT 1');
                    if ($prefStmt) {
                        $prefStmt->bind_param('i', $userId);
                        if ($prefStmt->execute()) {
                            $reminderTimes[$userId] = (string)($prefStmt->get_result()->fetch_assoc()['daily_reminder_time'] ?? '');
                        }
                        $prefStmt->close();
                    }
                }
                $at = trim((string)$reminderTimes[$userId]);
                if ($at !== '' && preg_match('/^(\d{1,2}):(\d{2})/', $at, $rm)) {
                    $nowEAT = new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi'));
                    $minutes = (int)$rm[1] * 60 + (int)$rm[2];
                    if ((int)$nowEAT->format('H') * 60 + (int)$nowEAT->format('i') < $minutes) return false;
                }
            } catch (Throwable $whenError) {
                // Column not migrated yet or clock unavailable: deliver as before.
            }
        }
        /* Optional deep link (2026_11 migration adds farm_notifications.action_url).
           Only same-site relative paths are stored. */
        $actionUrl = null;
        if (isset($options['action_url']) && is_string($options['action_url'])
            && preg_match('#^(?:[a-z0-9_]+\.php(\?[A-Za-z0-9_=&%.-]*)?(\#[A-Za-z0-9_-]+)?|drawer:(?:activity|money|produce|scout))$#', $options['action_url'])) {
            $actionUrl = substr($options['action_url'], 0, 255);
        }
        /* Prefer the newest columns when their migration has been applied and
           fall back tier by tier (action_url → Phase 7 priority/expiry →
           legacy) so deployments that have not run every migration
           keep working unchanged. */
        if ($actionUrl !== null) {
            try {
                $stmt = $conn->prepare('INSERT IGNORE INTO farm_notifications (user_id, farm_id, activity_id, recommendation_id, type, priority, expires_at, title, body, dedupe_key, action_url) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
                if ($stmt) {
                    $stmt->bind_param('iiiisssssss', $userId, $farmId, $activityId, $recommendationId, $type, $priority, $expiresAt, $title, $body, $dedupeKey, $actionUrl);
                    $ok = $stmt->execute() && $stmt->affected_rows === 1;
                    $stmt->close();
                    return $ok;
                }
            } catch (Throwable $columnMissing) {
                // action_url not migrated yet: use the next tier.
            }
        }
        try {
            $stmt = $conn->prepare('INSERT IGNORE INTO farm_notifications (user_id, farm_id, activity_id, recommendation_id, type, priority, expires_at, title, body, dedupe_key) VALUES (?,?,?,?,?,?,?,?,?,?)');
            if ($stmt) {
                $stmt->bind_param('iiiissssss', $userId, $farmId, $activityId, $recommendationId, $type, $priority, $expiresAt, $title, $body, $dedupeKey);
                // affected_rows is only meaningful AFTER execute(): true = newly
                // inserted, false = the dedupe key already existed (safe to rerun).
                $ok = $stmt->execute() && $stmt->affected_rows === 1;
                $stmt->close();
                return $ok;
            }
        } catch (Throwable $columnMissing) {
            // Phase 7 columns not migrated yet: legacy insert below.
        }
        $stmt = $conn->prepare('INSERT IGNORE INTO farm_notifications (user_id, farm_id, activity_id, recommendation_id, type, title, body, dedupe_key) VALUES (?,?,?,?,?,?,?,?)');
        if (!$stmt) return false;
        $stmt->bind_param('iiiissss', $userId, $farmId, $activityId, $recommendationId, $type, $title, $body, $dedupeKey);
        $ok = $stmt->execute() && $stmt->affected_rows === 1;
        $stmt->close();
        return $ok;
    } catch (Throwable $e) {
        error_log('VAYUMA notifications unavailable: ' . $e->getMessage());
        return false;
    }
}

function vayuma_notifications_list($conn, int $userId, int $limit = 20, bool $unreadOnly = false): array
{
    // farm_notifications ships with farms_core.sql; never break a page if it is absent.
    try {
        $sql = 'SELECT * FROM farm_notifications WHERE user_id=?' . ($unreadOnly ? ' AND read_at IS NULL' : '') . ' ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min($limit, 100));
        $stmt = $conn->prepare($sql);
        if (!$stmt) return [];
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        error_log('VAYUMA notifications unavailable: ' . $e->getMessage());
        return [];
    }
}

function vayuma_notifications_unread_count($conn, int $userId): int
{
    // farm_notifications ships with farms_core.sql; never break a page if it is absent.
    try {
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM farm_notifications WHERE user_id=? AND read_at IS NULL');
        if (!$stmt) return 0;
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $n = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
        $stmt->close();
        return $n;
    } catch (Throwable $e) {
        error_log('VAYUMA notifications unavailable: ' . $e->getMessage());
        return 0;
    }
}

function vayuma_notifications_mark_read($conn, int $userId, ?int $notificationId = null): bool
{
    // farm_notifications ships with farms_core.sql; never break a page if it is absent.
    try {
        if ($notificationId !== null) {
            $stmt = $conn->prepare('UPDATE farm_notifications SET read_at=NOW() WHERE user_id=? AND id=? AND read_at IS NULL');
            if (!$stmt) return false;
            $stmt->bind_param('ii', $userId, $notificationId);
        } else {
            $stmt = $conn->prepare('UPDATE farm_notifications SET read_at=NOW() WHERE user_id=? AND read_at IS NULL');
            if (!$stmt) return false;
            $stmt->bind_param('i', $userId);
        }
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    } catch (Throwable $e) {
        error_log('VAYUMA notifications unavailable: ' . $e->getMessage());
        return false;
    }
}


/**
 * Deliver due calendar event reminders into the in-platform notification
 * centre (Notifications screen + dashboard bell). Runs idempotently in-request
 * so reminders are "well notified" even when the CLI reminder cron is not
 * configured: rows move pending -> sent and the push is deduplicated.
 */
function vayuma_calendar_reminders_sweep($conn, ?int $userId = null, int $limit = 10): int
{
    try {
        $limit = max(1, min(50, $limit));
        $sql = "SELECT r.id AS rem_id, r.event_id, r.user_id, r.remind_at, r.offset_minutes,
                       e.farm_id, e.title, e.category, e.start_at, e.status AS event_status
                FROM farm_event_reminders r
                INNER JOIN farm_calendar_events e ON e.id = r.event_id
                WHERE r.status = 'pending' AND r.remind_at <= NOW()"
            . ($userId !== null ? " AND r.user_id = ?" : "")
            . " ORDER BY r.remind_at ASC LIMIT " . $limit;
        $stmt = $conn->prepare($sql);
        if (!$stmt) return 0;
        if ($userId !== null) {
            $stmt->bind_param('i', $userId);
        }
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $sent = 0;
        foreach ($rows as $row) {
            $remId = (int)$row['rem_id'];
            $eventId = (int)$row['event_id'];
            $uid = (int)$row['user_id'];
            $evStatus = (string)$row['event_status'];
            $update = null;
            if (in_array($evStatus, ['completed', 'skipped', 'cancelled'], true)) {
                $update = $conn->prepare("UPDATE farm_event_reminders SET status='cancelled', error_note='Task closed before reminder' WHERE id=?");
                if ($update) {
                    $update->bind_param('i', $remId);
                    $update->execute();
                    $update->close();
                }
                continue;
            }
            $whenLabel = date('D j M, H:i', strtotime((string)$row['start_at']));
            $title = 'Reminder: ' . (string)$row['title'];
            $body = 'Scheduled for ' . $whenLabel . ' (' . str_replace('_', ' ', (string)$row['category']) . '). Open your Smart Farm Calendar to review, reschedule, or mark complete.';
            vayuma_notification_push(
                $conn,
                $uid,
                'agenda_reminder',
                $title,
                $body,
                'smart_cal_rem_' . $remId . '_' . $eventId,
                isset($row['farm_id']) ? (int)$row['farm_id'] : null,
                null,
                null,
                ['action_url' => 'calendar.php', 'priority' => 'high']
            );
            $update = $conn->prepare("UPDATE farm_event_reminders SET status='sent', sent_at=NOW() WHERE id=? AND status='pending'");
            if ($update) {
                $update->bind_param('i', $remId);
                $update->execute();
                $update->close();
            }
            $sent++;
        }
        return $sent;
    } catch (Throwable $e) {
        error_log('VAYUMA reminder sweep skipped: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Intelligence bridge: compare upcoming calendar events with the forecast and
 * push actionable weather-conflict alerts (spray wind/rain, fertiliser
 * leaching, harvest rain, irrigation-vs-rain) into the notification centre.
 *
 * @param array $days normalised forecast day rows (date, temp_max_c, rain_prob_pct, rain_mm, wind_max_kmh)
 */
function vayuma_weather_event_conflicts_push($conn, int $userId, array $days, int $farmId = 0, string $today = ''): int
{
    try {
        if ($userId < 1 || !is_array($days) || $days === []) return 0;
        $today = $today !== '' ? $today : date('Y-m-d');
        $to = date('Y-m-d', strtotime($today . ' +7 days'));
        $sql = "SELECT id, farm_id, title, category, DATE(start_at) AS event_date
                FROM farm_calendar_events
                WHERE user_id = ? AND status IN ('planned','in_progress')
                  AND DATE(start_at) BETWEEN ? AND ?
                  AND category IN ('spraying','fertilizing','harvesting','irrigation')
                LIMIT 40";
        $stmt = $conn->prepare($sql);
        if (!$stmt) return 0;
        $stmt->bind_param('iss', $userId, $today, $to);
        $stmt->execute();
        $events = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        if (!$events) return 0;
        $byDate = [];
        foreach ($days as $d) {
            $dDate = (string)($d['date'] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dDate)) $byDate[$dDate] = $d;
        }
        $pushed = 0;
        foreach ($events as $ev) {
            $dDate = (string)$ev['event_date'];
            if (!isset($byDate[$dDate])) continue;
            $d = $byDate[$dDate];
            $pop = isset($d['rain_prob_pct']) && is_numeric($d['rain_prob_pct']) ? (float)$d['rain_prob_pct'] : 0.0;
            $rainMm = isset($d['rain_mm']) && is_numeric($d['rain_mm']) ? (float)$d['rain_mm'] : 0.0;
            $wind = isset($d['wind_max_kmh']) && is_numeric($d['wind_max_kmh']) ? (float)$d['wind_max_kmh'] : (isset($d['wind_kmh']) && is_numeric($d['wind_kmh']) ? (float)$d['wind_kmh'] : 0.0);
            $cat = (string)$ev['category'];
            $alert = null;
            if ($cat === 'spraying' && $wind >= 20.0) {
                $alert = ['Spray wind conflict: ' . (string)$ev['title'], 'Wind up to ' . (int)round($wind) . ' km/h expected on ' . $dDate . '. Drift risk — reschedule spraying or use a shield.'];
            } elseif ($cat === 'spraying' && ($pop >= 60.0 || $rainMm >= 2.0)) {
                $alert = ['Spray wash-off risk: ' . (string)$ev['title'], 'Rain expected right after your spray window on ' . $dDate . '. Consider moving the spray a day earlier or later.'];
            } elseif ($cat === 'fertilizing' && ($rainMm >= 2.0 || $pop >= 70.0)) {
                $alert = ['Fertiliser leaching risk: ' . (string)$ev['title'], 'Heavy rain is forecast on ' . $dDate . '. Split the dose or apply after the rain to avoid leaching.'];
            } elseif ($cat === 'harvesting' && $pop >= 60.0) {
                $alert = ['Harvest weather risk: ' . (string)$ev['title'], 'Rain is likely on ' . $dDate . '. Plan to harvest before the rain or prepare drying space.'];
            } elseif ($cat === 'irrigation' && $pop >= 70.0) {
                $alert = ['Skip irrigation: ' . (string)$ev['title'], 'Rain is expected on ' . $dDate . '. Save water and skip that irrigation round.'];
            }
            if ($alert === null) continue;
            vayuma_notification_push(
                $conn,
                $userId,
                'weather_warning',
                $alert[0],
                $alert[1],
                'wx_event_' . (int)$ev['id'] . '_' . $dDate,
                (int)($ev['farm_id'] ?? ($farmId ?: 0)) ?: null,
                null,
                null,
                ['action_url' => 'calendar.php', 'priority' => 'high']
            );
            $pushed++;
        }
        return $pushed;
    } catch (Throwable $e) {
        error_log('VAYUMA weather-event scan skipped: ' . $e->getMessage());
        return 0;
    }
}
