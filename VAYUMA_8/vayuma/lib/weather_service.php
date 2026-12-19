<?php
/**
 * VAYUMA — Farm weather service (Step 4).
 *
 * Server-side provider abstraction with caching, timeouts, retry, stale-data
 * fallback and honest location precision. Weather failure NEVER blocks the
 * calendar or farm workspace. Attribution required by the provider is kept on
 * every payload. Provider endpoints follow Open-Meteo (as used by the existing
 * get_climate.php); replace `provider` in config/weather.php to switch sources.
 */

function vayuma_weather_config(): array
{
    $provider = getenv('VAYUMA_WEATHER_PROVIDER');
    $provider = $provider !== false && $provider !== '' ? (string)$provider : 'open-meteo';
    return [
        'provider' => $provider,
        'mukoko_url' => 'https://weather-api.mukoko.com',
        'forecast_url' => 'https://api.open-meteo.com/v1/forecast',
        'attribution' => $provider === 'mukoko'
            ? 'Weather: Mukoko Weather (weather.mukoko.com) — Africa-weighted model blend (ECMWF, NOAA GFS, DWD ICON, UK Met Office).'
            : 'Weather: Open-Meteo model estimates (open-meteo.com) — not field observations.',
        'licence_note' => $provider === 'mukoko'
            ? 'Forecasts from ECMWF, NOAA, DWD, ECCC, Météo-France, UK Met Office, CMA and JMA via Open-Meteo (CC BY 4.0), blended and served by Mukoko Weather. Credit mukoko weather when displaying data.'
            : 'Commercial use of Open-Meteo requires an appropriate licence or paid plan before production reliance.',
        'stale_after_minutes' => 180,
        'connect_timeout' => 5,
        'timeout' => 12,
        'forecast_days' => 7,
    ];
}

/** Resolve the best available location for a farm, with honest precision.
 * Returns ['mode'=>'gps'|'county'|'none', 'lat'?,'lon'?,'label'?,'approximate'=>bool]. */
