<?php
/**
 * VAYUMA TRIX — Save an onboarding step action (complete / skip).
 * POST handler.
 */
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/role_onboarding.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php?return_to=onboarding.php');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !vayuma_csrf_valid()) {
    $_SESSION['onboarding_notice'] = 'Your request expired. Please try again.';
    $_SESSION['onboarding_notice_type'] = 'error';
    header('Location: onboarding.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$role = (string)($_SESSION['role'] ?? '');
$action = (string)($_POST['action'] ?? '');
$step = (string)($_POST['step'] ?? '');

$result = ['ok' => false, 'error' => 'Choose a valid action.'];
if ($action === 'complete') {
    $result = vayuma_role_onboarding_complete_step($conn, $userId, $role, $step);
} elseif ($action === 'skip') {
    $result = vayuma_role_onboarding_skip_step($conn, $userId, $role, $step);
}

if (!empty($result['ok'])) {
    $_SESSION['onboarding_notice'] = $result['status'] === 'completed'
        ? 'Setup complete — your workspace is personalized.'
        : 'Progress saved.';
    $_SESSION['onboarding_notice_type'] = 'success';
} else {
    $_SESSION['onboarding_notice'] = $result['error'] ?? 'Could not update your progress.';
    $_SESSION['onboarding_notice_type'] = 'error';
}
header('Location: onboarding.php');
exit;
