<?php
/**
 * VAYUMA — Free farm weather for preference AI (Open-Meteo, no API key).
 *
 * Contract: ALWAYS returns a normalised forecast within the 4-second budget
 * and never throws. Lookup order:
 *   1. session cache (fresh)            → source "cached"
 *   2. kenya_region_weather_cache (fresh) → source "cached"
 *   3. Open-Meteo live (connect 2 s, total 4 s) → source "open_meteo_live"
 *   4. stale DB/session cache (≤ 48 h)  → source "cached", stale = true
 *   5. regional seasonal normals        → source "regional_fallback"
 * The location always comes from lib/farm_location_service.php (registered
 * farm / chosen county / flagged default) — never from live browser GPS.
 *
 * Accuracy: Open-Meteo returns MODEL forecasts (ECMWF IFS ~9 km and other
 * national models blended by "best_match"), not station readings. Temperature
 * is usually within 1–2 °C; rain timing at one farm is the weakest part —
 * a model cell can show rain that falls a few kilometres away. So:
 *   - "now" is always the current model hour, never a cached snapshot that
 *     has gone old (vayuma_fws_current_now);
 *   - seasonal normals are labelled "seasonal" (never "Rain"/"Now").
 *
 * Open-Meteo's free tier is for non-commercial use; commercial production
 * use needs an Open-Meteo plan (see VAYUMA_MASTER_INSTALL.md).
 */

require_once __DIR__ . '/ai_preferences.php';

const VAYUMA_FWS_URL = 'https://api.open-meteo.com/v1/forecast';
const VAYUMA_FWS_TTL_MINUTES = 30;
/** A cached "current" reading older than this is re-read from the hourly rows. */
const VAYUMA_FWS_CURRENT_MAX_AGE_MINUTES = 75;
const VAYUMA_FWS_STALE_MAX_HOURS = 48;
const VAYUMA_FWS_CONNECT_TIMEOUT = 2;
const VAYUMA_FWS_TIMEOUT = 4;
const VAYUMA_FWS_FAIL_BACKOFF_SECONDS = 300;

/** Cache key such as "region_central_highlands_lat_neg1x17_lon_36x84". */
function vayuma_fws_cache_key(float $lat, float $lon, ?string $regionCode): string
{
    $fmt = static function (float $v): string {
        $s = sprintf('%.2f', round($v, 2));
        return str_replace(['-', '.'], ['neg', 'x'], $s);
    };
    $region = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$regionCode)) ?: 'kenya';
    return substr('region_' . $region . '_lat_' . $fmt($lat) . '_lon_' . $fmt($lon), 0, 128);
}

/** WMO weather code → condition key ('seasonal' is only set by the normals fallback). */
function vayuma_fws_condition(?int $code, ?float $rainMm = null, ?float $rainProb = null): string
{
    if ($code === null) {
        if ($rainMm !== null && $rainMm >= 20) return 'heavy_rain';
        if (($rainMm !== null && $rainMm >= 2) || ($rainProb !== null && $rainProb >= 60)) return 'rain';
        if ($rainProb !== null && $rainProb >= 35) return 'partly_cloudy';
        return $rainMm === null && $rainProb === null ? 'unknown' : 'clear';
    }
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

/** Numeric or null. */
function vayuma_fws_n($v): ?float
{
    return is_numeric($v) ? (float)$v : null;
}

/** Normalise an Open-Meteo response; null when unusable. */
function vayuma_fws_normalise_open_meteo(array $data): ?array
{
    $daily = $data['daily'] ?? null;
    if (!is_array($daily) || empty($daily['time']) || !is_array($daily['time'])) return null;
    $days = [];
    foreach ($daily['time'] as $i => $date) {
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) continue;
        $code = isset($daily['weather_code'][$i]) && is_numeric($daily['weather_code'][$i]) ? (int)$daily['weather_code'][$i] : null;
        $rainMm = vayuma_fws_n($daily['precipitation_sum'][$i] ?? null);
        $prob = vayuma_fws_n($daily['precipitation_probability_max'][$i] ?? null);
        $days[] = [
            'date' => $date, 'weather_code' => $code, 'condition' => vayuma_fws_condition($code, $rainMm, $prob),
            't_max' => vayuma_fws_n($daily['temperature_2m_max'][$i] ?? null),
            't_min' => vayuma_fws_n($daily['temperature_2m_min'][$i] ?? null),
            'rain_prob' => $prob, 'rain_mm' => $rainMm,
            'wind_max' => vayuma_fws_n($daily['wind_speed_10m_max'][$i] ?? null),
        ];
        if (count($days) >= 7) break;
    }
    if (!$days) return null;
    $c = is_array($data['current'] ?? null) ? $data['current'] : [];
    $code = isset($c['weather_code']) && is_numeric($c['weather_code']) ? (int)$c['weather_code'] : null;
    $hours = vayuma_fws_normalise_hours($data['hourly'] ?? null, is_string($c['time'] ?? null) ? $c['time'] : null);
    $out = [
        'current' => [
            'temp_c' => vayuma_fws_n($c['temperature_2m'] ?? null),
            'humidity_pct' => vayuma_fws_n($c['relative_humidity_2m'] ?? null),
            'precip_mm' => vayuma_fws_n($c['precipitation'] ?? null),
            'wind_kmh' => vayuma_fws_n($c['wind_speed_10m'] ?? null),
            'weather_code' => $code,
            'condition' => vayuma_fws_condition($code, vayuma_fws_n($c['precipitation'] ?? null)),
            'observed_at' => is_string($c['time'] ?? null) ? $c['time'] : null,
        ],
        'days' => $days,
    ];
    // Optional: the next 24 hours (added for the dashboard Today hub). Older
    // cached payloads simply have no "hours" key.
    if ($hours) $out['hours'] = $hours;
    return $out;
}

