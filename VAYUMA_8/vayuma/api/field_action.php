<?php
/**
 * VAYUMA — Offline field-action endpoint (master spec 5.2).
 *
 * POST csrf_token + action + idempotency_key (from the offline queue):
 *   advance_stage       crop_id                       (farmer, owns crop)
 *   log_livestock       farm_id, crop_id?, log_date, milk_litres?, eggs_count?, feed_stock_days?
 *   community_follow    target_user_id                (setup gate)
 *   community_comment   post_id, parent_id?, body     (setup gate)
 *   community_inquiry   target_user_id, post_id?, subject, message (setup gate)
 * → JSON { ok } or { ok:false, error }.
 *
 * Every mutation is applied exactly once per idempotency_key
 * (synced_mutations): a queued retry after reconnect can never advance a
 * stage twice, double-log milk, or duplicate a comment/inquiry. The
 * classic full-page POST handlers on farmer_dashboard.php /
 * farmer_community.php remain the no-JS fallback and share the same
 * ownership + validation rules.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/sync_idempotency.php';
require_once __DIR__ . '/../includes/farm_workspace.php';
require_once __DIR__ . '/../lib/farmer_hub_intelligence.php';
require_once __DIR__ . '/../lib/value_chain_community.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function vayuma_field_json(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    vayuma_field_json(405, ['ok' => false, 'error' => 'Method not allowed.']);
}
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    vayuma_field_json(401, ['ok' => false, 'error' => 'Please sign in again.']);
}
if (!vayuma_csrf_valid()) {
    vayuma_field_json(403, ['ok' => false, 'error' => 'Your session expired. Refresh the page and try again.']);
}

$userId = (int)$_SESSION['user_id'];
$role = strtolower((string)($_SESSION['role'] ?? ''));
$action = trim((string)($_POST['action'] ?? ''));
$syncKey = vayuma_sync_key($_POST);

if (!in_array($action, ['advance_stage', 'set_stage', 'log_livestock', 'community_follow', 'community_comment', 'community_inquiry'], true)) {
    vayuma_field_json(400, ['ok' => false, 'error' => 'Unknown action.']);
}
if (vayuma_sync_seen($conn, $userId, $syncKey)) {
    vayuma_field_json(200, ['ok' => true, 'replayed' => true]);
}
$record = static function () use ($conn, $userId, $syncKey, $action): void {
    vayuma_sync_record($conn, $userId, $syncKey, 'field_action:' . $action);
};
$eatToday = static fn(): string => (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d');

try {
    if ($action === 'set_stage') {
        if ($role !== 'farmer') vayuma_field_json(403, ['ok' => false, 'error' => 'Farmer accounts only.']);
        $cropId = (int)($_POST['crop_id'] ?? 0);
        $next = trim((string)($_POST['stage'] ?? ''));
        if ($cropId < 1) vayuma_field_json(422, ['ok' => false, 'error' => 'Invalid crop.']);
        $stmt = $conn->prepare('SELECT fc.* FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE fc.id = ? AND f.user_id = ? AND f.status = "active" LIMIT 1');
        if (!$stmt) vayuma_field_json(500, ['ok' => false, 'error' => 'Service unavailable.']);
        $stmt->bind_param('ii', $cropId, $userId);
        $stmt->execute();
        $crop = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        if (!is_array($crop)) vayuma_field_json(404, ['ok' => false, 'error' => 'Crop not found.']);
        $livestock = (string)($crop['crop_category'] ?? '') === 'livestock';
        $order = $livestock ? ['young', 'growing', 'producing', 'sold_closed'] : ['planting', 'emergence', 'vegetative', 'flowering', 'harvest'];
        if (!in_array($next, $order, true)) vayuma_field_json(422, ['ok' => false, 'error' => 'Invalid stage.']);
        $stageMap = ['land_prep' => 0, 'planting' => 0, 'emergence' => 1, 'vegetative' => 2, 'flowering' => 3, 'grain_fill' => 4, 'harvest' => 4, 'post_harvest' => 4];
        $currentKey = (string)($crop['current_stage'] ?? '');
        $currentIndex = $livestock ? (array_search($currentKey, $order, true) ?: 0) : ($stageMap[$currentKey] ?? 0);
        $nextIndex = array_search($next, $order, true);
        if ($nextIndex === false || abs((int)$nextIndex - (int)$currentIndex) !== 1) vayuma_field_json(422, ['ok' => false, 'error' => 'Stage must move one step at a time.']);
        $upd = $conn->prepare('UPDATE farm_crops SET current_stage = ?, stage_updated_at = NOW() WHERE id = ?');
        if (!$upd) vayuma_field_json(500, ['ok' => false, 'error' => 'Service unavailable.']);
        $upd->bind_param('si', $next, $cropId);
        $ok = $upd->execute();
        $upd->close();
        if (!$ok) vayuma_field_json(500, ['ok' => false, 'error' => 'Stage update failed.']);
        vayuma_farm_activity_log($conn, (int)$crop['farm_id'], $userId, 'crop_stage_updated', (string)$crop['crop_name'] . ' moved to ' . $next);
        $record();
        vayuma_field_json(200, ['ok' => true, 'stage' => $next]);
    }

    if ($action === 'advance_stage') {
        if ($role !== 'farmer') vayuma_field_json(403, ['ok' => false, 'error' => 'Farmer accounts only.']);
        $cropId = (int)($_POST['crop_id'] ?? 0);
        if ($cropId < 1) vayuma_field_json(422, ['ok' => false, 'error' => 'Invalid crop.']);
        $stmt = $conn->prepare('SELECT fc.* FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE fc.id = ? AND f.user_id = ? AND f.status = "active" LIMIT 1');
        if (!$stmt) vayuma_field_json(500, ['ok' => false, 'error' => 'Service unavailable.']);
        $stmt->bind_param('ii', $cropId, $userId);
        $stmt->execute();
        $crop = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        if (!is_array($crop)) vayuma_field_json(404, ['ok' => false, 'error' => 'Crop not found.']);
        $next = (string)(vayuma_fh_lifecycle($crop, $eatToday())['next_key'] ?? '');
        if ($next === '' || vayuma_fh_stage_index($next) === null) {
            vayuma_field_json(422, ['ok' => false, 'error' => 'No further stage.']);
        }
        $upd = $conn->prepare('UPDATE farm_crops SET current_stage = ?, stage_updated_at = NOW() WHERE id = ?');
        if (!$upd) vayuma_field_json(500, ['ok' => false, 'error' => 'Service unavailable.']);
        $upd->bind_param('si', $next, $cropId);
        $ok = $upd->execute();
        $upd->close();
        if (!$ok) vayuma_field_json(500, ['ok' => false, 'error' => 'Stage update failed.']);
        vayuma_farm_activity_log($conn, (int)$crop['farm_id'], $userId, 'crop_stage_advanced', 'Crop stage advanced to ' . $next . ' for ' . (string)$crop['crop_name']);
        $record();
        vayuma_field_json(200, ['ok' => true, 'stage' => $next]);
    }

    if ($action === 'log_livestock') {
        if ($role !== 'farmer') vayuma_field_json(403, ['ok' => false, 'error' => 'Farmer accounts only.']);
        $farmId = (int)($_POST['farm_id'] ?? 0);
        $cropId = max(0, (int)($_POST['crop_id'] ?? 0));
        $logDate = trim((string)($_POST['log_date'] ?? ''));
        $milk = trim((string)($_POST['milk_litres'] ?? ''));
        $eggs = trim((string)($_POST['eggs_count'] ?? ''));
        $feed = trim((string)($_POST['feed_stock_days'] ?? ''));
        $validDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $logDate) === 1 && $logDate >= '2000-01-01' && $logDate <= $eatToday();
        $validNums = ($milk === '' || (is_numeric($milk) && (float)$milk >= 0 && (float)$milk <= 9999))
            && ($eggs === '' || (ctype_digit($eggs) && (int)$eggs <= 100000))
            && ($feed === '' || (ctype_digit($feed) && (int)$feed <= 365));
        if ($farmId < 1 || !$validDate || !$validNums || ($milk === '' && $eggs === '' && $feed === '')) {
            vayuma_field_json(422, ['ok' => false, 'error' => 'Invalid livestock log.']);
        }
        $stmt = $conn->prepare('SELECT id FROM farms WHERE id = ? AND user_id = ? AND status = "active" LIMIT 1');
        if (!$stmt) vayuma_field_json(500, ['ok' => false, 'error' => 'Service unavailable.']);
        $stmt->bind_param('ii', $farmId, $userId);
        $stmt->execute();
        $farmOk = $stmt->get_result()->fetch_assoc() !== null;
        $stmt->close();
        if (!$farmOk) vayuma_field_json(404, ['ok' => false, 'error' => 'Farm not found.']);
        if ($cropId > 0) {
            $stmt = $conn->prepare('SELECT id FROM farm_crops WHERE id = ? AND farm_id = ? LIMIT 1');
            if (!$stmt) vayuma_field_json(500, ['ok' => false, 'error' => 'Service unavailable.']);
            $stmt->bind_param('ii', $cropId, $farmId);
            $stmt->execute();
            $cropOk = $stmt->get_result()->fetch_assoc() !== null;
            $stmt->close();
            if (!$cropOk) vayuma_field_json(404, ['ok' => false, 'error' => 'Enterprise not found.']);
        }
        $sel = $cropId > 0
            ? $conn->prepare('SELECT id FROM livestock_daily_logs WHERE user_id = ? AND farm_id = ? AND crop_id = ? AND log_date = ? LIMIT 1')
            : $conn->prepare('SELECT id FROM livestock_daily_logs WHERE user_id = ? AND farm_id = ? AND crop_id IS NULL AND log_date = ? LIMIT 1');
        if (!$sel) vayuma_field_json(500, ['ok' => false, 'error' => 'Livestock logs unavailable yet.']);
        if ($cropId > 0) $sel->bind_param('iiis', $userId, $farmId, $cropId, $logDate);
        else $sel->bind_param('iis', $userId, $farmId, $logDate);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        $existingId = is_array($row) ? (int)$row['id'] : 0;
        // Dynamic column list: omitted metrics stay NULL / unchanged.
        $cols = []; $types = ''; $vals = [];
        if ($milk !== '') { $cols[] = 'milk_litres'; $types .= 'd'; $vals[] = (float)$milk; }
        if ($eggs !== '') { $cols[] = 'eggs_count'; $types .= 'i'; $vals[] = (int)$eggs; }
        if ($feed !== '') { $cols[] = 'feed_stock_days'; $types .= 'i'; $vals[] = (int)$feed; }
        if ($existingId > 0) {
            $sql = 'UPDATE livestock_daily_logs SET ' . implode(' = ?, ', $cols) . ' = ? WHERE id = ?';
            $stmt = $conn->prepare($sql);
            if (!$stmt) vayuma_field_json(500, ['ok' => false, 'error' => 'Service unavailable.']);
            $types .= 'i'; $vals[] = $existingId;
            $stmt->bind_param($types, ...$vals);
            $ok = $stmt->execute();
            $stmt->close();
        } elseif ($cropId > 0) {
            $sql = 'INSERT INTO livestock_daily_logs (user_id, farm_id, crop_id, log_date, ' . implode(', ', $cols) . ') VALUES (?, ?, ?, ?' . str_repeat(', ?', count($cols)) . ')';
            $stmt = $conn->prepare($sql);
            if (!$stmt) vayuma_field_json(500, ['ok' => false, 'error' => 'Service unavailable.']);
            $stmt->bind_param('iiis' . $types, $userId, $farmId, $cropId, $logDate, ...$vals);
            $ok = $stmt->execute();
            $stmt->close();
        } else {
            $sql = 'INSERT INTO livestock_daily_logs (user_id, farm_id, log_date, ' . implode(', ', $cols) . ') VALUES (?, ?, ?' . str_repeat(', ?', count($cols)) . ')';
            $stmt = $conn->prepare($sql);
            if (!$stmt) vayuma_field_json(500, ['ok' => false, 'error' => 'Service unavailable.']);
            $stmt->bind_param('iis' . $types, $userId, $farmId, $logDate, ...$vals);
            $ok = $stmt->execute();
            $stmt->close();
        }
        if (!$ok) vayuma_field_json(500, ['ok' => false, 'error' => 'Livestock log failed.']);
        vayuma_farm_activity_log($conn, $farmId, $userId, 'livestock_output_logged', 'Livestock output logged for ' . $logDate);
        $record();
        vayuma_field_json(200, ['ok' => true]);
    }

    // Community actions: any signed-in role, account-setup gate (parity
    // with farmer_community.php), then the shared VC library writes.
    if (!vayuma_vc_setup_complete($conn, $userId)) {
        vayuma_field_json(403, ['ok' => false, 'error' => 'setup_incomplete']);
    }
    if ($action === 'community_follow') {
        $target = (int)($_POST['target_user_id'] ?? 0);
        if ($target < 1 || $target === $userId) vayuma_field_json(422, ['ok' => false, 'error' => 'Invalid member.']);
        if (!vayuma_vc_toggle_follow($conn, $userId, $target)) {
            vayuma_field_json(500, ['ok' => false, 'error' => 'Follow update unavailable yet.']);
        }
        $record();
        vayuma_field_json(200, ['ok' => true]);
    }
    if ($action === 'community_comment') {
        $postId = (int)($_POST['post_id'] ?? 0);
        $parentId = max(0, (int)($_POST['parent_id'] ?? 0));
        $body = trim((string)($_POST['body'] ?? ''));
        if ($postId < 1 || $body === '' || mb_strlen($body) > 2000) {
            vayuma_field_json(422, ['ok' => false, 'error' => 'Invalid comment.']);
        }
        if (!vayuma_vc_add_comment($conn, $userId, $postId, $parentId, $body)) {
            vayuma_field_json(500, ['ok' => false, 'error' => 'Comment unavailable yet.']);
        }
        $record();
        vayuma_field_json(200, ['ok' => true]);
    }
    // community_inquiry
    $target = (int)($_POST['target_user_id'] ?? 0);
    $postId = max(0, (int)($_POST['post_id'] ?? 0));
    $subject = trim((string)($_POST['subject'] ?? ''));
    $message = trim((string)($_POST['message'] ?? ''));
    if ($target < 1 || $subject === '' || $message === '') {
        vayuma_field_json(422, ['ok' => false, 'error' => 'Invalid inquiry.']);
    }
    if (!vayuma_vc_send_inquiry($conn, $userId, $target, $postId, $subject, $message)) {
        vayuma_field_json(500, ['ok' => false, 'error' => 'Inquiry unavailable yet.']);
    }
    $record();
    vayuma_field_json(200, ['ok' => true]);
} catch (Throwable $e) {
    error_log('VAYUMA field action failed: ' . get_class($e) . ' ' . $e->getMessage());
    vayuma_field_json(500, ['ok' => false, 'error' => 'Service unavailable.']);
}
