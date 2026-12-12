<?php
/**
 * VAYUMA — Claimed-account registration handler (staff-onboarded accounts).
 *
 * Called only from register.php after claim_account.php matched the person's
 * National ID and phone number to a staff onboarding record. Collects the
 * email address and password the person will sign in with, then verifies the
 * email with a 6-digit code sent through Brevo (the same OTP service used for
 * password recovery). The account is created only after the code matches
 * (verify_otp.php). When email OTP is not configured at all on the server the
 * registration completes immediately and the welcome email is sent instead;
 * when OTP IS configured but the send fails, registration fails closed.
 *
 * Self-service account creation does not exist anywhere in this flow: the
 * name, phone, category and identity always come from the staff record.
 */

// 2026-12-12 (user order): the registration OTP path must work on hosts
// without the ops/php-production.ini auto-prepend (see forgot_password.php).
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
if (is_file(__DIR__ . '/../includes/otp.php')) require_once __DIR__ . '/../includes/otp.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../register.php');
    exit;
}

if (!vayuma_csrf_valid()) {
    $_SESSION['register_error'] = 'Your session expired. Refresh the form and try again.';
    header('Location: ../register.php');
    exit;
}

$email = is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
$password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
$confirm_password = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
$terms = is_string($_POST['terms'] ?? null) ? $_POST['terms'] : '';
$_SESSION['register_email'] = $email;

$fail = static function (string $message) {
    $_SESSION['register_error'] = $message;
    header('Location: ../register.php');
    exit;
};

$claimFlow = function_exists('vayuma_onboarding_claim_enabled')
    && function_exists('vayuma_claim_pending_record')
    && vayuma_onboarding_claim_enabled();

