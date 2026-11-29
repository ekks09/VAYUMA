<?php
/**
 * VAYUMA — Subscription commercial domain (Step 3).
 * Central, authoritative helpers used by the subscription engine, admin tools,
 * payment callbacks and the lifecycle processor. This library EXTENDS
 * lib/subscription_lib.php; it does not create a second state machine.
 *
 * Monetary rule: plan prices are DECIMAL(12,2) KES. Providers that need minor
 * units (Paystack pesewas) receive integer minor units via
 * vayuma_minor_units(); floating-point arithmetic is never used for totals.
 */

/** Convert a decimal KES amount to integer minor units (pesewas, ×100). */
function vayuma_minor_units($amount): int {
    if (!is_numeric($amount)) throw new InvalidArgumentException('Amount must be numeric.');
    $amount = (float)$amount;
    if ($amount < 0) throw new InvalidArgumentException('Amount cannot be negative.');
    return (int)round($amount * 100);
}

/** Convert integer minor units back to a 2-decimal string. */
function vayuma_minor_to_decimal(int $minor): string {
    $sign = $minor < 0 ? '-' : '';
    $abs = abs($minor);
    return $sign . intdiv($abs, 100) . '.' . str_pad((string)($abs % 100), 2, '0', STR_PAD_LEFT);
}

/** Append an entry to the subscription audit log. Best-effort: auditing must
 * never break the underlying commercial operation. */
function vayuma_audit($conn, ?int $actorId, string $action, string $subjectType, ?int $subjectId, string $details = '', string $source = 'admin'): void {
    try {
        $stmt = $conn->prepare('INSERT INTO subscription_audit_log (actor_user_id, action, subject_type, subject_id, details, source) VALUES (?,?,?,?,?,?)');
        if (!$stmt) return;
        $actor = $actorId !== null && $actorId > 0 ? $actorId : null;
        $sid = $subjectId !== null && $subjectId > 0 ? $subjectId : null;
        $stmt->bind_param('ississ', $actor, $action, $subjectType, $sid, $details, $source);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('VAYUMA subscription audit skipped.');
    }
}

/** Record a plan price change. Old/new amounts preserved verbatim; history is
 * never rewritten. */
function vayuma_price_history_record($conn, int $planId, $oldAmount, $newAmount, string $currency, string $billingInterval, ?int $actorId, string $reason = ''): void {
    $stmt = $conn->prepare('INSERT INTO subscription_plan_price_history (plan_id, old_amount, new_amount, currency, billing_interval, changed_by, reason) VALUES (?,?,?,?,?,?,?)');
    if (!$stmt) throw new RuntimeException('Price history unavailable');
    $old = $oldAmount !== null ? (float)$oldAmount : null;
    $new = $newAmount !== null ? (float)$newAmount : null;
    $actor = $actorId !== null && $actorId > 0 ? $actorId : null;
    $stmt->bind_param('iddssis', $planId, $old, $new, $currency, $billingInterval, $actor, $reason);
    if (!$stmt->execute()) throw new RuntimeException('Price history failed');
    $stmt->close();
}

/**
 * Trial eligibility — PAID category accounts only (approved business rule).
 * Pure function: usable without a database connection in tests.
 *   - The account's plan must be type 'paid'.
 *   - The plan must have trial_days > 0 (admin-configurable; default 30).
 *   - The account must not have used a trial before (flag survives role changes).
 *   - The account must not hold an active paid period right now.
 */
function vayuma_trial_claimable(?array $subscription): bool {
    if (!$subscription) return false;
    if (($subscription['plan_type'] ?? '') !== 'paid') return false;
    if ((int)($subscription['trial_days'] ?? 0) <= 0) return false;
    if (!empty($subscription['has_used_trial'])) return false;
    if (!empty($subscription['expires_at']) && strtotime((string)$subscription['expires_at']) > time()) return false;
    if (($subscription['status'] ?? '') === 'trialing') return false;
    return true;
}

/** Trial length for a plan row (paid plans only; others never offer trials). */
function vayuma_trial_days_for_plan(?array $plan): int {
    if (!$plan || ($plan['plan_type'] ?? '') !== 'paid') return 0;
    $days = (int)($plan['trial_days'] ?? 0);
    return $days > 0 ? min($days, 90) : 0;
}

