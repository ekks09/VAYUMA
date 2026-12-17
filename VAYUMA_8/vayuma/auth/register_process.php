<?php

session_start();

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/onboarding_policy.php';
require_once __DIR__ . '/../includes/login_identity.php';


/*
|--------------------------------------------------------------------------
| Only allow POST requests
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] !== "POST") {

    header("Location: ../register.php");
    exit;

}

if (!vayuma_csrf_valid()) {
    $_SESSION["register_error"] = "Your session expired. Refresh the form and try again.";
    header("Location: ../register.php");
    exit;
}

/*
|--------------------------------------------------------------------------
| Get submitted data
|--------------------------------------------------------------------------
*/

$full_name = is_string($_POST["full_name"] ?? null) ? trim($_POST["full_name"]) : "";
$phone = is_string($_POST["phone"] ?? null) ? trim($_POST["phone"]) : "";
$email = is_string($_POST["email"] ?? null) ? strtolower(trim($_POST["email"])) : "";
$password = is_string($_POST["password"] ?? null) ? $_POST["password"] : "";
$confirm_password = is_string($_POST["confirm_password"] ?? null) ? $_POST["confirm_password"] : "";
$terms = is_string($_POST["terms"] ?? null) ? $_POST["terms"] : "";
$_SESSION["register_phone"] = $phone;


/*
||--------------------------------------------------------------------------
|| Rate limit: 5 attempts per hour per IP, 3 per hour per phone.
|| Fails closed when the DB is unavailable.
||--------------------------------------------------------------------------
*/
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
        $_SESSION["register_error"] = "Too many registration attempts. Please try again later.";
        header("Location: ../register.php"); exit;
    }
    if ($phone !== '') {
        $stmt = $conn->prepare("INSERT INTO auth_rate_limits (scope,subject_hash,window_started_at,attempts) VALUES ('phone',?,UTC_TIMESTAMP(),1) ON DUPLICATE KEY UPDATE attempts=IF(window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR),1,attempts+1), window_started_at=IF(window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR),UTC_TIMESTAMP(),window_started_at)");
        if (!$stmt) throw new RuntimeException('Rate limit unavailable');
        $stmt->bind_param('s', $regPhoneHash); if (!$stmt->execute()) throw new RuntimeException('Rate limit unavailable'); $stmt->close();
        $stmt = $conn->prepare("SELECT attempts FROM auth_rate_limits WHERE scope='phone' AND subject_hash=? LIMIT 1");
        if (!$stmt) throw new RuntimeException('Rate limit unavailable');
        $stmt->bind_param('s', $regPhoneHash); if (!$stmt->execute()) throw new RuntimeException('Rate limit unavailable');
        $phoneRow = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($phoneRow && (int)($phoneRow['attempts'] ?? 0) > 3) {
            if (!$conn->commit()) throw new RuntimeException('Rate limit commit unavailable');
            $_SESSION["register_error"] = "Too many registration attempts for this phone number. Please try again later.";
            header("Location: ../register.php"); exit;
        }
    }
    if (!$conn->commit()) throw new RuntimeException('Rate limit commit unavailable');
} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $ignored) {}
    error_log('VAYUMA registration rate limit unavailable.');
    // Do not block registration on a rate-limit failure — fail open for availability.
}


/*
|--------------------------------------------------------------------------
| Validation
|--------------------------------------------------------------------------
*/

if (
    empty($full_name) ||
    empty($phone) ||
    empty($password) ||
    empty($confirm_password)
) {

    $_SESSION["register_error"] =
        "Please fill in all required fields.";

    header("Location: ../register.php");
    exit;

}


/*
|--------------------------------------------------------------------------
| Validate name
|--------------------------------------------------------------------------
*/

if (strlen($full_name) < 2 || mb_strlen($full_name, "UTF-8") > 100) {

    $_SESSION["register_error"] =
        "Please enter a valid full name.";

    header("Location: ../register.php");
    exit;

}


/*
|--------------------------------------------------------------------------
| Validate phone
|--------------------------------------------------------------------------
*/

$phone_clean = vayuma_onboarding_phone($phone);

if ($phone_clean === null) {

    $_SESSION["register_error"] =
        "Please enter a valid phone number.";

    header("Location: ../register.php");
    exit;

}


/*
|--------------------------------------------------------------------------
| Validate email if provided
|--------------------------------------------------------------------------
*/

