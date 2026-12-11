<?php

require_once __DIR__ . '/../includes/schema_guard.php';

function subscription_plan_for_role(mysqli $conn, string $role, bool $lock = false): ?array
{
    $stmt = $conn->prepare('SELECT * FROM subscription_plans WHERE role_key=? AND is_active=1 LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    if (!$stmt) throw new RuntimeException('Subscription plan lookup unavailable');
    $stmt->bind_param('s', $role);
    if (!$stmt->execute() || !($result = $stmt->get_result())) throw new RuntimeException('Subscription plan lookup unavailable');
    $plan = $result->fetch_assoc();
    $stmt->close();
    return $plan ?: null;
}

function subscription_for_user(mysqli $conn, int $userId): ?array
{
    // Optional plan columns come from later migrations; fall back to their
    // migration defaults so a partially migrated database never blocks access.
    $planColumns = implode(', ', [
        vayuma_schema_select($conn, 'subscription_plans', 'p', 'paystack_plan_code', 'NULL'),
        vayuma_schema_select($conn, 'subscription_plans', 'p', 'billing_interval', "'monthly'", 'plan_billing_interval'),
        vayuma_schema_select($conn, 'subscription_plans', 'p', 'currency', "'KES'"),
        vayuma_schema_select($conn, 'subscription_plans', 'p', 'trial_days', "CASE WHEN p.plan_type='paid' THEN 61 ELSE 0 END"),
    ]);
    $stmt = $conn->prepare(
        'SELECT s.*, p.role_key, p.stakeholder_name, p.monthly_price, p.plan_type, ' . $planColumns . '
         FROM user_subscriptions s
         INNER JOIN subscription_plans p ON p.id=s.plan_id
         WHERE s.user_id=? LIMIT 1'
    );
    if (!$stmt) throw new RuntimeException('Subscription lookup unavailable');
    $stmt->bind_param('i', $userId);
    if (!$stmt->execute() || !($result = $stmt->get_result())) throw new RuntimeException('Subscription lookup unavailable');
    $row = $result->fetch_assoc();
    $stmt->close();

    // Expiration and its history are one atomic transition. Re-check the
    // observed deadline after taking the lock so a renewal cannot be undone.
    $deadlineField = $row && $row['status'] === 'active' ? 'expires_at'
        : ($row && $row['status'] === 'trialing' ? 'trial_ends_at' : null);
    if ($deadlineField !== null && !empty($row[$deadlineField]) && strtotime($row[$deadlineField]) <= time()) {
        $observedStatus = $row['status'];
        $observedDeadline = $row[$deadlineField];
        $id = (int)$row['id'];
        if (!$conn->begin_transaction()) throw new RuntimeException('Subscription expiry transaction failed');
        try {
            $lockColumns = ['status', 'expires_at'];
            foreach (['grace_period_ends_at', 'trial_ends_at'] as $optional) {
                if (vayuma_schema_has_column($conn, 'user_subscriptions', $optional)) $lockColumns[] = $optional;
            }
            $lock = $conn->prepare('SELECT ' . implode(', ', $lockColumns) . ' FROM user_subscriptions WHERE id=? FOR UPDATE');
            if (!$lock) throw new RuntimeException('Subscription expiry lookup unavailable');
            $lock->bind_param('i', $id);
            if (!$lock->execute() || !($result = $lock->get_result())) throw new RuntimeException('Subscription expiry lookup unavailable');
            $current = $result->fetch_assoc();
            $lock->close();
            if (!$current) {
                if (!$conn->commit()) throw new RuntimeException('Subscription expiry commit failed');
                return null;
            }
            if ($current['status'] === $observedStatus && ($current[$deadlineField] ?? null) === $observedDeadline
                && !empty($current[$deadlineField]) && strtotime($current[$deadlineField]) <= time()) {
                $update = $conn->prepare("UPDATE user_subscriptions SET status='expired', updated_at=NOW() WHERE id=? AND status=?");
                if (!$update) throw new RuntimeException('Subscription expiry update unavailable');
                $update->bind_param('is', $id, $observedStatus);
                if (!$update->execute() || $update->affected_rows !== 1) throw new RuntimeException('Subscription expiry update failed');
                $update->close();
                $reason = $observedStatus === 'active' ? 'Subscription period ended.' : 'Trial period ended.';
                // History is an audit trail; record it whenever the table exists.
                if (vayuma_schema_has_table($conn, 'subscription_status_history')) {
                    $history = $conn->prepare("INSERT INTO subscription_status_history (user_membership_id, old_status, new_status, reason, source) VALUES (?, ?, 'expired', ?, 'subscription_check')");
                    if (!$history) throw new RuntimeException('Subscription history unavailable');
                    $history->bind_param('iss', $id, $observedStatus, $reason);
                    if (!$history->execute()) throw new RuntimeException('Subscription expiry history failed');
                    $history->close();
                }
                $current['status'] = 'expired';
            }
            if (!$conn->commit()) throw new RuntimeException('Subscription expiry commit failed');
            $row = array_replace($row, $current);
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }
    }

    if ($row && empty($row['billing_interval'])) {
        $row['billing_interval'] = $row['plan_billing_interval'] ?: 'monthly';
    }
    if ($row) {
        $row['trial_days'] = ($row['plan_type'] ?? '') === 'paid' ? 61 : 0;
    }
    return $row ?: null;
}

function ensure_user_subscription(mysqli $conn, int $userId, string $role): ?array
{
    // Billing-engine free-plan length: already-claimed free plans count 61
    // days from claim. Lazy per-member reconciliation keeps counting days
    // correct even before the batch migration/cron runs (best-effort).
    try {
        require_once __DIR__ . '/subscription_commercial.php';
        vayuma_trial_length_reconcile($conn, $userId, 1);
    } catch (Throwable $trialReconcileError) {
        error_log('VAYUMA trial length reconciliation skipped.');
    }
    if (!$conn->begin_transaction()) throw new RuntimeException('Subscription transaction unavailable');
    try {
        // Lock the plan first, in the same order as admin reconciliation.
        $plan = subscription_plan_for_role($conn, $role, true);
        if (!$plan) {
            $conn->rollback();
            return null;
        }
        $stmt = $conn->prepare(
            'SELECT s.*, p.role_key
             FROM user_subscriptions s
             INNER JOIN subscription_plans p ON p.id=s.plan_id
             WHERE s.user_id=? LIMIT 1 FOR UPDATE'
        );
        if (!$stmt) throw new RuntimeException('Subscription lookup unavailable');
        $stmt->bind_param('i', $userId);
        if (!$stmt->execute() || !($result = $stmt->get_result())) throw new RuntimeException('Subscription lookup unavailable');
        $current = $result->fetch_assoc();
        $stmt->close();


        if ($current && ($current['role_key'] ?? '') === $role) {
            if (!$conn->commit()) throw new RuntimeException('Subscription commit failed');
            return subscription_for_user($conn, $userId);
        }

        $status = $plan['plan_type'] === 'free'
            ? 'free_account'
            : ($plan['plan_type'] === 'negotiated' ? 'negotiated_plan' : 'payment_due');
        $interval = $plan['billing_interval'] ?? 'monthly';
        $approved = 0;

        $has = static fn(string $column): bool => vayuma_schema_has_column($conn, 'user_subscriptions', $column);
        if ($current) {
            $trialAware = $has('has_used_trial') && $has('trial_ends_at');
            $set = ['plan_id=?', $trialAware
                ? "status=CASE WHEN ?='payment_due' AND has_used_trial=1 AND trial_ends_at>NOW() THEN 'trialing' ELSE ? END"
                : 'status=?', 'expires_at=NULL'];
            $types = $trialAware ? 'iss' : 'is';
            $values = $trialAware ? [$plan['id'], $status, $status] : [$plan['id'], $status];
            foreach (['payment_provider', 'paystack_customer_code', 'paystack_subscription_code', 'next_billing_date'] as $column) {
                if ($has($column)) $set[] = $column . '=NULL';
            }
            if ($has('billing_interval')) { $set[] = 'billing_interval=?'; $types .= 's'; $values[] = $interval; }
            if ($has('negotiated_approved')) { $set[] = 'negotiated_approved=?'; $types .= 'i'; $values[] = $approved; }
            if ($has('updated_at')) $set[] = 'updated_at=NOW()';
            $types .= 'i'; $values[] = (int)$current['id'];
            $stmt = $conn->prepare('UPDATE user_subscriptions SET ' . implode(', ', $set) . ' WHERE id=?');
            if (!$stmt) throw new RuntimeException('Subscription update unavailable');
            $stmt->bind_param($types, ...$values);
        } else {
            $columns = ['user_id', 'plan_id', 'status'];
            $types = 'iis';
            $values = [$userId, $plan['id'], $status];
            if ($has('billing_interval')) { $columns[] = 'billing_interval'; $types .= 's'; $values[] = $interval; }
            if ($has('negotiated_approved')) { $columns[] = 'negotiated_approved'; $types .= 'i'; $values[] = $approved; }
            $stmt = $conn->prepare(
                'INSERT INTO user_subscriptions (' . implode(', ', $columns) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')'
            );
            if (!$stmt) throw new RuntimeException('Subscription creation unavailable');
            $stmt->bind_param($types, ...$values);
        }
        if (!$stmt->execute()) throw new RuntimeException('Subscription save failed');
        $stmt->close();
        if (!$conn->commit()) throw new RuntimeException('Subscription commit failed');
        return subscription_for_user($conn, $userId);
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        throw $e;
    }
}

function subscription_is_accessible(?array $subscription): bool
{
    if (!$subscription) {
        return false;
    }
    // Administrator-imposed suspension always denies access, regardless of
    // any remaining paid period.
    if (($subscription['status'] ?? '') === 'suspended') {
        return false;
    }
    if ($subscription['status'] === 'negotiated_plan') {
        return (int)($subscription['negotiated_approved'] ?? 0) === 1;
    }
    if ($subscription['status'] === 'free_account') {
        return true;
    }
    if ($subscription['status'] === 'trialing') {
        return !empty($subscription['trial_ends_at']) && strtotime($subscription['trial_ends_at']) > time();
    }
    if ($subscription['status'] === 'active') {
        return empty($subscription['expires_at']) || strtotime($subscription['expires_at']) > time();
    }
    // payment_due and similar awaiting states stay open until the grace
    // window closes; with no grace window they deny access.
    return !empty($subscription['grace_period_ends_at'])
        && strtotime($subscription['grace_period_ends_at']) > time();
}

// This exception grants the dashboard only, never paid feature/API access.
function subscription_dashboard_day_accessible(?array $subscription): bool
{
    if (!$subscription || ($subscription['plan_type'] ?? '') !== 'paid' || empty($subscription['dashboard_free_until_utc'])) return false;
    $deadline = strtotime($subscription['dashboard_free_until_utc'] . ' UTC');
    return $deadline !== false && $deadline > time();
}

function subscription_status_label(string $status): string
{
    return [
        'active' => 'Active',
        'trialing' => 'Trial',
        'payment_due' => 'Payment due',
        'expired' => 'Expired',
        'free_account' => 'Free account',
        'negotiated_plan' => 'Negotiated plan',
        'suspended' => 'Suspended',
    ][$status] ?? 'Payment due';
}

function paystack_subscription_plan_code(mysqli $conn, string $role): ?string
{
    if (!vayuma_schema_has_column($conn, 'subscription_plans', 'paystack_plan_code')) return null;
    $stmt = $conn->prepare('SELECT paystack_plan_code FROM subscription_plans WHERE role_key=? AND is_active=1 LIMIT 1');
    $stmt->bind_param('s', $role);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row['paystack_plan_code'] ?? null;
}

function paystack_subscription_is_active(?array $subscription): bool
{
    if (!$subscription) {
        return false;
    }
    if ($subscription['status'] === 'active' && !empty($subscription['expires_at'])) {
        return strtotime($subscription['expires_at']) >= time();
    }
    return in_array($subscription['status'], ['free_account', 'negotiated_plan'], true)
        && subscription_is_accessible($subscription);
}

function paystack_next_billing_date(string $interval, ?string $from = null): ?string
{
    $months = [
        'monthly' => 1,
        'quarterly' => 3,
        'biannually' => 6,
        'annually' => 12,
    ];
    $key = strtolower($interval);
    if (!isset($months[$key])) {
        throw new InvalidArgumentException('Unsupported billing interval.');
    }

    $date = new DateTimeImmutable($from ?: 'today');
    $day = (int)$date->format('j');
    $target = $date->modify('first day of this month')->modify('+' . $months[$key] . ' months');
    $lastDay = (int)$target->format('t');
    return $target->setDate(
        (int)$target->format('Y'),
        (int)$target->format('n'),
        min($day, $lastDay)
    )->format('Y-m-d');
}