function vayuma_weather_location($conn, array $farm): array
{
    $loc = null;
    $stmt = $conn->prepare('SELECT latitude, longitude, county_name, county_id, village FROM farm_locations WHERE farm_id=? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $farm['id']);
        $stmt->execute();
        $loc = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
    $label = trim(implode(', ', array_filter([$loc['village'] ?? '', $loc['county_name'] ?? ''])));
    if ($loc && $loc['latitude'] !== null && $loc['longitude'] !== null) {
        return ['mode' => 'gps', 'lat' => (float)$loc['latitude'], 'lon' => (float)$loc['longitude'], 'label' => $label ?: 'Saved farm coordinates', 'approximate' => false];
    }
    // Fallback: county centroid, resolved by county NAME. farm_locations.county_id
    // holds administrative_units ids (a different id space from the config
    // file's region-scoped keys), so ids cannot be used for this lookup.
    $countyName = trim((string)($loc['county_name'] ?? ''));
    if ($countyName === '' && $loc && $loc['county_id']) {
        try {
            $cn = $conn->prepare("SELECT name FROM administrative_units WHERE id=? AND unit_type='county' LIMIT 1");
            if ($cn) {
                $cid = (int)$loc['county_id'];
                $cn->bind_param('i', $cid);
                $cn->execute();
                $countyName = (string)($cn->get_result()->fetch_assoc()['name'] ?? '');
                $cn->close();
            }
        } catch (Throwable $e) {
            $countyName = '';
        }
    }
    // Ward-level fallback: staff onboarding records carry the ward (and often
    // captured GPS) for claimed farmers; ward/sub-county centroids beat the
    // county centre for Open-Meteo forecasts and alerts.
    $subName = ''; $wardName = ''; $recordPoint = null;
    if (!empty($farm['user_id'])) {
        try {
            $rl = $conn->prepare('SELECT county, sub_county, ward, latitude, longitude, location_source FROM onboarding_records WHERE claimed_by_user_id=? ORDER BY id DESC LIMIT 1');
            if ($rl) {
                $rlUid = (int)$farm['user_id'];
                $rl->bind_param('i', $rlUid);
                $rl->execute();
                $recordRow = $rl->get_result()->fetch_assoc() ?: null;
                $rl->close();
                if ($recordRow) {
                    if ($countyName === '') $countyName = trim((string)($recordRow['county'] ?? ''));
                    $subName = trim((string)($recordRow['sub_county'] ?? ''));
                    $wardName = trim((string)($recordRow['ward'] ?? ''));
                    if (($recordRow['latitude'] ?? null) !== null && ($recordRow['longitude'] ?? null) !== null) {
                        $recordPoint = ['lat' => (float)$recordRow['latitude'], 'lon' => (float)$recordRow['longitude'], 'gps' => (string)($recordRow['location_source'] ?? '') === 'gps'];
                    }
                }
            }
        } catch (Throwable $e) { $recordPoint = null; }
    }
    if ($recordPoint && $recordPoint['gps']) {
        return ['mode' => 'gps', 'lat' => $recordPoint['lat'], 'lon' => $recordPoint['lon'], 'label' => trim(implode(', ', array_filter([$wardName, $countyName]))) ?: 'Recorded farm coordinates', 'approximate' => false];
    }
    if (!function_exists('vayuma_admin_centroid')) { require_once __DIR__ . '/../includes/admin_centroids.php'; }
    if (function_exists('vayuma_admin_centroid')) {
        $pt = vayuma_admin_centroid($countyName, $subName, $wardName);
        if ($pt !== null && $pt['level'] !== 'county') {
            return ['mode' => $pt['level'], 'lat' => $pt['lat'], 'lon' => $pt['lon'],
                    'label' => trim(implode(', ', array_filter([$wardName !== '' ? $wardName : $subName, $countyName]))) ?: 'Ward centre', 'approximate' => true];
        }
        if ($pt !== null && $countyName === '') {
            return ['mode' => 'county', 'lat' => $pt['lat'], 'lon' => $pt['lon'], 'label' => 'County centre', 'approximate' => true];
        }
    }
    if ($countyName !== '') {
        require_once __DIR__ . '/../includes/farm_setup_catalogue.php';
        $centroid = vayuma_county_centroid($countyName);
        if ($centroid) {
            return ['mode' => 'county', 'lat' => $centroid['lat'], 'lon' => $centroid['lon'],
                    'label' => $countyName . ' (county centre)', 'approximate' => true];
        }
    }
    return ['mode' => 'none', 'label' => $label, 'approximate' => true];
}

/**
 * weather_cache is only a cache. If the table is missing or has an older,
 * different shape (e.g. "Unknown column 'cache_key'"), every cache read or
 * write is skipped for the rest of the request — the forecast is fetched live
 * or shown as unavailable, but the page itself never fails. Logged once.
 */
function vayuma_weather_cache_off(?Throwable $error = null): bool
{
    static $off = false;
    if ($error !== null && !$off) {
        $off = true;
        error_log('VAYUMA weather cache disabled for this request (MySQL ' . (int)$error->getCode() . '): '
            . substr($error->getMessage(), 0, 160) . ' — recreate weather_cache from database/migrations/agronomy_intelligence_core.sql.');
    }
    return $off;
}

function vayuma_weather_cache_key(string $provider, float $lat, float $lon): string
{
    // ~1 km grid: the same cached forecast serves nearby farms without
    // identifying one farm's exact coordinates in the cache key.
    return $provider . ':' . md5(round($lat, 2) . ',' . round($lon, 2));
}

/** Fetch live forecast from Mukoko Weather (Africa-optimised, no API key).
 * Returns ['error'=>false, 'data'=>array] on success, ['error'=>true, ...] on failure.
 * Mukoko payload shape: { current: {temp, humidity, windSpeed, ...},
 *   daily: [{date, high, low, precipitationProbability, ...}], attribution, ... }
 * Fields Mukoko does not provide (rain_mm, wind_max, et0) are normalised to null. */
function vayuma_weather_fetch_mukoko(float $lat, float $lon, array $options = []): array
{
    $config = vayuma_weather_config();
    $timeout = max(1, (int)($options['timeout'] ?? $config['timeout']));
    $connectTimeout = min($config['connect_timeout'], max(1, $timeout - 1));

    $query = http_build_query([
        'latitude' => round($lat, 4),
        'longitude' => round($lon, 4),
    ]);

    $ch = curl_init($config['mukoko_url'] . '/v1/weather?' . $query);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => $connectTimeout,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: VAYUMA/1.0'],
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno = (int)curl_errno($ch);
    curl_close($ch);

    if ($errno !== 0 || !is_string($body) || $status !== 200) {
        return ['error' => true, 'status' => $status, 'errno' => $errno];
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        return ['error' => true, 'status' => $status];
    }
    return ['error' => false, 'data' => $decoded];
}

/** Normalise a Mukoko Weather payload into Open-Meteo-compatible shape so the
 * existing vayuma_weather_result() can assemble the VAYUMA day-list. Missing
 * Mukoko fields (rain mm, wind max, ET₀) become null. */
function vayuma_weather_mukoko_to_openmeteo(array $data): array
{
    $current = $data['current'] ?? [];
    $daily = $data['daily'] ?? [];
    $dates = array_map(fn($d) => (string)($d['date'] ?? ''), $daily);

    $highs = [];
    $lows = [];
    $rainProb = [];
    foreach ($daily as $day) {
        $highs[] = isset($day['high']) && is_numeric($day['high']) ? (float)$day['high'] : null;
        $lows[] = isset($day['low']) && is_numeric($day['low']) ? (float)$day['low'] : null;
        $rainProb[] = isset($day['precipitationProbability']) && is_numeric($day['precipitationProbability']) ? (float)$day['precipitationProbability'] : null;
    }

    return [
        'current' => [
            'temperature_2m' => isset($current['temp']) && is_numeric($current['temp']) ? (float)$current['temp'] : null,
            'relative_humidity_2m' => isset($current['humidity']) && is_numeric($current['humidity']) ? (float)$current['humidity'] : null,
            'wind_speed_10m' => isset($current['windSpeed']) && is_numeric($current['windSpeed']) ? (float)$current['windSpeed'] : null,
        ],
        'daily' => [
            'time' => $dates,
            'temperature_2m_max' => $highs,
            'temperature_2m_min' => $lows,
            'precipitation_sum' => array_fill(0, count($daily), null),
            'precipitation_probability_max' => $rainProb,
            'wind_speed_10m_max' => array_fill(0, count($daily), null),
            'et0_fao_evapotranspiration' => array_fill(0, count($daily), null),
        ],
        'timezone' => 'Africa/Nairobi',
        'attribution' => $data['attribution'] ?? 'Mukoko Weather',
    ];
}

/** Search place names via Mukoko (free, no key). Returns array of results or []. */
function vayuma_weather_search_places(string $query): array
{
    if (trim($query) === '') {
        return [];
    }
    $config = vayuma_weather_config();
    $url = $config['mukoko_url'] . '/v1/search?' . http_build_query(['q' => $query]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: VAYUMA/1.0'],
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($status !== 200 || !is_string($body)) {
        return [];
    }
    $decoded = json_decode($body, true);
    return is_array($decoded) ? $decoded : [];
}

/** Reverse-geocode coordinates to a place name via Mukoko. */
function vayuma_weather_geo_lookup(float $lat, float $lon): ?array
{
    $config = vayuma_weather_config();
    $url = $config['mukoko_url'] . '/v1/geo?' . http_build_query(['lat' => round($lat, 4), 'lon' => round($lon, 4)]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: VAYUMA/1.0'],
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($status !== 200 || !is_string($body)) {
        return null;
    }
    $decoded = json_decode($body, true);
    return is_array($decoded) ? $decoded : null;
}

/** Fetch (or reuse cached) forecast for coordinates. Returns:
 * ['status'=>'ok'|'stale'|'unavailable', 'current'=>?array, 'days'=>array,
 *  'fetched_at'=>?string, 'attribution'=>string, 'approximate_location'=>bool, 'label'=>?string]
 * Options (all optional, defaults keep the original behaviour):
 *   'cache_only' => true   never touch the network (page renders stay instant)
 *   'timeout'    => int    total upstream budget in seconds (e.g. 3 on dashboards)
 *   'attempts'   => int    upstream attempts (default 2) */
function vayuma_weather_forecast($conn, float $lat, float $lon, ?string $label = null, bool $approximate = true, array $options = []): array
{
    $config = vayuma_weather_config();
    if (isset($options['timeout'])) {
        $budget = max(1, (int)$options['timeout']);
        $config['timeout'] = $budget;
        $config['connect_timeout'] = min($config['connect_timeout'], max(1, $budget - 1));
    }
    $attempts = max(1, min(2, (int)($options['attempts'] ?? 2)));
    $key = vayuma_weather_cache_key($config['provider'], $lat, $lon);
    $payload = null;
    $fetchedAt = null;
    $row = null;
    if (!vayuma_weather_cache_off()) {
        try {
            $stmt = $conn->prepare('SELECT payload, fetched_at, stale_after_minutes FROM weather_cache WHERE cache_key=? LIMIT 1');
            if ($stmt) {
                $stmt->bind_param('s', $key);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
            }
        } catch (Throwable $e) {
            vayuma_weather_cache_off($e);
            $row = null;
        }
    }
    if ($row) {
        $payload = json_decode((string)$row['payload'], true);
        $fetchedAt = $row['fetched_at'];
        $ageMinutes = (int)floor((time() - strtotime((string)$row['fetched_at'])) / 60);
        if (is_array($payload) && $ageMinutes < (int)$row['stale_after_minutes']) {
            return vayuma_weather_result('ok', $payload, $fetchedAt, $label, $approximate, $config);
        }
    }
    if (!empty($options['cache_only'])) {
        if (is_array($payload)) return vayuma_weather_result('stale', $payload, $fetchedAt, $label, $approximate, $config);
        return ['status' => 'unavailable', 'current' => null, 'days' => [], 'fetched_at' => null, 'attribution' => $config['attribution'], 'label' => $label, 'approximate' => $approximate, 'cache_miss' => true];
    }
    // Cache miss or stale: one fresh request, single retry, strict timeouts.
    $data = null;
    $fetchError = false;
    $httpStatus = 0;
    $now = time();
    $gridLat = round($lat, 2);
    $gridLon = round($lon, 2);
    // Cooldown: if a recent upstream failure (e.g. HTTP 429) occurred, serve
    // stale cache / unavailable instead of hammering the provider.
    $backoffKey = 'vy_weather_fail_until';
    $failUntil = (session_status() === PHP_SESSION_ACTIVE)
        ? (int)($_SESSION[$backoffKey] ?? 0) : 0;
    $inCooldown = $failUntil > $now;
    if ($inCooldown) {
        $fetchError = true;
        error_log('VAYUMA weather: in cooldown for grid ' . $key . ' until '
            . date('Y-m-d H:i:s', $failUntil));
    }
    for ($attempt = 0; $attempt < $attempts && $data === null; $attempt++) {
        if ($inCooldown) break;
        if ($config['provider'] === 'mukoko') {
            $result = vayuma_weather_fetch_mukoko($lat, $lon, ['timeout' => $config['timeout'], 'connect_timeout' => $config['connect_timeout']]);
            if (!$result['error']) {
                $data = vayuma_weather_mukoko_to_openmeteo($result['data']);
            } else {
                $fetchError = true;
                $httpStatus = $result['status'] ?? 0;
                error_log('VAYUMA weather: Mukoko upstream request failed for grid ' . $key . ' (HTTP ' . $httpStatus . ', errno ' . ($result['errno'] ?? 0) . ')');
            }
        } else {
            $query = http_build_query([
                'latitude' => $gridLat, 'longitude' => $gridLon,
                'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_sum,precipitation_probability_max,wind_speed_10m_max,et0_fao_evapotranspiration',
                'current' => 'temperature_2m,relative_humidity_2m,precipitation,weather_code,wind_speed_10m',
                'timezone' => 'auto', 'forecast_days' => $config['forecast_days'],
            ]);
            $ch = curl_init($config['forecast_url'] . '?' . $query);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => $config['connect_timeout'],
                CURLOPT_TIMEOUT => $config['timeout'], CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            ]);
            $body = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErrorNumber = curl_errno($ch);
            $httpStatus = $status;
            curl_close($ch);
            if (is_string($body) && $status === 200 && strlen($body) <= 1000000) {
                $decoded = json_decode($body, true);
                if (is_array($decoded) && isset($decoded['daily'])) $data = $decoded;
            } else {
                $fetchError = true;
                if ($status === 429) {
                    // Rate limited: stop retrying, back off longer so repeated
                    // dashboard/API calls do not hammer the provider.
                    $attempts = $attempt;
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        $_SESSION[$backoffKey] = $now + max(300, (int)($config['timeout'] ?? 12) * 5);
                    }
                    error_log('VAYUMA weather: rate limited (HTTP 429) for grid ' . $key);
                }
                error_log('VAYUMA weather: upstream request failed for grid ' . $key . ' (HTTP ' . $status . ', errno ' . $curlErrorNumber . ')');
            }
        }
    }
    if ($fetchError && session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION[$backoffKey] = $now + 300;
    }
    if ($fetchError && $data === null) {
        error_log('VAYUMA weather: all upstream fetch attempts failed for grid ' . $key);
    }
    if ($data !== null) {
        $now = date('Y-m-d H:i:s');
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!vayuma_weather_cache_off()) {
            try {
                $store = $conn->prepare('INSERT INTO weather_cache (cache_key, provider, latitude, longitude, payload, timezone, fetched_at, stale_after_minutes, last_success_at) VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload), timezone=VALUES(timezone), fetched_at=VALUES(fetched_at), last_success_at=VALUES(last_success_at), last_error=NULL, last_error_at=NULL');
                if ($store) {
                    $tz = (string)($data['timezone'] ?? '');
                    $store->bind_param('ssddsssii', $key, $config['provider'], $lat, $lon, $json, $tz, $now, $config['stale_after_minutes'], $now);
                    $store->execute();
                    $store->close();
                }
            } catch (Throwable $e) {
                vayuma_weather_cache_off($e);
            }
        }
        return vayuma_weather_result('ok', $data, $now, $label, $approximate, $config);
    }
    // Failure: log, then serve stale data if any exists (clearly flagged).
    $errorAt = date('Y-m-d H:i:s');
    if (!vayuma_weather_cache_off()) {
        try {
            $mark = $conn->prepare('UPDATE weather_cache SET last_error=?, last_error_at=? WHERE cache_key=?');
            if ($mark) { $err = 'Upstream weather request failed.'; $mark->bind_param('sss', $err, $errorAt, $key); $mark->execute(); $mark->close(); }
        } catch (Throwable $e) {
            vayuma_weather_cache_off($e);
        }
    }
    error_log('VAYUMA weather: upstream request failed for grid ' . $key);
    if (is_array($payload)) return vayuma_weather_result('stale', $payload, $fetchedAt, $label, $approximate, $config);
    return ['status' => 'unavailable', 'current' => null, 'days' => [], 'fetched_at' => null, 'attribution' => $config['attribution'], 'label' => $label, 'approximate' => $approximate];
}

