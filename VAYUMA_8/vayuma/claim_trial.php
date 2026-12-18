<?php
session_start();
header('Cache-Control: private, no-store');
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/lib/subscription_lib.php';
require_once __DIR__ . '/lib/subscription_commercial.php';
if (($_SESSION['logged_in'] ?? false) !== true || (int)($_SESSION['user_id'] ?? 0) <= 0) {
    header('Location: login.php'); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !vayuma_csrf_valid()) {
    http_response_code(403); exit('Request could not be verified.');
}
try {
    $userId = (int)$_SESSION['user_id'];
    $role = (string)($_SESSION['role'] ?? '');
    // Every paid-category account receives one fixed 61-day free plan (two
    // months of VAYUMA). Free and negotiated plans never receive one.
    $plan = subscription_plan_for_role($conn, $role, true);
    // Without a `plan_type` column on subscription_plans in vayuma_db, a plan
    // is "paid" when it charges a monthly price (> 0). Free plans are $0.
    if (!$plan || (float)($plan['monthly_price'] ?? 0) <= 0) throw new RuntimeException('Trial not available');
    $days = vayuma_trial_days_for_plan($plan);
    if ($days < 1) throw new RuntimeException('Trial not available');
    // A single conditional write serializes simultaneous claims. The flag is
    // retained when a member changes roles, so changing plans cannot reset it,
    // and browser-side state cannot influence the outcome.
    $stmt = $conn->prepare("UPDATE user_subscriptions s JOIN subscription_plans p ON p.id=s.plan_id
        SET s.has_used_trial=1, s.trial_started_at=NOW(), s.trial_ends_at=DATE_ADD(NOW(), INTERVAL ? DAY),
            s.status='trialing', s.updated_at=NOW()
        WHERE s.user_id=? AND p.role_key=? AND p.is_active=1
          AND s.has_used_trial=0 AND NOT (s.status='active' AND s.expires_at IS NOT NULL AND s.expires_at>NOW())");
    if (!$stmt) throw new RuntimeException('Trial unavailable');
    $stmt->bind_param('iis', $days, $userId, $role);
    if (!$stmt->execute()) throw new RuntimeException('Trial unavailable');
    $granted = $stmt->affected_rows === 1;
    $stmt->close();
    if ($granted) {
        $subId = 0;
        $lookup = $conn->prepare('SELECT id FROM user_subscriptions WHERE user_id=? LIMIT 1');
        if ($lookup) {
            $lookup->bind_param('i', $userId);
            $lookup->execute();
            $subId = (int)($lookup->get_result()->fetch_assoc()['id'] ?? 0);
            $lookup->close();
        }
        if ($subId > 0) {
            $history = $conn->prepare("INSERT INTO subscription_status_history (user_membership_id, old_status, new_status, reason, source) VALUES (?, 'payment_due', 'trialing', ?, 'trial_claim')");
            if ($history) {
                $reason = $days . '-day trial granted to paid-category account.';
                $history->bind_param('is', $subId, $reason);
                $history->execute();
                $history->close();
            }
            vayuma_audit($conn, $userId, 'trial_granted', 'user_subscription', $subId, $days . '-day trial claimed.', 'trial_claim');
        }
        // Measurement and AI events are best-effort: the trial is already
        // granted, so a failure here must never turn the claim into an error.
        try {
            require_once __DIR__ . '/lib/funnel_measurement.php';
            vayuma_funnel_measure($conn, 'trial_claimed');
            require_once __DIR__ . '/lib/ai/events.php';
            vayuma_ai_event_publish($conn, 'trial_claimed', $userId, 'user_subscription', $subId > 0 ? $subId : null, []);
        } catch (Throwable $e) {
            error_log('Trial claim follow-up skipped: ' . $e->getMessage());
        }
        $_SESSION['trial_notice_key'] = 'trial_started_notice';
        $_SESSION['trial_notice_arg1'] = $days;
        $_SESSION['trial_notice_arg2'] = date('j F Y', time() + $days * 86400);
    } else {
        $_SESSION['trial_notice_key'] = 'trial_unavailable_notice';
    }
} catch (Throwable $e) {
    error_log('Trial claim unavailable: ' . $e->getMessage());
    $_SESSION['trial_notice_key'] = 'trial_temporarily_unavailable';
}
header('Location: subscription.php'); exit;
