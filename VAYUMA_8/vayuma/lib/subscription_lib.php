<?php

require_once __DIR__ . '/../includes/schema_guard.php';
require_once __DIR__ . '/../includes/account_admin.php';
// Trial length + reconciliation helpers live in the commercial extension;
// loading it here keeps the ONE entitlement service self-contained (R5).
// Isolated test harnesses copy only this file — degrade to the same fixed
// length below instead of fataling on a partial tree.
if (is_file(__DIR__ . '/subscription_commercial.php')) {
    require_once __DIR__ . '/subscription_commercial.php';
}

/** Centralized staff/free-account exemption check.
 *
 * Returns true when the user should bypass all subscription expiry,
 * trial, grace, and payment_due gates:
 *   - users.is_staff = 1 (TiDB Cloud vayuma_db: 120001, 210001)
 *   - user_subscriptions.status IN ('free_account', 'negotiated_plan')
 *
 * Used by every gate before evaluating expires_at, trial_ends_at,
 * grace_period_ends_at, payment_due, or expired.
 */
function vayuma_subscription_exempt($conn, int $userId): bool {
    // Subscription status (free_account / negotiated_plan) no longer exempts
    // anyone. Only the admin-designated staff flag does; free and negotiated
    // members go through the normal entitlement rules.
    if ($userId < 1) return false;
    try {
        $stmt = $conn->prepare('SELECT is_staff FROM users WHERE id = ? LIMIT 1');
        if (!$stmt) return false;
        $stmt->bind_param('i', $userId);
        if (!$stmt->execute()) return false;
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) return false;
        return (int)($row['is_staff'] ?? 0) === 1;
    } catch (Throwable $e) {
        error_log('VAYUMA subscription exemption check unavailable: ' . $e->getMessage());
        return false;
    }
}

/** Null-safe days-remaining for an expiry/trial/grace deadline.
 *
 * Never calls strtotime() or DateTimeImmutable on a NULL value.
 * When exempt or deadline IS NULL, returns days_remaining = null.
 */
function vayuma_days_remaining(?string $deadline, ?int $now = null): ?int {
    $now = $now ?? time();
    if (!is_string($deadline) || trim($deadline) === '') return null;
    $ts = strtotime($deadline);
    if ($ts === false) return null;
    $diff = $ts - $now;
    return $diff > 0 ? (int)ceil($diff / 86400) : null;
}

/** Entitlement summary for a user: exempt status, days remaining, access.
 *
 * Single source of truth used by the access guard, billing API, and cron.
 */
function vayuma_subscription_entitlement($conn, int $userId): array {
    $now = time();
    $out = [
        'user_id' => $userId,
        'is_exempt' => false,
        'is_staff' => false,
        'days_remaining' => null,
        'access_granted' => false,
        'status' => null,
        'deadline' => null,
    ];
    try {
        $exempt = vayuma_subscription_exempt($conn, $userId);
        $out['is_exempt'] = $exempt;
        $out['access_granted'] = $exempt;
        if ($exempt) {
            try {
                $stmt = $conn->prepare('SELECT is_staff FROM users WHERE id=? LIMIT 1');
                $stmt->bind_param('i', $userId);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $out['is_staff'] = (int)($row['is_staff'] ?? 0) === 1;
            } catch (Throwable $e) {}
            $out['status'] = 'free_account';
            $out['deadline'] = null;
            return $out;
        }
        $stmt = $conn->prepare(
            'SELECT s.status, s.expires_at, s.trial_ends_at, s.grace_period_ends_at
             FROM user_subscriptions s WHERE s.user_id=? LIMIT 1'
        );
        if (!$stmt) return $out;
        $stmt->bind_param('i', $userId);
        if (!$stmt->execute()) return $out;
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) return $out;
        $out['status'] = (string)($row['status'] ?? '');
        $deadline = null;
        switch ($out['status']) {
            case 'active':
                $deadline = $row['expires_at'] ?? null;
                break;
            case 'trialing':
                $deadline = $row['trial_ends_at'] ?? null;
                break;
            case 'payment_due':
                $deadline = $row['grace_period_ends_at'] ?? null;
                break;
            default:
                $deadline = null;
        }
        $out['deadline'] = $deadline;
        $out['days_remaining'] = vayuma_days_remaining($deadline, $now);
        $out['access_granted'] = subscription_is_accessible($row);
        return $out;
    } catch (Throwable $e) {
        error_log('VAYUMA subscription entitlement unavailable: ' . $e->getMessage());
        return $out;
    }
}

