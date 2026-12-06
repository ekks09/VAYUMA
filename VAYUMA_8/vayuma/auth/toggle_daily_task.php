<?php
/**
 * VAYUMA — Synced daily checklist toggle (no-JS friendly).
 * Flips one OWNED farmer_daily_tasks row's completion state and returns to
 * the dashboard schedule. Ownership verified server-side; CSRF enforced.
 * Completed rows are preserved by the next sync (never regenerated over).
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Location: ../farmer_dashboard.php'); exit; }
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: ../login.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'farmer') { http_response_code(403); exit('Access denied.'); }
if (!vayuma_csrf_valid()) { header('Location: ../farmer_dashboard.php#dash-calendar'); exit; }

$userId = (int)$_SESSION['user_id'];
$taskId = (int)($_POST['task_id'] ?? 0);
$done = ($_POST['done'] ?? '') === '1' ? 1 : 0;

try {
    // Ownership first: the task must belong to this account.
    $get = $conn->prepare('SELECT id FROM farmer_daily_tasks WHERE id=? AND user_id=? LIMIT 1');
    if (!$get) throw new RuntimeException('Task unavailable');
    $get->bind_param('ii', $taskId, $userId);
    $get->execute();
    $owned = $taskId > 0 && (bool)$get->get_result()->fetch_assoc();
    $get->close();
    if ($owned) {
        if ($done === 1) {
            $completedAt = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d H:i:s');
            $upd = $conn->prepare('UPDATE farmer_daily_tasks SET is_completed=1, completed_at=? WHERE id=? AND user_id=?');
            if (!$upd) throw new RuntimeException('Task unavailable');
            $upd->bind_param('sii', $completedAt, $taskId, $userId);
        } else {
            $upd = $conn->prepare('UPDATE farmer_daily_tasks SET is_completed=0, completed_at=NULL WHERE id=? AND user_id=?');
            if (!$upd) throw new RuntimeException('Task unavailable');
            $upd->bind_param('ii', $taskId, $userId);
        }
        $upd->execute();
        $upd->close();
    }
} catch (Throwable $e) {
    error_log('VAYUMA daily task toggle failed.');
}
header('Location: ../farmer_dashboard.php#dash-calendar');
exit;