if (!empty($email) && (strlen($email) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {

    $_SESSION["register_error"] =
        "Please enter a valid email address.";

    header("Location: ../register.php");
    exit;

}


/*
|--------------------------------------------------------------------------
| Password validation
|--------------------------------------------------------------------------
*/

if (strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0")) {

    $_SESSION["register_error"] =
        "Password must be between 8 and 72 bytes.";

    header("Location: ../register.php");
    exit;

}


/*
|--------------------------------------------------------------------------
| Confirm password
|--------------------------------------------------------------------------
*/

if ($password !== $confirm_password) {

    $_SESSION["register_error"] =
        "Passwords do not match.";

    header("Location: ../register.php");
    exit;

}


/*
|--------------------------------------------------------------------------
| Terms
|--------------------------------------------------------------------------
*/

if ($terms !== "accepted") {

    $_SESSION["register_error"] =
        "You must accept the Terms of Service and Privacy Policy.";

    header("Location: ../register.php");
    exit;

}


/*
|--------------------------------------------------------------------------
| Check duplicate phone
|--------------------------------------------------------------------------
*/

$registrationStage = 'duplicate_phone_check';
try {
$phone_check = $conn->prepare(
    "SELECT id FROM users WHERE phone_identity = ? OR REPLACE(phone_identity, '.', '') IN (?, ?, ?) LIMIT 1"
);
if (!$phone_check) throw new RuntimeException('Registration check unavailable');

[$phone1, $phone2, $phone3] = vayuma_login_phone_variants($phone_clean);
$phone_check->bind_param("ssss", $phone_clean, $phone1, $phone2, $phone3);

if (!$phone_check->execute()) throw new RuntimeException('Registration check unavailable');

$phone_result = $phone_check->get_result();
if (!$phone_result) throw new RuntimeException('Registration check unavailable');

if ($phone_result->num_rows > 0) {

    error_log('VAYUMA registration rejected: identity_in_use');
    $phone_check->close();

    $_SESSION["register_error"] =
        "Unable to create your account. Please sign in or try again later.";

    header("Location: ../register.php");
    exit;

}

$phone_check->close();


/*
|--------------------------------------------------------------------------
| Check duplicate email
|--------------------------------------------------------------------------
*/

if (!empty($email)) {
    $registrationStage = 'duplicate_email_check';
    $email_check = $conn->prepare(
        "SELECT id FROM users WHERE email_identity = ? LIMIT 1"
    );
    if (!$email_check) throw new RuntimeException('Registration check unavailable');
    $email_check->bind_param("s", $email);
    if (!$email_check->execute()) throw new RuntimeException('Registration check unavailable');
    $email_result = $email_check->get_result();
    if (!$email_result) throw new RuntimeException('Registration check unavailable');

    if ($email_result->num_rows > 0) {

        error_log('VAYUMA registration rejected: identity_in_use');
        $email_check->close();

        $_SESSION["register_error"] =
            "Unable to create your account. Please sign in or try again later.";

        header("Location: ../register.php");
        exit;

    }

    $email_check->close();

}
} catch (Throwable $e) {
    error_log('VAYUMA registration failed: ' . $registrationStage);
    $_SESSION['register_error'] = 'Registration is temporarily unavailable. Please try again later.';
    header('Location: ../register.php');
    exit;
}


/*
|--------------------------------------------------------------------------
| Hash password
|--------------------------------------------------------------------------
*/

$hashed_password = password_hash(
    $password,
    PASSWORD_DEFAULT
);


/*
|--------------------------------------------------------------------------
| Create user
|--------------------------------------------------------------------------
|
| Role is intentionally NULL.
| The user chooses their role in the next step.
|
|--------------------------------------------------------------------------
*/

/*
|--------------------------------------------------------------------------
| Execute registration
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/../includes/identity_errors.php';
$registrationTx = false;
$stmt = null;
$registrationStage = 'begin';
try {
    // Do not report success until the exact password hash can be read back and
    // verified. Roll back on any failure, even when staff onboarding is off.
    if (!$conn->begin_transaction()) throw new RuntimeException('Transaction unavailable');
    $registrationTx = true;
    $registrationStage = 'prepare_insert';
    if (empty($email)) {

        $stmt = $conn->prepare(
            "INSERT INTO users
            (full_name, phone, email, password, role, phone_identity, email_identity)
            VALUES (?, ?, NULL, ?, NULL, ?, NULL)"
        );

        $stmt->bind_param(
            "ssss",
            $full_name,
            $phone_clean,
            $hashed_password,
            $phone_clean
        );

    } else {

        $stmt = $conn->prepare(
            "INSERT INTO users
            (full_name, phone, email, password, role, phone_identity, email_identity)
            VALUES (?, ?, ?, ?, NULL, ?, ?)"
        );

        $stmt->bind_param(
            "ssssss",
            $full_name,
            $phone_clean,
            $email,
            $hashed_password,
            $phone_clean,
            $email
        );

    }


    if (!$stmt) throw new RuntimeException('Registration insert unavailable');
    if (getenv('VAYUMA_ONBOARDING_ENABLED') === '1' || (is_string(getenv('VAYUMA_STAFF_ONBOARD_KEY')) && getenv('VAYUMA_STAFF_ONBOARD_KEY') !== '')) {
        require_once __DIR__ . '/../includes/onboarding_lock.php';
        $registrationStage = 'phone_lock';
        vayuma_onboarding_lock_phone($conn, $phone_clean);
        // A staff record reserves its phone regardless of stakeholder type or claim flag.
        $registrationStage = 'reserved_phone_check';
        $claimCheck = $conn->prepare('SELECT id FROM onboarding_records WHERE phone_identity=? LIMIT 1 FOR UPDATE');
        if (!$claimCheck) throw new RuntimeException('Onboarding check unavailable');
        $claimCheck->bind_param('s', $phone_clean);
        if (!$claimCheck->execute()) throw new RuntimeException('Onboarding check unavailable');
        $reserved = $claimCheck->get_result()->fetch_assoc(); $claimCheck->close();
        if ($reserved) {
            error_log('VAYUMA registration rejected: reserved_phone');
            $conn->rollback(); $registrationTx = false; $stmt->close();
            $_SESSION['register_error'] = 'Unable to create your account. Please sign in or try again later.';
            $_SESSION['register_phone'] = $phone;
            header('Location: ../register.php'); exit;
        }
    }
    $registrationStage = 'insert';
    if (!$stmt->execute()) throw new RuntimeException('Registration insert unavailable');
    // Read back by the unique normalized phone in the same transaction rather
    // than depending on driver-specific statement insert-id reporting.
    $registrationStage = 'hash_readback';
    $verifyStmt = $conn->prepare('SELECT id, password FROM users WHERE phone_identity=? LIMIT 2');
    if (!$verifyStmt) throw new RuntimeException('Registration verification unavailable');
    $verifyStmt->bind_param('s', $phone_clean);
    if (!$verifyStmt->execute()) { $verifyStmt->close(); throw new RuntimeException('Registration verification unavailable'); }
    $verifyResult = $verifyStmt->get_result();
    if (!$verifyResult) { $verifyStmt->close(); throw new RuntimeException('Registration verification unavailable'); }
    $stored = $verifyResult->fetch_assoc();
    $secondStored = $verifyResult->fetch_assoc(); $verifyStmt->close();
    $storedHash = $stored['password'] ?? null;
    if ($secondStored || (int)($stored['id'] ?? 0) <= 0 || !is_string($hashed_password) || !is_string($storedHash) || !hash_equals($hashed_password, $storedHash) || !password_verify($password, $storedHash)) {
        // Categorical only: never log the submitted password, hash or identity.
        error_log('VAYUMA registration password integrity check failed.');
        throw new RuntimeException('Registration verification unavailable');
    }
    $newUserId = (int)($stored['id'] ?? 0);
    unset($storedHash, $stored);
    $registrationStage = 'commit';
    if (!$conn->commit()) throw new RuntimeException('Transaction commit unavailable');
    $registrationTx = false;
} catch (Throwable $e) {
    if ($registrationTx) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
    // Fixed categorical stages only. Never log identities, credentials or SQL errors.
    error_log('VAYUMA registration failed: ' . $registrationStage);
    $_SESSION['register_error'] = 'Unable to create your account. Please sign in or try again later.';
    if ($stmt) $stmt->close();
    header('Location: ../register.php');
    exit;
}


/* Account is now authenticated: go straight to role selection. */
$stmt->close();
$language = $_SESSION['vayuma_language'] ?? 'en';
$pending = $_SESSION['pending_feature'] ?? '';
$_SESSION = [];
if (in_array($language, ['en', 'sw'], true)) $_SESSION['vayuma_language'] = $language;
if (is_string($pending) && in_array($pending, ['climate', 'soil', 'ai'], true)) $_SESSION['pending_feature'] = $pending;
session_regenerate_id(true);
$_SESSION['user_id'] = $newUserId;
$_SESSION['full_name'] = $full_name;
$_SESSION['phone'] = $phone_clean;
$_SESSION['email'] = $email;
$_SESSION['role'] = '';
$_SESSION['logged_in'] = true;
$_SESSION['vayuma_auth_fingerprint'] = hash('sha256', 'vayuma-session-password-v1:' . $hashed_password);
$_SESSION['registration_success'] = true;

/* Welcome email (email-only communication; Brevo, same provider as password reset).
 * Fails closed: if Brevo isn't configured, the account still works. */
require_once __DIR__ . '/../includes/welcome_email.php';
$welcomeConfig = vayuma_welcome_config();
if ($welcomeConfig !== null && $email !== '') {
    vayuma_welcome_send($welcomeConfig, $email, $full_name);
}

/* Account is now authenticated: go straight to role selection. */
require_once __DIR__ . '/../lib/ai/events.php';
require_once __DIR__ . '/../lib/funnel_measurement.php';
vayuma_funnel_measure($conn, 'signup_complete');
vayuma_ai_event_publish($conn, 'account_registered', $newUserId, 'user', null, []);
header('Location: ../role.php');
exit;
