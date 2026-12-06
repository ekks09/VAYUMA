<?php
declare(strict_types=1);

/**
 * POST /api/weather/refresh.php
 * Force-refreshes `farm_weather_cache` for an owned farm (`farm_id`), protected by
 * session authentication, CSRF token, and strict farm ownership check.
 */
require_once __DIR__ . '/../_json_bootstrap.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../app/Services/WeatherService.php';

use Vayuma\Services\WeatherService;

vayuma_api_require_methods(['POST']);
$userId = vayuma_api_require_auth();
vayuma_api_require_csrf();
$input = vayuma_api_input();
session_write_close();

$farmId = isset($input['farm_id']) ? (int)$input['farm_id'] : 0;
if ($farmId < 1) {
    vayuma_api_respond(400, false, null, 'Valid farm_id is required.', 'invalid_farm_id');
}

$service = new WeatherService($conn);
$bundle = $service->getWeatherForFarm($farmId, $userId, true);

if (empty($bundle['ok'])) {
    $httpStatus = (int)($bundle['http_status'] ?? 503);
    vayuma_api_respond($httpStatus, false, null, (string)($bundle['error'] ?? 'Unable to refresh weather.'), (string)($bundle['code'] ?? 'unavailable'));
}

unset($bundle['ok'], $bundle['http_status']);
vayuma_api_respond(200, true, $bundle);