/**
 * Lifecycle processor — expires memberships whose deadline has passed.
 * Independent of user visits: run from cron (cron/subscription_tick.php) or the
 * admin endpoint. Idempotent: each guarded UPDATE only matches a row still in
 * the observed state, so repeated runs never double-apply or overwrite renewals.
 * Returns [expired => n, checked => n].
 */
function vayuma_subscription_tick($conn, int $limit = 200): array {
    $limit = max(1, min(1000, $limit));
    $expired = 0; $checked = 0;
    // Candidates: live states whose deadline has passed. One bulk read, then
    // per-row guarded transitions (cheap: only due rows are touched).
    $stmt = $conn->prepare(
        "SELECT id, status FROM user_subscriptions
         WHERE (status='active' AND expires_at IS NOT NULL AND expires_at<=NOW())
            OR (status='trialing' AND trial_ends_at IS NOT NULL AND trial_ends_at<=NOW())
         ORDER BY id ASC LIMIT " . $limit
    );
    if (!$stmt) throw new RuntimeException('Subscription tick unavailable');
    $stmt->execute();
    $res = $stmt->get_result();
    $candidates = [];
    while ($row = $res->fetch_assoc()) $candidates[] = $row;
    $stmt->close();
    $checked = count($candidates);

    foreach ($candidates as $candidate) {
        $id = (int)$candidate['id'];
        $observed = (string)$candidate['status'];
        $wasTrial = $observed === 'trialing';
        if (!$conn->begin_transaction()) throw new RuntimeException('Subscription tick transaction failed');
        try {
            $lock = $conn->prepare('SELECT id, status FROM user_subscriptions WHERE id=? FOR UPDATE');
            if (!$lock) throw new RuntimeException('Subscription tick lock unavailable');
            $lock->bind_param('i', $id);
            $lock->execute();
            $current = $lock->get_result()->fetch_assoc();
            $lock->close();
            if (!$current || $current['status'] !== $observed) {
                // Renewed or already transitioned — nothing to do (idempotent).
                $conn->commit();
                continue;
            }
            // Guarded write: only still-in-state rows are expired.
            $update = $conn->prepare("UPDATE user_subscriptions SET status='expired', updated_at=NOW() WHERE id=? AND status=?");
            if (!$update) throw new RuntimeException('Subscription tick update unavailable');
            $update->bind_param('is', $id, $observed);
            if (!$update->execute() || $update->affected_rows !== 1) throw new RuntimeException('Subscription tick transition failed');
            $update->close();
            $reason = $wasTrial ? 'Trial period ended.' : 'Subscription period ended.';
            $history = $conn->prepare("INSERT INTO subscription_status_history (user_membership_id, old_status, new_status, reason, source) VALUES (?, ?, 'expired', ?, 'lifecycle_tick')");
            if (!$history) throw new RuntimeException('Subscription tick history unavailable');
            $history->bind_param('iss', $id, $observed, $reason);
            if (!$history->execute()) throw new RuntimeException('Subscription tick history failed');
            $history->close();
            vayuma_audit($conn, null, 'subscription_expired', 'user_subscription', $id, $reason, 'lifecycle_tick');
            if (!$conn->commit()) throw new RuntimeException('Subscription tick commit failed');
            $expired++;
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('VAYUMA subscription tick row skipped.');
        }
    }
    return ['expired' => $expired, 'checked' => $checked];
}

/** Replay guard for provider callbacks/webhooks. Returns true when the caller
 * should process this event: either it is the first delivery, or an earlier
 * delivery failed before completion (processed=0) and may safely retry.
 * Returns false only when the event was already fully processed (processed=1)
 * — a duplicate or replay that must not re-fulfil. */
