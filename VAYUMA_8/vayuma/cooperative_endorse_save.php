<?php
/**
 * VAYUMA TRIX — Save a cooperative endorsement action (endorse / revoke).
 * POST handler.
 */
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/trust_engine.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php?return_to=cooperative_endorse.php');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !vayuma_csrf_valid()) {
    $_SESSION['endorse_notice'] = 'Your request expired. Please try again.';
    $_SESSION['endorse_notice_type'] = 'error';
    header('Location: cooperative_endorse.php');
    exit;
}

$cooperativeId = (int)$_SESSION['user_id'];
$action = (string)($_POST['action'] ?? '');
$targetId = (int)($_POST['user_id'] ?? 0);

if ($action === 'endorse') {
    $type = (string)($_POST['endorsement_type'] ?? 'trusted_partner');
    $result = vayuma_trust_endorse_create($conn, $cooperativeId, $targetId, $type, '');
    $_SESSION['endorse_notice'] = $result['ok'] ? 'Member endorsed — the trust badge is now live.' : ($result['error'] ?? 'Could not create the endorsement.');
    $_SESSION['endorse_notice_type'] = $result['ok'] ? 'success' : 'error';
} elseif ($action === 'revoke') {
    // Revoke all active endorsements for this member by this cooperative.
    try {
        $stmt = $conn->prepare("UPDATE cooperative_endorsements SET status='revoked' WHERE cooperative_id=? AND endorsed_user_id=? AND status='active'");
        $stmt->bind_param('ii', $cooperativeId, $targetId);
        $ok = $stmt->execute(); $stmt->close();
    } catch (Throwable $e) { $ok = false; }
    $_SESSION['endorse_notice'] = $ok ? 'Endorsement revoked.' : 'Could not revoke the endorsement.';
    $_SESSION['endorse_notice_type'] = $ok ? 'success' : 'error';
} else {
    $_SESSION['endorse_notice'] = 'Choose a valid action.';
    $_SESSION['endorse_notice_type'] = 'error';
}
header('Location: cooperative_endorse.php');
exit;
