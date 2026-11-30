<?php
/**
 * VAYUMA — Notification preferences (Phase 7, Milestone 7.3).
 * Stores the member's quiet hours and daily notification cap. The writer in
 * lib/farm_notifications.php honours them ('urgent' always delivers).
 * POST + CSRF; missing migration produces an honest, actionable notice.
 */
session_start();
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../config/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: ../login.php');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !vayuma_csrf_valid()) {
    $_SESSION['notif_prefs_notice'] = 'Your session expired. Refresh notifications and try again.';
    $_SESSION['notif_prefs_ok'] = false;
    header('Location: ../notifications.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];

function vayuma_time_valid(string $value): bool
{
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value)) return false;
    return true;
}

$start = trim((string)($_POST['quiet_hours_start'] ?? ''));
$end = trim((string)($_POST['quiet_hours_end'] ?? ''));
$capRaw = trim((string)($_POST['max_per_day'] ?? '20'));

if ($start !== '' && !vayuma_time_valid($start)) {
    $_SESSION['notif_prefs_notice'] = 'Quiet-hours start must be a time like 22:00.';
    $_SESSION['notif_prefs_ok'] = false;
    header('Location: ../notifications.php');
    exit;
}
if ($end !== '' && !vayuma_time_valid($end)) {
    $_SESSION['notif_prefs_notice'] = 'Quiet-hours end must be a time like 06:00.';
    $_SESSION['notif_prefs_ok'] = false;
    header('Location: ../notifications.php');
    exit;
}
$cap = (int)$capRaw;
if ($cap < 1 || $cap > 50) {
    $_SESSION['notif_prefs_notice'] = 'The daily notification limit must be between 1 and 50.';
    $_SESSION['notif_prefs_ok'] = false;
    header('Location: ../notifications.php');
    exit;
}
if (($start === '') !== ($end === '')) {
    $_SESSION['notif_prefs_notice'] = 'Set both quiet-hours times, or clear both to receive notifications any time.';
    $_SESSION['notif_prefs_ok'] = false;
    header('Location: ../notifications.php');
    exit;
}

try {
    $stmt = $conn->prepare(
        'INSERT INTO ai_notification_prefs (user_id, quiet_hours_start, quiet_hours_end, max_per_day)
         VALUES (?,?,?,?)
         ON DUPLICATE KEY UPDATE quiet_hours_start = VALUES(quiet_hours_start), quiet_hours_end = VALUES(quiet_hours_end), max_per_day = VALUES(max_per_day), updated_at = NOW()'
    );
    if (!$stmt) throw new RuntimeException('prepare failed');
    $startDb = $start !== '' ? $start : null;
    $endDb = $end !== '' ? $end : null;
    $stmt->bind_param('issi', $userId, $startDb, $endDb, $cap);
    $stmt->execute();
    $stmt->close();
    $_SESSION['notif_prefs_notice'] = 'Notification preferences saved. Urgent alerts always reach you.';
    $_SESSION['notif_prefs_ok'] = true;
} catch (Throwable $e) {
    error_log('Notification preferences unavailable: ' . $e->getMessage());
    $_SESSION['notif_prefs_notice'] = 'Preferences are not available yet — the AI foundation migration has not been applied on this server.';
    $_SESSION['notif_prefs_ok'] = false;
}
header('Location: ../notifications.php');
exit;