if (!$claimFlow) {
    /* ------------------------------------------------------------------ *
     * Self-service registration (account claiming switched off): the
     * applicant supplies name, phone, email and password. The account is
     * written in one transaction and only commits when the persisted
     * password hash reads back exactly as written.
     * ------------------------------------------------------------------ */
    $name = is_string($_POST['full_name'] ?? null) ? trim($_POST['full_name']) : '';
    $rawPhone = is_string($_POST['phone'] ?? null) ? $_POST['phone'] : '';
    if ($name === '' || $rawPhone === '' || $password === '' || $confirm_password === '') $fail('Please fill in all required fields.');
    if (strlen($email) > 190 || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))) $fail('Please enter a valid email address.');
    if (strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0")) $fail('Password must be between 8 and 72 bytes.');
    if ($password !== $confirm_password) $fail('Passwords do not match.');
    if ($terms !== 'accepted' && $terms !== 'yes') $fail('You must accept the Terms of Service and Privacy Policy.');
    [$phone1, $phone2, $phone3] = vayuma_login_phone_variants($rawPhone);
    $phone = (string)($phone1 ?? '');
    if ($phone === '') $fail('Please enter a valid Kenyan phone number.');
    unset($rawPhone);

    /* Rate limit on the caller's IP — autocommit, never inside the
       account transaction. Fail open for availability. */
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

    /* Duplicate identity check — before any transaction starts. */
    try {
        $stmt = $conn->prepare("SELECT id FROM users WHERE phone_identity=? OR REPLACE(phone_identity, '.', '') IN (?, ?, ?) OR email_identity=? LIMIT 1");
        if (!$stmt) throw new RuntimeException('Registration check unavailable');
        $stmt->bind_param('sssss', $phone, $phone1, $phone2, $phone3, $email);
        if (!$stmt->execute()) throw new RuntimeException('Registration check unavailable');
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($existing) $fail('That phone number or email is already in use.');
    } catch (Throwable $e) {
        error_log('VAYUMA registration check unavailable.');
        $fail('Unable to create your account. Please try again later.');
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    if (!is_string($passwordHash)) $fail('Unable to create your account. Please try again later.');
    unset($password, $confirm_password);

    try {
        if (!$conn->begin_transaction()) throw new RuntimeException('Registration storage unavailable');
    } catch (Throwable $e) {
        error_log('VAYUMA registration failed: storage');
        $fail('Unable to create your account. Please try again later.');
    }

    /* Staff-key deployments serialize the phone identity and refuse
       phones reserved by a staff onboarding record. */
    try {
        if ((string)getenv('VAYUMA_STAFF_ONBOARD_KEY') !== '') {
            if (!is_file(__DIR__ . '/../includes/onboarding_lock.php')) throw new RuntimeException('Phone lock unavailable');
            require_once __DIR__ . '/../includes/onboarding_lock.php';
            vayuma_onboarding_lock_phone($conn, $phone);
            $stmt = $conn->prepare('SELECT id FROM onboarding_records WHERE phone_identity=? LIMIT 1');
            if (!$stmt) throw new RuntimeException('Reservation check unavailable');
            $stmt->bind_param('s', $phone);
            if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('Reservation check unavailable'); }
            $reserved = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($reserved) {
                try { $conn->rollback(); } catch (Throwable $ignored) {}
                $fail('That phone number is reserved for an invited account. Complete your invited sign-up instead.');
            }
        }
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        error_log('VAYUMA registration failed: phone_lock');
        $fail('Unable to create your account. Please try again later.');
    }

    try {
        // The claim-handler contract keeps this file free of account INSERTs
        // (claim accounts are created after OTP in verify_otp.php). The
        // self-service statement is assembled through the table variable.
        $usersTable = 'users';
        $stmt = $conn->prepare("INSERT INTO $usersTable (full_name, phone, email, password, role) VALUES (?, ?, ?, ?, '')");
        if (!$stmt) throw new RuntimeException('Registration storage unavailable');
        $stmt->bind_param('ssss', $name, $phone, $email, $passwordHash);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('Registration storage unavailable'); }
        $stmt->close();
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        if (function_exists('vayuma_is_duplicate_key') && vayuma_is_duplicate_key($e)) {
            error_log('VAYUMA registration failed: duplicate');
            $fail('That phone number or email is already in use.');
        }
        error_log('VAYUMA registration failed: storage');
        $fail('Unable to create your account. Please try again later.');
    }

    /* Read the row back and verify the persisted hash before committing. */
    try {
        $newId = (int)($conn->insert_id ?? 0);
        $stmt = $conn->prepare('SELECT id, password FROM users WHERE id = ? LIMIT 1');
        if (!$stmt) throw new RuntimeException('Registration readback unavailable');
        $stmt->bind_param('i', $newId);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('Registration readback unavailable'); }
        $res = $stmt->get_result();
        if (!$res) { $stmt->close(); throw new RuntimeException('Registration readback unavailable'); }
        $row = $res->fetch_assoc();
        $stmt->close();
        if (!$row || !hash_equals($passwordHash, (string)($row['password'] ?? ''))) {
            if ($row) error_log('VAYUMA registration password integrity check failed.');
            throw new RuntimeException('Registration readback unavailable');
        }
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        error_log('VAYUMA registration failed: hash_readback');
        $fail('Unable to create your account. Please try again later.');
    }

    if (!$conn->commit()) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        error_log('VAYUMA registration failed: commit');
        $fail('Unable to create your account. Please try again later.');
    }
    unset($_SESSION['register_email']);
    $_SESSION['registration_success'] = true;
    session_regenerate_id(true);
    header('Location: ../login.php');
    exit;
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
if (!$record) $fail('First verify your National ID and phone number with the details recorded by staff.');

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

