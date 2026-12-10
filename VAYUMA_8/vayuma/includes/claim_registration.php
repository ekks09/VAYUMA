<?php
/**
 * VAYUMA — Claimed-account registration helpers (staff-onboarded accounts).
 *
 * Accounts are created ONLY from a staff onboarding record. The member first
 * proves the record is theirs (National ID + phone on claim_account.php), then
 * registers the email + password they will sign in with (register.php /
 * auth/register_process.php), verified by an email OTP (verify_otp.php).
 *
 * Session contract (server-side only, never in a URL):
 *   $_SESSION['claim_pending']    = ['record_id' => int, 'created_at' => ts]
 *       Set by claim_account.php after the National ID + phone match.
 *       Consumed by register.php / auth/register_process.php / verify_otp.php.
 *   $_SESSION['claim_register']   = ['record_id' => int, 'email' => string,
 *                                    'password_hash' => string, 'created_at' => ts]
 *       Set by auth/register_process.php once the email OTP has been sent.
 *       Consumed by verify_otp.php to create the account after the OTP matches.
 *   $_SESSION['otp_pending_email'] / $_SESSION['otp_purpose'] = 'registration'
 *       Shared with the password-recovery OTP flow (includes/otp.php).
 */

const VAYUMA_CLAIM_SESSION_TTL = 1800; // 30 minutes per step

/** The pending claim record, or null when missing, stale or already claimed. */
function vayuma_claim_pending_record($conn): ?array
{
    $pending = $_SESSION['claim_pending'] ?? null;
    if (!is_array($pending) || !isset($pending['record_id'], $pending['created_at'])) return null;
    $recordId = (int)$pending['record_id'];
    if ($recordId < 1 || (time() - (int)$pending['created_at']) > VAYUMA_CLAIM_SESSION_TTL) {
        unset($_SESSION['claim_pending']);
        return null;
    }
    $stmt = $conn->prepare('SELECT id, full_name, phone_identity, stakeholder_role, claimed_by_user_id FROM onboarding_records WHERE id=? LIMIT 1');
    if (!$stmt) throw new RuntimeException('Claim lookup unavailable');
    $stmt->bind_param('i', $recordId);
    if (!$stmt->execute()) throw new RuntimeException('Claim lookup unavailable');
    $record = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$record || $record['claimed_by_user_id'] !== null) {
        unset($_SESSION['claim_pending']);
        return null;
    }
    return $record;
}

/** Start the pending claim after the National ID + phone matched a record. */
function vayuma_claim_pending_start(int $recordId): void
{
    session_regenerate_id(true);
    $_SESSION['claim_pending'] = ['record_id' => $recordId, 'created_at' => time()];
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
    if ($recordId < 1 || $email === '' || $hash === '') throw new DomainException('Registration session expired. Start again.');
    if ((time() - (int)($register['created_at'] ?? 0)) > VAYUMA_CLAIM_SESSION_TTL) throw new DomainException('Registration session expired. Start again.');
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
        if (!$record || $record['claimed_by_user_id'] !== null) throw new DomainException('This record was already claimed. Sign in or contact staff.');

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

        $stmt = $conn->prepare('UPDATE onboarding_records SET claimed_by_user_id=?, claimed_at=UTC_TIMESTAMP(), claim_attempts=0, claim_code_hash=NULL, claim_expires_at=NULL WHERE id=? AND claimed_by_user_id IS NULL');
        if (!$stmt) throw new RuntimeException('Claim update unavailable');
        $stmt->bind_param('ii', $userId, $recordId);
        if (!$stmt->execute() || $stmt->affected_rows !== 1) throw new RuntimeException('Claim update failed');
        $stmt->close();
        if (!$conn->commit()) throw new RuntimeException('Claim commit failed');
        $inTransaction = false;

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
