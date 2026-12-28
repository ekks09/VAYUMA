<?php
declare(strict_types=1);

namespace Vayuma\Services;

require_once __DIR__ . '/WeatherProviderInterface.php';

/**
 * Open-Meteo Meteorological Provider (PHP 8.3).
 *
 * Supports both the standard Open-Meteo endpoint (`https://api.open-meteo.com/v1/forecast`)
 * and commercial/self-hosted instances via `OPEN_METEO_BASE_URL` and optional
 * `OPEN_METEO_API_KEY` environment variables.
 *
 * Fetches agronomic variables required by VAYUMA Weather Intelligence:
 *   - Current: temperature_2m, apparent_temperature, relative_humidity_2m,
 *              dew_point_2m, precipitation, weather_code, wind_speed_10m,
 *              wind_direction_10m, wind_gusts_10m, surface_pressure
 *   - Hourly:  temperature_2m, apparent_temperature, relative_humidity_2m,
 *              dew_point_2m, precipitation_probability, precipitation,
 *              weather_code, wind_speed_10m, wind_direction_10m,
 *              soil_temperature_0cm, soil_moisture_0_to_1cm,
 *              et0_fao_evapotranspiration
 *   - Daily:   weather_code, temperature_2m_max, temperature_2m_min,
 *              apparent_temperature_max, apparent_temperature_min,
 *              sunrise, sunset, uv_index_max, precipitation_sum,
 *              precipitation_probability_max, wind_speed_10m_max,
 *              wind_gusts_10m_max, wind_direction_10m_dominant,
 *              et0_fao_evapotranspiration
 */
final class OpenMeteoProvider implements WeatherProviderInterface
{
    private string $baseUrl;
    private string $apiKey;
    private int $connectTimeout;
    private int $timeout;
    /** @var null|callable(string):array{status:int,body:string,errno:int} */
    private $httpTransport;

    public function __construct(
        ?string $baseUrl = null,
        ?string $apiKey = null,
        int $connectTimeout = 4,
        int $timeout = 10,
        ?callable $httpTransport = null
    ) {
        $envUrl = getenv('OPEN_METEO_BASE_URL');
        $resolvedUrl = $baseUrl ?? ($envUrl !== false && trim($envUrl) !== '' ? trim($envUrl) : 'https://api.open-meteo.com/v1/forecast');
        $this->baseUrl = rtrim($resolvedUrl, '?&');

        $envKey = getenv('OPEN_METEO_API_KEY');
        $this->apiKey = $apiKey ?? ($envKey !== false ? trim($envKey) : '');

        $this->connectTimeout = max(1, $connectTimeout);
        $this->timeout = max(2, $timeout);
        $this->httpTransport = $httpTransport;
    }

    public function getProviderSlug(): string
    {
        return 'open-meteo';
    }

    public function getAttribution(): string
    {
        return 'Weather data by Open-Meteo.com (CC BY 4.0) — ECMWF, NOAA GFS, DWD ICON & UK Met Office models.';
    }

    public function getLicenceNote(): string
    {
        return $this->apiKey !== ''
            ? 'Commercial Open-Meteo API key configured.'
            : 'Open-Meteo non-commercial endpoint (CC BY 4.0); configure OPEN_METEO_API_KEY + OPEN_METEO_BASE_URL for commercial production.';
    }

