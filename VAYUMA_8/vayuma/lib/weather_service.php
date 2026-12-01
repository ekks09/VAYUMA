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
    return [
        'provider' => 'open-meteo',
        'forecast_url' => 'https://api.open-meteo.com/v1/forecast',
        'attribution' => 'Weather: Open-Meteo model estimates (open-meteo.com) — not field observations.',
        'licence_note' => 'Commercial use of Open-Meteo requires an appropriate licence or paid plan before production reliance.',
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
    $query = http_build_query([
        'latitude' => round($lat, 4), 'longitude' => round($lon, 4),
        'daily' => 'temperature_2m_max,temperature_2m_min,precipitation_sum,precipitation_probability_max,wind_speed_10m_max,et0_fao_evapotranspiration',
        'current' => 'temperature_2m,relative_humidity_2m,precipitation,wind_speed_10m',
        'timezone' => 'auto', 'forecast_days' => $config['forecast_days'],
    ]);
    $data = null;
    for ($attempt = 0; $attempt < $attempts && $data === null; $attempt++) {
        $ch = curl_init($config['forecast_url'] . '?' . $query);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => $config['connect_timeout'],
            CURLOPT_TIMEOUT => $config['timeout'], CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (is_string($body) && $status === 200 && strlen($body) <= 1000000) {
            $decoded = json_decode($body, true);
            if (is_array($decoded) && isset($decoded['daily'])) $data = $decoded;
        }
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
