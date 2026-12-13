<?php
/** GET: list my marketplace notifications. POST: mark ids read (spec §15). */
session_start();
require_once __DIR__ . '/../../lib/market_api.php';
$uid = vayuma_mp_require_user();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    vayuma_mp_require_csrf();
    $input = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($input)) $input = $_POST;
    $all = !empty($input['all']);
    if ($all) {
        $stmt = $conn->prepare('UPDATE mp_notifications SET is_read = 1 WHERE user_id = ?');
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $stmt->close();
        vayuma_mp_json(true, ['marked' => 'all']);
    }
    $ids = array_values(array_filter(array_map('intval', (array)($input['ids'] ?? []))));
    if ($ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $conn->prepare("UPDATE mp_notifications SET is_read = 1 WHERE user_id = ? AND id IN ($ph)");
        $types = str_repeat('i', count($ids));
        $stmt->bind_param($types, $uid, ...$ids);
        $stmt->execute();
        $stmt->close();
    }
    vayuma_mp_json(true, ['marked' => count($ids)]);
}
$stmt = $conn->prepare('SELECT id, type, message, link, is_read, created_at FROM mp_notifications WHERE user_id = ? ORDER BY id DESC LIMIT 30');
$stmt->bind_param('i', $uid);
$stmt->execute();
$rows = [];
$res = $stmt->get_result();
while ($res && ($r = $res->fetch_assoc())) $rows[] = $r;
$stmt->close();
$unread = $conn->prepare('SELECT COUNT(*) AS n FROM mp_notifications WHERE user_id = ? AND is_read = 0');
$unread->bind_param('i', $uid);
$unread->execute();
$n = (int)($unread->get_result()->fetch_assoc()['n'] ?? 0);
$unread->close();
vayuma_mp_json(true, ['notifications' => $rows, 'unread' => $n]);
