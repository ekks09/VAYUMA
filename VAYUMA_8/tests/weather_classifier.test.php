<?php
declare(strict_types=1);
require_once __DIR__ . '/../vayuma/includes/weather_classifier.php';

function expect_same($expected, $actual, string $case): void {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$case}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
        exit(1);
    }
}

$trace = vayuma_classify_weather(51, 0.1, 25);
expect_same('Mostly cloudy (trace risk)', $trace['label'], 'trace deadband');
expect_same(false, $trace['is_raining_now'], 'trace is not current rain');

$light = vayuma_classify_weather(61, 0.6, 72);
expect_same('Light drizzle (modeled)', $light['label'], 'modeled drizzle');
$rain = vayuma_classify_weather(61, 2.0, 80);
expect_same('Rain expected', $rain['label'], 'modeled rain');

$missing = vayuma_classify_weather(61, null, 20);
expect_same('Precipitation possible (modeled)', $missing['label'], 'missing precipitation stays unknown');
expect_same(null, $missing['ground_rain_observed'], 'unknown ground observation remains null');
$missingLikely = vayuma_classify_weather(3, null, 80);
expect_same('Rain likely (modeled)', $missingLikely['label'], 'probability survives missing amount');

$reportedRain = vayuma_classify_weather(0, null, 0, null, null, null, true, true);
expect_same('Raining now', $reportedRain['label'], 'farmer rain report overrides model');
expect_same(true, $reportedRain['is_raining_now'], 'rain report marks current rain');
$reportedDry = vayuma_classify_weather(95, 3.0, 100, null, null, null, true, false);
expect_same('No rain observed', $reportedDry['label'], 'farmer dry report overrides model current condition');
expect_same(false, $reportedDry['is_raining_now'], 'dry report cannot claim current rain');

$advisory = vayuma_classify_weather(0, 0.0, 0, 18.0, 35.0, 30.0);
expect_same(true, $advisory['advisory']['drift_risk'], 'spray wind advisory');
expect_same(true, $advisory['advisory']['soil_mulch_warning'], 'soil heat advisory');
expect_same('Mvua inanyesha sasa', vayuma_classify_weather_sw('Raining now'), 'Swahili rain label');

echo "PASS weather classifier: trace, modeled/missing rain, ground verification, advisory thresholds, translations\n";