/**
 * Billing classification of a plan row. Price drives paid vs free. A plan with
 * no fixed price is either free or negotiated: Strategic Partner has no fixed
 * KSh amount and is a negotiated arrangement, never a free account.
 * Until subscription_plans carries an explicit classification column, this
 * rule is the single place that decides it.
 */
function vayuma_plan_type_for_row(array $row): string
{
    if ((float)($row['monthly_price'] ?? 0) > 0) return 'paid';
    if (($row['role_key'] ?? '') === 'strategic_partner') return 'negotiated';
    return 'free';
}

function subscription_plan_for_role($conn, string $role, bool $lock = false): ?array
{
    $stmt = $conn->prepare('SELECT * FROM subscription_plans WHERE role_key=? AND is_active=1 LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    if (!$stmt) throw new RuntimeException('Subscription plan lookup unavailable');
    $stmt->bind_param('s', $role);
    if (!$stmt->execute() || !($result = $stmt->get_result())) throw new RuntimeException('Subscription plan lookup unavailable');
    $plan = $result->fetch_assoc();
    $stmt->close();
    if ($plan) {
        // Without a `plan_type` column on subscription_plans in vayuma_db,
        // compute plan type from monthly_price: > 0 = paid, otherwise free.
        $plan['plan_type'] = vayuma_plan_type_for_row($plan);
    }
    return $plan ?: null;
}

function vayuma_subscription_user_is_staff($conn, int $userId): bool
{
    if ($userId < 1) return false;
    try {
        $stmt = $conn->prepare('SELECT is_staff FROM users WHERE id=? LIMIT 1');
        if (!$stmt) return false;
        $stmt->bind_param('i', $userId);
        if (!$stmt->execute() || !($result = $stmt->get_result())) { $stmt->close(); return false; }
        $row = $result->fetch_assoc();
        $stmt->close();
        return (int)($row['is_staff'] ?? 0) === 1;
    } catch (Throwable $exception) {
        error_log('VAYUMA staff notice metadata unavailable: ' . get_class($exception));
        return false;
    }
}

function subscription_for_user($conn, int $userId): ?array
{
    // Staff and exempt accounts bypass all subscription logic entirely.
    if (vayuma_subscription_exempt($conn, $userId)) {
        return [
            'id' => 0,
            'user_id' => $userId,
            'plan_id' => null,
            'status' => 'free_account',
            // Presentation metadata only; the exemption/access decision above is unchanged.
            'is_staff' => vayuma_subscription_user_is_staff($conn, $userId),
            'role_key' => null,
            'plan_type' => null,
            'monthly_price' => 0,
            'currency' => 'KES',
            'billing_interval' => 'monthly',
            'expires_at' => null,
            'trial_ends_at' => null,
            'grace_period_ends_at' => null,
            'negotiated_approved' => 1,
            'dashboard_free_until_utc' => null,
            'payment_provider' => null,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
    }

    // Optional plan columns come from later migrations; fall back to their
    // migration defaults so a partially migrated database never blocks access.
    // NOTE: subscription_plans does NOT have a `name` column in vayuma_db.
    // Use only columns confirmed to exist. Do NOT reference `plan_type` —
    // that column does not exist on subscription_plans in this database.
    $planColumns = implode(', ', [
        vayuma_schema_select($conn, 'subscription_plans', 'p', 'paystack_plan_code', 'NULL'),
        vayuma_schema_select($conn, 'subscription_plans', 'p', 'billing_interval', "'monthly'", 'plan_billing_interval'),
        vayuma_schema_select($conn, 'subscription_plans', 'p', 'currency', "'KES'"),
        vayuma_schema_select($conn, 'subscription_plans', 'p', 'trial_days', "0"),
    ]);
    $stmt = $conn->prepare(
        'SELECT s.*, p.role_key, p.stakeholder_name, p.monthly_price, ' . $planColumns . '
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
    // Null-safe: never call strtotime() on NULL expires_at/trial_ends_at.
    $deadlineField = null;
    if ($row) {
        if ($row['status'] === 'active' && !empty($row['expires_at'])) $deadlineField = 'expires_at';
        elseif ($row['status'] === 'trialing' && !empty($row['trial_ends_at'])) $deadlineField = 'trial_ends_at';
    }
    if ($deadlineField !== null && $row[$deadlineField] !== null && strtotime($row[$deadlineField]) <= time()) {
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
            $currentDeadline = $current[$deadlineField] ?? null;
            if ($current['status'] === $observedStatus
                && $currentDeadline === $observedDeadline
                && !empty($currentDeadline)
                && strtotime($currentDeadline) <= time()) {
                $update = $conn->prepare("UPDATE user_subscriptions SET status='expired', updated_at=NOW() WHERE id=? AND status=?");
                if (!$update) throw new RuntimeException('Subscription expiry update unavailable');
                $update->bind_param('is', $id, $observedStatus);
                if (!$update->execute() || $update->affected_rows !== 1) throw new RuntimeException('Subscription expiry update failed');
                $update->close();
                $reason = $observedStatus === 'active' ? 'Subscription period ended.' : 'Trial period ended.';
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
        // Without a `plan_type` column on subscription_plans in vayuma_db,
        // compute plan type from monthly_price: > 0 = paid, otherwise free.
        $row['plan_type'] = vayuma_plan_type_for_row($row);
        $row['trial_days'] = $row['plan_type'] === 'paid' ? 61 : 0;
    }
    return $row ?: null;
}

function ensure_user_subscription($conn, int $userId, string $role): ?array
{
    // Staff and exempt accounts (is_staff=1 or free_account/negotiated_plan)
    // bypass all subscription enforcement — full platform access without
    // a paid plan or trial.
    if (vayuma_subscription_exempt($conn, $userId)) {
        return [
            'id' => 0,
            'user_id' => $userId,
            'plan_id' => null,
            'status' => 'free_account',
            'role_key' => $role,
            'plan_type' => null,
            'monthly_price' => 0,
            'currency' => 'KES',
            'billing_interval' => 'monthly',
            'expires_at' => null,
            'trial_ends_at' => null,
            'grace_period_ends_at' => null,
            'negotiated_approved' => 1,
            'dashboard_free_until_utc' => null,
            'payment_provider' => null,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
    }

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

        // Reconciliation (admin decision): a non-staff free_account member who
        // now sits on a paid plan returns to that paid plan. The 61 days are
        // counted from the ORIGINAL free-plan start, so the remaining trial is
        // the rest of that window. Once it has run out the member is payment_due.
        // Never re-grants a fresh 61 days. Staff never reach this path.
        $convertFreeTrialColumns = vayuma_schema_has_column($conn, 'user_subscriptions', 'has_used_trial') && vayuma_schema_has_column($conn, 'user_subscriptions', 'trial_started_at') && vayuma_schema_has_column($conn, 'user_subscriptions', 'trial_ends_at');
        if ($current
            && ($current['status'] ?? '') === 'free_account'
            && $plan['plan_type'] === 'paid'
            && $convertFreeTrialColumns) {
            $originParts = [];
            if (vayuma_schema_has_column($conn, 'user_subscriptions', 'starts_at')) $originParts[] = 'starts_at';
            if (vayuma_schema_has_column($conn, 'user_subscriptions', 'created_at')) $originParts[] = 'created_at';
            $origin = $originParts ? 'COALESCE(' . implode(', ', $originParts) . ')' : 'NULL';
            $convertDays = defined('VAYUMA_TRIAL_DAYS') ? (int)VAYUMA_TRIAL_DAYS : 61;
            $convert = $conn->prepare(
                "UPDATE user_subscriptions
                 SET plan_id=?,
                     status=CASE WHEN {$origin} IS NOT NULL AND DATE_ADD({$origin}, INTERVAL ? DAY) > NOW() THEN 'trialing' ELSE 'payment_due' END,
                     has_used_trial=1,
                     trial_started_at={$origin},
                     trial_ends_at=CASE WHEN {$origin} IS NULL THEN NULL ELSE DATE_ADD({$origin}, INTERVAL ? DAY) END,
                     expires_at=NULL,
                     updated_at=NOW()
                 WHERE id=? AND status='free_account'"
            );
            if (!$convert) throw new RuntimeException('Free-account conversion unavailable');
            $convertId = (int)$current['id'];
            $convert->bind_param('iiii', $plan['id'], $convertDays, $convertDays, $convertId);
            if (!$convert->execute()) throw new RuntimeException('Free-account conversion failed');
            $convert->close();
            if (!$conn->commit()) throw new RuntimeException('Free-account conversion commit failed');
            return subscription_for_user($conn, $userId);
        }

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
        // R3: every paid category activates with ONE automatic 61-day trial,
        // server-assigned from this activation timestamp. The flag survives
        // category edits (R4), so re-activation never re-grants; free and
        // negotiated plans never grant one (R2); staff never reach this path
        // (R1). Everything runs inside the FOR UPDATE row lock above, so
        // concurrent devices cannot double-grant.
        $trialColumns = $has('has_used_trial') && $has('trial_started_at') && $has('trial_ends_at');
        $trialDays = defined('VAYUMA_TRIAL_DAYS') ? (int)VAYUMA_TRIAL_DAYS : 61; // mirrors VAYUMA_TRIAL_DAYS
        $grantTrial = false;
        $grantFromInsert = false;
        $repairedTrial = false;
        if ($current) {
            $currentStatus = (string)($current['status'] ?? '');
            $activePaid = $currentStatus === 'active'
                && !empty($current['expires_at'])
                && strtotime((string)$current['expires_at']) > time();
            // Admin suspension and live paid periods survive every category
            // change untouched (R4: preserve existing subscription records).
            $preserveStatus = $currentStatus === 'suspended' || $activePaid;
            $trialAware = $has('has_used_trial') && $has('trial_ends_at');
            $autoTrialNow = $trialColumns
                && $plan['plan_type'] === 'paid'
                && (int)($current['has_used_trial'] ?? 0) === 0
                && !$preserveStatus;
            // R4 ambiguous history: a consumed-trial flag with no recorded
            // window can never be validated — report it and fall back to the
            // paywall instead of inventing dates or silently re-granting.
            if ($trialAware
                && $currentStatus === 'trialing'
                && (int)($current['has_used_trial'] ?? 0) === 1
                && empty($current['trial_ends_at'])) {
                $status = 'payment_due';
                $repairedTrial = true;
            } elseif ($autoTrialNow) {
                $status = 'trialing';
                $grantTrial = true;
            }
            $set = ['plan_id=?'];
            if ($preserveStatus) {
                // Status (and a live expiry) stay exactly as they are.
                $set[] = 'status=?';
                $types = 's';
                $values = [$currentStatus];
                if (!$activePaid) $set[] = 'expires_at=NULL';
            } elseif ($grantTrial) {
                $runningTrial = !empty($current['trial_ends_at'])
                    && strtotime((string)$current['trial_ends_at']) > time();
                $set[] = "status='trialing'";
                $set[] = 'has_used_trial=1';
                if (!$runningTrial) {
                    // Fresh grant: exactly 61 calendar days from activation.
                    $set[] = 'trial_started_at=NOW()';
                    $set[] = 'trial_ends_at=DATE_ADD(NOW(), INTERVAL ' . $trialDays . ' DAY)';
                }
                $types = '';
                $values = [];
            } elseif ($repairedTrial) {
                $set[] = "status='payment_due'";
                $types = '';
                $values = [];
            } elseif ($trialAware) {
                $set[] = "status=CASE WHEN ?='payment_due' AND has_used_trial=1 AND trial_ends_at>NOW() THEN 'trialing' ELSE ? END";
                $types = 'ss';
                $values = [$status, $status];
            } else {
                $set[] = 'status=?';
                $types = 's';
                $values = [$status];
            }
            foreach (['payment_provider', 'paystack_customer_code', 'paystack_subscription_code', 'next_billing_date'] as $column) {
                if ($has($column) && !$preserveStatus) $set[] = $column . '=NULL';
            }
            if ($has('billing_interval')) { $set[] = 'billing_interval=?'; $types .= 's'; $values[] = $interval; }
            if ($has('negotiated_approved')) { $set[] = 'negotiated_approved=?'; $types .= 'i'; $values[] = $approved; }
            if ($has('updated_at')) $set[] = 'updated_at=NOW()';
            $types .= 'i'; $values[] = (int)$current['id'];
            $stmt = $conn->prepare('UPDATE user_subscriptions SET ' . implode(', ', $set) . ' WHERE id=?');
            if (!$stmt) throw new RuntimeException('Subscription update unavailable');
            $stmt->bind_param($types, ...$values);
        } else {
            $grantFromInsert = $trialColumns && $plan['plan_type'] === 'paid';
            $columns = ['user_id', 'plan_id', 'status'];
            $types = 'iis';
            // The row lands in payment_due and the guarded UPDATE below flips
            // it to trialing in the same transaction — one atomic grant.
            $values = [$userId, $plan['id'], $grantFromInsert ? 'payment_due' : $status];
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
        if ($grantFromInsert) {
            $grantStmt = $conn->prepare(
                "UPDATE user_subscriptions
                 SET status='trialing', has_used_trial=1,
                     trial_started_at=NOW(),
                     trial_ends_at=DATE_ADD(NOW(), INTERVAL " . $trialDays . " DAY),
                     updated_at=NOW()
                 WHERE user_id=? AND status='payment_due' AND has_used_trial=0
                   AND NOT (expires_at IS NOT NULL AND expires_at>NOW())"
            );
            if (!$grantStmt) throw new RuntimeException('Subscription trial grant unavailable');
            $grantStmt->bind_param('i', $userId);
            if (!$grantStmt->execute()) throw new RuntimeException('Subscription trial grant failed');
            $grantTrial = $grantStmt->affected_rows === 1;
            $grantStmt->close();
        }
        $membershipId = $current !== null ? (int)$current['id'] : (int)$conn->insert_id;
        $oldStatusForHistory = $current !== null ? (string)$current['status'] : null;
        if (!$conn->commit()) throw new RuntimeException('Subscription commit failed');
        // Best-effort trail AFTER the commit: the entitlement decision is
        // already durable; a logging fault must never roll the member back
        // (mirrors the claim endpoint's post-commit history + audit).
        if ($grantTrial || $repairedTrial) {
            try {
                if (vayuma_schema_has_table($conn, 'subscription_status_history')) {
                    $reason = $grantTrial
                        ? ($trialDays . '-day trial activated automatically on paid-category activation.')
                        : 'Trial flag without a recorded window reported; returned to payment due (no dates invented).';
                    $source = $grantTrial ? 'auto_trial' : 'trial_state_repair';
                    $newStatus = $grantTrial ? 'trialing' : 'payment_due';
                    $history = $conn->prepare(
                        'INSERT INTO subscription_status_history (user_membership_id, old_status, new_status, reason, source)
                         VALUES (?, ?, ?, ?, ?)'
                    );
                    if ($history) {
                        $history->bind_param('issss', $membershipId, $oldStatusForHistory, $newStatus, $reason, $source);
                        $history->execute();
                        $history->close();
                    }
                }
                if ($grantTrial) {
                    vayuma_audit($conn, $userId, 'trial_granted', 'user_subscription', $membershipId,
                        $trialDays . '-day trial activated automatically.', 'auto_trial');
                } else {
                    vayuma_audit($conn, $userId, 'trial_state_repaired', 'user_subscription', $membershipId,
                        'Trial flag without recorded dates; status normalized to payment_due.', 'trial_state_repair');
                }
            } catch (Throwable $trialTrailError) {
                error_log('VAYUMA subscription trail skipped: ' . $trialTrailError->getMessage());
            }
        }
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
    // Staff and exempt accounts always have access — check before any
    // deadline evaluation so NULL expires_at never blocks them.
    if (($subscription['is_exempt'] ?? false) || ($subscription['status'] ?? '') === 'free_account' || ($subscription['status'] ?? '') === 'negotiated_plan') {
        if (($subscription['status'] ?? '') === 'negotiated_plan') {
            return (int)($subscription['negotiated_approved'] ?? 0) === 1;
        }
        return true;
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
    if (!$subscription || ($subscription['is_exempt'] ?? false)) return true;
    if (($subscription['plan_type'] ?? '') !== 'paid' || empty($subscription['dashboard_free_until_utc'])) return false;
    $deadline = $subscription['dashboard_free_until_utc'] . ' UTC';
    $ts = strtotime($deadline);
    return $ts !== false && $ts > time();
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

function paystack_subscription_plan_code($conn, string $role): ?string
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
