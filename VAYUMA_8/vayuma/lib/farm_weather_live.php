<?php
// D15 (2026-12-12 master spec): every weather date is Africa/Nairobi.
date_default_timezone_set('Africa/Nairobi');
/**
 * VAYUMA — Strict live farm weather (Open-Meteo, exact specification query).
 *
 * A single-purpose path for the farmer dashboard weather card:
 *   1. Resolve coordinates from the REGISTERED farm only: stored GPS, else a
 *      one-time Open-Meteo geocoding lookup for the saved town/ward/county
 *      (persisted to farm_locations so reloads and deploys never re-ask),
 *      else the saved county centroid (honestly labelled approximate).
 *   2. Fetch ONE strict live forecast with the compact dashboard query —
 *      current temperature, apparent temperature, humidity, dew point,
 *      precipitation/code/wind direction, daily highs/lows/rain probability,
 *      and hourly conditions; timezone=auto&forecast_days=5.
 *   3. Render one compact card: temperature + icon + condition label, Rain /
 *      Humidity / Wind in tabular numerals, and a one-line spray note ONLY
 *      when conditions are relevant (hold or window). No seasonal fallback,
 *      no dummy figures, no invented readings: missing numbers render "—"
 *      and a failed fetch renders an explicit unavailable + retry state.
 *
 * Budgets: live fetch connect 2 s / total 4 s; geocode connect 2 s / total
 * 3 s, attempted at most once per farm per session. Never throws: every
 * database or network failure degrades to coords mode 'none' or wx null.
 */

require_once __DIR__ . '/today_hub.php';
require_once __DIR__ . '/../includes/http_client.php';

const VAYUMA_LIVEWX_URL = 'https://api.open-meteo.com/v1/forecast';
const VAYUMA_LIVEWX_CONNECT_TIMEOUT = 3;
const VAYUMA_LIVEWX_TIMEOUT = 6;
const VAYUMA_LIVEWX_WIND_LIMIT = 15;
const VAYUMA_LIVEWX_RAIN_LIMIT = 60;

/** Compact dashboard query — live field metrics and a five-day outlook. */
function vayuma_livewx_query(float $lat, float $lon): string
{
    return http_build_query([
        'latitude' => round($lat, 4),
        'longitude' => round($lon, 4),
        'current' => 'temperature_2m,apparent_temperature,relative_humidity_2m,dew_point_2m,precipitation,weather_code,wind_speed_10m,wind_direction_10m',
        'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_probability_max',
        // Spray-engine hourly subset: 'hourly' => 'temperature_2m,precipitation_probability,wind_speed_10m,relative_humidity_2m'
        'hourly' => 'temperature_2m,precipitation_probability,wind_speed_10m,relative_humidity_2m,soil_moisture_0_to_1cm',
        'timezone' => 'Africa/Nairobi',
        'forecast_days' => 5,
    ]);
}

/** True when the pair is usable farm coordinates (Kenya bounds when known). */
function vayuma_livewx_valid_coords($lat, $lon): bool
{
    if (!is_numeric($lat) || !is_numeric($lon)) return false;
    if (function_exists('vayuma_kenya_coordinates_valid')) {
        return vayuma_kenya_coordinates_valid($lat, $lon);
    }
    $lat = (float)$lat;
    $lon = (float)$lon;
    if ($lat < -90.0 || $lat > 90.0 || $lon < -180.0 || $lon > 180.0) return false;
    return !($lat === 0.0 && $lon === 0.0);
}

/** Numeric float or null (never a dummy zero). */
function vayuma_livewx_num($value): ?float
{
    return is_numeric($value) ? (float)$value : null;
}

/**
 * Adapt the shared WeatherService bundle to the compact dashboard-card shape.
 *
 * @param array<string, mixed> $bundle
 * @return array<string, mixed>|null
 */
