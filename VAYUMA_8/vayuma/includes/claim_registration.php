<?php
/**
 * VAYUMA — Claimed-account registration helpers (staff-onboarded accounts).
 *
 * Staff-onboarded records are claimed by matching the exact normalized phone
 * and National ID entered by the farmer against the staff intake record. No
 * directory search or profile details are exposed before both match. The
 * verified member then registers an email and password on register.php.
 *
 * Session contract (server-side only, never in a URL):
 *   $_SESSION['claim_pending']    = ['record_id' => int, 'created_at' => ts, 'verified_at' => ts]
 *       Set by claim_account.php after the exact phone + National ID match.
 *       Consumed by register.php / auth/register_process.php / verify_otp.php.
 *   $_SESSION['claim_register']   = ['record_id' => int, 'email' => string,
 *                                    'password_hash' => string, 'created_at' => ts]
 *       Set by auth/register_process.php once the email OTP has been sent.
 *       Consumed by verify_otp.php to create the account after the OTP matches.
 *   $_SESSION['otp_pending_email'] / $_SESSION['otp_purpose'] = 'registration'
 *       Shared with the password-recovery OTP flow (includes/otp.php).
 */

const VAYUMA_CLAIM_SESSION_TTL = 1800; // 30 minutes after code verification

/** Only farmer records may be claimed through the public phone + National ID form. */
function vayuma_claim_role_eligible(string $role): bool
{
    // Claim Account is for staff-onboarded farmers only. Staff/admin and all
    // other stakeholder profiles require their authorized onboarding path.
    return strtolower(trim($role)) === 'farmer';
}

function vayuma_claim_event($conn, int $recordId, ?int $actorId, string $action): void
{
    try {
        $stmt = $conn->prepare('INSERT INTO onboarding_record_events (record_id,actor_user_id,action,detail) VALUES (?,?,?,?)');
        if (!$stmt) return;
        $detail = null;
        $stmt->bind_param('iiss', $recordId, $actorId, $action, $detail);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) { error_log('VAYUMA claim event log skipped.'); }
}

/** Minimal verified record, or null when the one-time session is stale/revoked. */
function vayuma_claim_pending_record($conn): ?array
{
    $pending = $_SESSION['claim_pending'] ?? null;
    if (!is_array($pending) || !isset($pending['record_id'], $pending['created_at'], $pending['verified_at'])) return null;
    $recordId = (int)$pending['record_id'];
    if ($recordId < 1 || (time() - (int)$pending['created_at']) > VAYUMA_CLAIM_SESSION_TTL) {
        unset($_SESSION['claim_pending']);
        return null;
    }
    $stmt = $conn->prepare('SELECT id, phone_identity, stakeholder_role, claimed_by_user_id FROM onboarding_records WHERE id=? LIMIT 1');
    if (!$stmt) throw new RuntimeException('Claim lookup unavailable');
    $stmt->bind_param('i', $recordId);
    if (!$stmt->execute()) throw new RuntimeException('Claim lookup unavailable');
    $record = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$record || $record['claimed_by_user_id'] !== null || !vayuma_claim_role_eligible((string)$record['stakeholder_role'])) {
        unset($_SESSION['claim_pending']);
        return null;
    }
    return $record;
}

/** Start the short-lived claim after exact phone + National ID verification. */
function vayuma_claim_pending_start(int $recordId): void
{
    session_regenerate_id(true);
    $_SESSION['claim_pending'] = ['record_id' => $recordId, 'created_at' => time(), 'verified_at' => time()];
    unset($_SESSION['claim_register']);
}

/**
 * Create the account for a verified + OTP-confirmed claim and link the staff
 * record. One transaction: the record is locked, re-checked as unclaimed, the
 * identity re-checked against users, then the account is inserted and the
 * record marked claimed. Returns the new user id.
 */