function vayuma_provider_event_begin($conn, string $provider, string $eventKey, ?string $reference, ?int $paymentId, ?string $payload): bool {
    if ($provider === '' || $eventKey === '') return false;
    $stmt = $conn->prepare('INSERT IGNORE INTO subscription_provider_events (provider, event_key, reference, payment_id, payload) VALUES (?,?,?,?,?)');
    if (!$stmt) return false;
    $ref = $reference !== null ? mb_substr($reference, 0, 150) : null;
    $pay = $paymentId !== null && $paymentId > 0 ? $paymentId : null;
    $data = $payload !== null ? mb_substr($payload, 0, 60000) : null;
    $stmt->bind_param('sssiss', $provider, $eventKey, $ref, $pay, $data);
    $stmt->execute();
    $inserted = $stmt->affected_rows === 1;
    $stmt->close();
    if ($inserted) return true;
    // Row already exists: allow a retry only if it never completed.
    $check = $conn->prepare('SELECT processed FROM subscription_provider_events WHERE provider=? AND event_key=? LIMIT 1');
    if (!$check) return false;
    $check->bind_param('ss', $provider, $eventKey);
    $check->execute();
    $row = $check->get_result()->fetch_assoc();
    $check->close();
    return $row !== null && (int)$row['processed'] !== 1;
}

/** Mark a recorded provider event as processed. */
function vayuma_provider_event_complete($conn, string $provider, string $eventKey): void {
    $stmt = $conn->prepare('UPDATE subscription_provider_events SET processed=1, processed_at=NOW() WHERE provider=? AND event_key=?');
    if (!$stmt) return;
    $stmt->bind_param('ss', $provider, $eventKey);
    $stmt->execute();
    $stmt->close();
}

/** Record an approved negotiated agreement (custom commercial terms). */
function vayuma_negotiated_agreement_record($conn, int $subscriptionId, int $userId, $amount, string $currency, string $billingInterval, ?string $startsAt, ?string $endsAt, string $entitlementsNote, int $approverId): int {
    $stmt = $conn->prepare(
        'INSERT INTO subscription_negotiated_agreements (subscription_id, user_id, amount, currency, billing_interval, starts_at, ends_at, entitlements_note, status, approved_by, approved_at)
         VALUES (?,?,?,?,?,?,?,?, "active", ?, NOW())'
    );
    if (!$stmt) throw new RuntimeException('Agreement record unavailable');
    $amt = $amount !== null && $amount !== '' ? (float)$amount : null;
    $approver = $approverId > 0 ? $approverId : null;
    $stmt->bind_param('iidssssi', $subscriptionId, $userId, $amt, $currency, $billingInterval, $startsAt, $endsAt, $entitlementsNote, $approver);
    if (!$stmt->execute()) throw new RuntimeException('Agreement record failed');
    $id = (int)$conn->insert_id;
    $stmt->close();
    return $id;
}

/** Suspend a membership (admin action). Suspended access is always denied and
 * every suspension is audited with a reason. */
function vayuma_subscription_suspend($conn, int $membershipId, int $actorId, string $reason): bool {
    if ($membershipId < 1) return false;
    if (!$conn->begin_transaction()) return false;
    try {
        $lock = $conn->prepare('SELECT id, status FROM user_subscriptions WHERE id=? FOR UPDATE');
        if (!$lock) throw new RuntimeException('Lookup unavailable');
        $lock->bind_param('i', $membershipId);
        $lock->execute();
        $current = $lock->get_result()->fetch_assoc();
        $lock->close();
        if (!$current || in_array($current['status'], ['suspended'], true)) { $conn->commit(); return false; }
        $stmt = $conn->prepare("UPDATE user_subscriptions SET status='suspended', updated_at=NOW() WHERE id=?");
        if (!$stmt) throw new RuntimeException('Update unavailable');
        $stmt->bind_param('i', $membershipId);
        if (!$stmt->execute()) throw new RuntimeException('Suspend failed');
        $stmt->close();
        $history = $conn->prepare("INSERT INTO subscription_status_history (user_membership_id, old_status, new_status, reason, source) VALUES (?, ?, 'suspended', ?, 'admin')");
        if (!$history) throw new RuntimeException('History unavailable');
        $reasonText = $reason !== '' ? mb_substr($reason, 0, 255) : 'Suspended by administrator.';
        $history->bind_param('iss', $membershipId, $current['status'], $reasonText);
        if (!$history->execute()) throw new RuntimeException('History failed');
        $history->close();
        vayuma_audit($conn, $actorId, 'subscription_suspended', 'user_subscription', $membershipId, $reasonText, 'admin');
        if (!$conn->commit()) throw new RuntimeException('Commit failed');
        return true;
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('VAYUMA suspension unavailable.');
        return false;
    }
}

