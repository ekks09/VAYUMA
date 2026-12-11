<?php
/**
 * VAYUMA — Harvest log handler (Phase A).
 * Records one harvest row for an OWNED crop. The farm id is resolved
 * server-side from the crop — never trusted from the request.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../lib/farm_season.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Location: ../crops_enterprises.php'); exit; }
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: ../login.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'farmer') { http_response_code(403); exit('Access denied.'); }
if (!vayuma_csrf_valid()) {
    $_SESSION['crops_flash'] = 'Your session expired. Refresh the page and try again.';
    header('Location: ../crops_enterprises.php'); exit;
}

$userId = (int)$_SESSION['user_id'];
$farmId = (int)($_POST['farm_id'] ?? 0);
$back = static function (int $farmId) {
    header('Location: ../crops_enterprises.php' . ($farmId > 0 ? '?farm_id=' . $farmId : ''));
    exit;
};

try {
    $out = vayuma_harvest_save($conn, $userId, [
        'crop_id' => (int)($_POST['crop_id'] ?? 0),
        'quantity' => $_POST['quantity'] ?? null,
        'quantity_unit' => (string)($_POST['quantity_unit'] ?? ''),
        'harvest_date' => (string)($_POST['harvest_date'] ?? ''),
        'notes' => trim((string)($_POST['notes'] ?? '')),
        'plot_id' => $_POST['plot_id'] ?? null,
    ]);
    if ($out['ok']) {
        $_SESSION['fd_save_flash'] = ['ok', 'Harvest saved — your season report and market suggestions now include it.'];
        $savedOk = true;
    } else {
        $_SESSION['crops_flash'] = $out['error'];
    }
} catch (Throwable $e) {
    error_log('VAYUMA harvest log failed.');
    $_SESSION['crops_flash'] = 'We could not save that harvest. Check your connection and try again.';
}
if (!empty($savedOk)) {
    /* Success: land on the dashboard with a clear saved state. Errors fall
       through to $back() so the farmer keeps their form context. */
    header('Location: ../farmer_dashboard.php'); exit;
}
$back($farmId);
