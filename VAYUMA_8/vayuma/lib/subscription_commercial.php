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
 *   - Every paid plan receives one fixed 61-day trial.
 *   - The account must not have used a trial before (flag survives role changes).
 *   - The account must not hold an active paid period right now.
 */
function vayuma_trial_claimable(?array $subscription): bool {
    if (!$subscription) return false;
    // Without a `plan_type` column, a plan is "paid" when monthly_price > 0.
    // Free plans ($0) and negotiated plans never offer trials.
    if ((float)($subscription['monthly_price'] ?? 0) <= 0) return false;
    if (!empty($subscription['has_used_trial'])) return false;
    if (!empty($subscription['expires_at']) && strtotime((string)$subscription['expires_at']) > time()) return false;
    if (($subscription['status'] ?? '') === 'trialing') return false;
    return true;
}

/** The fixed free-plan length every paid account receives once: 61 free days
 *  (about two months) of VAYUMA. Free and negotiated plans never offer it. */
const VAYUMA_TRIAL_DAYS = 61;

/** Trial length for a plan row (paid plans only; others never offer trials).
 *
 * Without a `plan_type` column on subscription_plans in vayuma_db, a plan is
 * "paid" when it charges a monthly price (> 0).
 */
function vayuma_trial_days_for_plan(?array $plan): int {
    if (!$plan || (float)($plan['monthly_price'] ?? 0) <= 0) return 0;
    return VAYUMA_TRIAL_DAYS;
}

/**
 * Billing-engine reconciliation for the free-plan length: every account that
 * already claimed its free plan counts against the current standard (61 days)
 * from the moment it was claimed. Already-claimed accounts that can still sign
 * in get their counting days increased — trial_ends_at only ever moves forward,
 * never shrinks. When the extended period is still running, a membership that
 * expired only because the old, shorter trial ended is returned to 'trialing'.
 * Deactivated accounts (no sign-in) are never revived.
 *
 * Returns how many rows were extended. Idempotent and safe to run repeatedly
 * (cron tick, admin tick, or lazily for one signed-in member).
 */
