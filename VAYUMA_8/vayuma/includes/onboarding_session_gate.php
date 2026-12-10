<?php
/** Session gate for staff pages that edit onboarding records: the page is
 *  only reachable while the signed-in staff member has unlocked Staff Access
 *  on onboarding.php in this session. The unlock UI itself stays on
 *  onboarding.php; here we only verify and redirect. */

function vayuma_onboarding_session_gate($conn): int
{
    if (($_SESSION['logged_in'] ?? false) !== true || !isset($_SESSION['user_id'])) {
        header('Location: ../login.php');
        exit;
    }
    $staffId = (int)$_SESSION['user_id'];
    $staffKey = getenv('VAYUMA_STAFF_ONBOARD_KEY');
    $keyFingerprint = is_string($staffKey) && $staffKey !== '' ? hash('sha256', $staffKey) : '';
    unset($staffKey);
    if (($_SESSION['onboarding_unlocked_user_id'] ?? null) !== $staffId
        || $keyFingerprint === ''
        || !is_string($_SESSION['onboarding_key_fingerprint'] ?? null)
        || !hash_equals($keyFingerprint, $_SESSION['onboarding_key_fingerprint'])) {
        unset($_SESSION['onboarding_unlocked_user_id'], $_SESSION['onboarding_key_fingerprint']);
        header('Location: ../onboarding.php');
        exit;
    }
    require_once __DIR__ . '/onboarding_config.php';
    if (!vayuma_onboarding_staff_authorized($conn, $staffId)) {
        http_response_code(403);
        exit('This account is not authorized for staff onboarding.');
    }
    return $staffId;
}
