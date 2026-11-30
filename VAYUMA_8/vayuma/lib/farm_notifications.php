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
        $allowed = ['activity_due_soon', 'activity_due_today', 'activity_overdue', 'weather_warning', 'recommendation_new', 'schedule_change', 'trial_ending', 'trial_ended', 'ai_insight', 'marketplace_opportunity', 'operational_reminder', 'marketplace_bulletin', 'setup_complete', 'daily_checklist', 'agenda_reminder'];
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
        /* Prefer the Phase 7 columns when the migration has been applied; fall
           back to the legacy insert otherwise so existing deployments that have
           not run ai_intelligence_core.sql keep working unchanged. */
        $stmt = $conn->prepare('INSERT IGNORE INTO farm_notifications (user_id, farm_id, activity_id, recommendation_id, type, priority, expires_at, title, body, dedupe_key) VALUES (?,?,?,?,?,?,?,?,?,?)');
        if ($stmt) {
            $stmt->bind_param('iiiissssss', $userId, $farmId, $activityId, $recommendationId, $type, $priority, $expiresAt, $title, $body, $dedupeKey);
            // affected_rows is only meaningful AFTER execute(): true = newly
            // inserted, false = the dedupe key already existed (safe to rerun).
            $ok = $stmt->execute() && $stmt->affected_rows === 1;
            $stmt->close();
            return $ok;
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
