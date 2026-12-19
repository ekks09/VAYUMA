<?php
/**
 * VAYUMA — Verification Centre decision endpoint (approve / reject / return).
 * Thin wrapper over includes/verification_decision.php: the single engine
 * owns permission-adjacent validation, the transition matrix, eligibility,
 * FOR UPDATE row locking, both audit trails and the applicant notification.
 * Success redirects (Post/Redirect/Get) so the UI reloads from the database;
 * failures redirect with a machine-readable error code the page explains —
 * never a silent failure, never a client-side-only approval.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/admin.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/account_admin.php';
require_once __DIR__ . '/../includes/verification_decision.php';
require_once __DIR__ . '/../lib/farm_notifications.php';
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true || !vayuma_admin_panel_access()) {
    http_response_code(403); exit('Forbidden: administrator access required.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !vayuma_csrf_valid()) {
    http_response_code(400); exit('Invalid or expired form security token. Go back, refresh the page and try again.');
}
$profileId = (int)($_POST['profile_id'] ?? 0);
$newStatus = (string)($_POST['status'] ?? '');
$note = trim((string)($_POST['decision_note'] ?? ''));
$role = (string)($_POST['return_role'] ?? '');
if (!preg_match('/^[a-z_]{0,40}$/', $role)) $role = '';
$adminId = (int)$_SESSION['user_id'];

$result = vayuma_verification_decide($conn, $profileId, $newStatus, $note, $adminId);
if (!$result['ok']) {
    // Redirect back with the machine code so the centre renders the real
    // server-side outcome (no fabricated success, no silent swallow).
    $query = http_build_query([
        'status' => $newStatus === 'verified' ? 'verified' : ($newStatus === 'rejected' ? 'rejected' : 'pending'),
        'role' => $role,
        'err' => (string)$result['code'],
        'missing' => implode(',', array_slice($result['missing'], 0, 6)),
        'updated' => '0',
    ]);
    header('Location: ../admin_verification.php?' . $query);
    exit;
}
$query = http_build_query([
    'status' => $newStatus,
    'role' => $role,
    'updated' => $result['changed'] ? '1' : '0',
    'noop' => $result['changed'] ? '0' : '1',
]);
header('Location: ../admin_verification.php?' . $query);
exit;
