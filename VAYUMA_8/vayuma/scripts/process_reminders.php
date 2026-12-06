<?php
declare(strict_types=1);

/**
 * VAYUMA — Smart Calendar & Trial Lifecycle Reminder Worker (CLI).
 *
 * Processes:
 *   1. Due `farm_event_reminders` rows (`status = 'pending'` AND `remind_at <= NOW()`):
 *      - `in_app`: writes idempotently into VAYUMA's existing `farm_notifications`
 *        center (`vayuma_notification_push`).
 *      - `sms`: dispatches via `VayumaSms` (Africa's Talking) when configured.
 *      - `email`: dispatches via configured SMTP/PHP mail transport when enabled.
 *   2. Marks overdue `farm_calendar_events` (`status = 'planned'` where `start_at`
 *      passed yesterday) as `overdue`.
 *   3. Trial Day-23 (7 days remaining) advance reminder notifications for active
 *      30-day free trials (`user_subscriptions.status = 'trialing'`), ensuring
 *      transparency before Day 30.
 *
 * Usage:
 *   php scripts/process_reminders.php [--limit=200] [--dry-run]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/farm_notifications.php';
require_once __DIR__ . '/../lib/VayumaSms.php';

$limit = 200;
$dryRun = false;
foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = max(1, min(1000, (int)$m[1]));
    } elseif ($arg === '--dry-run') {
        $dryRun = true;
    }
}

$stats = [
    'reminders_scanned' => 0,
    'reminders_sent' => 0,
    'reminders_failed' => 0,
    'reminders_cancelled' => 0,
    'events_marked_overdue' => 0,
    'trial_7d_reminders' => 0,
];

try {
    // 1. Mark past-due planned events as overdue
    if (!$dryRun) {
        $ovSql = "UPDATE farm_calendar_events
                  SET status = 'overdue'
                  WHERE status = 'planned'
                    AND recurrence_type = 'none'
                    AND start_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)";
        if ($conn->query($ovSql)) {
            $stats['events_marked_overdue'] = max(0, (int)$conn->affected_rows);
        }
    }

    // 2. Process due farm_event_reminders
    $remSql = "SELECT r.id, r.event_id, r.user_id, r.remind_at, r.channel,
                      e.farm_id, e.title, e.category, e.start_at, e.status AS event_status,
                      u.email, u.phone, u.full_name
               FROM farm_event_reminders r
               INNER JOIN farm_calendar_events e ON e.id = r.event_id
               INNER JOIN users u ON u.id = r.user_id
               WHERE r.status = 'pending'
                 AND r.remind_at <= NOW()
               ORDER BY r.remind_at ASC
               LIMIT ?";
    $stmt = $conn->prepare($remSql);
    if ($stmt) {
        $stmt->bind_param('i', $limit);
        $stmt->execute();
        $res = $stmt->get_result();

        $updStmt = $conn->prepare(
            "UPDATE farm_event_reminders
             SET status = ?, sent_at = CASE WHEN ? = 'sent' THEN NOW() ELSE sent_at END, error_message = ?
             WHERE id = ?"
        );
        $smsService = new VayumaSms($conn);

        while ($row = $res->fetch_assoc()) {
            $stats['reminders_scanned']++;
            $remId = (int)$row['id'];
            $eventId = (int)$row['event_id'];
            $uid = (int)$row['user_id'];
            $channel = (string)$row['channel'];
            $evStatus = (string)$row['event_status'];

            if (in_array($evStatus, ['completed', 'skipped', 'cancelled'], true)) {
                if (!$dryRun && $updStmt) {
                    $st = 'cancelled';
                    $err = 'Task already ' . $evStatus;
                    $updStmt->bind_param('sssi', $st, $st, $err, $remId);
                    $updStmt->execute();
                }
                $stats['reminders_cancelled']++;
                continue;
            }

            if ($dryRun) {
                $stats['reminders_sent']++;
                continue;
            }

            $whenLabel = date('D j M, H:i', strtotime((string)$row['start_at']));
            $notifTitle = 'Upcoming Farm Task: ' . (string)$row['title'];
            $notifBody = sprintf(
                'Scheduled for %s (%s). Open your Smart Farm Calendar to review or mark complete.',
                $whenLabel,
                ucwords(str_replace('_', ' ', (string)$row['category']))
            );

            $sentOk = false;
            $errMsg = null;

            if ($channel === 'in_app') {
                $dedupe = 'smart_cal_rem_' . $remId . '_' . $eventId;
                vayuma_notification_push(
                    $conn,
                    $uid,
                    'activity_due_soon',
                    $notifTitle,
                    $notifBody,
                    $dedupe,
                    (int)$row['farm_id'],
                    null,
                    null
                );
                $sentOk = true;
            } elseif ($channel === 'sms') {
                $smsRes = $smsService->send((string)($row['phone'] ?? ''), 'VAYUMA: ' . $notifTitle . ' (' . $whenLabel . ')', 'calendar_reminder');
                $sentOk = !empty($smsRes['ok']);
                $errMsg = $sentOk ? null : (string)($smsRes['error'] ?? 'SMS delivery failed');
            } elseif ($channel === 'email') {
                $emailAddr = trim((string)($row['email'] ?? ''));
                $smtpEnabled = getenv('VAYUMA_EMAIL_REMINDERS_ENABLED') === '1';
                if ($emailAddr !== '' && $smtpEnabled && function_exists('mail')) {
                    $sentOk = @mail($emailAddr, $notifTitle, $notifBody, "From: no-reply@vayuma.co.ke\r\nContent-Type: text/plain; charset=UTF-8");
                    $errMsg = $sentOk ? null : 'mail() transport returned false';
                } else {
                    $sentOk = false;
                    $errMsg = 'Email transport not enabled (VAYUMA_EMAIL_REMINDERS_ENABLED!=1)';
                }
            }

            $finalStatus = $sentOk ? 'sent' : 'failed';
            if ($updStmt) {
                $updStmt->bind_param('sssi', $finalStatus, $finalStatus, $errMsg, $remId);
                $updStmt->execute();
            }
            if ($sentOk) {
                $stats['reminders_sent']++;
            } else {
                $stats['reminders_failed']++;
            }
        }

        if ($updStmt) {
            $updStmt->close();
        }
        $stmt->close();
    }

    // 3. Advance Day-23 (7 days before trial end) notification for active trials
    $trialSql = "SELECT s.id AS sub_id, s.user_id, s.trial_ends_at, p.monthly_price
                 FROM user_subscriptions s
                 INNER JOIN subscription_plans p ON p.id = s.plan_id
                 WHERE s.status = 'trialing'
                   AND s.trial_ends_at IS NOT NULL
                   AND s.trial_ends_at > NOW()
                   AND s.trial_ends_at <= DATE_ADD(NOW(), INTERVAL 7 DAY)
                 LIMIT ?";
    $tStmt = $conn->prepare($trialSql);
    if ($tStmt) {
        $tStmt->bind_param('i', $limit);
        $tStmt->execute();
        $tRes = $tStmt->get_result();
        while ($tRow = $tRes->fetch_assoc()) {
            $subId = (int)$tRow['sub_id'];
            $uid = (int)$tRow['user_id'];
            $endFormatted = date('j F Y', strtotime((string)$tRow['trial_ends_at']));
            $feeFormatted = number_format((float)$tRow['monthly_price'], 2);
            $dedupeKey = 'trial_advance_7d_' . $subId;

            if (!$dryRun) {
                $inserted = vayuma_notification_push(
                    $conn,
                    $uid,
                    'trial_ending',
                    'Your 1-Month Free Trial ends in 7 days',
                    "Your complimentary VAYUMA access runs through {$endFormatted}. Standard billing is KES {$feeFormatted}/month thereafter — manage or cancel anytime from Subscription.",
                    $dedupeKey
                );
                if ($inserted) {
                    $stats['trial_7d_reminders']++;
                }
            } else {
                $stats['trial_7d_reminders']++;
            }
        }
        $tStmt->close();
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'process_reminders error: ' . $e->getMessage() . "\n");
    exit(1);
}

echo json_encode(['ok' => true, 'dry_run' => $dryRun, 'stats' => $stats], JSON_UNESCAPED_SLASHES) . "\n";