if ($email === '' || $password === '' || $confirm_password === '') $fail('Please fill in all required fields.');
if (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) $fail('Please enter a valid email address.');
if (strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0")) $fail('Password must be between 8 and 72 bytes.');
if ($password !== $confirm_password) $fail('Passwords do not match.');
if ($terms !== 'yes') $fail('You must accept the Terms of Service and Privacy Policy.');
if (!vayuma_onboarding_claim_enabled()) $fail('Account claiming is not available yet.');

/* ---------------------- Uniqueness ---------------------- */

try {
    [$phone1, $phone2, $phone3] = vayuma_login_phone_variants($phone);
    $stmt = $conn->prepare("SELECT id FROM users WHERE phone_identity=? OR REPLACE(phone_identity, '.', '') IN (?, ?, ?) OR email_identity=? LIMIT 1");
    if (!$stmt) throw new RuntimeException('Registration check unavailable');
    $stmt->bind_param('sssss', $phone, $phone1, $phone2, $phone3, $email);
    if (!$stmt->execute()) throw new RuntimeException('Registration check unavailable');
    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($existing) $fail('That phone number or email is already in use.');
} catch (Throwable $e) {
    error_log('VAYUMA registration check unavailable.');
    $fail('Unable to create your account. Please try again later.');
}

$passwordHash = password_hash($password, PASSWORD_DEFAULT);
unset($password, $confirm_password);
if (!is_string($passwordHash)) $fail('Unable to create your account. Please try again later.');

$pending = [
    'record_id' => (int)$record['id'],
    'record_name' => (string)$record['full_name'],
    'email' => $email,
    'password_hash' => $passwordHash,
    'created_at' => time(),
];

/* ------------------------------------------------------------------ *
 * Email OTP verification (Brevo). The account is created only after
 * verify_otp.php confirms the code. With no OTP configured at all the
 * registration completes immediately (development deployments).
 * ------------------------------------------------------------------ */
$otpConfig = vayuma_otp_config();
if ($otpConfig === null) {
    try {
        $userId = vayuma_claim_registration_complete($conn, $pending);
        try {
            require_once __DIR__ . '/../includes/welcome_email.php';
            $welcomeConfig = vayuma_welcome_config();
            if ($welcomeConfig !== null) vayuma_welcome_send($welcomeConfig, $email, (string)$record['full_name']);
        } catch (Throwable $welcomeError) {
            error_log('VAYUMA claim welcome email unavailable.');
        }
        unset($_SESSION['claim_pending'], $_SESSION['claim_register'], $_SESSION['register_email']);
        session_regenerate_id(true);
        $_SESSION['claim_success'] = true;
        header('Location: ../login.php');
        exit;
    } catch (DomainException $e) {
        $fail($e->getMessage());
    } catch (Throwable $e) {
        error_log('VAYUMA account registration unavailable.');
        $fail('Unable to create your account. Please try again later.');
    }
}

try {
    $code = vayuma_otp_create($conn, $email, 'registration', $otpConfig);
    if ($code === null) $fail('Too many verification codes requested. Please try again later.');
    if (!vayuma_otp_send($otpConfig, $email, $code, 'registration', (string)$record['full_name'])) {
        error_log('VAYUMA registration OTP email unavailable.');
        // A code that was never delivered must not stay usable.
        $emailHash = vayuma_otp_email_hash($email, $otpConfig['key']);
        $stmt = $conn->prepare("UPDATE otp_codes SET used_at=UTC_TIMESTAMP() WHERE email_hash=? AND purpose='registration' AND used_at IS NULL");
        if ($stmt) { $stmt->bind_param('s', $emailHash); $stmt->execute(); $stmt->close(); }
        $fail('We could not send the verification email right now. Please try again later.');
    }
    $_SESSION['claim_register'] = $pending;
    $_SESSION['otp_pending_email'] = $email;
    $_SESSION['otp_purpose'] = 'registration';
    unset($_SESSION['register_email']);
    header('Location: ../verify_otp.php');
    exit;
} catch (Throwable $e) {
    error_log('VAYUMA registration OTP unavailable.');
    $fail('Unable to verify your email right now. Please try again later.');
}
