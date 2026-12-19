<?php
/**
 * VAYUMA — legacy verification mutation endpoint.
 *
 * Kept for compatibility, but it no longer owns any decision logic: it runs
 * the same includes/verification_decision.php engine as the Verification
 * Centre (admin gate + CSRF + transition matrix + eligibility + FOR UPDATE
 * + dual audit + applicant notification), so this path can never record an
 * unreviewed, unaudited or conflicting decision.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/admin.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/account_admin.php';
require_once __DIR__ . '/../includes/verification_decision.php';
require_once __DIR__ . '/../lib/farm_notifications.php';
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true || !vayuma_admin_panel_access()) {
    http_response_code(403); exit('Forbidden.');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !vayuma_csrf_valid()) {
    http_response_code(400); exit('Invalid or expired form security token. Refresh and try again.');
}
$target = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$status = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
$note = trim((string)($_POST['decision_note'] ?? ''));
if ($target === false || $target === null || !in_array($status, ['verified', 'rejected'], true)) {
    http_response_code(400); exit('Invalid verification update.');
}
// Resolve the stakeholder profile for this user through the shared engine
// (the engine re-reads and locks the row itself).
$profileId = 0;
$stmt = $conn->prepare('SELECT id FROM stakeholder_profiles WHERE user_id = ? LIMIT 1');
if ($stmt) {
    $stmt->bind_param('i', $target);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($row) $profileId = (int)$row['id'];
}
if ($profileId < 1) {
    http_response_code(404); exit('Stakeholder profile not found.');
}
$result = vayuma_verification_decide($conn, $profileId, $status, $note, (int)$_SESSION['user_id']);
if (!$result['ok']) {
    http_response_code((int)$result['code']);
    exit((string)$result['error']);
}
header('Location: ../admin_verification.php?status=' . urlencode($status) . '&updated=' . ($result['changed'] ? '1' : '0'));
exit;
