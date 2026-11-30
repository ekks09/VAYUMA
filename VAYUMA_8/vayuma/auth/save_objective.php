<?php
/**
 * VAYUMA — Farm objective actions (Phase 7 UX tranche).
 * create / progress / achieve / close — all farmer-owned, CSRF'd, user-scoped.
 * A missing migration produces an honest notice, never a silent failure.
 */
session_start();
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../lib/farm_objectives.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: ../login.php');
    exit;
}
$userId = (int)$_SESSION['user_id'];
$returnTo = (string)($_POST['return_to'] ?? 'farmer_dashboard.php');
$return = preg_match('/^[a-zA-Z0-9._-]+\.php$/', $returnTo) ? $returnTo : 'farmer_dashboard.php';

function objective_back(string $return, string $key, string $message): void
{
    $_SESSION[$key] = $message;
    header('Location: ../' . $return);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !vayuma_csrf_valid()) {
    objective_back($return, 'objective_notice_error', 'Your session expired. Please try again.');
}

$action = (string)($_POST['action'] ?? '');
$objectiveId = (int)($_POST['objective_id'] ?? 0);

if ($action === 'create') {
    $title = trim((string)($_POST['title'] ?? ''));
    if ($title === '') {
        objective_back($return, 'objective_notice_error', 'Write the objective you want to track.');
    }
    $farmId = (int)($_POST['farm_id'] ?? 0);
    $farmOk = false;
    if ($farmId > 0) {
        try {
            $farmStmt = $conn->prepare('SELECT id FROM farms WHERE id = ? AND user_id = ? LIMIT 1');
            if ($farmStmt) {
                $farmStmt->bind_param('ii', $farmId, $userId);
                $farmStmt->execute();
                $farmOk = (bool)$farmStmt->get_result()->fetch_assoc();
                $farmStmt->close();
            }
        } catch (Throwable $farmError) { $farmOk = false; }
    }
    $id = vayuma_objectives_create($conn, $userId, $title, (string)($_POST['target_note'] ?? ''), (string)($_POST['due_date'] ?? '') ?: null, $farmOk ? $farmId : null);
    objective_back($return, $id ? 'objective_notice' : 'objective_notice_error', $id ? 'Objective added. It stays on your dashboard until you achieve it.' : 'Objectives are not available yet — the farm_objectives migration has not been applied on this server.');
}

if (in_array($action, ['progress', 'achieve', 'close'], true) && $objectiveId > 0) {
    $ok = vayuma_objectives_update($conn, $userId, $objectiveId, $action, (int)($_POST['progress'] ?? 0));
    $messages = [
        'progress' => $ok ? 'Progress updated — reported by you, as always.' : 'That objective could not be updated (it may already be achieved or closed).',
        'achieve' => $ok ? 'Objective achieved. Well done — that is real progress on the farm.' : 'That objective could not be marked achieved.',
        'close' => $ok ? 'Objective closed.' : 'That objective could not be closed.',
    ];
    objective_back($return, $ok ? 'objective_notice' : 'objective_notice_error', $messages[$action]);
}
objective_back($return, 'objective_notice_error', 'Unknown objective action.');
