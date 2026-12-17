<?php
/**
 * VAYUMA — Claimed-account registration handler (staff-onboarded accounts).
 *
 * Standard Create Account accepts a user's name, phone and password; email is optional.
 * Claim registration is a separate mode gated by the short-lived verified
 * session created only after phone + National ID verification against the staff onboarding record.
 * Staff profile fields stay server-side; self-service duplicates of reserved
 * staff records are rejected with generic feedback.
 */

if (is_file(__DIR__ . '/../includes/auth_session_guard.php')) require_once __DIR__ . '/../includes/auth_session_guard.php';
session_start();

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/onboarding_policy.php';
require_once __DIR__ . '/../includes/login_identity.php';
require_once __DIR__ . '/../includes/identity_errors.php';
// Optional onboarding stack: loaded only when the deployment ships it. The
// self-service registration path below works without any of these modules.
if (is_file(__DIR__ . '/../includes/onboarding_config.php')) require_once __DIR__ . '/../includes/onboarding_config.php';
if (is_file(__DIR__ . '/../includes/claim_registration.php')) require_once __DIR__ . '/../includes/claim_registration.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../register.php');
    exit;
}

$registrationMode = is_string($_POST['registration_mode'] ?? null) ? $_POST['registration_mode'] : 'self';
$isClaimRegistration = $registrationMode === 'claim';
$fail = static function (string $message) use ($isClaimRegistration) {
    $_SESSION['register_error'] = $message;
    $_SESSION['register_error_flow'] = $isClaimRegistration ? 'claim' : 'self';
    header('Location: ../register.php' . ($isClaimRegistration ? '?flow=claim' : ''));
    exit;
};
if (!in_array($registrationMode, ['self', 'claim'], true)) $fail('Unable to create your account. Please try again.');
if (!vayuma_csrf_valid()) $fail('Your session expired. Refresh the form and try again.');