/**
 * Hourly rows from the current hour on (max 24): time (local
 * "YYYY-MM-DDTHH:00"), temp_c, rain_prob, rain_mm, wind_kmh, condition,
 * humidity_pct.
 * $from is Open-Meteo's current.time; without it every row is kept.
 */
function vayuma_fws_normalise_hours($hourly, ?string $from): array
{
    if (!is_array($hourly) || !is_array($hourly['time'] ?? null)) return [];
    $fromHour = $from !== null && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}/', $from) ? substr($from, 0, 13) : '';
    $rows = [];
    foreach ($hourly['time'] as $i => $time) {
        if (!is_string($time) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $time)) continue;
        if ($fromHour !== '' && substr($time, 0, 13) < $fromHour) continue;
        $code = isset($hourly['weather_code'][$i]) && is_numeric($hourly['weather_code'][$i]) ? (int)$hourly['weather_code'][$i] : null;
        $mm = vayuma_fws_n($hourly['precipitation'][$i] ?? null);
        $prob = vayuma_fws_n($hourly['precipitation_probability'][$i] ?? null);
        $rows[] = [
            'time' => $time, 'temp_c' => vayuma_fws_n($hourly['temperature_2m'][$i] ?? null),
            'rain_prob' => $prob, 'rain_mm' => $mm,
            'wind_kmh' => vayuma_fws_n($hourly['wind_speed_10m'][$i] ?? null),
            'condition' => vayuma_fws_condition($code, $mm, $prob),
            'humidity_pct' => vayuma_fws_n($hourly['relative_humidity_2m'][$i] ?? null),
        ];
        if (count($rows) >= 24) break;
    }
    return $rows;
}

/** One live Open-Meteo request within the strict budget. Null on failure. */
function vayuma_fws_fetch_live(float $lat, float $lon): ?array
{
    if (!function_exists('curl_init')) return null;
    $query = http_build_query([
        'latitude' => round($lat, 2), 'longitude' => round($lon, 2),
        'current' => 'temperature_2m,relative_humidity_2m,precipitation,weather_code,wind_speed_10m',
        'hourly' => 'temperature_2m,precipitation_probability,precipitation,weather_code,wind_speed_10m,relative_humidity_2m',
        'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_probability_max,precipitation_sum,wind_speed_10m_max',
        'timezone' => 'Africa/Nairobi', 'forecast_days' => 7, 'forecast_hours' => 30,
    ]);
    try {
        $ch = curl_init(VAYUMA_FWS_URL . '?' . $query);
        if ($ch === false) return null;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => VAYUMA_FWS_CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => VAYUMA_FWS_TIMEOUT,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'VAYUMA-TRIX/1.0 (+farm weather)',
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    } catch (Throwable $e) {
        return null;
    }
    if (!is_string($body) || $status !== 200 || strlen($body) > 500000) return null;
    $decoded = json_decode($body, true);
    return is_array($decoded) ? vayuma_fws_normalise_open_meteo($decoded) : null;
}

