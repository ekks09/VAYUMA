<?php
declare(strict_types=1);
require_once __DIR__ . '/../vayuma/app/Services/WeatherAdvisoryService.php';

use Vayuma\Services\WeatherAdvisoryService;

$service = new WeatherAdvisoryService(null);
$brief = $service->buildAgronomicBriefing([
    'current' => [],
    'daily' => [['date' => '2026-12-18', 'rain_mm' => null, 'rain_prob_pct' => null,
                'wind_max_kmh' => null, 'temp_max_c' => null, 'et0_mm' => null]],
]);
if ($brief['headline'] !== 'Forecast data incomplete'
    || !str_contains($brief['spray_window'], 'Forecast incomplete')) {
    fwrite(STDERR, "FAIL missing weather inputs were represented as a favourable spray window\n"); exit(1);
}

$advisories = $service->evaluateAdvisories(1, 1, [
    'daily' => [['date' => '2026-12-18', 'rain_mm' => null, 'rain_prob_pct' => null, 'wind_max_kmh' => null]],
], [[
    'id' => 7, 'source' => 'events', 'title' => 'Spray maize', 'category' => 'spraying',
    'start_at' => '2026-12-18 08:00:00',
]]);
if ($advisories !== []) {
    fwrite(STDERR, "FAIL missing weather inputs fabricated an event conflict advisory\n"); exit(1);
}
echo "PASS weather advisories: incomplete measurements are unknown, never favourable or fabricated risk\n";
