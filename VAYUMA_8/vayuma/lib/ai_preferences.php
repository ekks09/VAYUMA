<?php
/**
 * VAYUMA — Farmer AI preferences (storage, validation, i18n, API guard).
 *
 * One row per farmer in farmer_ai_preferences (migration
 * database/migrations/2026_11_ai_preferences_weather_triggers.sql). Every
 * reader tolerates a missing table: defaults are returned and flagged
 * `stored => false`, so dashboards never break before the migration runs.
 */

require_once __DIR__ . '/../includes/farm_setup_catalogue.php';

const VAYUMA_AIP_LANGS = ['en', 'sw'];
const VAYUMA_AIP_FOCUS = ['pest_disease', 'spray_window', 'top_dressing', 'market_timing', 'water_stress'];
const VAYUMA_AIP_CADENCE = ['on_trigger', 'daily', 'twice_daily'];

/* ------------------------------------------------------------------ i18n */

/** The AI-preference dictionary plus the shared UI strings (crop stages),
 * loaded once and independent of the page language. */
function vayuma_aip_dict(): array
{
    static $dict = null;
    if ($dict === null) {
        $translations = [];
        include __DIR__ . '/../includes/lang_ui.php';
        include __DIR__ . '/../includes/lang_ai_prefs.php';
        $dict = is_array($translations) ? $translations : [];
    }
    return $dict;
}

function vayuma_aip_lang(?string $lang = null): string
{
    $lang = $lang ?? (string)($GLOBALS['current_language'] ?? ($_SESSION['vayuma_language'] ?? 'en'));
    if ($lang === 'sheng') return 'sw'; // retired option: read as Kiswahili
    return in_array($lang, VAYUMA_AIP_LANGS, true) ? $lang : 'en';
}

/** Translate (sw → en) and fill sprintf placeholders. */
function vayuma_aip_tr(string $key, ?string $lang = null, ...$args): string
{
    $lang = vayuma_aip_lang($lang);
    $dict = vayuma_aip_dict();
    $text = $dict[$lang][$key] ?? $dict['en'][$key] ?? $key;
    if (!$args) return str_replace('%%', '%', $text); // sprintf templates: "80%%" reads "80%"
    try {
        return vsprintf($text, $args);
    } catch (Throwable $e) {
        try {
            return vsprintf($dict['en'][$key] ?? $key, $args);
        } catch (Throwable $e2) {
            return $text;
        }
    }
}

/** Short localised date ("Today", "Wed 3 Dec", "Jtano 3 Des"). */
function vayuma_aip_date_label(string $date, ?string $lang = null): string
{
    $ts = strtotime($date);
    if (!$ts) return $date;
    $lang = vayuma_aip_lang($lang);
    if (date('Y-m-d', $ts) === date('Y-m-d')) return vayuma_aip_tr('aip_wx_today', $lang);
    if ($lang === 'en') return date('D j M', $ts);
    $days = ['Jpi', 'Jtt', 'Jnn', 'Jtn', 'Alh', 'Ijm', 'Jmo'];
    $months = ['Jan', 'Feb', 'Mac', 'Apr', 'Mei', 'Jun', 'Jul', 'Ago', 'Sep', 'Okt', 'Nov', 'Des'];
    return $days[(int)date('w', $ts)] . ' ' . date('j', $ts) . ' ' . $months[(int)date('n', $ts) - 1];
}

/** Inline date phrase for sentences: "today" / "on Tue 1 Dec" (localised). */
function vayuma_aip_when(string $date, ?string $lang = null): string
{
    $ts = strtotime($date);
    if ($ts && date('Y-m-d', $ts) === date('Y-m-d')) return vayuma_aip_tr('aip_when_today', $lang);
    return vayuma_aip_tr('aip_when_on', $lang, vayuma_aip_date_label($date, $lang));
}

/** Number for display: no trailing ".0". */
function vayuma_aip_num($value, int $decimals = 0): string
{
    if ($value === null || !is_numeric($value)) return '—';
    $rounded = round((float)$value, $decimals);
    if ($decimals > 0 && abs($rounded - round($rounded)) < 0.00001) $decimals = 0;
    return number_format($rounded, $decimals, '.', '');
}

/* ----------------------------------------------------------- regions */

function vayuma_aip_regions(): array
{
    static $config = null;
    if ($config === null) {
        $loaded = require __DIR__ . '/../config/kenya_regions.php';
        $config = is_array($loaded) ? $loaded : ['default' => ['county' => 'Kiambu', 'region_code' => 'central_highlands'], 'regions' => [], 'counties' => []];
    }
    return $config;
}