function vayuma_trial_length_reconcile($conn, ?int $userId = null, int $limit = 500): int {
    $limit = max(1, min(5000, $limit));
    $extended = 0;
    $types = ''; $params = [];
    $where = 's.has_used_trial=1 AND s.trial_started_at IS NOT NULL
              AND (s.trial_ends_at IS NULL OR s.trial_ends_at < DATE_ADD(s.trial_started_at, INTERVAL ' . VAYUMA_TRIAL_DAYS . ' DAY))
              AND u.password NOT LIKE \'!vayuma-disabled:%\'
              AND u.is_staff = 0
              AND NOT EXISTS (
                  SELECT 1 FROM user_subscriptions s2
                  WHERE s2.user_id = u.id
                    AND s2.status IN (\'free_account\', \'negotiated_plan\')
              )';
    if ($userId !== null) { $where .= ' AND s.user_id=?'; $types = 'i'; $params[] = $userId; }
    $sql = 'SELECT s.id, s.status, s.expires_at FROM user_subscriptions s
            INNER JOIN users u ON u.id=s.user_id
            WHERE ' . $where . ' LIMIT ' . $limit;
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new RuntimeException('Trial reconciliation unavailable');
    if ($types !== '') $stmt->bind_param($types, ...$params);
    if (!$stmt->execute()) throw new RuntimeException('Trial reconciliation unavailable');
    $res = $stmt->get_result();
    $rows = [];
    while ($row = $res->fetch_assoc()) $rows[] = $row;
    $stmt->close();
    foreach ($rows as $row) {
        $id = (int)$row['id'];
        if (!$conn->begin_transaction()) throw new RuntimeException('Trial reconciliation transaction failed');
        try {
            $stmt = $conn->prepare('SELECT id, status, expires_at, has_used_trial, trial_started_at FROM user_subscriptions WHERE id=? LIMIT 1 FOR UPDATE');
            if (!$stmt) throw new RuntimeException('Trial reconciliation lock unavailable');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $current = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$current || (int)$current['has_used_trial'] !== 1 || $current['trial_started_at'] === null) {
                $conn->commit();
                continue;
            }
            // The trial deadline only moves forward to the current standard.
            $stmt = $conn->prepare("UPDATE user_subscriptions SET trial_ends_at=DATE_ADD(trial_started_at, INTERVAL " . VAYUMA_TRIAL_DAYS . " DAY), updated_at=NOW()
                                    WHERE id=? AND has_used_trial=1 AND trial_started_at IS NOT NULL
                                      AND (trial_ends_at IS NULL OR trial_ends_at < DATE_ADD(trial_started_at, INTERVAL " . VAYUMA_TRIAL_DAYS . " DAY))");
            if (!$stmt) throw new RuntimeException('Trial reconciliation update unavailable');
            $stmt->bind_param('i', $id);
            if (!$stmt->execute() || $stmt->affected_rows !== 1) {
                $stmt->close();
                $conn->commit();
                continue;
            }
            $stmt->close();
            $extended++;
            // A membership that expired only because the old trial ended comes
            // back to 'trialing' while the extended period is still running.
            if ($current['status'] === 'expired' && ($current['expires_at'] === null || $current['expires_at'] === '')) {
                $stmt = $conn->prepare("UPDATE user_subscriptions SET status='trialing', updated_at=NOW()
                                        WHERE id=? AND status='expired' AND (expires_at IS NULL OR expires_at='')
                                          AND trial_ends_at > UTC_TIMESTAMP()");
                if ($stmt) {
                    $stmt->bind_param('i', $id);
                    $stmt->execute();
                    if ($stmt->affected_rows === 1) {
                        // History is an audit trail; record it best-effort when
                        // the table exists so a partial schema never rolls back
                        // the extension itself.
                        try {
                            $history = $conn->prepare("INSERT INTO subscription_status_history (user_membership_id, old_status, new_status, reason, source) VALUES (?, 'expired', 'trialing', ?, 'trial_length_reconcile')");
                            if ($history) {
                                $reason = 'Free plan extended to ' . VAYUMA_TRIAL_DAYS . ' free days.';
                                $history->bind_param('is', $id, $reason);
                                $history->execute();
                                $history->close();
                            }
                        } catch (Throwable $historyError) {
                            error_log('VAYUMA trial reconciliation history skipped.');
                        }
                    }
                    $stmt->close();
                }
            }
            if (!$conn->commit()) throw new RuntimeException('Trial reconciliation commit failed');
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('VAYUMA trial reconciliation row skipped.');
        }
    }
    return $extended;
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
    // First raise every already-claimed free plan to the current 61-day
    // standard (best-effort), so the expiry pass below judges the new deadlines.
    try {
        vayuma_trial_length_reconcile($conn, null, $limit);
    } catch (Throwable $trialReconcileError) {
        error_log('VAYUMA trial length reconciliation skipped.');
    }
    // Candidates: live states whose deadline has passed. Exempt accounts
    // (is_staff=1 or free_account/negotiated_plan) are never expired by cron.
    // One bulk read, then per-row guarded transitions (cheap: only due rows are touched).
    $stmt = $conn->prepare(
        "SELECT s.id, s.status FROM user_subscriptions s
         INNER JOIN users u ON u.id = s.user_id
         WHERE u.is_staff = 0
           AND s.status NOT IN ('free_account', 'negotiated_plan', 'suspended')
           AND (
               (s.status='active' AND s.expires_at IS NOT NULL AND s.expires_at<=NOW())
               OR (s.status='trialing' AND s.trial_ends_at IS NOT NULL AND s.trial_ends_at<=NOW())
           )
         ORDER BY s.id ASC LIMIT " . $limit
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
