<?php
/**
 * VAYUMA — Claimed-account registration handler (staff-onboarded accounts).
 *
 * Standard Create Account accepts a user's name, phone, email and password.
 * Claim registration is a separate mode gated by the short-lived verified
 * session created only after phone + National ID verification against the staff onboarding record.
 * Email verification codes are paused: accounts are created directly after the checks below.
 * Staff profile fields stay server-side; self-service duplicates of reserved
 * staff records are rejected with generic feedback.
 */

// Works on hosts without the ops/php-production.ini auto-prepend (see forgot_password.php).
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

/** Welcome mail is best-effort: never roll back a created account if the provider is unavailable. */
function vayuma_registration_welcome(string $email, string $name): void
{
    try {
        require_once __DIR__ . '/../includes/welcome_email.php';
        $welcomeConfig = vayuma_welcome_config();
        if ($welcomeConfig !== null) vayuma_welcome_send($welcomeConfig, $email, $name);
    } catch (Throwable $welcomeError) {
        error_log('VAYUMA welcome email follow-up unavailable.');
    }
}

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

$email = is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
$password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
$confirm_password = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
$terms = is_string($_POST['terms'] ?? null) ? $_POST['terms'] : '';
$_SESSION['register_email'] = $email;
if (!$isClaimRegistration) {
    // Self-service accounts are created directly once the checks below pass.
    $name = is_string($_POST['full_name'] ?? null) ? trim($_POST['full_name']) : '';
    $rawPhone = is_string($_POST['phone'] ?? null) ? $_POST['phone'] : '';
    if ($name === '' || $rawPhone === '' || $email === '' || $password === '' || $confirm_password === '') $fail('Please fill in all required fields.');
    $nameLength = preg_match_all('/./us', $name);
    if ($nameLength === false || $nameLength < 2 || $nameLength > 100) $fail('Enter your name (2–100 characters).');
    if (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) $fail('Please enter a valid email address.');
    if (strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0")) $fail('Password must be between 8 and 72 bytes.');
    if ($password !== $confirm_password) $fail('Passwords do not match.');
    if ($terms !== 'accepted' && $terms !== 'yes') $fail('You must accept the Terms of Service and Privacy Policy.');
    // Category chosen on the form (farmer first, agricultural extension officer second).
    $category = is_string($_POST['account_category'] ?? null) ? strtolower(trim($_POST['account_category'])) : 'farmer';
    $_SESSION['register_category'] = $category;
    if (!in_array($category, ['farmer', 'extension_officer'], true)) $fail('Please choose an account category.');
    [$phone1, $phone2, $phone3] = vayuma_login_phone_variants($rawPhone);
    $phone = (string)($phone1 ?? '');
    if ($phone === '') $fail('Please enter a valid Kenyan phone number.');
    try {
        $stmt = $conn->prepare("SELECT id FROM users WHERE phone_identity=? OR REPLACE(phone_identity, '.', '') IN (?, ?, ?) OR email_identity=? LIMIT 1");
        if (!$stmt) throw new RuntimeException('Registration check unavailable');
        $stmt->bind_param('sssss', $phone, $phone1, $phone2, $phone3, $email);
        if (!$stmt->execute()) throw new RuntimeException('Registration check unavailable');
        $existing = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($existing) $fail('We could not continue with those details. Use Claim Account with the phone number and National ID recorded by staff; otherwise try signing in or resetting your password.');
        if (function_exists('vayuma_schema_has_table') && vayuma_schema_has_table($conn, 'onboarding_records')) {
            $stmt = $conn->prepare('SELECT id FROM onboarding_records WHERE phone_identity=? LIMIT 1');
            if (!$stmt) throw new RuntimeException('Registration reservation unavailable');
            $stmt->bind_param('s', $phone);
            if (!$stmt->execute()) throw new RuntimeException('Registration reservation unavailable');
            $reserved = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if ($reserved) $fail('We could not continue with those details. Use Claim Account with the phone number and National ID recorded by staff; otherwise try signing in or resetting your password.');
        }
    } catch (Throwable $e) { error_log('VAYUMA registration check unavailable.'); $fail('Unable to create your account. Please try again later.'); }
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    if (!is_string($passwordHash)) $fail('Unable to create your account. Please try again later.');
    unset($password, $confirm_password);
    try {
        if (!$conn->begin_transaction()) throw new RuntimeException('Registration storage unavailable');
        $stmt = $conn->prepare('SELECT id FROM users WHERE phone_identity=? OR email_identity=? LIMIT 1 FOR UPDATE');
        if (!$stmt) throw new RuntimeException('Registration check unavailable');
        $stmt->bind_param('ss', $phone, $email);
        if (!$stmt->execute()) throw new RuntimeException('Registration check unavailable');
        $duplicate = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($duplicate) {
            $conn->rollback();
            $fail('We could not continue with those details. Use Claim Account with the phone number and National ID recorded by staff; otherwise try signing in or resetting your password.');
        }
        $tables = $conn->query("SHOW TABLES LIKE 'onboarding_records'");
        if ($tables && $tables->num_rows > 0) {
            $stmt = $conn->prepare('SELECT id FROM onboarding_records WHERE phone_identity=? LIMIT 1 FOR UPDATE');
            if (!$stmt) throw new RuntimeException('Registration reservation unavailable');
            $stmt->bind_param('s', $phone);
            if (!$stmt->execute()) throw new RuntimeException('Registration reservation unavailable');
            $reserved = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if ($reserved) {
                $conn->rollback();
                $fail('We could not continue with those details. Use Claim Account with the phone number and National ID recorded by staff; otherwise try signing in or resetting your password.');
            }
        }
        $stmt = $conn->prepare('INSERT INTO users (full_name, phone, email, password, role) VALUES (?, ?, ?, ?, ?)');
        if (!$stmt) throw new RuntimeException('Registration storage unavailable');
        $stmt->bind_param('sssss', $name, $phone, $email, $passwordHash, $category);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('Registration storage unavailable'); }
        $stmt->close();
        if (!$conn->commit()) throw new RuntimeException('Registration storage unavailable');
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        error_log('VAYUMA self registration unavailable.');
        $fail('Unable to create your account. Please try again later.');
    }
    unset($_SESSION['register_email'], $_SESSION['register_full_name'], $_SESSION['register_phone'], $_SESSION['register_category']);
    try {
        require_once __DIR__ . '/../lib/funnel_measurement.php';
        vayuma_funnel_measure($conn, 'role_chosen');
    } catch (Throwable $funnelError) {
        error_log('VAYUMA funnel measurement skipped.');
    }
    session_regenerate_id(true);
    $_SESSION['claim_success'] = true;
    vayuma_registration_welcome($email, $name);
    header('Location: ../login.php'); exit;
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

/* The phone and National ID prove the farmer-profile match; the claim is completed directly. */
try {
    vayuma_claim_registration_complete($conn, $pending);
} catch (DomainException $e) {
    $fail($e->getMessage());
} catch (Throwable $e) {
    error_log('VAYUMA claim registration unavailable.');
    $fail('Unable to create your account. Please try again later.');
}
unset($_SESSION['claim_pending'], $_SESSION['claim_register'], $_SESSION['otp_pending_email'], $_SESSION['otp_purpose']);
vayuma_registration_welcome($email, (string)$record['full_name']);
session_regenerate_id(true);
$_SESSION['claim_success'] = true;
header('Location: ../login.php'); exit;