function vayuma_livewx_from_service_bundle(array $bundle): ?array
{
    if (empty($bundle['ok'])) return null;

    $current = is_array($bundle['current'] ?? null) ? $bundle['current'] : [];
    $dailyRows = is_array($bundle['daily_7d'] ?? null) ? $bundle['daily_7d'] : [];
    $hourlyRows = is_array($bundle['hourly_24h'] ?? null) ? $bundle['hourly_24h'] : [];
    $daily = [];
    foreach (array_slice($dailyRows, 0, 5) as $row) {
        if (!is_array($row)) continue;
        $date = (string)($row['date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) continue;
        $daily[] = [
            'date' => $date,
            'tmax' => vayuma_livewx_num($row['temp_max_c'] ?? null),
            'tmin' => vayuma_livewx_num($row['temp_min_c'] ?? null),
            'rain_prob' => vayuma_livewx_num($row['rain_prob_pct'] ?? null),
            'code' => is_numeric($row['weather_code'] ?? null) ? (int)$row['weather_code'] : null,
        ];
    }

    $hourly = [];
    foreach (array_slice($hourlyRows, 0, 24) as $row) {
        if (!is_array($row)) continue;
        $hourly[] = [
            'time' => (string)($row['time'] ?? ''),
            'temp' => vayuma_livewx_num($row['temp_c'] ?? null),
            'rain_prob' => vayuma_livewx_num($row['rain_prob_pct'] ?? null),
            'precip' => vayuma_livewx_num($row['rain_mm'] ?? null),
            'code' => is_numeric($row['weather_code'] ?? null) ? (int)$row['weather_code'] : null,
            'wind' => vayuma_livewx_num($row['wind_kmh'] ?? null),
            'humidity' => vayuma_livewx_num($row['humidity_pct'] ?? null),
        ];
    }

    // A daily code describes the day's overall forecast, not the current sky.
    // Never use it to fill a missing current condition.
    $code = is_numeric($current['weather_code'] ?? null) ? (int)$current['weather_code'] : null;
    $currentRainProbability = null;
    if ($hourly !== []) {
        $code ??= is_numeric($hourly[0]['code'] ?? null) ? (int)$hourly[0]['code'] : null;
        $currentRainProbability = $hourly[0]['rain_prob'] ?? null;
    }
    $temp = vayuma_livewx_num($current['temp_c'] ?? null);
    if ($daily === [] || ($temp === null && $code === null)) return null;

    return [
        'temp' => $temp,
        'feels_like' => vayuma_livewx_num($current['feels_like_c'] ?? null),
        'dew_point' => vayuma_livewx_num($current['dew_point_c'] ?? null),
        'humidity' => vayuma_livewx_num($current['humidity_pct'] ?? null),
        'precip' => vayuma_livewx_num($current['precipitation_mm'] ?? null),
        'rain_prob' => $currentRainProbability,
        'code' => $code,
        'wind' => vayuma_livewx_num($current['wind_kmh'] ?? null),
        'wind_compass' => is_string($current['wind_compass'] ?? null) ? $current['wind_compass'] : null,
        'soil_moisture' => vayuma_livewx_num($current['soil_moisture_m3'] ?? null),
        'observed_at' => is_string($current['observed_at'] ?? null) ? $current['observed_at'] : null,
        'timezone' => is_string($bundle['timezone'] ?? null) && $bundle['timezone'] !== ''
            ? $bundle['timezone'] : 'Africa/Nairobi',
        'daily' => $daily,
        'hourly' => $hourly,
        'fetched_at' => (string)($bundle['fetched_at'] ?? ''),
        'is_stale' => !empty($bundle['is_stale']),
    ];
}

/**
 * Clean human label for the farm's saved place (PURE): the most specific
 * saved town first, then the county — never coordinates, never blank.
 * Returns e.g. "Kamau · Nyeri", "Nyeri County", or the farm name.
 */
function vayuma_livewx_place_label(array $farm, ?array $loc = null): string
{
    $loc = is_array($loc) ? $loc : [];
    $pick = static function (array $row, array $keys): string {
        foreach ($keys as $key) {
            $value = trim((string)($row[$key] ?? ''));
            if ($value !== '' && $value !== '0') return $value;
        }
        return '';
    };
    $town = $pick($loc, ['village', 'ward_name', 'sub_county_name']);
    if ($town === '') $town = $pick($farm, ['village', 'ward_name', 'sub_county_name']);
    $county = $pick($loc, ['county_name']);
    if ($county === '') $county = $pick($farm, ['county_name']);
    if ($town !== '' && $county !== '') return $town . ' · ' . $county;
    if ($county !== '') return $county . ' County';
    if ($town !== '') return $town;
    $farmName = trim((string)($farm['farm_name'] ?? ''));
    return $farmName !== '' ? $farmName : 'Farm';
}

/**
 * One Open-Meteo geocoding lookup for a saved town inside a county.
 * Reuses the hub's county-validated picker; null on any failure.
 */
function vayuma_livewx_geocode(string $town, string $county): ?array
{
    if (function_exists('vayuma_td_geocode')) {
        return vayuma_td_geocode($town, $county);
    }
    if (trim($town) === '') return null;
    $url = 'https://geocoding-api.open-meteo.com/v1/search?' . http_build_query([
        'name' => trim($town), 'count' => 5, 'language' => 'en',
        'format' => 'json', 'countryCode' => 'KE',
    ]);
    $res = vayuma_http_get($url, 3, 4, 200000);
    if ($res['errno'] !== 0 || $res['status'] !== 200 || $res['body'] === '') return null;
    $body = $res['body'];
    $data = json_decode($body, true);
    $results = is_array($data) ? ($data['results'] ?? null) : null;
    if (!is_array($results) || !$results) return null;
    foreach ($results as $row) {
        if (!is_array($row) || strtoupper((string)($row['country_code'] ?? '')) !== 'KE') continue;
        if (!vayuma_livewx_valid_coords($row['latitude'] ?? null, $row['longitude'] ?? null)) continue;
        return ['lat' => round((float)$row['latitude'], 5), 'lon' => round((float)$row['longitude'], 5)];
    }
    return null;
}

/**
 * Persist geocoded coordinates for an owned farm (same upsert shape as the
 * farm-location writers). Returns true when the row now holds the coords.
 */
function vayuma_livewx_save_coords($conn, int $farmId, float $lat, float $lon, array $names): bool
{
    if ($farmId < 1 || !vayuma_livewx_valid_coords($lat, $lon)) return false;
    $county = trim((string)($names['county_name'] ?? ''));
    $sub = trim((string)($names['sub_county_name'] ?? ''));
    $ward = trim((string)($names['ward_name'] ?? ''));
    $village = trim((string)($names['village'] ?? ''));
    try {
        $stmt = $conn->prepare(
            'INSERT INTO farm_locations (farm_id, county_name, sub_county_name, ward_name, village, latitude, longitude, location_source)
             VALUES (?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE latitude=VALUES(latitude), longitude=VALUES(longitude), location_source=VALUES(location_source)'
        );
        if (!$stmt) return false;
        $source = 'geocoded';
        $countySave = $county !== '' ? $county : null;
        $subSave = $sub !== '' ? $sub : null;
        $wardSave = $ward !== '' ? $ward : null;
        $villageSave = $village !== '' ? $village : null;
        $stmt->bind_param('issssdds', $farmId, $countySave, $subSave, $wardSave, $villageSave, $lat, $lon, $source);
        $ok = $stmt->execute();
        $stmt->close();
        return (bool)$ok;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Resolve the registered farm's forecast point: stored GPS, else a one-time
 * geocode of the saved town (persisted), else the saved county centroid.
 * Returns ['lat','lon','label','mode','approximate']; lat/lon null when none.
 */
function vayuma_livewx_ensure_farm_coords($conn, int $farmId, array $farm, ?array $loc = null): array
{
    $loc = is_array($loc) ? $loc : [];
    $label = vayuma_livewx_place_label($farm, $loc);
    $none = static fn() => ['lat' => null, 'lon' => null, 'label' => $label, 'mode' => 'none', 'approximate' => true];

    $lat = $loc['latitude'] ?? ($farm['latitude'] ?? null);
    $lon = $loc['longitude'] ?? ($farm['longitude'] ?? null);
    if (vayuma_livewx_valid_coords($lat, $lon)) {
        return ['lat' => (float)$lat, 'lon' => (float)$lon, 'label' => $label, 'mode' => 'gps', 'approximate' => false];
    }

    $towns = [];
    foreach (['village', 'ward_name', 'sub_county_name'] as $key) {
        foreach ([$loc[$key] ?? null, $farm[$key] ?? null] as $candidate) {
            $candidate = trim((string)$candidate);
            if ($candidate !== '' && !in_array($candidate, $towns, true)) $towns[] = $candidate;
        }
    }
    $county = trim((string)($loc['county_name'] ?? ($farm['county_name'] ?? '')));

    // Geocode at most once per farm per hour: a transient network failure
    // must not poison the whole session (the old once-per-session flag made
    // "Weather unavailable" permanent until re-login). Legacy flag value 1
    // reads as a long-ago attempt, so existing sessions retry immediately.
    $tried = isset($_SESSION['vy_livewx_geo_tried']) && is_array($_SESSION['vy_livewx_geo_tried'])
        ? $_SESSION['vy_livewx_geo_tried'] : [];
    $lastTry = (int)($tried[$farmId] ?? 0);
    if ($towns !== [] && (time() - $lastTry) >= 3600) {
        $tried[$farmId] = time();
        $_SESSION['vy_livewx_geo_tried'] = $tried;
        foreach ($towns as $town) {
            $hit = vayuma_livewx_geocode($town, $county);
            if (!is_array($hit) || !isset($hit['lat'], $hit['lon'])) continue;
            $saved = vayuma_livewx_save_coords($conn, $farmId, (float)$hit['lat'], (float)$hit['lon'], [
                'county_name' => $county,
                'sub_county_name' => (string)($loc['sub_county_name'] ?? ($farm['sub_county_name'] ?? '')),
                'ward_name' => (string)($loc['ward_name'] ?? ($farm['ward_name'] ?? '')),
                'village' => (string)($loc['village'] ?? ($farm['village'] ?? '')),
            ]);
            return [
                'lat' => (float)$hit['lat'], 'lon' => (float)$hit['lon'], 'label' => $label,
                'mode' => 'geocoded', 'approximate' => !$saved,
            ];
        }
    }

    if ($county !== '' && function_exists('vayuma_county_centroid')) {
        $centre = vayuma_county_centroid($county);
        if (is_array($centre) && isset($centre['lat'], $centre['lon'])
            && vayuma_livewx_valid_coords($centre['lat'], $centre['lon'])) {
            return [
                'lat' => (float)$centre['lat'], 'lon' => (float)$centre['lon'],
                'label' => $county . ' County', 'mode' => 'county', 'approximate' => true,
            ];
        }
    }
    return $none();
}

/**
 * ONE strict live Open-Meteo fetch with the exact specification query.
 * Returns the normalised payload or null — never partial dummy figures.
 */
function vayuma_livewx_fetch(float $lat, float $lon): ?array
{
    if (!vayuma_livewx_valid_coords($lat, $lon)) return null;
    $res = vayuma_http_get(
        VAYUMA_LIVEWX_URL . '?' . vayuma_livewx_query($lat, $lon),
        VAYUMA_LIVEWX_CONNECT_TIMEOUT,
        VAYUMA_LIVEWX_TIMEOUT,
        200000
    );
    if ($res['errno'] !== 0 || $res['status'] !== 200 || $res['body'] === '') {
        // Diagnosable trace (once per request): errno 60 = CA bundle missing,
        // 28 = timeout, 6 = DNS — previously this failed silently forever.
        static $logged = false;
        if (!$logged) {
            $logged = true;
            error_log(sprintf(
                'VAYUMA live weather fetch failed (lat %.4f lon %.4f): status %d errno %d %s',
                $lat, $lon, $res['status'], $res['errno'], $res['error']
            ));
        }
        return null;
    }
    $body = $res['body'];
    $data = json_decode($body, true);
    if (!is_array($data)) return null;

    $current = is_array($data['current'] ?? null) ? $data['current'] : [];
    $daily = is_array($data['daily'] ?? null) ? $data['daily'] : [];
    $dates = is_array($daily['time'] ?? null) ? array_values($daily['time']) : [];
    if ($dates === []) return null;
    $tmax = is_array($daily['temperature_2m_max'] ?? null) ? array_values($daily['temperature_2m_max']) : [];
    $tmin = is_array($daily['temperature_2m_min'] ?? null) ? array_values($daily['temperature_2m_min']) : [];
    $prob = is_array($daily['precipitation_probability_max'] ?? null) ? array_values($daily['precipitation_probability_max']) : [];
    $dayCodes = is_array($daily['weather_code'] ?? null) ? array_values($daily['weather_code']) : [];
    $days = [];
    foreach (array_slice($dates, 0, 5) as $i => $date) {
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) continue;
        $days[] = [
            'date' => $date,
            'tmax' => vayuma_livewx_num($tmax[$i] ?? null),
            'tmin' => vayuma_livewx_num($tmin[$i] ?? null),
            'rain_prob' => vayuma_livewx_num($prob[$i] ?? null),
            'code' => is_numeric($dayCodes[$i] ?? null) ? (int)$dayCodes[$i] : null,
        ];
    }
    if ($days === []) return null;

    $hourlyRows = [];
    $hourlyRaw = is_array($data['hourly'] ?? null) ? $data['hourly'] : [];
    $hTimes = is_array($hourlyRaw['time'] ?? null) ? array_values($hourlyRaw['time']) : [];
    $hTemp = is_array($hourlyRaw['temperature_2m'] ?? null) ? array_values($hourlyRaw['temperature_2m']) : [];
    $hRain = is_array($hourlyRaw['precipitation_probability'] ?? null) ? array_values($hourlyRaw['precipitation_probability']) : [];
    $hWind = is_array($hourlyRaw['wind_speed_10m'] ?? null) ? array_values($hourlyRaw['wind_speed_10m']) : [];
    $hHum = is_array($hourlyRaw['relative_humidity_2m'] ?? null) ? array_values($hourlyRaw['relative_humidity_2m']) : [];
    $hSoil = is_array($hourlyRaw['soil_moisture_0_to_1cm'] ?? null) ? array_values($hourlyRaw['soil_moisture_0_to_1cm']) : [];
    $currentTime = is_string($current['time'] ?? null) ? (string)$current['time'] : '';
    $currentHour = substr($currentTime, 0, 13);
    $soilMoisture = null;
    $hourStartIndex = 0;
    foreach ($hTimes as $i => $hourTime) {
        if (is_string($hourTime) && substr($hourTime, 0, 13) === $currentHour) {
            $hourStartIndex = $i;
            $soilMoisture = vayuma_livewx_num($hSoil[$i] ?? null);
            break;
        }
    }
    foreach (array_slice($hTimes, $hourStartIndex, 24) as $offset => $timeStr) {
        $i = $hourStartIndex + $offset;
        if (!is_string($timeStr) || $timeStr === '') continue;
        $hourlyRows[] = [
            'time' => $timeStr,
            'temp' => vayuma_livewx_num($hTemp[$i] ?? null),
            'rain_prob' => vayuma_livewx_num($hRain[$i] ?? null),
            'wind' => vayuma_livewx_num($hWind[$i] ?? null),
            'humidity' => vayuma_livewx_num($hHum[$i] ?? null),
        ];
    }

    $code = isset($current['weather_code']) && is_numeric($current['weather_code']) ? (int)$current['weather_code'] : null;
    $temp = vayuma_livewx_num($current['temperature_2m'] ?? null);
    $windDegrees = vayuma_livewx_num($current['wind_direction_10m'] ?? null);
    $windCompass = null;
    if ($windDegrees !== null) {
        $compassPoints = ['N', 'NNE', 'NE', 'ENE', 'E', 'ESE', 'SE', 'SSE', 'S', 'SSW', 'SW', 'WSW', 'W', 'WNW', 'NW', 'NNW'];
        $windCompass = $compassPoints[(int)round($windDegrees / 22.5) % 16];
    }
    // A live card without a temperature is not a live card: fail honestly.
    if ($temp === null && $code === null) return null;
    return [
        'temp' => $temp,
        'feels_like' => vayuma_livewx_num($current['apparent_temperature'] ?? null),
        'dew_point' => vayuma_livewx_num($current['dew_point_2m'] ?? null),
        'humidity' => vayuma_livewx_num($current['relative_humidity_2m'] ?? null),
        'precip' => vayuma_livewx_num($current['precipitation'] ?? null),
        'code' => $code,
        'wind' => vayuma_livewx_num($current['wind_speed_10m'] ?? null),
        'wind_compass' => $windCompass,
        'soil_moisture' => $soilMoisture,
        'observed_at' => $currentTime !== '' ? $currentTime : null,
        'timezone' => is_string($data['timezone'] ?? null) && $data['timezone'] !== '' ? (string)$data['timezone'] : 'Africa/Nairobi',
        'daily' => $days,
        'hourly' => $hourlyRows,
        'fetched_at' => gmdate('Y-m-d H:i:s'),
    ];
}

/** WMO weather code → condition key for icons and labels. */
function vayuma_livewx_condition(?int $code): string
{
    if (function_exists('vayuma_fws_condition')) return vayuma_fws_condition($code);
    if ($code === null) return 'unknown';
    if ($code === 0) return 'clear';
    if ($code <= 2) return 'partly_cloudy';
    if ($code === 3) return 'cloudy';
    if ($code === 45 || $code === 48) return 'fog';
    if ($code >= 51 && $code <= 57) return 'drizzle';
    if (in_array($code, [65, 67, 82], true)) return 'heavy_rain';
    if (($code >= 61 && $code <= 67) || ($code >= 80 && $code <= 82)) return 'rain';
    if ($code >= 95) return 'thunder';
    return 'cloudy';
}

/**
 * One-line spray note — ONLY when relevant: a hold (wind/rain) or a calm
 * dry window. Unknown readings stay silent instead of guessing.
 */
function vayuma_livewx_spray_note(array $wx, ?string $lang = null): ?array
{
    $lang = function_exists('vayuma_td_lang') ? vayuma_td_lang($lang) : 'en';
    $today = $wx['daily'][0] ?? [];
    $day = [
        'wind_max' => $wx['wind'] ?? null,
        'rain_prob' => $today['rain_prob'] ?? null,
        'rain_mm' => null,
    ];
    $thr = ['wind' => VAYUMA_LIVEWX_WIND_LIMIT, 'rain' => VAYUMA_LIVEWX_RAIN_LIMIT];
    if (function_exists('vayuma_td_spray_note')) {
        $verdict = vayuma_td_spray_note($day, $thr, $lang);
    } else {
        $wind = is_numeric($day['wind_max']) ? (float)$day['wind_max'] : null;
        $prob = is_numeric($day['rain_prob']) ? (float)$day['rain_prob'] : null;
        if ($wind !== null && $wind > $thr['wind']) {
            $verdict = ['tone' => 'bad', 'line' => 'Hold sprays — wind ' . (int)round($wind) . ' km/h'];
        } elseif ($prob !== null && $prob >= $thr['rain']) {
            $verdict = ['tone' => 'bad', 'line' => 'Hold sprays — rain likely (' . (int)round($prob) . '%)'];
        } elseif ($wind !== null && ($prob === null || $prob < 40)) {
            $verdict = ['tone' => 'good', 'line' => 'Calm dry window — spray early or late'];
        } else {
            $verdict = ['tone' => 'info', 'line' => ''];
        }
    }
    if (($verdict['tone'] ?? 'info') === 'info') return null;
    return ['tone' => (string)$verdict['tone'], 'line' => (string)$verdict['line']];
}


/**
 * Deterministic hourly spray verdict (flagship spec):
 *   GO      rain <20% next 4h, wind 3–15 km/h, temp 15–28°C
 *   CAUTION wind 16–22 km/h or temp 29–32°C in the next 6h
 *   HOLD    rain ≥30% within 3h, wind >22 km/h, or dead calm <2 km/h
 * Returns null when no hourly rows exist (caller falls back to the
 * daily-aggregate note). Tones map to existing td-preview__spray classes:
 * good / caution / bad.
 */
function vayuma_livewx_spray_hourly(array $wx, ?string $lang = null): ?array
{
    $lang = function_exists('vayuma_td_lang') ? vayuma_td_lang($lang) : 'en';
    $tr = static fn(string $key, ...$a): string => function_exists('vayuma_td_tr') ? vayuma_td_tr($key, $lang, ...$a) : $key;
    $rows = is_array($wx['hourly'] ?? null) ? $wx['hourly'] : [];
    if (!$rows) return null;
    $tzName = is_string($wx['timezone'] ?? null) && $wx['timezone'] !== '' ? (string)$wx['timezone'] : 'Africa/Nairobi';
    try {
        $tz = new DateTimeZone($tzName);
    } catch (Throwable $e) {
        $tz = new DateTimeZone('Africa/Nairobi');
    }
    $now = new DateTimeImmutable('now', $tz);
    $startIdx = null;
    foreach ($rows as $i => $row) {
        try {
            $at = new DateTimeImmutable(str_replace('T', ' ', (string)($row['time'] ?? '')), $tz);
        } catch (Throwable $e) {
            continue;
        }
        if ($at >= $now->modify('-1 hour')) { $startIdx = $i; break; }
    }
    if ($startIdx === null) $startIdx = 0;
    $next6 = array_slice($rows, $startIdx, 6);
    if (!$next6) return null;
    $rainNext6 = null; $windMax6 = null; $tempMax6 = null; $tempMin6 = null;
    $rainHoldAt = null; $goUntil = null;
    foreach ($next6 as $j => $row) {
        $rain = isset($row['rain_prob']) && is_numeric($row['rain_prob']) ? (float)$row['rain_prob'] : null;
        $wind = isset($row['wind']) && is_numeric($row['wind']) ? (float)$row['wind'] : null;
        $temp = isset($row['temp']) && is_numeric($row['temp']) ? (float)$row['temp'] : null;
        if ($rain !== null) $rainNext6 = $rainNext6 === null ? $rain : max($rainNext6, $rain);
        if ($wind !== null) $windMax6 = $windMax6 === null ? $wind : max($windMax6, $wind);
        if ($temp !== null) {
            $tempMax6 = $tempMax6 === null ? $temp : max($tempMax6, $temp);
            $tempMin6 = $tempMin6 === null ? $temp : min($tempMin6, $temp);
        }
        if ($rainHoldAt === null && $j < 3 && $rain !== null && $rain >= 30) {
            $rainHoldAt = vayuma_livewx_hm((string)($row['time'] ?? ''), $tzName);
        }
        $goOk = ($rain === null || $rain < 20) && ($wind === null || ($wind >= 3 && $wind <= 15)) && ($temp === null || ($temp >= 15 && $temp <= 28));
        if ($goUntil === null && !$goOk) {
            $goUntil = vayuma_livewx_hm((string)($row['time'] ?? ''), $tzName);
        }
    }
    $firstWind = isset($next6[0]['wind']) && is_numeric($next6[0]['wind']) ? (float)$next6[0]['wind'] : null;
    $base = ['rain_next6' => $rainNext6, 'wind_max6' => $windMax6, 'temp_max6' => $tempMax6];
    if ($rainHoldAt !== null && $rainHoldAt !== '') {
        return $base + ['verdict' => 'HOLD', 'tone' => 'bad', 'line' => $tr('td_spray_hold_rain_at', $rainHoldAt)];
    }
    if ($windMax6 !== null && $windMax6 > 22) {
        return $base + ['verdict' => 'HOLD', 'tone' => 'bad', 'line' => $tr('td_spray_hold_wind', (int)round($windMax6))];
    }
    if ($firstWind !== null && $firstWind < 2) {
        return $base + ['verdict' => 'HOLD', 'tone' => 'bad', 'line' => $tr('td_spray_hold_calm')];
    }
    if (($windMax6 !== null && $windMax6 >= 16) || ($tempMax6 !== null && $tempMax6 >= 29 && $tempMax6 <= 32)) {
        return $base + ['verdict' => 'CAUTION', 'tone' => 'caution', 'line' => $tr('td_spray_caution')];
    }
    $rain4 = null;
    foreach (array_slice($next6, 0, 4) as $row) {
        if (isset($row['rain_prob']) && is_numeric($row['rain_prob'])) {
            $rain4 = $rain4 === null ? (float)$row['rain_prob'] : max($rain4, (float)$row['rain_prob']);
        }
    }
    if (($rain4 === null || $rain4 < 20) && ($windMax6 === null || $windMax6 <= 15)
        && ($tempMax6 === null || ($tempMax6 >= 15 && $tempMax6 <= 28))) {
        $line = ($goUntil !== null && $goUntil !== '')
            ? $tr('td_spray_go_until', $goUntil)
            : $tr('td_spray_go');
        return $base + ['verdict' => 'GO', 'tone' => 'good', 'line' => $line];
    }
    return $base + ['verdict' => 'CAUTION', 'tone' => 'caution', 'line' => $tr('td_spray_caution')];
}

/** "HH:MM" in the farm timezone from an Open-Meteo timestamp. */
function vayuma_livewx_hm(?string $value, string $timezone): string
{
    if (!is_string($value) || !preg_match('/[ T](\d{2}:\d{2})/', $value, $m)) return '';
    try {
        $tz = new DateTimeZone($timezone !== '' ? $timezone : 'Africa/Nairobi');
        $at = new DateTimeImmutable(str_replace('T', ' ', $value), $tz);
        return $at->format('H:i');
    } catch (Throwable $e) {
        return $m[1];
    }
}

/**
 * The compact strict-live card: temperature + icon + condition label, Rain /
 * Humidity / Wind in tabular numerals, and the spray note only when
 * relevant. $wx null (or coords mode 'none') renders the explicit
 * unavailable state with a retry button — zero dummy figures, always.
 */
function vayuma_livewx_render_card(?array $wx, array $coords, ?string $lang = null, array $options = []): string
{
    $lang = function_exists('vayuma_td_lang') ? vayuma_td_lang($lang) : 'en';
    $h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $tr = static fn(string $key, ...$a): string => function_exists('vayuma_td_tr') ? vayuma_td_tr($key, $lang, ...$a) : $key;
    $icon = static fn(string $name, int $size): string => function_exists('vayuma_td_icon')
        ? vayuma_td_icon($name, $size)
        : '<span aria-hidden="true">·</span>';
    $num = static function ($v, int $decimals = 0): string {
        if (!is_numeric($v)) return '—';
        $n = round((float)$v, $decimals);
        return $decimals > 0 ? number_format($n, $decimals) : (string)(int)$n;
    };

    $place = (string)($coords['label'] ?? '');
    $approx = !empty($coords['approximate']) && ($coords['mode'] ?? '') === 'county';
    $badge = $h($tr('td_live_badge', $place));
    if ($approx) $badge .= ' <span class="vy-livewx__approx">' . $h($tr('td_live_county_note')) . '</span>';

    $html = '<div class="vy-livewx" data-livewx data-livewx-mode="' . $h($coords['mode'] ?? 'none') . '">';
    $html .= '<p class="vy-livewx__badge"><span class="vy-livewx__dot" aria-hidden="true"></span><strong>' . $badge . '</strong></p>';

    if ($wx === null) {
        $html .= '<div class="vy-livewx__unavailable" role="status">'
            . '<span class="vy-livewx__unavailable-icon">' . $icon('partly_cloudy', 32) . '</span>'
            . '<p class="vy-livewx__unavailable-title">' . $h($tr('td_live_unavailable_t')) . '</p>'
            . '<p class="vy-livewx__unavailable-body">' . $h($tr('td_live_unavailable_b')) . '</p>'
            . '<button type="button" class="td-btn td-btn--ghost td-btn--sm" data-livewx-retry>'
            . $icon('refresh', 14) . '<span>' . $h($tr('td_live_retry')) . '</span></button>';
        // No resolved coordinates: retrying can never succeed — offer the fix.
        $locationHref = (string)($options['location_href'] ?? '');
        if (($coords['mode'] ?? '') === 'none' && $locationHref !== '') {
            $html .= '<a class="td-btn td-btn--ghost td-btn--sm" href="' . $h($locationHref) . '">'
                . '<span>' . $h($tr('td_live_add_location')) . '</span></a>';
        }
        $html .= '</div>';
        return $html . '</div>';
    }

    $cond = vayuma_livewx_condition($wx['code'] ?? null);
    $condLabel = function_exists('vayuma_aip_tr') ? vayuma_aip_tr('aip_cond_' . $cond, $lang) : ucfirst(str_replace('_', ' ', $cond));
    $today = $wx['daily'][0] ?? [];
    $rainStat = $num($today['rain_prob'] ?? null) . '%';
    $humStat = $num($wx['humidity'] ?? null) . '%';
    $windStat = $num($wx['wind'] ?? null) . ' km/h';
    $range = ($today['tmax'] ?? null) !== null || ($today['tmin'] ?? null) !== null
        ? $num($today['tmax'] ?? null) . '° / ' . $num($today['tmin'] ?? null) . '°' : '—';
    $observed = vayuma_livewx_hm($wx['observed_at'] ?? null, (string)($wx['timezone'] ?? 'Africa/Nairobi'));
    $meta = $observed !== '' ? $tr('td_live_updated', $observed) : $tr('td_live_badge_live');
    // Freshness at a glance (master spec Tier 2): "Updated Xm ago" beats a
    // bare clock time outdoors; older readings keep the clock form.
    $obsRaw = trim((string)($wx['observed_at'] ?? ''));
    if ($obsRaw !== '') {
        try {
            $obsTz = new DateTimeZone(((string)($wx['timezone'] ?? '') !== '') ? (string)$wx['timezone'] : 'Africa/Nairobi');
            $obsDt = new DateTimeImmutable(str_replace('T', ' ', $obsRaw), $obsTz);
            $mins = (int)floor(((new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->getTimestamp() - $obsDt->getTimestamp()) / 60);
            if ($mins < 1) $meta = $tr('td_live_updated_now');
            elseif ($mins < 180) $meta = $tr('td_live_updated_ago', $mins);
        } catch (Throwable $e) { /* keep the clock-time meta */ }
    }

    $html .= '<div class="vy-livewx__hero">'
        . '<span class="vy-livewx__icon">' . $icon($cond, 40) . '</span>'
        . '<span class="vy-livewx__temp tnum">' . $h($num($wx['temp'] ?? null)) . '<span class="vy-livewx__deg">°C</span></span>'
        . '<span class="vy-livewx__main">'
        . '<strong class="vy-livewx__cond">' . $h($condLabel) . ' <span class="vy-livewx__range tnum">· ' . $h($range) . '</span></strong>'
        . '<span class="vy-livewx__meta tnum">' . $h($meta) . '</span>'
        . '</span></div>';

    $html .= '<div class="vy-livewx__stats tnum">'
        . '<span class="td-stat-pill td-glass--soft">' . $icon('drop', 14) . '<span class="td-stat-pill__body"><small>' . $h($tr('td_wx_rain')) . '</small><b>' . $h($rainStat) . '</b></span></span>'
        . '<span class="td-stat-pill td-glass--soft">' . $icon('humidity', 14) . '<span class="td-stat-pill__body"><small>' . $h($tr('td_wx_humidity')) . '</small><b>' . $h($humStat) . '</b></span></span>'
        . '<span class="td-stat-pill td-glass--soft">' . $icon('wind', 14) . '<span class="td-stat-pill__body"><small>' . $h($tr('td_wx_wind')) . '</small><b>' . $h($windStat) . '</b></span></span>'
        . '</div>';

    $sprayHourly = vayuma_livewx_spray_hourly($wx, $lang);
    $spray = $sprayHourly ?? vayuma_livewx_spray_note($wx, $lang);
    if ($sprayHourly !== null && isset($sprayHourly['rain_next6']) && is_numeric($sprayHourly['rain_next6'])) {
        $rainStat = $num($sprayHourly['rain_next6']) . '%';
    }
    if (($options['spray'] ?? true) && $spray !== null && ($spray['line'] ?? '') !== '') {
        $html .= '<p class="td-preview__spray is-' . $h($spray['tone']) . '">' . $icon('spray', 15) . '<span>' . $h($spray['line']) . '</span></p>';
    }

    $html .= '<div class="vy-livewx__foot"><p class="td-src is-open_meteo_live"><span>'
        . $h($tr('td_live_attrib')) . '</span></p>'
        . '<button type="button" class="td-icon-btn td-wx__icon-action" data-livewx-retry title="' . $h($tr('td_live_retry')) . '" aria-label="' . $h($tr('td_live_retry')) . '">'
        . $icon('refresh', 15) . '</button></div>';
    return $html . '</div>';
}

/**
 * Live weather + coordinates for one registered farm, for pages other than the
 * dashboard (the recommendations screen). Same resolution order as the
 * dashboard: service bundle first, then the one-time location lookup.
 * Returns ['wx' => ?array, 'coords' => array]. Never throws.
 */
function vayuma_livewx_farm_payload($conn, int $userId, int $farmId, array $farm): array
{
    $coords = ['lat' => null, 'lon' => null, 'label' => '', 'mode' => 'none', 'approximate' => false];
    $wx = null;
    try {
        require_once __DIR__ . '/../app/Services/WeatherService.php';
        $bundle = $farmId > 0
            ? (new \Vayuma\Services\WeatherService($conn))->getWeatherForFarm($farmId, $userId)
            : ['ok' => false, 'code' => 'missing_coordinates'];
        $wf = is_array($bundle['farm'] ?? null) ? $bundle['farm'] : [];
        $coords = [
            'lat' => $wf['latitude'] ?? null,
            'lon' => $wf['longitude'] ?? null,
            'label' => (string)($wf['label'] ?? $wf['county'] ?? ''),
            'mode' => (string)($wf['mode'] ?? 'none'),
            'approximate' => !empty($wf['approximate']),
        ];
        $wx = vayuma_livewx_from_service_bundle($bundle);
        if (($bundle['code'] ?? '') === 'missing_coordinates') {
            $loc = null;
            if (function_exists('vayuma_schema_select')) {
                $verificationColumn = vayuma_schema_select($conn, 'farm_locations', '', 'verification_status', "''", 'verification_status');
                $locStmt = $conn->prepare('SELECT farm_id, county_id, sub_county_id, ward_id, county_name, sub_county_name, ward_name, village, latitude, longitude, location_source, ' . $verificationColumn . ' FROM farm_locations WHERE farm_id=? LIMIT 1');
                if ($locStmt) {
                    $locStmt->bind_param('i', $farmId);
                    $locStmt->execute();
                    $loc = $locStmt->get_result()->fetch_assoc() ?: null;
                    $locStmt->close();
                }
            }
            $coords = vayuma_livewx_ensure_farm_coords($conn, $farmId, $farm, $loc);
            if ($coords['lat'] !== null && $coords['lon'] !== null) {
                $wx = vayuma_livewx_fetch((float)$coords['lat'], (float)$coords['lon']);
            }
        }
    } catch (Throwable $e) {
        error_log('VAYUMA live weather payload unavailable: ' . get_class($e));
    }
    return ['wx' => $wx, 'coords' => $coords];
}