/** Normalise a provider payload into the VAYUMA day-list shape. */
function vayuma_weather_result(string $status, array $payload, ?string $fetchedAt, ?string $label, bool $approximate, array $config): array
{
    $daily = $payload['daily'] ?? [];
    $times = $daily['time'] ?? [];
    $days = [];
    $n = count($times);
    for ($i = 0; $i < $n; $i++) {
        $days[] = [
            'date' => (string)$times[$i],
            't_max' => isset($daily['temperature_2m_max'][$i]) && is_numeric($daily['temperature_2m_max'][$i]) ? (float)$daily['temperature_2m_max'][$i] : null,
            't_min' => isset($daily['temperature_2m_min'][$i]) && is_numeric($daily['temperature_2m_min'][$i]) ? (float)$daily['temperature_2m_min'][$i] : null,
            'rain_mm' => isset($daily['precipitation_sum'][$i]) && is_numeric($daily['precipitation_sum'][$i]) ? (float)$daily['precipitation_sum'][$i] : null,
            'rain_probability' => isset($daily['precipitation_probability_max'][$i]) && is_numeric($daily['precipitation_probability_max'][$i]) ? (float)$daily['precipitation_probability_max'][$i] : null,
            'weather_code' => isset($daily['weather_code'][$i]) && is_numeric($daily['weather_code'][$i]) ? (int)$daily['weather_code'][$i] : null,
            'wind_max' => isset($daily['wind_speed_10m_max'][$i]) && is_numeric($daily['wind_speed_10m_max'][$i]) ? (float)$daily['wind_speed_10m_max'][$i] : null,
            'et0' => isset($daily['et0_fao_evapotranspiration'][$i]) && is_numeric($daily['et0_fao_evapotranspiration'][$i]) ? (float)$daily['et0_fao_evapotranspiration'][$i] : null,
        ];
    }
    $current = $payload['current'] ?? null;
    return [
        'status' => $status, 'current' => is_array($current) ? [
            'temperature' => is_numeric($current['temperature_2m'] ?? null) ? (float)$current['temperature_2m'] : null,
            'humidity' => is_numeric($current['relative_humidity_2m'] ?? null) ? (float)$current['relative_humidity_2m'] : null,
            'wind' => is_numeric($current['wind_speed_10m'] ?? null) ? (float)$current['wind_speed_10m'] : null,
            'weather_code' => isset($current['weather_code']) && is_numeric($current['weather_code']) ? (int)$current['weather_code'] : null,
        ] : null,
        'days' => $days, 'fetched_at' => $fetchedAt, 'timezone' => (string)($payload['timezone'] ?? ''),
        'attribution' => $config['attribution'], 'licence_note' => $config['licence_note'],
        'label' => $label, 'approximate_location' => $approximate,
    ];
}