/** Seasonal regional estimate from config/kenya_climate_normals.php. */
function vayuma_fws_regional_fallback(?string $regionCode, string $today): array
{
    $regions = vayuma_aip_regions()['regions'];
    $normalsKey = (string)($regions[(string)$regionCode]['normals'] ?? 'Central');
    $normals = require __DIR__ . '/../config/kenya_climate_normals.php';
    $n = $normals[$normalsKey] ?? $normals['Central'];
    $days = [];
    for ($i = 0; $i < 7; $i++) {
        $date = date('Y-m-d', strtotime($today . ' +' . $i . ' days'));
        $m = (int)date('n', strtotime($date)) - 1;
        $monthRain = (float)$n['rain'][$m];
        $rainMm = round($monthRain / 30, 1);
        $prob = (float)min(85, round($monthRain / ($monthRain + 60) * 100));
        // Normals are a monthly average, not a forecast: never claim "Rain".
        $days[] = [
            'date' => $date, 'weather_code' => null, 'condition' => 'seasonal',
            't_max' => (float)$n['tmax'][$m], 't_min' => (float)$n['tmin'][$m],
            'rain_prob' => $prob, 'rain_mm' => $rainMm, 'wind_max' => (float)$n['wind'][$m],
        ];
    }
    $m0 = (int)date('n', strtotime($today)) - 1;
    return [
        'current' => [
            'temp_c' => null, 'humidity_pct' => (float)$n['humidity'][$m0], 'precip_mm' => null,
            'wind_kmh' => null, 'weather_code' => null, 'condition' => 'unknown', 'observed_at' => null,
        ],
        'days' => $days,
        'estimate' => true,
    ];
}

/**
 * Keep "now" honest for a cached payload (PURE). When the stored current
 * reading is older than VAYUMA_FWS_CURRENT_MAX_AGE_MINUTES, it is replaced
 * by the model's row for the current hour; with no such row the reading is
 * cleared (shown as "—"), so an old snapshot is never presented as now.
 * $nowLocal is Africa/Nairobi "Y-m-d H:i".
 */
function vayuma_fws_current_now(array $payload, string $nowLocal): array
{
    $c = is_array($payload['current'] ?? null) ? $payload['current'] : [];
    $nowTs = strtotime($nowLocal) ?: time();
    $obs = is_string($c['observed_at'] ?? null) ? strtotime(str_replace('T', ' ', $c['observed_at'])) : false;
    if ($obs && $obs <= $nowTs + 900 && $obs >= $nowTs - VAYUMA_FWS_CURRENT_MAX_AGE_MINUTES * 60) return $payload;
    if (($c['temp_c'] ?? null) === null && $obs === false && empty($payload['hours'])) return $payload;
    $hourKey = substr(str_replace(' ', 'T', date('Y-m-d H', $nowTs)), 0, 13);
    $row = null;
    foreach (($payload['hours'] ?? []) as $h) {
        if (is_array($h) && substr((string)($h['time'] ?? ''), 0, 13) === $hourKey) { $row = $h; break; }
    }
    if ($row !== null) {
        $payload['current'] = [
            'temp_c' => $row['temp_c'] ?? null,
            'humidity_pct' => $row['humidity_pct'] ?? null,
            'precip_mm' => $row['rain_mm'] ?? null,
            'wind_kmh' => $row['wind_kmh'] ?? null,
            'weather_code' => null,
            'condition' => (string)($row['condition'] ?? 'unknown'),
            'observed_at' => (string)$row['time'],
        ];
    } else {
        $payload['current'] = ['temp_c' => null, 'humidity_pct' => null, 'precip_mm' => null, 'wind_kmh' => null,
            'weather_code' => null, 'condition' => 'unknown', 'observed_at' => null];
    }
    return $payload;
}

