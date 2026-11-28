<?php
/**
 * VAYUMA TRIX — Save a produce passport action (create / verify).
 * POST handler.
 */
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/trust_engine.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php?return_to=produce_passport.php');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !vayuma_csrf_valid()) {
    $_SESSION['passport_notice'] = 'Your request expired. Please try again.';
    $_SESSION['passport_notice_type'] = 'error';
    header('Location: produce_passport.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$action = (string)($_POST['action'] ?? '');

if ($action === 'create') {
    $crop = trim((string)($_POST['crop'] ?? ''));
    $harvestDate = trim((string)($_POST['harvest_date'] ?? ''));
    $county = trim((string)($_POST['county'] ?? ''));
    $farmLocation = trim((string)($_POST['farm_location'] ?? ''));
    $inputRaw = trim((string)($_POST['input_logs'] ?? ''));
    $inputLogs = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $inputRaw) ?: []), static fn($l) => $l !== ''));

    $location = $farmLocation !== '' ? $farmLocation : $county;
    $result = vayuma_trust_provenance_create($conn, $userId, $crop, $harvestDate, $location, $inputLogs);
    if ($result['ok']) {
        $_SESSION['passport_notice'] = 'Produce record created. Batch code: ' . $result['code'] . ' — share it so buyers can verify origin.';
        $_SESSION['passport_notice_type'] = 'success';
    } else {
        $_SESSION['passport_notice'] = $result['error'] ?? 'The produce record could not be saved.';
        $_SESSION['passport_notice_type'] = 'error';
    }
} elseif ($action === 'verify') {
    $recordId = (int)($_POST['record_id'] ?? 0);
    $ok = vayuma_trust_provenance_verify($conn, $userId, $recordId);
    $_SESSION['passport_notice'] = $ok ? 'Record verified — it is now traceable and trust-badged.' : 'That record could not be verified.';
    $_SESSION['passport_notice_type'] = $ok ? 'success' : 'error';
} else {
    $_SESSION['passport_notice'] = 'Choose a valid action.';
    $_SESSION['passport_notice_type'] = 'error';
}
header('Location: produce_passport.php');
exit;