    public function fetchForecast(float $latitude, float $longitude, string $timezone = 'auto'): array
    {
        if ($latitude < -90.0 || $latitude > 90.0 || $longitude < -180.0 || $longitude > 180.0) {
            return [
                'ok' => false,
                'provider' => $this->getProviderSlug(),
                'attribution' => $this->getAttribution(),
                'licence_note' => $this->getLicenceNote(),
                'error' => 'Invalid coordinates.',
            ];
        }

        $params = [
            'latitude' => round($latitude, 4),
            'longitude' => round($longitude, 4),
            'current' => implode(',', [
                'temperature_2m',
                'apparent_temperature',
                'relative_humidity_2m',
                'dew_point_2m',
                'precipitation',
                'weather_code',
                'wind_speed_10m',
                'wind_direction_10m',
                'wind_gusts_10m',
                'surface_pressure',
            ]),
            'hourly' => implode(',', [
                'temperature_2m',
                'apparent_temperature',
                'relative_humidity_2m',
                'dew_point_2m',
                'precipitation_probability',
                'precipitation',
                'weather_code',
                'wind_speed_10m',
                'wind_direction_10m',
                'soil_temperature_0cm',
                'soil_moisture_0_to_1cm',
                'et0_fao_evapotranspiration',
            ]),
            'daily' => implode(',', [
                'weather_code',
                'temperature_2m_max',
                'temperature_2m_min',
                'apparent_temperature_max',
                'apparent_temperature_min',
                'sunrise',
                'sunset',
                'uv_index_max',
                'precipitation_sum',
                'precipitation_probability_max',
                'wind_speed_10m_max',
                'wind_gusts_10m_max',
                'wind_direction_10m_dominant',
                'et0_fao_evapotranspiration',
            ]),
            'timezone' => $timezone !== '' ? $timezone : 'auto',
            'forecast_days' => 7,
        ];

        if ($this->apiKey !== '') {
            $params['apikey'] = $this->apiKey;
        }

        $url = $this->baseUrl . '?' . http_build_query($params);
        $res = $this->performRequest($url);

        if ($res['errno'] !== 0 || $res['status'] !== 200 || $res['body'] === '') {
            return [
                'ok' => false,
                'provider' => $this->getProviderSlug(),
                'attribution' => $this->getAttribution(),
                'licence_note' => $this->getLicenceNote(),
                'http_status' => $res['status'],
                'error' => $res['status'] === 429
                    ? 'Upstream weather provider rate limit reached.'
                    : 'Unable to reach weather provider.',
            ];
        }

        $decoded = json_decode($res['body'], true);
        if (!is_array($decoded)) {
            return [
                'ok' => false,
                'provider' => $this->getProviderSlug(),
                'attribution' => $this->getAttribution(),
                'licence_note' => $this->getLicenceNote(),
                'error' => 'Malformed weather provider response.',
            ];
        }

        return $this->normalizePayload($decoded);
    }

