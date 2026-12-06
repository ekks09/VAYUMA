<?php
declare(strict_types=1);

/**
 * GET /api/weather/current.php?farm_id=<id>
 * Returns current meteorological observation, agronomic briefing, and cache freshness
 * for an authenticated member's owned farm (`farms.user_id = ?`).
 */
require_once __DIR__ . '/../_json_bootstrap.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../app/Services/WeatherService.php';

use Vayuma\Services\WeatherService;

vayuma_api_require_methods(['GET']);
$userId = vayuma_api_require_auth();
session_write_close();

$farmId = isset($_GET['farm_id']) ? (int)$_GET['farm_id'] : 0;
if ($farmId < 1) {
    vayuma_api_respond(400, false, null, 'Valid farm_id query parameter is required.', 'invalid_farm_id');
}

$service = new WeatherService($conn);
$bundle = $service->getWeatherForFarm($farmId, $userId, false);

if (empty($bundle['ok'])) {
    $httpStatus = (int)($bundle['http_status'] ?? 503);
    vayuma_api_respond($httpStatus, false, null, (string)($bundle['error'] ?? 'Weather unavailable.'), (string)($bundle['code'] ?? 'unavailable'));
}

vayuma_api_respond(200, true, [
    'farm' => $bundle['farm'],
    'provider' => $bundle['provider'],
    'timezone' => $bundle['timezone'],
    'attribution' => $bundle['attribution'],
    'licence_note' => $bundle['licence_note'],
    'fetched_at' => $bundle['fetched_at'],
    'expires_at' => $bundle['expires_at'],
    'minutes_ago' => $bundle['minutes_ago'],
    'is_stale' => $bundle['is_stale'],
    'from_cache' => $bundle['from_cache'],
    'stale_reason' => $bundle['stale_reason'],
    'current' => $bundle['current'],
    'briefing' => $bundle['briefing'],
]);