/** Region code for a county name (normalised match), or null. */
function vayuma_aip_region_for_county(?string $county): ?string
{
    $key = vayuma_county_key((string)$county);
    if ($key === '') return null;
    foreach (vayuma_aip_regions()['counties'] as $name => $code) {
        if (vayuma_county_key((string)$name) === $key) return (string)$code;
    }
    return null;
}

/** Canonical county spelling from the 47-county list, or null. */
function vayuma_aip_canonical_county(?string $county): ?string
{
    $key = vayuma_county_key((string)$county);
    if ($key === '') return null;
    foreach (vayuma_kenya_counties_static() as $name) {
        if (vayuma_county_key($name) === $key) return $name;
    }
    return null;
}

function vayuma_aip_region_label(?string $code, ?string $lang = null): string
{
    $lang = vayuma_aip_lang($lang);
    $region = vayuma_aip_regions()['regions'][(string)$code] ?? null;
    if (!$region) return '';
    return (string)($region['labels'][$lang] ?? $region['labels']['en'] ?? $code);
}

/* ------------------------------------------------------- preferences */

function vayuma_aip_defaults(int $userId = 0): array
{
    return [
        'user_id' => $userId, 'farm_id' => null, 'preferred_lang' => vayuma_aip_lang(),
        'focus_areas' => ['spray_window', 'pest_disease'],
        'region_override' => null, 'county_override' => null,
        'rain_alert_threshold_pct' => 60, 'wind_spray_limit_kmh' => 15.0,
        'max_temp_alert_c' => 32.0, 'min_temp_alert_c' => 10.0,
        'advisory_cadence' => 'daily', 'notifications_enabled' => true,
        'last_check_at' => null, 'updated_at' => null, 'stored' => false,
    ];
}

/** Decode + whitelist a focus-area list. */
function vayuma_aip_focus_list($raw): array
{
    if (is_string($raw)) $raw = json_decode($raw, true);
    if (!is_array($raw)) return [];
    $out = [];
    foreach ($raw as $value) {
        $value = (string)$value;
        if (in_array($value, VAYUMA_AIP_FOCUS, true) && !in_array($value, $out, true)) $out[] = $value;
    }
    return $out;
}

/** The farmer's preferences (defaults when no row / no table). */
function vayuma_aip_load(mysqli $conn, int $userId): array
{
    $prefs = vayuma_aip_defaults($userId);
    if ($userId < 1) return $prefs;
    try {
        $stmt = $conn->prepare('SELECT farm_id, preferred_lang, focus_areas_json, region_override, county_override, rain_alert_threshold_pct, wind_spray_limit_kmh, max_temp_alert_c, min_temp_alert_c, advisory_cadence, notifications_enabled, last_check_at, updated_at FROM farmer_ai_preferences WHERE user_id=? LIMIT 1');
        if (!$stmt) return $prefs;
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('VAYUMA AI preferences unavailable: ' . get_class($e));
        return $prefs;
    }
    if (!$row) return $prefs;
    $lang = (string)($row['preferred_lang'] ?? 'en');
    $cadence = (string)($row['advisory_cadence'] ?? 'daily');
    return [
        'user_id' => $userId,
        'farm_id' => isset($row['farm_id']) && (int)$row['farm_id'] > 0 ? (int)$row['farm_id'] : null,
        'preferred_lang' => $lang === 'sheng' ? 'sw' : (in_array($lang, VAYUMA_AIP_LANGS, true) ? $lang : 'en'),
        'focus_areas' => vayuma_aip_focus_list($row['focus_areas_json'] ?? '[]'),
        'region_override' => isset(vayuma_aip_regions()['regions'][(string)($row['region_override'] ?? '')]) ? (string)$row['region_override'] : null,
        'county_override' => vayuma_aip_canonical_county($row['county_override'] ?? null),
        'rain_alert_threshold_pct' => max(0, min(100, (int)($row['rain_alert_threshold_pct'] ?? 60))),
        'wind_spray_limit_kmh' => max(1.0, min(120.0, (float)($row['wind_spray_limit_kmh'] ?? 15))),
        'max_temp_alert_c' => (float)($row['max_temp_alert_c'] ?? 32),
        'min_temp_alert_c' => (float)($row['min_temp_alert_c'] ?? 10),
        'advisory_cadence' => in_array($cadence, VAYUMA_AIP_CADENCE, true) ? $cadence : 'daily',
        'notifications_enabled' => (int)($row['notifications_enabled'] ?? 1) === 1,
        'last_check_at' => $row['last_check_at'] ?? null,
        'updated_at' => $row['updated_at'] ?? null,
        'stored' => true,
    ];
}

/**
 * Validate submitted preferences. $ownedFarmIds = ids of the farmer's active
 * farms. Returns [array $prefs, array $errors] where errors map field → key.
 */
