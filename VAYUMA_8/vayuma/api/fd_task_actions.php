<?php
/** VAYUMA — command deck: task Remind Me (24h), Done (GPS + photo),
 *  notification cadence, crop selection, AI-suggested schedule. */
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../includes/csrf.php';

function fdj(string $msg = 'forbidden'): void { echo json_encode(['ok' => false, 'error' => $msg]); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fdj('method');
if ((int)($_SESSION['user_id'] ?? 0) < 1 || ($_SESSION['logged_in'] ?? false) !== true) fdj('auth');
if (!vayuma_csrf_valid()) fdj('csrf');
$userId = (int)$_SESSION['user_id'];
$action = (string)($_POST['action'] ?? '');

require_once __DIR__ . '/../config/db.php';
if (!isset($conn) || !$conn) fdj('database unavailable');

/** Upsert the user_karma prefs row (table may not exist until the sync runs). */
$fdPrefs = function (string $cadence, ?int $cropId) use ($conn, $userId): void {
    try {
        $st = $conn->prepare('INSERT INTO user_karma (user_id, notification_cadence, selected_crop_id) VALUES (?,?,?) ON DUPLICATE KEY UPDATE notification_cadence = VALUES(notification_cadence), selected_crop_id = VALUES(selected_crop_id)');
        if (!$st) return;
        $st->bind_param('isi', $userId, $cadence, $cropId);
        $st->execute();
        $st->close();
    } catch (Throwable $e) { /* optional table */ }
};

if ($action === 'cadence') {
    $cad = ((string)($_POST['cadence'] ?? '')) === 'high_only' ? 'high_only' : 'all';
    $fdPrefs($cad, null);
    echo json_encode(['ok' => true]);
    exit;
}
if ($action === 'select_crop') {
    $cropId = (int)($_POST['crop_id'] ?? 0);
    try {
        $st = $conn->prepare('SELECT notification_cadence FROM user_karma WHERE user_id = ? LIMIT 1');
        $cad = 'all';
        if ($st) { $st->bind_param('i', $userId); $st->execute(); $r = $st->get_result()->fetch_assoc(); $st->close(); if ($r) $cad = (string)($r['notification_cadence'] ?? 'all'); }
    } catch (Throwable $e) { $cad = 'all'; }
    $fdPrefs($cad, $cropId > 0 ? $cropId : null);
    echo json_encode(['ok' => true]);
    exit;
}

$taskId = (int)($_POST['task_id'] ?? 0);
if ($taskId < 1) fdj('task required');

if ($action === 'remind') {
    $on = ((string)($_POST['on'] ?? '1')) === '1' ? 1 : 0;
    $st = $conn->prepare('UPDATE farmer_daily_tasks SET remind_24h = ?, remind_at = IF(? = 1, DATE_SUB(CONCAT(task_date, \' 07:00:00\'), INTERVAL 24 HOUR), NULL) WHERE id = ? AND user_id = ?');
    if (!$st) fdj('tasks unavailable');
    $st->bind_param('iiii', $on, $on, $taskId, $userId);
    $ok = false; try { $ok = $st->execute(); } catch (Throwable $e) { $ok = false; }
    $st->close();
    if (!$ok) fdj('could not save reminder');
    echo json_encode(['ok' => true]);
    exit;
}

if ($action === 'done') {
    $lat = is_numeric($_POST['gps_lat'] ?? null) ? round((float)$_POST['gps_lat'], 7) : null;
    $lng = is_numeric($_POST['gps_lng'] ?? null) ? round((float)$_POST['gps_lng'], 7) : null;
    $st = $conn->prepare('UPDATE farmer_daily_tasks SET is_completed = 1, completed_at = NOW(), completed_lat = ?, completed_lng = ? WHERE id = ? AND user_id = ?');
    if (!$st) fdj('tasks unavailable');
    $st->bind_param('ddii', $lat, $lng, $taskId, $userId);
    $ok = false; try { $ok = $st->execute(); } catch (Throwable $e) { $ok = false; }
    $st->close();
    if (!$ok) fdj('could not complete task');
    echo json_encode(['ok' => true, 'gps' => $lat !== null]);
    exit;
}

if ($action === 'photo') {
    if (empty($_FILES['photo']['tmp_name']) || !is_uploaded_file($_FILES['photo']['tmp_name'])) fdj('photo required');
    if ($_FILES['photo']['size'] > 5 * 1024 * 1024) fdj('photo too large (max 5 MB)');
    $fin = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
    $detected = $fin ? finfo_file($fin, $_FILES['photo']['tmp_name']) : (string)($_FILES['photo']['type'] ?? '');
    if ($fin) finfo_close($fin);
    $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extMap[$detected])) fdj('photo must be JPEG, PNG or WebP');
    $dir = __DIR__ . '/../assets/uploads/field-photos';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $name = 'tp_' . $userId . '_' . bin2hex(random_bytes(8)) . '.' . $extMap[$detected];
    if (!@move_uploaded_file($_FILES['photo']['tmp_name'], $dir . '/' . $name)) fdj('photo upload failed');
    $path = 'assets/uploads/field-photos/' . $name;
    $st = $conn->prepare('UPDATE farmer_daily_tasks SET photo_path = ? WHERE id = ? AND user_id = ?');
    if (!$st) fdj('tasks unavailable');
    $st->bind_param('sii', $path, $taskId, $userId);
    $ok = false; try { $ok = $st->execute(); } catch (Throwable $e) { $ok = false; }
    $st->close();
    if (!$ok) fdj('could not attach photo');
    echo json_encode(['ok' => true, 'path' => $path]);
    exit;
}

if ($action === 'schedule') {
    $date = trim((string)($_POST['date'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fdj('valid date required');
    $st = $conn->prepare('SELECT id FROM farms WHERE user_id = ? AND status = "active" ORDER BY id LIMIT 1');
    $st->bind_param('i', $userId); $st->execute();
    $farmId = (int)($st->get_result()->fetch_assoc()['id'] ?? 0); $st->close();
    if ($farmId < 1) fdj('no active farm');
    $title = 'Manual weeding (suggested by VAYUMA)';
    $src = 'custom_objective';
    $st = $conn->prepare('INSERT INTO farmer_daily_tasks (user_id, farm_id, task_date, title, guidance_note, task_source, priority, remind_24h) VALUES (?,?,?,?,?,?,"high",1) ON DUPLICATE KEY UPDATE remind_24h = 1');
    if (!$st) fdj('tasks unavailable');
    $tip = 'Weed on schedule to protect your yield.';
    $st->bind_param('iissss', $userId, $farmId, $date, $title, $tip, $src);
    $ok = false; try { $ok = $st->execute(); } catch (Throwable $e) { $ok = false; }
    $st->close();
    if (!$ok) fdj('could not schedule task');
    echo json_encode(['ok' => true]);
    exit;
}

fdj('unknown action');