    /**
     * Normalize raw Open-Meteo JSON into VAYUMA's typed agronomic payload.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public function normalizePayload(array $raw): array
    {
        $dailyRaw = is_array($raw['daily'] ?? null) ? $raw['daily'] : [];
        $dates = is_array($dailyRaw['time'] ?? null) ? $dailyRaw['time'] : [];
        if ($dates === []) {
            return [
                'ok' => false,
                'provider' => $this->getProviderSlug(),
                'attribution' => $this->getAttribution(),
                'licence_note' => $this->getLicenceNote(),
                'error' => 'Weather payload missing daily forecast series.',
            ];
        }

        $tz = is_string($raw['timezone'] ?? null) && $raw['timezone'] !== ''
            ? $raw['timezone']
            : 'Africa/Nairobi';

        $hourlyRaw = is_array($raw['hourly'] ?? null) ? $raw['hourly'] : [];
        $hourlyTimes = is_array($hourlyRaw['time'] ?? null) ? $hourlyRaw['time'] : [];
        $hourly = [];
        $hourCount = count($hourlyTimes);
        for ($i = 0; $i < $hourCount; $i++) {
            $tStr = (string)$hourlyTimes[$i];
            if ($tStr === '') {
                continue;
            }
            $hourly[] = [
                'time' => $tStr,
                'temp_c' => self::num($hourlyRaw['temperature_2m'][$i] ?? null),
                'feels_like_c' => self::num($hourlyRaw['apparent_temperature'][$i] ?? null),
                'humidity_pct' => self::num($hourlyRaw['relative_humidity_2m'][$i] ?? null),
                'dew_point_c' => self::num($hourlyRaw['dew_point_2m'][$i] ?? null),
                'rain_prob_pct' => self::num($hourlyRaw['precipitation_probability'][$i] ?? null),
                'rain_mm' => self::num($hourlyRaw['precipitation'][$i] ?? null),
                'weather_code' => self::intOrNull($hourlyRaw['weather_code'][$i] ?? null),
                'condition' => self::conditionLabel(self::intOrNull($hourlyRaw['weather_code'][$i] ?? null) ?? 0),
                'wind_kmh' => self::num($hourlyRaw['wind_speed_10m'][$i] ?? null),
                'wind_dir_deg' => self::intOrNull($hourlyRaw['wind_direction_10m'][$i] ?? null),
                'wind_compass' => self::compassDirection(self::intOrNull($hourlyRaw['wind_direction_10m'][$i] ?? null)),
                'soil_temp_0cm_c' => self::num($hourlyRaw['soil_temperature_0cm'][$i] ?? null),
                'soil_moisture_m3' => self::num($hourlyRaw['soil_moisture_0_to_1cm'][$i] ?? null),
                'et0_mm' => self::num($hourlyRaw['et0_fao_evapotranspiration'][$i] ?? null),
            ];
        }

        $daily = [];
        $dayCount = min(7, count($dates));
        for ($d = 0; $d < $dayCount; $d++) {
            $dStr = (string)$dates[$d];
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dStr)) {
                continue;
            }
            $wCode = self::intOrNull($dailyRaw['weather_code'][$d] ?? null);
            $wDeg = self::intOrNull($dailyRaw['wind_direction_10m_dominant'][$d] ?? null);
            $daily[] = [
                'date' => $dStr,
                'weather_code' => $wCode,
                'condition' => self::conditionLabel($wCode ?? 0),
                'temp_max_c' => self::num($dailyRaw['temperature_2m_max'][$d] ?? null),
                'temp_min_c' => self::num($dailyRaw['temperature_2m_min'][$d] ?? null),
                'feels_max_c' => self::num($dailyRaw['apparent_temperature_max'][$d] ?? null),
                'feels_min_c' => self::num($dailyRaw['apparent_temperature_min'][$d] ?? null),
                'sunrise' => is_string($dailyRaw['sunrise'][$d] ?? null) ? $dailyRaw['sunrise'][$d] : null,
                'sunset' => is_string($dailyRaw['sunset'][$d] ?? null) ? $dailyRaw['sunset'][$d] : null,
                'uv_max' => self::num($dailyRaw['uv_index_max'][$d] ?? null),
                'rain_mm' => self::num($dailyRaw['precipitation_sum'][$d] ?? null),
                'rain_prob_pct' => self::num($dailyRaw['precipitation_probability_max'][$d] ?? null),
                'wind_max_kmh' => self::num($dailyRaw['wind_speed_10m_max'][$d] ?? null),
                'wind_gusts_kmh' => self::num($dailyRaw['wind_gusts_10m_max'][$d] ?? null),
                'wind_dir_deg' => $wDeg,
                'wind_compass' => self::compassDirection($wDeg),
                'et0_mm' => self::num($dailyRaw['et0_fao_evapotranspiration'][$d] ?? null),
            ];
        }

        if ($daily === []) {
            return [
                'ok' => false,
                'provider' => $this->getProviderSlug(),
                'attribution' => $this->getAttribution(),
                'licence_note' => $this->getLicenceNote(),
                'error' => 'No valid daily forecast dates in provider response.',
            ];
        }

        $curRaw = is_array($raw['current'] ?? null) ? $raw['current'] : [];
        // Daily weather describes any conditions during the whole day. Keep a
        // missing current code unknown instead of displaying a day's rain as
        // the current weather.
        $curCode = self::intOrNull($curRaw['weather_code'] ?? null);
        $curWindDeg = self::intOrNull($curRaw['wind_direction_10m'] ?? null) ?? ($daily[0]['wind_dir_deg'] ?? null);

        // Locate nearest hourly slot to extract live soil_temperature_0cm & soil_moisture
        $nowSoilTemp = null;
        $nowSoilMoist = null;
        $curTime = is_string($curRaw['time'] ?? null) ? $curRaw['time'] : '';
        if ($hourly !== []) {
            $matchedHour = $hourly[0];
            if ($curTime !== '') {
                $curPrefix = substr($curTime, 0, 13); // YYYY-MM-DDTHH
                foreach ($hourly as $hSlot) {
                    if (str_starts_with($hSlot['time'], $curPrefix)) {
                        $matchedHour = $hSlot;
                        break;
                    }
                }
            }
            $nowSoilTemp = $matchedHour['soil_temp_0cm_c'];
            $nowSoilMoist = $matchedHour['soil_moisture_m3'];
        }

        $tempC = self::num($curRaw['temperature_2m'] ?? null);
        $humidityPct = self::num($curRaw['relative_humidity_2m'] ?? null);
        $dewPointC = self::num($curRaw['dew_point_2m'] ?? null);
        if ($dewPointC === null && $tempC !== null && $humidityPct !== null && $humidityPct > 0) {
            // Magnus approximation when provider omits current dew_point_2m
            $alpha = ((17.27 * $tempC) / (237.7 + $tempC)) + log(max(1.0, $humidityPct) / 100.0);
            $dewPointC = round((237.7 * $alpha) / (17.27 - $alpha), 1);
        }

        $current = [
            'observed_at' => $curTime !== '' ? $curTime : null,
            'temp_c' => $tempC,
            'feels_like_c' => self::num($curRaw['apparent_temperature'] ?? null) ?? $tempC,
            'humidity_pct' => $humidityPct,
            'dew_point_c' => $dewPointC,
            'precipitation_mm' => self::num($curRaw['precipitation'] ?? null),
            'weather_code' => $curCode,
            'condition' => $curCode === null ? null : self::conditionLabel($curCode),
            'wind_kmh' => self::num($curRaw['wind_speed_10m'] ?? null),
            'wind_gusts_kmh' => self::num($curRaw['wind_gusts_10m'] ?? null),
            'wind_dir_deg' => $curWindDeg,
            'wind_compass' => self::compassDirection($curWindDeg),
            'pressure_hpa' => self::num($curRaw['surface_pressure'] ?? null),
            'soil_temp_0cm_c' => $nowSoilTemp,
            'soil_moisture_m3' => $nowSoilMoist,
            'uv_max' => $daily[0]['uv_max'] ?? null,
            'et0_today_mm' => $daily[0]['et0_mm'] ?? null,
            'sunrise' => $daily[0]['sunrise'] ?? null,
            'sunset' => $daily[0]['sunset'] ?? null,
            'high_c' => $daily[0]['temp_max_c'] ?? null,
            'low_c' => $daily[0]['temp_min_c'] ?? null,
        ];

        return [
            'ok' => true,
            'provider' => $this->getProviderSlug(),
            'timezone' => $tz,
            'elevation_m' => self::num($raw['elevation'] ?? null),
            'attribution' => $this->getAttribution(),
            'licence_note' => $this->getLicenceNote(),
            'current' => $current,
            'hourly' => $hourly,
            'daily' => $daily,
        ];
    }

    public static function conditionLabel(int $wmoCode): string
    {
        return match (true) {
            $wmoCode === 0 => 'Clear sky',
            $wmoCode === 1 => 'Mostly clear',
            $wmoCode === 2 => 'Partly cloudy',
            $wmoCode === 3 => 'Overcast',
            $wmoCode === 45, $wmoCode === 48 => 'Misty fog',
            $wmoCode >= 51 && $wmoCode <= 55 => 'Light drizzle',
            $wmoCode === 56, $wmoCode === 57 => 'Freezing drizzle',
            $wmoCode === 61 => 'Light rain',
            $wmoCode === 63 => 'Moderate rain',
            $wmoCode === 65 => 'Heavy rain',
            $wmoCode === 66, $wmoCode === 67 => 'Cold rain',
            $wmoCode >= 71 && $wmoCode <= 77 => 'Hail / sleet',
            $wmoCode === 80 => 'Scattered showers',
            $wmoCode === 81 => 'Rain showers',
            $wmoCode === 82 => 'Heavy downpours',
            $wmoCode >= 95 => 'Thunderstorm',
            default => 'Partly cloudy',
        };
    }

    public static function compassDirection(?int $degrees): string
    {
        if ($degrees === null) {
            return '—';
        }
        $dirs = ['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW'];
        $idx = (int)round(((($degrees % 360) + 360) % 360) / 45) % 8;
        return $dirs[$idx];
    }

    private static function num(mixed $value): ?float
    {
        return is_numeric($value) ? round((float)$value, 2) : null;
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int)round((float)$value) : null;
    }

    /**
     * @return array{status:int,body:string,errno:int}
     */
    private function performRequest(string $url): array
    {
        if ($this->httpTransport !== null) {
            return ($this->httpTransport)($url);
        }
        // Shared transport: CA-bundle aware curl, streams fallback when the
        // curl extension is absent (previously a silent permanent failure).
        if (!function_exists('vayuma_http_get')) {
            require_once dirname(__DIR__, 2) . '/includes/http_client.php';
        }
        $res = vayuma_http_get(
            $url,
            $this->connectTimeout,
            $this->timeout,
            2000000,
            ['Accept: application/json'],
            'VAYUMA-Agritech/2.0 (+https://vayuma.com)'
        );
        if ($res['errno'] !== 0 || $res['status'] !== 200 || $res['body'] === '') {
            error_log(sprintf(
                'VAYUMA Open-Meteo fetch failed: status %d errno %d %s',
                $res['status'],
                $res['errno'],
                $res['error'] !== '' ? $res['error'] : 'upstream returned no forecast'
            ));
        }
        return [
            'status' => $res['status'],
            'body' => $res['body'],
            'errno' => $res['errno'],
        ];
    }
}
