<?php

session_start();

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: ../login.php");
    exit;
}

$identifier = is_string($_POST["identifier"] ?? null) ? trim($_POST["identifier"]) : '';
$submittedPassword = is_string($_POST["password"] ?? null) ? $_POST["password"] : '';
if ($identifier === "" || $submittedPassword === "") {
    header("Location: ../login.php?error=empty");
    exit;
}

require_once __DIR__ . '/../includes/login_identity.php';
require_once __DIR__ . '/../config/db.php';
$isEmail = filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false && strlen($identifier) <= 190;
if ($isEmail) {
    // Restore the established email sign-in path while retaining phone login
    // for new accounts that intentionally do not collect email at signup.
    $emailIdentity = strtolower(trim($identifier));
    $lookupSql = "SELECT id, full_name, phone, email, password, role FROM users WHERE email_identity = ? OR LOWER(TRIM(email)) = ? LIMIT 2";
} else {
    [$phone1, $phone2, $phone3] = vayuma_login_phone_variants($identifier);
    if ($phone1 === null) {
        header("Location: ../login.php?error=invalid");
        exit;
    }
    $lookupSql = "SELECT id, full_name, phone, email, password, role FROM users WHERE phone_identity = ? OR REPLACE(phone_identity, '.', '') IN (?, ?, ?) LIMIT 2";
}
try {
    $stmt = $conn->prepare($lookupSql);
    if (!$stmt) throw new RuntimeException('Login query unavailable');
    if ($isEmail) {
        $stmt->bind_param('ss', $emailIdentity, $emailIdentity);
    } else {
        $stmt->bind_param("ssss", $phone1, $phone1, $phone2, $phone3);
    }
    if (!$stmt->execute()) throw new RuntimeException('Login query unavailable');
    $result = $stmt->get_result();
    if (!$result) throw new RuntimeException('Login query unavailable');
    $user = $result->fetch_assoc();
    // Never authenticate an ambiguous identity.
    $ambiguous = $user && $result->fetch_assoc();
    if ($ambiguous) $user = null;
    $stmt->close();
} catch (Throwable $e) {
    error_log('VAYUMA login query failed.');
    http_response_code(503);
    exit('VAYUMA is temporarily unavailable. Please try again later.');
}

// Accounts deactivated in Staff Access carry this prefix on the stored hash
// (includes/account_admin.php). Say so only to someone who knows the password.
$deactivatedPrefix = '!vayuma-disabled:';
if ($user && is_string($user['password'] ?? null) && strncmp($user['password'], $deactivatedPrefix, strlen($deactivatedPrefix)) === 0) {
    $innerHash = substr($user['password'], strlen($deactivatedPrefix));
    header('Location: ../login.php?error=' . (password_verify($submittedPassword, $innerHash) ? 'deactivated' : 'invalid'));
    exit;
}
$submittedPasswordMatches = $user && is_string($user['password'] ?? null) && password_verify($submittedPassword, $user['password']);
if (!$submittedPasswordMatches) {
    // Temporary opt-in operational diagnostic: no identities, passwords, hashes,
    // request metadata or user-supplied values are written to the log.
    if (getenv('VAYUMA_AUTH_DIAGNOSTICS') === '1') {
        $stage = $ambiguous ? 'ambiguous' : (!$user ? 'no_match' : 'password_verification_failed');
        error_log('VAYUMA login diagnostic: ' . $stage);
    }
    header("Location: ../login.php?error=invalid");
    exit;
}

$role = strtolower(trim($user["role"] ?? ""));
$allowed_roles = [
    "farmer", "buyer", "consumer", "transport_provider", "input_supplier",
    "manufacturer", "warehouse_provider", "retailer", "agribusiness", "cooperative",
    "researcher", "extension_officer", "veterinary_officer", "financial_institution",
    "insurance_provider", "government_officer", "ngo_partner", "agricultural_service_provider",
    "strategic_partner",
];

// Newly registered accounts have no role until the user completes onboarding.
if ($role !== '' && !in_array($role, $allowed_roles, true)) {
    header("Location: ../login.php?error=profile");
    exit;
}

session_regenerate_id(true);
$_SESSION["user_id"] = (int) $user["id"];
$_SESSION["full_name"] = $user["full_name"];
$_SESSION["phone"] = $user["phone"];
$_SESSION["email"] = $user["email"];
$_SESSION["role"] = $role;
$_SESSION["logged_in"] = true;
$_SESSION["vayuma_auth_fingerprint"] = hash('sha256', 'vayuma-session-password-v1:' . $user['password']);

/* Activation first: a newly signed-in (or newly claimed) account goes to
   Subscriptions & Billing to claim the 61-day free plan before opening the
   workspace. Accounts that already have working access continue normally. */