$password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
$confirm_password = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
$terms = is_string($_POST['terms'] ?? null) ? $_POST['terms'] : '';
if (!$isClaimRegistration) {
    // Email is deliberately not collected or verified. Keep phone uniqueness,
    // staff-record reservation checks, and password hashing as the account gate.
    $name = is_string($_POST['full_name'] ?? null) ? trim($_POST['full_name']) : '';
    $rawPhone = is_string($_POST['phone'] ?? null) ? $_POST['phone'] : '';
    if ($name === '' || $rawPhone === '' || $password === '' || $confirm_password === '') $fail('Please fill in all required fields.');
    $nameLength = preg_match_all('/./us', $name);
    if ($nameLength === false || $nameLength < 2 || $nameLength > 100) $fail('Enter your name (2–100 characters).');
    if (strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0")) $fail('Password must be between 8 and 72 bytes.');
    if ($password !== $confirm_password) $fail('Passwords do not match.');
    if ($terms !== 'accepted' && $terms !== 'yes') $fail('You must accept the Terms of Service and Privacy Policy.');
    [$phone1, $phone2, $phone3] = vayuma_login_phone_variants($rawPhone);
    $phone = (string)($phone1 ?? '');
    if ($phone === '') $fail('Please enter a valid Kenyan phone number.');
    // Keep the existing privacy-preserving signup throttle; only a keyed hash
    // of the caller IP is stored, and outages never make signup depend on email.
    try {
        $regIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $regIpHash = hash('sha256', 'reg:ip:' . $regIp);
        $stmt = $conn->prepare("INSERT INTO auth_rate_limits (scope,subject_hash,window_started_at,attempts) VALUES ('ip',?,UTC_TIMESTAMP(),1) ON DUPLICATE KEY UPDATE attempts=IF(window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR),1,attempts+1), window_started_at=IF(window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR),UTC_TIMESTAMP(),window_started_at)");
        if ($stmt) { $stmt->bind_param('s', $regIpHash); $stmt->execute(); $stmt->close(); }
        $stmt = $conn->prepare("SELECT attempts FROM auth_rate_limits WHERE scope='ip' AND subject_hash=? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param('s', $regIpHash); $stmt->execute();
            $ipRow = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if ($ipRow && (int)($ipRow['attempts'] ?? 0) > 5) $fail('Too many registration attempts. Please try again later.');
        }
    } catch (Throwable $e) {
        error_log('VAYUMA registration rate limit unavailable.');
    }
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    unset($password, $confirm_password);
    if (!is_string($passwordHash)) $fail('Unable to create your account. Please try again later.');
    $inTransaction = false;
    try {
        if (!$conn->begin_transaction()) throw new RuntimeException('Registration transaction unavailable');
        $inTransaction = true;
        if (is_file(__DIR__ . '/../includes/onboarding_lock.php')) {
            require_once __DIR__ . '/../includes/onboarding_lock.php';
            if (function_exists('vayuma_onboarding_lock_phone')
                && function_exists('vayuma_schema_has_table')
                && vayuma_schema_has_table($conn, 'onboarding_phone_locks')) {
                vayuma_onboarding_lock_phone($conn, $phone);
            }
        }
        $stmt = $conn->prepare("SELECT id FROM users WHERE phone_identity=? OR REPLACE(phone_identity, '.', '') IN (?, ?, ?) LIMIT 1 FOR UPDATE");
        if (!$stmt) throw new RuntimeException('Registration check unavailable');
        $stmt->bind_param('ssss', $phone, $phone1, $phone2, $phone3);
        if (!$stmt->execute()) throw new RuntimeException('Registration check unavailable');
        $existing = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($existing) throw new DomainException('We could not continue with those details. Use Claim Account with the phone number and National ID recorded by staff; otherwise try signing in or resetting your password.');
        if (function_exists('vayuma_schema_has_table') && vayuma_schema_has_table($conn, 'onboarding_records')) {
            $stmt = $conn->prepare('SELECT id FROM onboarding_records WHERE phone_identity=? LIMIT 1 FOR UPDATE');
            if (!$stmt) throw new RuntimeException('Registration reservation unavailable');
            $stmt->bind_param('s', $phone);
            if (!$stmt->execute()) throw new RuntimeException('Registration reservation unavailable');
            $reserved = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if ($reserved) throw new DomainException('We could not continue with those details. Use Claim Account with the phone number and National ID recorded by staff; otherwise try signing in or resetting your password.');
        }
        // users.email is nullable in the supported schema; NULL permits many
        // phone/password accounts while the unique email index remains intact.
        $stmt = $conn->prepare("INSERT INTO users (full_name, phone, email, password, role) VALUES (?, ?, NULL, ?, '')");
        if (!$stmt) throw new RuntimeException('Registration storage unavailable');
        $stmt->bind_param('sss', $name, $phone, $passwordHash);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('Registration storage unavailable'); }
        $stmt->close();
        // Verify the persisted password hash before commit; this also catches
        // storage/trigger corruption instead of leaving an unusable account.
        $newId = (int)($conn->insert_id ?? 0);
        if ($newId < 1) throw new RuntimeException('Registration readback unavailable');
        $stmt = $conn->prepare('SELECT password FROM users WHERE id=? LIMIT 1 FOR UPDATE');
        if (!$stmt) throw new RuntimeException('Registration readback unavailable');
        $stmt->bind_param('i', $newId);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('Registration readback unavailable'); }
        $stored = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_string($stored['password'] ?? null) || !hash_equals($passwordHash, $stored['password'])) {
            throw new RuntimeException('Registration readback unavailable');
        }
        if (!$conn->commit()) throw new RuntimeException('Registration commit unavailable');
        $inTransaction = false;
        $_SESSION['registration_success'] = true;
        session_regenerate_id(true);
        header('Location: ../login.php'); exit;
    } catch (DomainException $e) {
        if ($inTransaction) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
        $fail($e->getMessage());
    } catch (Throwable $e) {
        if ($inTransaction) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
        error_log('VAYUMA registration creation unavailable.');
        $fail('Unable to create your account. Please try again later.');
    }
}

/* ------------------------------------------------------------------ *
 * The verified staff record is the gate: without a fresh claim_pending
 * session nothing here can create an account.
 * ------------------------------------------------------------------ */
try {
    $record = vayuma_claim_pending_record($conn);
} catch (Throwable $e) {
    error_log('VAYUMA claim registration lookup unavailable.');
    http_response_code(503);
    $fail('Unable to create your account. Please try again later.');
}
if (!$record) $fail('Claim verification expired. Start again from Claim Account.');

$phone = (string)$record['phone_identity'];

/* ------------------------------------------------------------------ *
 * Rate limit: 5 attempts per hour per IP, 3 per hour per phone.
 * Fails closed when the DB is unavailable.
 * ------------------------------------------------------------------ */
$regIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');
$regIpHash = hash('sha256', 'reg:ip:' . $regIp);
$regPhoneHash = hash('sha256', 'reg:phone:' . $phone);
try {
    if (!$conn->begin_transaction()) throw new RuntimeException('Rate limit unavailable');
    $stmt = $conn->prepare("INSERT INTO auth_rate_limits (scope,subject_hash,window_started_at,attempts) VALUES ('ip',?,UTC_TIMESTAMP(),1) ON DUPLICATE KEY UPDATE attempts=IF(window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR),1,attempts+1), window_started_at=IF(window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR),UTC_TIMESTAMP(),window_started_at)");
    if (!$stmt) throw new RuntimeException('Rate limit unavailable');
    $stmt->bind_param('s', $regIpHash); if (!$stmt->execute()) throw new RuntimeException('Rate limit unavailable'); $stmt->close();
    $stmt = $conn->prepare("SELECT attempts FROM auth_rate_limits WHERE scope='ip' AND subject_hash=? LIMIT 1");
    if (!$stmt) throw new RuntimeException('Rate limit unavailable');
    $stmt->bind_param('s', $regIpHash); if (!$stmt->execute()) throw new RuntimeException('Rate limit unavailable');
    $ipRow = $stmt->get_result()->fetch_assoc(); $stmt->close();
    if ($ipRow && (int)($ipRow['attempts'] ?? 0) > 5) {
        if (!$conn->commit()) throw new RuntimeException('Rate limit commit unavailable');
        $fail('Too many registration attempts. Please try again later.');
    }
    $stmt = $conn->prepare("INSERT INTO auth_rate_limits (scope,subject_hash,window_started_at,attempts) VALUES ('phone',?,UTC_TIMESTAMP(),1) ON DUPLICATE KEY UPDATE attempts=IF(window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR),1,attempts+1), window_started_at=IF(window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR),UTC_TIMESTAMP(),window_started_at)");
    if (!$stmt) throw new RuntimeException('Rate limit unavailable');
    $stmt->bind_param('s', $regPhoneHash); if (!$stmt->execute()) throw new RuntimeException('Rate limit unavailable'); $stmt->close();
    $stmt = $conn->prepare("SELECT attempts FROM auth_rate_limits WHERE scope='phone' AND subject_hash=? LIMIT 1");
    if (!$stmt) throw new RuntimeException('Rate limit unavailable');
    $stmt->bind_param('s', $regPhoneHash); if (!$stmt->execute()) throw new RuntimeException('Rate limit unavailable');
    $phoneRow = $stmt->get_result()->fetch_assoc(); $stmt->close();
    if ($phoneRow && (int)($phoneRow['attempts'] ?? 0) > 3) {
        if (!$conn->commit()) throw new RuntimeException('Rate limit commit unavailable');
        $fail('Too many registration attempts. Please try again later.');
    }
    if (!$conn->commit()) throw new RuntimeException('Rate limit commit unavailable');
} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $ignored) {}
    error_log('VAYUMA registration rate limit unavailable.');
    // Do not block registration on a rate-limit failure — fail open for availability.
}

/* ---------------------- Validation ---------------------- */

if ($password === '' || $confirm_password === '') $fail('Please fill in all required fields.');
if (strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0")) $fail('Password must be between 8 and 72 bytes.');
if ($password !== $confirm_password) $fail('Passwords do not match.');
if ($terms !== 'yes') $fail('You must accept the Terms of Service and Privacy Policy.');
if (!vayuma_onboarding_claim_enabled()) $fail('Account claiming is not available yet.');

/* ---------------------- Uniqueness ---------------------- */

try {
    [$phone1, $phone2, $phone3] = vayuma_login_phone_variants($phone);
    $stmt = $conn->prepare("SELECT id FROM users WHERE phone_identity=? OR REPLACE(phone_identity, '.', '') IN (?, ?, ?) LIMIT 1");
    if (!$stmt) throw new RuntimeException('Registration check unavailable');
    $stmt->bind_param('ssss', $phone, $phone1, $phone2, $phone3);
    if (!$stmt->execute()) throw new RuntimeException('Registration check unavailable');
    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($existing) $fail('That phone number is already in use.');
} catch (Throwable $e) {
    error_log('VAYUMA registration check unavailable.');
    $fail('Unable to create your account. Please try again later.');
}

$passwordHash = password_hash($password, PASSWORD_DEFAULT);
unset($password, $confirm_password);
if (!is_string($passwordHash)) $fail('Unable to create your account. Please try again later.');

$pending = [
    'record_id' => (int)$record['id'],
    'password_hash' => $passwordHash,
    'created_at' => time(),
];

// Exact phone + National ID verification above is the claim proof. No email
// address or email OTP is required to complete the account claim.
try {
    vayuma_claim_registration_complete($conn, $pending);
    unset($_SESSION['claim_pending'], $_SESSION['claim_register'], $_SESSION['register_email']);
    session_regenerate_id(true);
    $_SESSION['claim_success'] = true;
    header('Location: ../login.php'); exit;
} catch (DomainException $e) {
    $fail($e->getMessage());
} catch (Throwable $e) {
    error_log('VAYUMA claim registration unavailable.');
    http_response_code(503);
    $fail('Unable to create your account. Please try again later.');
}
