<?php
declare(strict_types=1);

/**
 * GET /api/weather.php?farm_id=<id>[&lang=en|sw]
 *
 * Unified normalized weather endpoint for the VAYUMA Weather Intelligence UI.
 * Returns raw Open-Meteo fields alongside the deadband-classified condition
 * label and advisory status, so the UI and cache stay deterministic.
 *
 * Normalized contract fields:
 *   weather_code, precipitation_mm, rain_mm, showers_mm,
 *   precipitation_probability, wind_speed_kmh, wind_gusts_kmh,
 *   soil_temp_0c, soil_moisture, observed_at, source_model, is_ground_verified,
 *   display_label, advisory_status
 */
require_once __DIR__ . '/_json_bootstrap.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/weather_classifier.php';
require_once __DIR__ . '/../app/Services/WeatherService.php';

use Vayuma\Services\WeatherService;

vayuma_api_require_methods(['GET']);
$userId = vayuma_api_require_auth();
session_write_close();

$farmId = isset($_GET['farm_id']) ? (int)$_GET['farm_id'] : 0;
if ($farmId < 1) {
    vayuma_api_respond(400, false, null, 'Valid farm_id query parameter is required.', 'invalid_farm_id');
}

$lang = in_array($_GET['lang'] ?? '', ['en', 'sw'], true) ? (string)$_GET['lang'] : 'en';

$service = new WeatherService($conn);
$bundle = $service->getWeatherForFarm($farmId, $userId, false);

if (empty($bundle['ok'])) {
    $httpStatus = (int)($bundle['http_status'] ?? 503);
    vayuma_api_respond($httpStatus, false, null, (string)($bundle['error'] ?? 'Weather unavailable.'), (string)($bundle['code'] ?? 'unavailable'));
}

$cur = $bundle['current'] ?? [];
$hourly24 = $bundle['hourly_24h'] ?? [];
$daily7 = $bundle['daily_7d'] ?? [];

/**
 * Apply the trace-rain deadband classifier to one weather slot.
 */
$classifySlot = function (array $slot) use ($lang): array {
    $code = is_numeric($slot['weather_code'] ?? null) ? (int)$slot['weather_code'] : 0;
    $precipRaw = $slot['precipitation_mm'] ?? $slot['precip_mm'] ?? $slot['rain_mm'] ?? null;
    $precipMm = is_numeric($precipRaw) ? (float)$precipRaw : null;
    $precipProb = is_numeric($slot['rain_prob_pct'] ?? $slot['precipitation_probability'] ?? null)
        ? (int)($slot['rain_prob_pct'] ?? $slot['precipitation_probability']) : 0;
    $windSpeed = isset($slot['wind_kmh']) && is_numeric($slot['wind_kmh']) ? (float)$slot['wind_kmh'] : null;
    $windGusts = isset($slot['wind_gusts_kmh']) && is_numeric($slot['wind_gusts_kmh']) ? (float)$slot['wind_gusts_kmh'] : null;
    $soilTemp = isset($slot['soil_temp_0cm_c']) && is_numeric($slot['soil_temp_0cm_c']) ? (float)$slot['soil_temp_0cm_c'] : null;
    $groundVerified = !empty($slot['is_ground_verified']);
    $groundRainObserved = array_key_exists('ground_rain_observed', $slot)
        ? (bool)$slot['ground_rain_observed'] : null;

    $classified = vayuma_classify_weather(
        $code, $precipMm, $precipProb, $windSpeed, $windGusts, $soilTemp, $groundVerified, $groundRainObserved
    );

    $label = $classified['label'];
    if ($lang === 'sw') {
        $label = vayuma_classify_weather_sw($label);
    }

    $advisoryStatus = [];
    if ($classified['advisory']['drift_risk']) {
        $advisoryStatus[] = $lang === 'sw' ? vayuma_classify_advisory_sw('drift_risk') : 'Spray drift risk';
    }
    if ($classified['advisory']['soil_mulch_warning']) {
        $advisoryStatus[] = $lang === 'sw' ? vayuma_classify_advisory_sw('soil_mulch_warning') : 'Soil heat — mulch recommended';
    }

    return [
        'weather_code' => $code,
        'precipitation_mm' => $precipMm,
        'rain_mm' => is_numeric($slot['rain_mm'] ?? null) ? (float)$slot['rain_mm'] : null,
        'showers_mm' => is_numeric($slot['showers_mm'] ?? null) ? (float)$slot['showers_mm'] : null,
        'precipitation_probability' => $precipProb,
        'wind_speed_kmh' => $windSpeed,
        'wind_gusts_kmh' => $windGusts,
        'soil_temp_0c' => $soilTemp,
        'soil_moisture' => isset($slot['soil_moisture_m3']) && is_numeric($slot['soil_moisture_m3']) ? (float)$slot['soil_moisture_m3'] : null,
        'observed_at' => $slot['time'] ?? $slot['observed_at'] ?? null,
        'source_model' => $bundle['provider'] ?? 'open-meteo',
        'is_ground_verified' => $groundVerified,
        'ground_rain_observed' => $groundRainObserved,
        'ground_reported_at' => $slot['ground_reported_at'] ?? null,
        'display_label' => $label,
        'badge_tone' => $classified['badge_tone'],
        'is_raining_now' => $classified['is_raining_now'],
        'reason' => $classified['reason'],
        'advisory_status' => $advisoryStatus,
        'temp_c' => isset($slot['temp_c']) && is_numeric($slot['temp_c']) ? (float)$slot['temp_c'] : null,
        'humidity_pct' => isset($slot['humidity_pct']) && is_numeric($slot['humidity_pct']) ? (float)$slot['humidity_pct'] : null,
        'dew_point_c' => isset($slot['dew_point_c']) && is_numeric($slot['dew_point_c']) ? (float)$slot['dew_point_c'] : null,
        'wind_dir_deg' => isset($slot['wind_dir_deg']) ? (int)$slot['wind_dir_deg'] : null,
        'wind_compass' => $slot['wind_compass'] ?? null,
    ];
};

// Current slot (classified)
$currentClassified = $classifySlot($cur);

// Hourly slots (classified)
$hourlyClassified = array_map($classifySlot, $hourly24);

// Daily slots (classified)
$dailyClassified = array_map($classifySlot, $daily7);

// Top-level advisory summary
$topAdvisory = [];
foreach ($hourlyClassified as $h) {
    if ($h['is_raining_now']) { $topAdvisory[] = 'raining_now'; break; }
}
foreach ($hourlyClassified as $h) {
    if (!empty($h['advisory_status'])) { $topAdvisory = array_merge($topAdvisory, $h['advisory_status']); break; }
}
foreach ($dailyClassified as $d) {
    if (!empty($d['advisory_status'])) { $topAdvisory = array_merge($topAdvisory, $d['advisory_status']); break; }
}
$topAdvisory = array_values(array_unique($topAdvisory));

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
    'lang' => $lang,
    'current' => $currentClassified,
    'ground_observation' => $bundle['ground_observation'] ?? null,
    'hourly_24h' => $hourlyClassified,
    'daily_7d' => $dailyClassified,
    'advisory_status' => $topAdvisory,
    'briefing' => $bundle['briefing'] ?? [],
]);