try {
    if (is_file(__DIR__ . '/../lib/subscription_lib.php')) {
        require_once __DIR__ . '/../lib/subscription_lib.php';
    }
    if (function_exists('ensure_user_subscription') && function_exists('subscription_is_accessible')) {
        $activationSub = ensure_user_subscription($conn, (int)$user['id'], $role);
        if ($activationSub !== null && !subscription_is_accessible($activationSub) && ($activationSub['plan_type'] ?? '') === 'paid') {
            header('Location: ../subscription.php');
            exit;
        }
    }
} catch (Throwable $activationError) {
    // Subscription routing must never block a valid sign-in; the subscription
    // guard performs the authoritative check on the next page.
    error_log('VAYUMA subscription activation routing unavailable.');
}

// Claimed farmers complete their own profile before subscription/dashboard routing.
// Onboarding is active at all times (see includes/onboarding_config.php); the
// helper is loaded only where it exists so reduced mock/embedded trees keep working.
if ($role === 'farmer' && is_file(__DIR__ . '/../includes/onboarding_config.php')) {
    require_once __DIR__ . '/../includes/onboarding_config.php';
}
if ($role === 'farmer' && function_exists('vayuma_onboarding_claim_enabled') && vayuma_onboarding_claim_enabled()) {
    try {
        $claimUserId = (int)$user['id'];
        $claimStmt = $conn->prepare('SELECT r.id FROM onboarding_records r WHERE r.claimed_by_user_id=? AND NOT EXISTS (SELECT 1 FROM farmer_profiles fp WHERE fp.user_id=r.claimed_by_user_id) LIMIT 1');
        $claimStmt->bind_param('i', $claimUserId); $claimStmt->execute(); $needsProfile = $claimStmt->get_result()->fetch_assoc(); $claimStmt->close();
        if ($needsProfile) { header('Location: ../profile_setup.php'); exit; }
    } catch (Throwable $e) {
        // Optional claimed-record prefill/routing must not block a valid login
        // on a deployment that has not applied the onboarding schema yet.
        error_log('VAYUMA claimed profile lookup unavailable; continuing normal farmer routing.');
    }
}

/* Resume-where-you-left-off: a farmer who abandoned the guided farm-setup
   wizard returns to their exact next step instead of being dropped on a
   dashboard (or bounced by the subscription guard). Only a started, still
   incomplete wizard triggers this; failures fall back to normal routing. */
if ($role === 'farmer') {
    try {
        $resumeStmt = $conn->prepare('SELECT current_step, review_done FROM farmer_onboarding_progress WHERE user_id = ? LIMIT 1');
        if ($resumeStmt) {
            $resumeUserId = (int)$user['id'];
            $resumeStmt->bind_param('i', $resumeUserId);
            $resumeStmt->execute();
            $resumeRow = $resumeStmt->get_result()->fetch_assoc();
            $resumeStmt->close();
            $resumeStep = (string)($resumeRow['current_step'] ?? '');
            /*
             * Prefer the authoritative resume point (farmer_intelligence_profiles,
             * which is what the dashboard gate uses) so signing in returns a farmer to
             * the same journey the gate would send them into. The legacy ledger is
             * written with four different vocabularies by three flows — 'baseline'
             * here, 'crops'/'value' from the conversational onboarding, 'done' from the
             * wizard — so a farmer who abandoned those flows was silently dropped on
             * the dashboard instead of resumed.
             */
            $resumeHref = null;
            if (is_file(__DIR__ . '/../includes/dashboard_sync.php')) {
                require_once __DIR__ . '/../includes/dashboard_sync.php';
                $setupGate = vayuma_setup_gate_state($conn, $resumeUserId);
                if (is_array($setupGate) && empty($setupGate['setup_completed_at'])) {
                    $resumeHref = '../setup_wizard.php?step=' . max(1, min(3, (int)$setupGate['setup_current_step']));
                }
            }
            if ($resumeHref === null && $resumeRow
                && (int)($resumeRow['review_done'] ?? 0) !== 1
                && in_array($resumeStep, ['identity', 'location', 'baseline'], true)) {
                $resumeHref = '../farm_setup.php?step=' . $resumeStep . '&start=1';
            }
            if ($resumeHref !== null) { header('Location: ' . $resumeHref); exit; }
        }
    } catch (Throwable $resumeException) {
        error_log('VAYUMA onboarding resume lookup unavailable.');
    }
}

$pending = $_SESSION['pending_feature'] ?? '';
if (is_string($pending) && ($pending === 'ai' || ($role !== '' && in_array($pending, ['climate', 'soil'], true)))) {
    header('Location: ../feature_access.php?feature=' . $pending);
} else {
    header('Location: ' . ($role === '' ? '../role.php' : '../dashboard.php'));
}
exit;