/** Read the DB cache row (payload + timestamps) or null. */
function vayuma_fws_db_read(mysqli $conn, string $key): ?array
{
    try {
        $stmt = $conn->prepare('SELECT payload_json, fetched_at, expires_at FROM kenya_region_weather_cache WHERE cache_key=? LIMIT 1');
        if (!$stmt) return null;
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (Throwable $e) {
        return null;
    }
    if (!$row) return null;
    $payload = json_decode((string)$row['payload_json'], true);
    if (!is_array($payload) || empty($payload['days'])) return null;
    return ['payload' => $payload, 'fetched_at' => (string)$row['fetched_at'], 'expires_at' => (string)$row['expires_at']];
}

/** Upsert a live payload into the DB cache. Never throws. */
function vayuma_fws_db_write(mysqli $conn, string $key, array $location, array $payload, string $fetchedAt, string $expiresAt): void
{
    try {
        $json = json_encode($payload + ['source' => 'open_meteo_live'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $region = (string)($location['region_code'] ?? '');
        $county = (string)($location['county'] ?? '');
        $lat = (float)$location['lat'];
        $lon = (float)$location['lon'];
        $stmt = $conn->prepare('INSERT INTO kenya_region_weather_cache (cache_key, region_name, county_name, latitude, longitude, payload_json, fetched_at, expires_at) VALUES (?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE region_name=VALUES(region_name), county_name=VALUES(county_name), payload_json=VALUES(payload_json), fetched_at=VALUES(fetched_at), expires_at=VALUES(expires_at)');
        if (!$stmt) return;
        $stmt->bind_param('sssddsss', $key, $region, $county, $lat, $lon, $json, $fetchedAt, $expiresAt);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('VAYUMA free weather cache write skipped: ' . get_class($e));
    }
}

/** Session cache helpers (only when a session is active). */
function vayuma_fws_session_get(string $key): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE) return null;
    $entry = $_SESSION['vy_fws'][$key] ?? null;
    return is_array($entry) && isset($entry['payload'], $entry['fetched_at'], $entry['expires']) ? $entry : null;
}

function vayuma_fws_session_put(string $key, array $payload, string $fetchedAt, int $expires): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) return;
    $cache = is_array($_SESSION['vy_fws'] ?? null) ? $_SESSION['vy_fws'] : [];
    $cache[$key] = ['payload' => $payload, 'fetched_at' => $fetchedAt, 'expires' => $expires];
    if (count($cache) > 4) $cache = array_slice($cache, -4, null, true);
    $_SESSION['vy_fws'] = $cache;
}

/**
 * Forecast for a resolved location. Options:
 *   network (bool, default true)  allow one live request (≤ 4 s)
 *   force   (bool, default false) skip fresh caches (manual refresh)
 * Returns the normalised shape plus: source, is_live, stale, fetched_at,
 * cache_key, location_label, attribution, elapsed_ms.
 */
function vayuma_fws_get(mysqli $conn, array $location, array $options = []): array
{
    $started = microtime(true);
    $network = $options['network'] ?? true;
    $force = !empty($options['force']);
    $today = date('Y-m-d');
    $lat = (float)($location['lat'] ?? -1.1714);
    $lon = (float)($location['lon'] ?? 36.8356);
    $key = vayuma_fws_cache_key($lat, $lon, $location['region_code'] ?? null);
    $now = time();
    $finish = static function (array $payload, string $source, ?string $fetchedAt, bool $stale) use ($key, $location, $started, $options): array {
        unset($payload['source']);
        if ($source === 'cached') $payload = vayuma_fws_current_now($payload, (string)($options['now'] ?? date('Y-m-d H:i')));
        return $payload + [
            'source' => $source, 'is_live' => $source === 'open_meteo_live', 'stale' => $stale,
            'fetched_at' => $fetchedAt, 'cache_key' => $key,
            'location_label' => (string)($location['label'] ?? ''),
            'attribution' => 'Open-Meteo (open-meteo.com) model estimates',
            'estimate' => $source === 'regional_fallback',
            'elapsed_ms' => (int)round((microtime(true) - $started) * 1000),
        ];
    };
    $staleCandidate = null;

    if (!$force) {
        $s = vayuma_fws_session_get($key);
        if ($s && $s['expires'] > $now && vayuma_fws_starts_today($s['payload'], $today)) return $finish($s['payload'], 'cached', $s['fetched_at'], false);
        if ($s) $staleCandidate = $s;
        $db = vayuma_fws_db_read($conn, $key);
        if ($db) {
            $exp = strtotime($db['expires_at']) ?: 0;
            if ($exp > $now && vayuma_fws_starts_today($db['payload'], $today)) {
                vayuma_fws_session_put($key, $db['payload'], $db['fetched_at'], $exp);
                return $finish($db['payload'], 'cached', $db['fetched_at'], false);
            }
            if (!$staleCandidate || strtotime($db['fetched_at']) > strtotime($staleCandidate['fetched_at'])) {
                $staleCandidate = ['payload' => $db['payload'], 'fetched_at' => $db['fetched_at']];
            }
        }
    } else {
        $db = vayuma_fws_db_read($conn, $key);
        if ($db) $staleCandidate = ['payload' => $db['payload'], 'fetched_at' => $db['fetched_at']];
    }

    $backoff = session_status() === PHP_SESSION_ACTIVE ? (int)($_SESSION['vy_fws_fail_until'] ?? 0) : 0;
    if ($network && $backoff <= $now) {
        $live = vayuma_fws_fetch_live($lat, $lon);
        if ($live) {
            $fetchedAt = date('Y-m-d H:i:s');
            $expires = $now + VAYUMA_FWS_TTL_MINUTES * 60;
            vayuma_fws_db_write($conn, $key, ['lat' => $lat, 'lon' => $lon] + $location, $live, $fetchedAt, date('Y-m-d H:i:s', $expires));
            vayuma_fws_session_put($key, $live, $fetchedAt, $expires);
            return $finish($live, 'open_meteo_live', $fetchedAt, false);
        }
        if (session_status() === PHP_SESSION_ACTIVE) $_SESSION['vy_fws_fail_until'] = $now + VAYUMA_FWS_FAIL_BACKOFF_SECONDS;
        error_log('VAYUMA free weather: live request failed for ' . $key);
    }

    if ($staleCandidate && (strtotime((string)$staleCandidate['fetched_at']) ?: 0) >= $now - VAYUMA_FWS_STALE_MAX_HOURS * 3600) {
        $payload = vayuma_fws_trim_past($staleCandidate['payload'], $today);
        if ($payload) return $finish($payload, 'cached', (string)$staleCandidate['fetched_at'], true);
    }
    return $finish(vayuma_fws_regional_fallback($location['region_code'] ?? null, $today), 'regional_fallback', null, false);
}