function vayuma_aip_validate(array $input, array $ownedFarmIds, int $userId): array
{
    $errors = [];
    $prefs = vayuma_aip_defaults($userId);

    $lang = (string)($input['preferred_lang'] ?? 'en');
    if (!in_array($lang, VAYUMA_AIP_LANGS, true)) $errors['preferred_lang'] = 'aip_err_lang';
    else $prefs['preferred_lang'] = $lang;

    $rawFocus = $input['focus_areas'] ?? [];
    if (!is_array($rawFocus)) $rawFocus = $rawFocus === '' ? [] : [$rawFocus];
    $focus = vayuma_aip_focus_list($rawFocus);
    if (count($focus) !== count(array_unique(array_map('strval', $rawFocus)))) $errors['focus_areas'] = 'aip_err_focus';
    $prefs['focus_areas'] = $focus;

    $rain = trim((string)($input['rain_alert_threshold_pct'] ?? ''));
    if ($rain === '' || !preg_match('/^\d{1,3}$/', $rain) || (int)$rain > 100) $errors['rain_alert_threshold_pct'] = 'aip_err_rain';
    else $prefs['rain_alert_threshold_pct'] = (int)$rain;

    $wind = trim((string)($input['wind_spray_limit_kmh'] ?? ''));
    if ($wind === '' || !is_numeric($wind) || (float)$wind < 1 || (float)$wind > 120) $errors['wind_spray_limit_kmh'] = 'aip_err_wind';
    else $prefs['wind_spray_limit_kmh'] = round((float)$wind, 2);

    $tMax = trim((string)($input['max_temp_alert_c'] ?? ''));
    $tMin = trim((string)($input['min_temp_alert_c'] ?? ''));
    $maxOk = $tMax !== '' && is_numeric($tMax) && (float)$tMax >= -5 && (float)$tMax <= 50;
    $minOk = $tMin !== '' && is_numeric($tMin) && (float)$tMin >= -5 && (float)$tMin <= 50;
    if (!$maxOk) $errors['max_temp_alert_c'] = 'aip_err_temp_range';
    if (!$minOk) $errors['min_temp_alert_c'] = 'aip_err_temp_range';
    if ($maxOk && $minOk && (float)$tMin >= (float)$tMax) $errors['min_temp_alert_c'] = 'aip_err_temp';
    if ($maxOk) $prefs['max_temp_alert_c'] = round((float)$tMax, 1);
    if ($minOk) $prefs['min_temp_alert_c'] = round((float)$tMin, 1);

    $cadence = (string)($input['advisory_cadence'] ?? 'daily');
    if (!in_array($cadence, VAYUMA_AIP_CADENCE, true)) $errors['advisory_cadence'] = 'aip_err_cadence';
    else $prefs['advisory_cadence'] = $cadence;

    $prefs['notifications_enabled'] = in_array((string)($input['notifications_enabled'] ?? '0'), ['1', 'on', 'true'], true);

    $farmRaw = trim((string)($input['farm_id'] ?? ''));
    if ($farmRaw !== '' && $farmRaw !== '0') {
        $farmId = ctype_digit($farmRaw) ? (int)$farmRaw : 0;
        if ($farmId < 1 || !in_array($farmId, array_map('intval', $ownedFarmIds), true)) $errors['farm_id'] = 'aip_err_farm';
        else $prefs['farm_id'] = $farmId;
    }

    $countyRaw = trim((string)($input['county_override'] ?? ''));
    if ($countyRaw !== '') {
        $county = vayuma_aip_canonical_county($countyRaw);
        if ($county === null) $errors['county_override'] = 'aip_err_county';
        else {
            $prefs['county_override'] = $county;
            $prefs['region_override'] = vayuma_aip_region_for_county($county);
        }
    } else {
        $region = trim((string)($input['region_override'] ?? ''));
        if ($region !== '' && isset(vayuma_aip_regions()['regions'][$region])) $prefs['region_override'] = $region;
    }

    return [$prefs, $errors];
}

