<?php
/**
 * VAYUMA — Trial lifecycle reminders (in-app only).
 * Called opportunistically from pages the member actually visits (billing page,
 * dashboards). Everything is idempotent via farm_notifications dedupe keys, so
 * running this on every page load cannot spam duplicates. No SMS/email is
 * claimed and none is sent — rows are displayed in notifications.php only.
 *
 * Reminders (each fires once per subscription):
 *   - trial ending within 5 days  → "ends soon"
 *   - trial ending within 1 day   → "last day"
 *   - trial ended (recently)      → "ended, renew to restore access"
 */

if (!function_exists('t')) {
    require_once __DIR__ . '/../includes/language.php';
}
require_once __DIR__ . '/farm_notifications.php';
require_once __DIR__ . '/subscription_lib.php';

function vayuma_trial_reminders_sync(mysqli $conn, int $userId): void
{
    if ($userId < 1) return;
    try {
        $stmt = $conn->prepare(
            'SELECT s.id, s.status, s.has_used_trial, s.trial_ends_at
             FROM user_subscriptions s
             INNER JOIN subscription_plans p ON p.id = s.plan_id
             WHERE s.user_id = ? LIMIT 1'
        );
        if (!$stmt) return;
        $stmt->bind_param('i', $userId);
        if (!$stmt->execute()) { $stmt->close(); return; }
        $sub = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$sub) return;

        $now = time();
        $status = (string)($sub['status'] ?? '');
        $trialEndsRaw = (string)($sub['trial_ends_at'] ?? '');
        $trialEnds = $trialEndsRaw !== '' ? strtotime($trialEndsRaw) : false;
        $subId = (int)($sub['id'] ?? 0);
        if ($subId < 1) return;

        if ($status === 'trialing' && $trialEnds !== false && $trialEnds > $now) {
            $secondsLeft = $trialEnds - $now;
            if ($secondsLeft <= 5 * 86400) {
                $daysLeft = max(1, (int)ceil($secondsLeft / 86400));
                vayuma_notification_push(
                    $conn,
                    $userId,
                    'trial_ending',
                    sprintf(t('trial_remind_soon_title'), $daysLeft),
                    sprintf(t('trial_remind_soon_body'), date('j F Y', $trialEnds)),
                    'trial_ending_5d_' . $subId
                );
            }
            if ($secondsLeft <= 1 * 86400) {
                vayuma_notification_push(
                    $conn,
                    $userId,
                    'trial_ending',
                    t('trial_remind_last_title'),
                    sprintf(t('trial_remind_last_body'), date('j F Y', $trialEnds)),
                    'trial_ending_1d_' . $subId
                );
            }
            return;
        }

        // Ended: the transition to payment_due already happened in subscription_lib.
        if (
            $status === 'payment_due'
            && (int)($sub['has_used_trial'] ?? 0) === 1
            && $trialEnds !== false
            && $trialEnds <= $now
            && ($now - $trialEnds) <= 2 * 86400
        ) {
            vayuma_notification_push(
                $conn,
                $userId,
                'trial_ended',
                t('trial_ended_title'),
                t('trial_ended_body'),
                'trial_ended_' . $subId
            );
        }
    } catch (Throwable $e) {
        error_log('Trial reminders unavailable: ' . $e->getMessage());
    }
}