/** True when the cached forecast's first day is today (date rollover guard). */
function vayuma_fws_starts_today(array $payload, string $today): bool
{
    return ($payload['days'][0]['date'] ?? '') === $today;
}

/** Drop past days from a stale payload; null when nothing current remains. */
function vayuma_fws_trim_past(array $payload, string $today): ?array
{
    $days = array_values(array_filter($payload['days'] ?? [], static fn($d) => is_array($d) && ($d['date'] ?? '') >= $today));
    if (!$days) return null;
    $payload['days'] = $days;
    return $payload;
}

/**
 * Evaluate the forecast against the farmer's thresholds (PURE).
 * Returns spray_advisory (safe|caution_wind|avoid_rain|avoid_wind_and_rain:
 * caution_wind = wind above the farmer's limit, avoid_rain = rain chance at or
 * above the threshold), spray_today, spray_window (next fully safe date within
 * 3 days or null), alerts (one per type: heat_stress, cold_stress, heavy_rain,
 * rain_likely, high_wind) and summary numbers for the AI context.
 */
function vayuma_fws_analyse(array $wx, array $prefs): array
{
    $days = $wx['days'] ?? [];
    $rainT = (int)($prefs['rain_alert_threshold_pct'] ?? 60);
    $windT = (float)($prefs['wind_spray_limit_kmh'] ?? 15);
    $hot = (float)($prefs['max_temp_alert_c'] ?? 32);
    $cold = (float)($prefs['min_temp_alert_c'] ?? 10);

    $sprayFor = static function (?float $wind, ?float $prob) use ($windT, $rainT): string {
        $windy = $wind !== null && $wind > $windT;
        $wet = $prob !== null && $prob >= $rainT;
        if ($windy && $wet) return 'avoid_wind_and_rain';
        if ($wet) return 'avoid_rain';
        if ($windy) return 'caution_wind';
        return 'safe';
    };
    $d0 = $days[0] ?? null;
    $todayWind = $wx['current']['wind_kmh'] ?? null;
    if ($todayWind === null && $d0) $todayWind = $d0['wind_max'];
    $todayProb = $d0['rain_prob'] ?? null;
    $advisory = $d0 ? $sprayFor($todayWind, $todayProb) : 'caution_wind';
    $window = null;
    foreach (array_slice($days, 0, 3) as $i => $d) {
        $state = $i === 0 ? $advisory : $sprayFor($d['wind_max'], $d['rain_prob']);
        if ($state === 'safe') { $window = $d['date']; break; }
    }

    $alerts = [];
    $add = static function (string $type, string $severity, string $date, float $value, float $limit) use (&$alerts): void {
        $rank = ['info' => 1, 'warning' => 2, 'urgent' => 3];
        if (!isset($alerts[$type])) {
            $alerts[$type] = ['type' => $type, 'severity' => $severity, 'date' => $date, 'value' => $value, 'limit' => $limit];
            return;
        }
        if ($rank[$severity] > $rank[$alerts[$type]['severity']]) $alerts[$type]['severity'] = $severity;
        $peakHigher = $type === 'cold_stress' ? $value < $alerts[$type]['value'] : $value > $alerts[$type]['value'];
        if ($peakHigher) { $alerts[$type]['value'] = $value; $alerts[$type]['date'] = $date; }
    };
    foreach ($days as $i => $d) {
        if ($d['t_max'] !== null && $d['t_max'] >= $hot) $add('heat_stress', $d['t_max'] >= $hot + 4 ? 'urgent' : 'warning', $d['date'], $d['t_max'], $hot);
        if ($d['t_min'] !== null && $d['t_min'] <= $cold) $add('cold_stress', ($d['t_min'] <= $cold - 4 || $d['t_min'] <= 2) ? 'urgent' : 'warning', $d['date'], $d['t_min'], $cold);
        if ($d['rain_mm'] !== null && ($d['rain_mm'] >= 25 || ($d['rain_mm'] >= 15 && ($d['rain_prob'] ?? 0) >= 80))) $add('heavy_rain', $d['rain_mm'] >= 50 ? 'urgent' : 'warning', $d['date'], $d['rain_mm'], 25);
        if ($i < 3 && $d['rain_prob'] !== null && $d['rain_prob'] >= $rainT) $add('rain_likely', 'info', $d['date'], $d['rain_prob'], $rainT);
        if ($i < 3 && $d['wind_max'] !== null && $d['wind_max'] > $windT) $add('high_wind', $d['wind_max'] >= 60 ? 'urgent' : ($d['wind_max'] > $windT * 1.5 ? 'warning' : 'info'), $d['date'], $d['wind_max'], $windT);
    }

    $rain5 = 0.0;
    foreach (array_slice($days, 0, 5) as $d) $rain5 += (float)($d['rain_mm'] ?? 0);
    $maxT = null;
    foreach ($days as $d) if ($d['t_max'] !== null) $maxT = $maxT === null ? $d['t_max'] : max($maxT, $d['t_max']);

    return [
        'spray_advisory' => $advisory,
        'spray_today' => ['wind_kmh' => $todayWind, 'rain_prob' => $todayProb, 'wind_limit' => $windT, 'rain_threshold' => $rainT],
        'spray_window' => $window,
        'alerts' => array_values($alerts),
        'rain_5d_mm' => round($rain5, 1),
        'max_t_7d' => $maxT,
        'humidity_pct' => $wx['current']['humidity_pct'] ?? null,
    ];
}