/** Upsert the farmer's preferences. Returns true on success. */
function vayuma_aip_save(mysqli $conn, int $userId, array $prefs): bool
{
    $farmId = $prefs['farm_id'] !== null ? (int)$prefs['farm_id'] : null;
    $lang = (string)$prefs['preferred_lang'];
    $focus = json_encode(array_values($prefs['focus_areas']), JSON_UNESCAPED_UNICODE);
    $region = $prefs['region_override'];
    $county = $prefs['county_override'];
    $rain = (int)$prefs['rain_alert_threshold_pct'];
    $wind = (float)$prefs['wind_spray_limit_kmh'];
    $tMax = (float)$prefs['max_temp_alert_c'];
    $tMin = (float)$prefs['min_temp_alert_c'];
    $cadence = (string)$prefs['advisory_cadence'];
    $notify = $prefs['notifications_enabled'] ? 1 : 0;
    $now = date('Y-m-d H:i:s');
    $stmt = $conn->prepare('INSERT INTO farmer_ai_preferences (user_id, farm_id, preferred_lang, focus_areas_json, region_override, county_override, rain_alert_threshold_pct, wind_spray_limit_kmh, max_temp_alert_c, min_temp_alert_c, advisory_cadence, notifications_enabled, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE farm_id=VALUES(farm_id), preferred_lang=VALUES(preferred_lang), focus_areas_json=VALUES(focus_areas_json), region_override=VALUES(region_override), county_override=VALUES(county_override), rain_alert_threshold_pct=VALUES(rain_alert_threshold_pct), wind_spray_limit_kmh=VALUES(wind_spray_limit_kmh), max_temp_alert_c=VALUES(max_temp_alert_c), min_temp_alert_c=VALUES(min_temp_alert_c), advisory_cadence=VALUES(advisory_cadence), notifications_enabled=VALUES(notifications_enabled), updated_at=VALUES(updated_at)');
    if (!$stmt) return false;
    $stmt->bind_param('iissssidddsiss', $userId, $farmId, $lang, $focus, $region, $county, $rain, $wind, $tMax, $tMin, $cadence, $notify, $now, $now);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

/** Stamp the last backend check (cadence bookkeeping). Never throws. */
function vayuma_aip_touch_check(mysqli $conn, int $userId): void
{
    try {
        $now = date('Y-m-d H:i:s');
        $stmt = $conn->prepare('UPDATE farmer_ai_preferences SET last_check_at=? WHERE user_id=?');
        if ($stmt) {
            $stmt->bind_param('si', $now, $userId);
            $stmt->execute();
            $stmt->close();
        }
    } catch (Throwable $e) {
        error_log('VAYUMA AI preference check stamp skipped: ' . get_class($e));
    }
}

/** Public-safe shape of the preferences (JSON responses + AI context). */
function vayuma_aip_public(array $prefs): array
{
    return [
        'farm_id' => $prefs['farm_id'], 'preferred_lang' => $prefs['preferred_lang'],
        'focus_areas' => array_values($prefs['focus_areas']),
        'region_override' => $prefs['region_override'], 'county_override' => $prefs['county_override'],
        'rain_alert_threshold_pct' => (int)$prefs['rain_alert_threshold_pct'],
        'wind_spray_limit_kmh' => (float)$prefs['wind_spray_limit_kmh'],
        'max_temp_alert_c' => (float)$prefs['max_temp_alert_c'],
        'min_temp_alert_c' => (float)$prefs['min_temp_alert_c'],
        'advisory_cadence' => $prefs['advisory_cadence'],
        'notifications_enabled' => (bool)$prefs['notifications_enabled'],
        'last_check_at' => $prefs['last_check_at'],
        'stored' => (bool)$prefs['stored'],
    ];
}

/* ------------------------------------------------------------- API */

/** Emit JSON and stop. */
function vayuma_aip_json(int $code, array $payload): void
{
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/**
 * Shared guard for the AI preference endpoints: signed-in (401), farmer
 * (403), accessible plan (402), POST only (405), valid CSRF (403).
 * Returns the user id; never returns on failure.
 */
function vayuma_aip_api_guard(mysqli $conn): int
{
    require_once __DIR__ . '/farm_agro.php';
    $denied = vayuma_agro_api_denied($conn);
    if ($denied) vayuma_aip_json($denied[0], ['ok' => false, 'error' => $denied[1]]);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        if (!headers_sent()) header('Allow: POST');
        vayuma_aip_json(405, ['ok' => false, 'error' => 'Method not allowed.']);
    }
    require_once __DIR__ . '/../includes/csrf.php';
    if (!vayuma_csrf_valid()) vayuma_aip_json(403, ['ok' => false, 'error' => vayuma_aip_tr('aip_session_expired')]);
    return (int)$_SESSION['user_id'];
}

/** Ids of the farmer's active farms (empty on any failure). */
function vayuma_aip_farm_ids(mysqli $conn, int $userId): array
{
    try {
        $stmt = $conn->prepare('SELECT id FROM farms WHERE user_id=? AND status="active" ORDER BY id ASC');
        if (!$stmt) return [];
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $ids = array_map(static fn($r) => (int)$r['id'], $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
        $stmt->close();
        return $ids;
    } catch (Throwable $e) {
        return [];
    }
}
