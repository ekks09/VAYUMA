<?php
declare(strict_types=1);
require_once __DIR__ . '/../vayuma/app/Services/WeatherService.php';

use Vayuma\Services\WeatherService;

$method = new ReflectionMethod(WeatherService::class, 'providerRetryDelaySeconds');
$assertRange = static function (int $status, int $attempt, int $min, int $max) use ($method): void {
    for ($i = 0; $i < 40; $i++) {
        $actual = (int)$method->invoke(null, $status, $attempt);
        if ($actual < $min || $actual > $max) {
            throw new RuntimeException("retry delay out of bounds: status={$status}, attempt={$attempt}, delay={$actual}");
        }
    }
};
$assertRange(429, 1, 300, 360);
$assertRange(429, 2, 600, 720);
$assertRange(429, 10, 3600, 3600);
$assertRange(503, 1, 30, 36);
$assertRange(503, 10, 1200, 1200);
$assertRange(0, 0, 30, 36);
echo "PASS weather retry policy: 429 and transient failures use bounded exponential backoff with jitter\n";