/** Localised one-line alert text. */
function vayuma_fws_alert_text(array $alert, ?string $lang = null): string
{
    $date = vayuma_aip_date_label((string)$alert['date'], $lang);
    $dec = in_array($alert['type'], ['heavy_rain'], true) ? 1 : 0;
    return vayuma_aip_tr('aip_alert_' . $alert['type'], $lang, vayuma_aip_num($alert['value'], $dec), $date);
}

/** Compact, model-friendly summary of the forecast for logs and prompts. */
function vayuma_fws_summary(array $wx, array $analysis): string
{
    $parts = [];
    $c = $wx['current'] ?? [];
    if (($c['temp_c'] ?? null) !== null) $parts[] = 'now ' . vayuma_aip_num($c['temp_c'], 1) . 'C, wind ' . vayuma_aip_num($c['wind_kmh']) . 'km/h, RH ' . vayuma_aip_num($c['humidity_pct']) . '%';
    foreach (array_slice($wx['days'] ?? [], 0, 7) as $d) {
        $parts[] = $d['date'] . ': ' . vayuma_aip_num($d['t_min']) . '-' . vayuma_aip_num($d['t_max']) . 'C, rain ' . vayuma_aip_num($d['rain_prob']) . '%/' . vayuma_aip_num($d['rain_mm'], 1) . 'mm, wind ' . vayuma_aip_num($d['wind_max']) . 'km/h';
    }
    $parts[] = 'spray today: ' . $analysis['spray_advisory'] . ($analysis['spray_window'] ? ', next safe ' . $analysis['spray_window'] : ', no safe day in 3');
    return 'source=' . ($wx['source'] ?? 'unknown') . '; ' . implode('; ', $parts);
}
