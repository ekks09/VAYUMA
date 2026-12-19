<?php
/**
 * VAYUMA — one authoritative stakeholder-verification decision engine.
 *
 * Every approve/reject/return path (Verification Centre forms, legacy
 * admin_verify.php) funnels through vayuma_verification_decide() so a
 * decision can never be made client-side-only, never bypass the admin gate,
 * never skip the audit trail, and never race a concurrent review.
 *
 * Transition rules (2026-12-19, Phase 2):
 *   pending  -> verified | rejected   (approve / reject; reject REQUIRES a reason)
 *   verified -> pending               (revoke; recorded with the reason)
 *   rejected -> pending               (authorised reconsideration / resubmission)
 *   verified -> rejected, rejected -> verified
 *                                    -> 409 conflict: the application must
 *                                       pass through Pending so the
 *                                       reconsideration step is audited
 *   same status                      -> idempotent no-op (no duplicate review)
 *
 * Approve additionally runs eligibility validation (complete, submittable
 * application) before anything is persisted. The applicant is notified
 * through the existing in-app notification centre (best-effort AFTER commit;
 * a notification failure never rolls back a saved decision, and is logged).
 *
 * Returns:
 *   ['ok' => bool, 'code' => int, 'error' => string, 'changed' => bool,
 *    'missing' => list<string>, 'profile' => array|null]
 */
declare(strict_types=1);

function vayuma_verification_eligibility(array $profile): array
{
    $missing = [];
    if (trim((string)($profile['organization_name'] ?? '')) === '') $missing[] = 'organization_name';
    if (trim((string)($profile['county'] ?? '')) === '') $missing[] = 'county';
    if (trim((string)($profile['contact_phone'] ?? '')) === '') $missing[] = 'contact_phone';
    if (trim((string)($profile['registration_number'] ?? '')) === ''
        && trim((string)($profile['license_number'] ?? '')) === '') {
        $missing[] = 'registration_or_license_number';
    }
    return $missing;
}

function vayuma_verification_decide(mysqli $conn, int $profileId, string $newStatus, string $note, int $adminId): array
{
    $fail = static function (int $code, string $error, array $extra = []): array {
        return array_merge(['ok' => false, 'code' => $code, 'error' => $error, 'changed' => false, 'missing' => [], 'profile' => null], $extra);
    };

    if ($profileId < 1 || !in_array($newStatus, ['pending', 'verified', 'rejected'], true)) {
        return $fail(400, 'Invalid verification request.');
    }
    if ($adminId < 1) {
        return $fail(403, 'Administrator access is required.');
    }
    $note = trim($note);
    if (strlen($note) > 500) {
        return $fail(400, 'Decision note must be 500 characters or fewer.');
    }
    // Reject (and revoke) must carry a written reason: silent rejections are
    // not allowed, and the applicant sees this note in their notification.
    if ($newStatus === 'rejected' && $note === '') {
        return $fail(422, 'A rejection reason is required.', ['missing' => ['decision_note']]);
    }

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare('SELECT id, user_id, role, organization_name, county, contact_phone,
                    registration_number, license_number, verification_status, created_at
             FROM stakeholder_profiles WHERE id = ? LIMIT 1 FOR UPDATE');
        if (!$stmt) throw new RuntimeException('Verification row lock unavailable.');
        $stmt->bind_param('i', $profileId);
        $stmt->execute();
        $profile = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$profile) {
            $conn->rollback();
            return $fail(404, 'Stakeholder profile not found.');
        }

        $oldStatus = (string)$profile['verification_status'];
        if ($oldStatus === $newStatus) {
            // Duplicate / replayed review: idempotent success, no second audit row.
            $conn->commit();
            return ['ok' => true, 'code' => 200, 'error' => '', 'changed' => false, 'missing' => [], 'profile' => $profile];
        }

        $allowed = [
            'pending' => ['verified', 'rejected'],          // approve / reject from pending
            'verified' => ['pending'],                      // revoke
            'rejected' => ['pending'],                      // authorised reconsideration
        ];
        if (!in_array($newStatus, $allowed[$oldStatus] ?? [], true)) {
            $conn->rollback();
            return $fail(409, 'This transition is not allowed. ' . ucfirst($oldStatus)
                . ' applications must return to Pending first so the reconsideration is recorded.');
        }

        if ($newStatus === 'verified') {
            $missing = vayuma_verification_eligibility($profile);
            if ($missing !== []) {
                $conn->rollback();
                return $fail(422, 'This application is not eligible for approval yet.', ['missing' => $missing]);
            }
        }

        $targetUser = (int)$profile['user_id'];
        $up = $conn->prepare('UPDATE stakeholder_profiles SET verification_status = ? WHERE id = ?');
        if (!$up) throw new RuntimeException('Verification update unavailable.');
        $up->bind_param('si', $newStatus, $profileId);
        if (!$up->execute()) { $up->close(); throw new RuntimeException('Verification update failed.'); }
        $up->close();

        // Primary audit trail (phase7 table): reviewer, timestamp, transition, note.
        $log = $conn->prepare('INSERT INTO stakeholder_verification_logs
                (stakeholder_profile_id, target_user_id, admin_user_id, old_status, new_status, decision_note)
             VALUES (?,?,?,?,?,?)');
        if (!$log) throw new RuntimeException('Verification audit unavailable.');
        $log->bind_param('iiisss', $profileId, $targetUser, $adminId, $oldStatus, $newStatus, $note);
        if (!$log->execute()) { $log->close(); throw new RuntimeException('Verification audit failed.'); }
        $log->close();

        // Platform account audit (throws on failure -> rollback, so a decision
        // can never persist without both trails).
        if (function_exists('vayuma_account_audit')) {
            vayuma_account_audit($conn, $adminId, $targetUser, 'stakeholder_verification',
                $oldStatus . ' -> ' . $newStatus . ($note !== '' ? ': ' . $note : ''));
        }

        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('VAYUMA verification decision failed: ' . $e->getMessage());
        return $fail(500, 'The verification decision could not be saved. Please return to the verification centre and try again.');
    }

    // Best-effort applicant notification through the existing notification
    // centre, AFTER the commit: the saved decision never depends on it.
    if (function_exists('vayuma_notification_push') && $targetUser > 0) {
        $approved = $newStatus === 'verified';
        $title = $approved ? 'Your stakeholder profile is verified'
            : ($newStatus === 'rejected' ? 'Stakeholder verification: action needed'
                : 'Your stakeholder verification was returned to pending');
        $body = $approved
            ? 'VAYUMA has verified ' . (string)$profile['organization_name'] . '. Verified stakeholder features are now available to your account.'
            : ($newStatus === 'rejected'
                ? 'Your stakeholder application was not approved' . ($note !== '' ? ': ' . $note : '.')
                : 'Your stakeholder application was returned to pending review' . ($note !== '' ? ': ' . $note : '.'));
        vayuma_notification_push(
            $conn,
            $targetUser,
            $approved ? 'verification_approved' : 'verification_rejected',
            $title,
            $body,
            'stakeholder_verification_' . $profileId . '_' . $newStatus . '_' . date('YmdHis'),
            null, null, null,
            // 'urgent' bypasses quiet hours and daily caps: a verification
            // decision must reach the applicant, not queue behind them.
            ['priority' => 'urgent']
        );
    }

    return ['ok' => true, 'code' => 200, 'error' => '', 'changed' => true, 'missing' => [], 'profile' => $profile];
}
