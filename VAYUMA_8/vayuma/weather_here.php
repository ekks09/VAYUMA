<?php
/**
 * VAYUMA — Opt-in "weather at my location" (Phase 7 UX tranche 3).
 * Research-backed pattern: location is requested ONLY after the member taps
 * the opt-in control. Coordinates are used for a single weather lookup and a
 * rounded-grid cache entry; they are never stored with the member's profile
 * and never leave the server except to the weather provider (same as any
 * farm lookup). Session-held for 12 hours; the member can return to farm
 * weather at any time.
 */
session_start();
header('Cache-Control: no-store');
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/lib/weather_service.php';

function here_respond(int $status, array $data): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    here_respond(401, ['ok' => false, 'error' => 'Please sign in first.']);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    here_respond(405, ['ok' => false, 'error' => 'Only POST is allowed.']);
}
$token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
if ($token === '' || empty($_SESSION['vayuma_csrf_token']) || !hash_equals($_SESSION['vayuma_csrf_token'], $token)) {
    here_respond(403, ['ok' => false, 'error' => 'Your session expired. Refresh the page and try again.']);
}

$latRaw = $_POST['lat'] ?? null;
$lonRaw = $_POST['lon'] ?? null;
if (!is_numeric($latRaw) || !is_numeric($lonRaw)) {
    here_respond(400, ['ok' => false, 'error' => 'Location was not readable. Please allow location access and try again.']);
}
$lat = round((float)$latRaw, 4);
$lon = round((float)$lonRaw, 4);
if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180 || ($lat === 0.0 && $lon === 0.0)) {
    here_respond(400, ['ok' => false, 'error' => 'That location is out of range.']);
}

try {
    // Exact coordinates: the approximate-location honesty chip is not needed.
    $weather = vayuma_weather_forecast($conn, $lat, $lon, 'Your current location', false);
} catch (Throwable $weatherError) {
    error_log('Location weather unavailable: ' . $weatherError->getMessage());
    here_respond(503, ['ok' => false, 'error' => 'Weather is temporarily unavailable. Please try again shortly.']);
}

if (!in_array($weather['status'] ?? '', ['ok', 'stale'], true)) {
    here_respond(503, ['ok' => false, 'error' => 'Weather is temporarily unavailable for your location. Your farm weather stays available.']);
}
$_SESSION['vayuma_here_weather'] = ['data' => $weather, 'saved_at' => time()];
here_respond(200, ['ok' => true, 'status' => $weather['status']]);