/** Restore a suspended membership to payment_due (the farmer then renews or an
 * administrator activates explicitly). Audited. */
function vayuma_subscription_restore($conn, int $membershipId, int $actorId, string $reason = ''): bool {
    if ($membershipId < 1) return false;
    if (!$conn->begin_transaction()) return false;
    try {
        $lock = $conn->prepare('SELECT id, status FROM user_subscriptions WHERE id=? FOR UPDATE');
        if (!$lock) throw new RuntimeException('Lookup unavailable');
        $lock->bind_param('i', $membershipId);
        $lock->execute();
        $current = $lock->get_result()->fetch_assoc();
        $lock->close();
        if (!$current || $current['status'] !== 'suspended') { $conn->commit(); return false; }
        $stmt = $conn->prepare("UPDATE user_subscriptions SET status='payment_due', updated_at=NOW() WHERE id=?");
        if (!$stmt) throw new RuntimeException('Update unavailable');
        $stmt->bind_param('i', $membershipId);
        if (!$stmt->execute()) throw new RuntimeException('Restore failed');
        $stmt->close();
        $history = $conn->prepare("INSERT INTO subscription_status_history (user_membership_id, old_status, new_status, reason, source) VALUES (?, 'suspended', 'payment_due', ?, 'admin')");
        if (!$history) throw new RuntimeException('History unavailable');
        $reasonText = $reason !== '' ? mb_substr($reason, 0, 255) : 'Suspension lifted by administrator.';
        $history->bind_param('is', $membershipId, $reasonText);
        if (!$history->execute()) throw new RuntimeException('History failed');
        $history->close();
        vayuma_audit($conn, $actorId, 'subscription_restored', 'user_subscription', $membershipId, $reasonText, 'admin');
        if (!$conn->commit()) throw new RuntimeException('Commit failed');
        return true;
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('VAYUMA restore unavailable.');
        return false;
    }
}

/**
 * Entitlement resolution for a plan/role/feature.
 * Default-allow: when NO rule rows exist for the plan or role, the feature
 * stays allowed — rules can only narrow access, never silently broaden it.
 * Role rules take precedence over plan rules for the same feature.
 */
function vayuma_feature_entitled($conn, ?int $planId, string $role, string $featureKey): bool {
    static $cache = [];
    $key = ($planId ?? 0) . '|' . strtolower($role) . '|' . strtolower($featureKey);
    if (isset($cache[$key])) return $cache[$key];
    $allowed = true;
    try {
        $stmt = $conn->prepare(
            'SELECT plan_id, role_key, allowed FROM subscription_entitlement_rules
             WHERE feature_key=? AND (plan_id <=> ? OR role_key=?) ORDER BY role_key DESC LIMIT 5'
        );
        if ($stmt) {
            $pid = $planId !== null && $planId > 0 ? $planId : null;
            $r = strtolower(trim($role));
            $stmt->bind_param('sis', $featureKey, $pid, $r);
            $stmt->execute();
            $res = $stmt->get_result();
            $planAllowed = null; $roleAllowed = null;
            while ($row = $res->fetch_assoc()) {
                if ($row['role_key'] !== null && $roleAllowed === null) $roleAllowed = (int)$row['allowed'] === 1;
                if ($row['plan_id'] !== null && $planAllowed === null) $planAllowed = (int)$row['allowed'] === 1;
            }
            $stmt->close();
            if ($roleAllowed !== null) $allowed = $roleAllowed;
            elseif ($planAllowed !== null) $allowed = $planAllowed;
        }
    } catch (Throwable $e) {
        error_log('VAYUMA entitlement lookup unavailable.');
        $allowed = true; // fail-open to preserve current behaviour on infra error
    }
    $cache[$key] = $allowed;
    return $allowed;
}
