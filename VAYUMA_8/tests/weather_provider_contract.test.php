<?php
declare(strict_types=1);
require_once __DIR__ . '/../vayuma/app/Services/OpenMeteoProvider.php';
require_once __DIR__ . '/../vayuma/includes/weather_classifier.php';

use Vayuma\Services\OpenMeteoProvider;

$provider = new OpenMeteoProvider('https://provider.invalid/forecast', '', 1, 2, static fn(string $url): array => [
    'status' => 500, 'body' => '', 'errno' => 0,
]);
$raw = [
    'timezone' => 'Africa/Nairobi',
    'current' => [
        'time' => '2026-12-18T12:00', 'temperature_2m' => 24, 'weather_code' => 61,
        'precipitation' => null, 'wind_speed_10m' => 6,
    ],
    'hourly' => [
        'time' => ['2026-12-18T12:00'], 'precipitation' => [null],
        'precipitation_probability' => [20], 'weather_code' => [61],
    ],
    'daily' => [
        'time' => ['2026-12-18'], 'weather_code' => [61],
        'precipitation_sum' => [null], 'precipitation_probability_max' => [35],
    ],
];
$normalized = $provider->normalizePayload($raw);
if (empty($normalized['ok'])) {
    fwrite(STDERR, "FAIL provider normalization returned non-ok\n"); exit(1);
}
if ($normalized['current']['precipitation_mm'] !== null || $normalized['hourly'][0]['rain_mm'] !== null || $normalized['daily'][0]['rain_mm'] !== null) {
    fwrite(STDERR, "FAIL missing provider rain was coerced into a numeric zero\n"); exit(1);
}
$class = vayuma_classify_weather(
    (int)$normalized['current']['weather_code'],
    $normalized['current']['precipitation_mm'], 0
);
if ($class['label'] === 'Raining now' || $class['label'] === 'Rain expected') {
    fwrite(STDERR, "FAIL missing rain measurement was asserted as current/expected measured rain\n"); exit(1);
}
echo "PASS Open-Meteo contract: absent precipitation remains null through current/hourly/daily normalization\n";
