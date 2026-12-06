<?php
declare(strict_types=1);

/**
 * GET /api/weather/forecast.php?farm_id=<id>
 * Returns complete 24-hour hourly strip, 7-day forecast, current metrics,
 * deterministic agronomic briefing, and task-linked advisories for an owned farm.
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

unset($bundle['ok'], $bundle['http_status']);
vayuma_api_respond(200, true, $bundle);
