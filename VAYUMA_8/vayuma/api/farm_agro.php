<?php
/**
 * VAYUMA — Farmer agro-weather module fragment (async refresh).
 *
 * GET farm_id, crop, day → text/html fragment of the module, rendered by the
 * same lib/farm_agro.php renderer as the dashboard. The upstream forecast
 * gets a strict 3-second budget; on failure the county-centre forecast,
 * cached copy or seasonal norm is used. Ownership is enforced through
 * vayuma_farmer_farms(); nothing here writes records except weather_cache.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/farm_workspace.php';
require_once __DIR__ . '/../lib/farm_agro.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

$denied = vayuma_agro_api_denied($conn);
if ($denied) { http_response_code($denied[0]); exit; }

$userId = (int)$_SESSION['user_id'];
$farmId = (int)($_GET['farm_id'] ?? 0);
$cropId = (int)($_GET['crop'] ?? 0);
$day = (string)($_GET['day'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) $day = '';

try {
    $farms = vayuma_farmer_farms($conn, $userId) ?? [];
    $farm = null;
    foreach ($farms as $f) if ((int)$f['id'] === $farmId) $farm = $f;
    if (!$farm) { http_response_code(404); exit; }
    session_write_close(); // never hold the session lock during the upstream call
    $weather = vayuma_agro_weather($conn, $farm, ['network' => true, 'budget' => VAYUMA_AGRO_WEATHER_BUDGET_S]);
    $model = vayuma_agro_model($conn, $userId, $farm, vayuma_farm_crops($conn, $farmId), $weather, $cropId ?: null, $day ?: null);
    if (!$model) { http_response_code(503); exit; }
    echo vayuma_agro_render($model, ['csrf' => (string)($_SESSION['vayuma_csrf_token'] ?? ''), 'fragment' => true]);
} catch (Throwable $e) {
    error_log('VAYUMA farm_agro fragment failed: ' . get_class($e));
    http_response_code(503);
}