function vayuma_claim_registration_complete($conn, array $register): int
{
    $recordId = (int)($register['record_id'] ?? 0);
    $email = strtolower(trim((string)($register['email'] ?? '')));
    $hash = (string)($register['password_hash'] ?? '');
    $verifiedClaim = $_SESSION['claim_pending'] ?? null;
    if (!is_array($verifiedClaim) || (int)($verifiedClaim['record_id'] ?? 0) !== $recordId || empty($verifiedClaim['verified_at'])) throw new DomainException('Claim verification expired. Start again.');
    if ($recordId < 1 || $email === '' || $hash === '') throw new DomainException('Registration session expired. Start again.');
    if ((time() - (int)($register['created_at'] ?? 0)) > VAYUMA_CLAIM_SESSION_TTL || (time() - (int)($verifiedClaim['created_at'] ?? 0)) > VAYUMA_CLAIM_SESSION_TTL) throw new DomainException('Registration session expired. Start again.');
    if (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new DomainException('Enter a valid email address.');

    require_once __DIR__ . '/onboarding_lock.php';
    require_once __DIR__ . '/login_identity.php';

    if (!$conn->begin_transaction()) throw new RuntimeException('Claim unavailable');
    $inTransaction = true;
    try {
        $stmt = $conn->prepare('SELECT id, full_name, phone_identity, stakeholder_role, claimed_by_user_id FROM onboarding_records WHERE id=? LIMIT 1 FOR UPDATE');
        if (!$stmt) throw new RuntimeException('Claim lookup unavailable');
        $stmt->bind_param('i', $recordId);
        if (!$stmt->execute()) throw new RuntimeException('Claim lookup unavailable');
        $record = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$record || $record['claimed_by_user_id'] !== null || !vayuma_claim_role_eligible((string)($record['stakeholder_role'] ?? ''))) throw new DomainException('Unable to complete the claim. Sign in or contact authorized staff.');

        $phone = (string)$record['phone_identity'];
        vayuma_onboarding_lock_phone($conn, $phone);
        [$phone1, $phone2, $phone3] = vayuma_login_phone_variants($phone);
        $stmt = $conn->prepare("SELECT id FROM users WHERE phone_identity=? OR REPLACE(phone_identity, '.', '') IN (?, ?, ?) OR email_identity=? LIMIT 1 FOR UPDATE");
        if (!$stmt) throw new RuntimeException('Account check unavailable');
        $stmt->bind_param('sssss', $phone, $phone1, $phone2, $phone3, $email);
        if (!$stmt->execute()) throw new RuntimeException('Account check unavailable');
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($existing) throw new DomainException('Unable to complete the claim. Sign in or contact authorized staff.');

        // The role column always receives the staff-recorded stakeholder role.
        $role = strtolower(trim((string)$record['stakeholder_role']));
        if ($role === '') $role = 'farmer';
        $name = (string)$record['full_name'];
        $stmt = $conn->prepare('INSERT INTO users (full_name,phone,email,password,role) VALUES (?,?,?,?,?)');
        if (!$stmt) throw new RuntimeException('Account creation unavailable');
        $stmt->bind_param('sssss', $name, $phone, $email, $hash, $role);
        if (!$stmt->execute()) throw new RuntimeException('Account creation failed');
        $userId = (int)$stmt->insert_id;
        $stmt->close();
        if ($userId < 1) throw new RuntimeException('Account creation failed');

        $stmt = $conn->prepare('UPDATE onboarding_records SET claimed_by_user_id=?, claimed_at=UTC_TIMESTAMP(), claim_attempts=0 WHERE id=? AND claimed_by_user_id IS NULL');
        if (!$stmt) throw new RuntimeException('Claim update unavailable');
        $stmt->bind_param('ii', $userId, $recordId);
        if (!$stmt->execute() || $stmt->affected_rows !== 1) throw new RuntimeException('Claim update failed');
        $stmt->close();
        if (!$conn->commit()) throw new RuntimeException('Claim commit failed');
        $inTransaction = false;
        vayuma_claim_event($conn, $recordId, $userId, 'claimed');

        // Measurement and AI events are best-effort: the account already
        // exists, so a failure here must never turn the claim into an error.
        $publishedUserId = (int)$userId;
        try {
            require_once __DIR__ . '/../lib/funnel_measurement.php';
            vayuma_funnel_measure($conn, 'signup_complete');
            require_once __DIR__ . '/../lib/ai/events.php';
            vayuma_ai_event_publish($conn, 'account_registered', $publishedUserId, 'user', $publishedUserId, []);
        } catch (Throwable $publishError) {
            error_log('VAYUMA account registration follow-up skipped.');
        }
        return $userId;
    } catch (Throwable $e) {
        if ($inTransaction) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
        throw $e;
    }
}