/** Evaluate configurable weather rules against a forecast (PURE evaluation).
 * Returns alerts: ['rule_key','title','message','value','unit','days','period','priority','confidence']. */
function vayuma_weather_evaluate_rules(array $rules, array $forecast, string $today, int $maxWindow = 3): array
{
    $alerts = [];
    if ($forecast['status'] === 'unavailable') return $alerts;
    $days = $forecast['days'];
    foreach ($rules as $rule) {
        $window = max(1, min($maxWindow, (int)$rule['window_days']));
        $metric = (string)$rule['metric'];
        $unitMap = ['precipitation_sum' => 'mm', 'precipitation_probability' => '%', 'wind_max' => 'km/h', 'temp_max' => '°C', 'temp_min' => '°C', 'humidity' => '%'];
        $fieldMap = ['precipitation_sum' => 'rain_mm', 'precipitation_probability' => 'rain_probability', 'wind_max' => 'wind_max', 'temp_max' => 't_max', 'temp_min' => 't_min', 'humidity' => 'humidity'];
        $field = $fieldMap[$metric] ?? null;
        if ($field === null) continue;
        $worst = null;
        $covered = [];
        for ($i = 0; $i < $window && $i < count($days); $i++) {
            $value = $days[$i][$field] ?? null;
            if ($value === null) continue;
            $covered[] = $days[$i]['date'];
            $exceeds = ((string)$rule['operator'] === 'gte' && $value >= (float)$rule['threshold'])
                    || ((string)$rule['operator'] === 'lte' && $value <= (float)$rule['threshold']);
            if ($exceeds && ($worst === null || abs($value - (float)$rule['threshold']) > abs($worst - (float)$rule['threshold']))) $worst = $value;
        }
        if ($worst === null) continue;
        $message = str_replace(
            ['{value}', '{window}', '{days}'],
            [(string)round($worst, 1), (string)$window, implode(', ', $covered)],
            (string)$rule['alert_template']
        );
        $alerts[] = [
            'rule_key' => $rule['rule_key'], 'title' => (string)$rule['alert_title'],
            'message' => $message, 'value' => round($worst, 1), 'unit' => $unitMap[$metric],
            'period' => implode(', ', $covered), 'priority' => (string)$rule['priority'],
            'confidence' => (string)$rule['confidence_note'],
            'applies_category' => (string)$rule['applies_category'],
        ];
    }
    return $alerts;
}

/** Convenience: forecast for a farm with location precision labelling. */
function vayuma_weather_for_farm($conn, array $farm, array $options = []): array
{
    $location = vayuma_weather_location($conn, $farm);
    if ($location['mode'] === 'none') {
        return ['status' => 'unavailable', 'location' => $location, 'days' => [], 'attribution' => vayuma_weather_config()['attribution'],
                'label' => $location['label'], 'approximate_location' => true];
    }
    $forecast = vayuma_weather_forecast($conn, $location['lat'], $location['lon'], $location['label'] ?? null, $location['approximate'], $options);
    $forecast['location'] = $location;
    return $forecast;
}
