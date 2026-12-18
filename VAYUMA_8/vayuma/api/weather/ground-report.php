<?php
declare(strict_types=1);

/**
 * POST /api/weather/ground-report.php
 * Record a farmer's first-hand rain/no-rain observation for an owned farm.
 * Reports are scoped to the user's farm and expire from the live classification
 * after two hours; they never overwrite provider cache data.
 */
require_once __DIR__ . '/../_json_bootstrap.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../app/Repositories/WeatherRepository.php';

use Vayuma\Repositories\WeatherRepository;

vayuma_api_require_methods(['POST']);
$userId = vayuma_api_require_auth();
vayuma_api_require_csrf();
$input = vayuma_api_input();
$farmId = filter_var($input['farm_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$rainObserved = $input['rain_observed'] ?? null;
if ($farmId === false || !is_bool($rainObserved)) {
    vayuma_api_respond(400, false, null, 'A valid farm_id and boolean rain_observed are required.', 'invalid_observation');
}

$repository = new WeatherRepository($conn);
if ($repository->getOwnedFarm((int)$farmId, $userId) === null) {
    vayuma_api_respond(403, false, null, 'Farm not found or access denied.', 'forbidden');
}
if (!$repository->saveGroundObservation((int)$farmId, $userId, $rainObserved)) {
    vayuma_api_respond(503, false, null, 'Rain observation could not be saved.', 'observation_unavailable');
}

vayuma_api_respond(201, true, [
    'farm_id' => (int)$farmId,
    'rain_observed' => $rainObserved,
    'is_ground_verified' => true,
    'reported_at' => gmdate('Y-m-d H:i:s'),
    'valid_for_minutes' => 120,
]);
