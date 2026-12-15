<?php
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/admin.php';
require_once __DIR__ . '/../includes/account_admin.php';
require_once __DIR__ . '/../includes/csrf.php';
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true || !vayuma_admin_panel_access()) {
    http_response_code(403);
    exit('Forbidden.');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !vayuma_csrf_valid()) {
    http_response_code(400);
    exit('Invalid or expired form security token. Refresh and try again.');
}
$target = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$status = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
if ($target === false || $target === null || !in_array($status, ['verified', 'rejected'], true)) {
    http_response_code(400);
    exit('Invalid verification update.');
}
$stmt = $conn->prepare('UPDATE stakeholder_profiles SET verification_status=? WHERE user_id=?');
if (!$stmt) {
    http_response_code(503);
    exit('Verification is temporarily unavailable.');
}
$stmt->bind_param('si', $status, $target);
if (!$stmt->execute()) {
    $stmt->close();
    http_response_code(503);
    exit('Verification could not be saved.');
}
$stmt->close();
header('Location: ../admin.php');
exit;
