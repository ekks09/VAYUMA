<?php
/** VAYUMA Phase 7 — Crop health check PDF download.
 *
 * Serves a dependency-free PDF of a photo health check assessment.
 * CSRF-free GET (read-only, user-scoped). No new tables.
 */

session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/lib/crop_health.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}
if (($_SESSION['role'] ?? '') !== 'farmer') {
    header('Location: dashboard.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$recId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($recId === false || $recId === null) {
    http_response_code(400);
    exit('Invalid report.');
}

$pdf = vayuma_crop_health_pdf($conn, $userId, $recId);
if ($pdf === false) {
    http_response_code(404);
    exit('Report not found.');
}

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="vayuma_crop_health_' . $recId . '.pdf"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: private, no-store, max-age=0');
echo $pdf;
exit;
