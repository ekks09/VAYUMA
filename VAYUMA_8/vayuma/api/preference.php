<?php
/**
 * VAYUMA — Persist the signed-in user's preferred language (en | sw).
 *
 * POST csrf_token + lang=en|sw → JSON { ok }
 * Writes users.preferred_lang when the column exists (migration
 * 2026_12_livestock_logs_and_language.sql); always mirrors the choice into
 * the session + cookie so it survives even before the migration runs.
 * Fired fire-and-forget by assets/js/vayuma-language.js on toggle.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function vayuma_pref_json(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    vayuma_pref_json(405, ['ok' => false, 'error' => 'Method not allowed.']);
}
$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId < 1) vayuma_pref_json(401, ['ok' => false, 'error' => 'Not signed in.']);
if (!vayuma_csrf_valid()) vayuma_pref_json(403, ['ok' => false, 'error' => 'Session expired.']);

$lang = strtolower(trim((string)($_POST['lang'] ?? '')));
if ($lang === 'sheng') $lang = 'sw';
if (!in_array($lang, ['en', 'sw'], true)) {
    vayuma_pref_json(422, ['ok' => false, 'error' => 'Unsupported language.']);
}

$_SESSION['vayuma_language'] = $lang;
if (!headers_sent()) {
    setcookie('vayuma_lang', $lang, [
        'expires' => time() + 2592000,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

$stored = false;
try {
    $stmt = $conn->prepare('UPDATE users SET preferred_lang = ? WHERE id = ?');
    if ($stmt) {
        $stmt->bind_param('si', $lang, $userId);
        $stored = (bool)$stmt->execute();
        $stmt->close();
    }
} catch (Throwable $e) {
    $stored = false; // column pending migration — session + cookie still hold it
}

vayuma_pref_json(200, ['ok' => true, 'lang' => $lang, 'stored' => $stored]);
