<?php
/**
 * VAYUMA — Farmer agro helpers (weather resolution, crop stages, endpoint guard).
 *
 * Shared by the daily plan (lib/farm_daily_plan.php), the AI trigger engine
 * (lib/ai_trigger_engine.php) and the calendar-task JSON API. The old
 * server-rendered agro-weather module (model + renderer + api/farm_agro.php +
 * assets/js/farmer-agro.js) was removed: no page rendered it, so the "Rest
 * day" strings and hero markup were unreachable dead code.
 *
 * Weather resolution chain (honest at every step, labelled in the UI):
 *   farm GPS forecast → county-centre forecast → cached copy of either →
 *   regional seasonal norm (config/kenya_climate_normals.php) → "add location".
 *
 * Calendar data comes only from real farm_calendar_activities rows; nothing
 * is invented. Completion is persisted by api/calendar_task.php with the same
 * ownership, audit-event and AI-event rules as calendar.php.
 */
require_once __DIR__ . '/weather_service.php';
require_once __DIR__ . '/agronomy_scheduler.php';
require_once __DIR__ . '/../includes/components/ui_kit.php';

const VAYUMA_AGRO_SPRAY_WIND_KMH = 15.0;
const VAYUMA_AGRO_RAIN_ADVISORY_PCT = 60.0;
const VAYUMA_AGRO_WEATHER_BUDGET_S = 3;

/* ------------------------------------------------------------------ helpers */

function vayuma_agro_tr(string $key, string $english, ...$args): string
{
    $text = vayuma_ui_t($key, $english);
    if ($args) {
        $formatted = @vsprintf($text, $args);
        return $formatted === false ? vsprintf($english, $args) : $formatted;
    }
    return $text;
}

/** Inline arrow (never a Unicode glyph — some Android fonts lack U+2192). */
function vayuma_agro_arrow(): string
{
    return '<svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';
}

function vayuma_agro_today(): string
{
    return date('Y-m-d');
}

/**
 * Region + centroid for a farm's county. Resolved by county NAME (normalised,
 * so "Murang'a" and "Muranga" match): farm_locations.county_id stores
 * administrative_units ids, which do not correspond to the region-scoped keys
 * in config/kenya_counties.php. A bare id is only used to look the name up.
 */
function vayuma_agro_county(?int $countyId, ?string $countyName = null, ?mysqli $conn = null): ?array
{
    require_once __DIR__ . '/../includes/farm_setup_catalogue.php';
    $name = trim((string)$countyName);
    if ($name === '' && $countyId && $conn) {
        try {
            $stmt = $conn->prepare("SELECT name FROM administrative_units WHERE id=? AND unit_type='county' LIMIT 1");
            if ($stmt) {
                $stmt->bind_param('i', $countyId);
                $stmt->execute();
                $name = (string)($stmt->get_result()->fetch_assoc()['name'] ?? '');
                $stmt->close();
            }
        } catch (Throwable $e) {
            $name = '';
        }
    }
    $c = $name !== '' ? vayuma_county_centroid($name) : null;
    if (!$c) return null;
    return ['region' => $c['region'], 'name' => $c['name'], 'lat' => $c['lat'], 'lon' => $c['lon']];
}

/* ------------------------------------------------------------------ crops */

/** Typical days from planting to harvest for annual crops grown in Kenya. */
function vayuma_agro_crop_profile(string $name, ?string $category): array
{
    $n = strtolower(trim($name));
    $category = strtolower((string)$category);
    if ($category !== '' && $category !== 'crop' && $category !== 'crops') {
        return ['type' => 'enterprise', 'days' => null];
    }
    $perennials = ['tea', 'coffee', 'banana', 'avocado', 'mango', 'macadamia', 'sugarcane', 'pineapple', 'passion', 'citrus', 'orange', 'cashew', 'coconut', 'pawpaw', 'papaya', 'apple', 'tree tomato', 'pyrethrum', 'sisal'];
    foreach ($perennials as $p) if (str_contains($n, $p)) return ['type' => 'perennial', 'days' => null];
    $annuals = [
        'sweet potato' => 130, 'irish potato' => 105, 'potato' => 105, 'maize' => 120, 'corn' => 120,
        'green gram' => 75, 'cowpea' => 75, 'groundnut' => 110, 'soy' => 110, 'bean' => 85, 'pea' => 80,
        'tomato' => 110, 'kale' => 75, 'sukuma' => 75, 'cabbage' => 90, 'spinach' => 50, 'onion' => 120,
        'carrot' => 85, 'capsicum' => 100, 'pepper' => 100, 'chilli' => 100, 'watermelon' => 85, 'sorghum' => 110,
        'millet' => 95, 'rice' => 130, 'wheat' => 120, 'barley' => 115, 'cassava' => 300, 'sunflower' => 110,
        'french bean' => 60, 'garlic' => 150, 'cucumber' => 60, 'pumpkin' => 110, 'butternut' => 100,
    ];
    foreach ($annuals as $key => $days) if (str_contains($n, $key)) return ['type' => 'annual', 'days' => $days];
    return ['type' => 'annual', 'days' => 110];
}

/** Local 160px crop thumbnail (no people) or the botanical fallback. */
function vayuma_agro_crop_thumb(string $name): string
{
    $n = strtolower($name);
    $map = ['maize' => 'maize', 'corn' => 'maize', 'bean' => 'beans', 'gram' => 'beans', 'pea' => 'beans', 'coffee' => 'coffee',
        'kale' => 'kale', 'sukuma' => 'kale', 'cabbage' => 'kale', 'spinach' => 'kale', 'potato' => 'potato', 'tea' => 'tea',
        'tomato' => 'tomato', 'banana' => 'banana', 'plantain' => 'banana'];
    foreach ($map as $needle => $file) {
        if ($needle === 'tea' && !preg_match('/\btea\b/', $n)) continue;
        if (str_contains($n, $needle)) return 'assets/images/agro/crop-' . $file . '.webp';
    }
    return 'assets/images/agro/botanical.svg';
}

/** Stage of a crop on $today from its real planting / establishment date. */
function vayuma_agro_crop_stage(array $crop, string $today): array
{
    $profile = vayuma_agro_crop_profile((string)($crop['crop_name'] ?? ''), $crop['crop_category'] ?? null);
    $date = $crop['planting_date'] ?? null;
    if (!$date) $date = $crop['establishment_date'] ?? null;
    $ts = $date ? strtotime((string)$date) : false;
    if ($profile['type'] === 'enterprise') {
        return ['key' => null, 'day' => $ts ? max(1, vayuma_days_between(date('Y-m-d', $ts), $today) + 1) : null, 'pct' => null, 'has_date' => (bool)$ts, 'type' => 'enterprise'];
    }
    if (!$ts) return ['key' => null, 'day' => null, 'pct' => null, 'has_date' => false, 'type' => $profile['type']];
    $day = vayuma_days_between(date('Y-m-d', $ts), $today) + 1;
    if ($day < 1) return ['key' => 'not_planted', 'day' => null, 'pct' => null, 'has_date' => true, 'type' => $profile['type']];
    if ($profile['type'] === 'perennial') return ['key' => 'established', 'day' => $day, 'pct' => null, 'has_date' => true, 'type' => 'perennial'];
    $cycle = (int)$profile['days'];
    $f = $day / $cycle;
    $key = $f < 0.12 ? 'establishment' : ($f < 0.45 ? 'vegetative' : ($f < 0.62 ? 'flowering' : ($f < 0.88 ? 'fruiting' : ($f <= 1.0 ? 'maturity' : 'harvest'))));
    return ['key' => $key, 'day' => $day, 'pct' => (int)max(2, min(100, round($f * 100))), 'has_date' => true, 'type' => 'annual'];
}

function vayuma_agro_stage_label(?string $key): string
{
    $en = ['establishment' => 'Establishment', 'vegetative' => 'Vegetative', 'flowering' => 'Flowering', 'fruiting' => 'Yield formation',
        'maturity' => 'Maturity', 'harvest' => 'Harvest window', 'established' => 'Established', 'not_planted' => 'Not planted yet'];
    return $key ? vayuma_agro_tr('stage_' . $key, $en[$key] ?? ucfirst($key)) : '';
}

/* ------------------------------------------------------------------ weather */

/** Seasonal norm "forecast" for the next 7 days from regional climate normals. */
function vayuma_agro_normals(string $region, string $today): ?array
{
    $normals = require __DIR__ . '/../config/kenya_climate_normals.php';
    if (!isset($normals[$region])) return null;
    $n = $normals[$region];
    $days = [];
    for ($i = 0; $i < 7; $i++) {
        $date = vayuma_date_add($today, $i);
        $m = (int)date('n', strtotime($date)) - 1;
        $rain = (float)$n['rain'][$m];
        // Spread the monthly norm over realistic rain days (about 8 mm per wet
        // day in Kenya) and vary which days are wet deterministically, so the
        // seasonal fallback never shows "rain" as identical cards every day.
        $rainDays = max(2, min(20, (int)round($rain / 8)));
        $wetShare = $rainDays / 30;
        $roll = crc32($region . '|' . $date) % 100;
        $isWet = $roll < (int)round($wetShare * 100);
        $dayMm = $isWet ? round($rain / $rainDays, 1) : 0.0;
        $prob = $isWet ? min(75, 45 + (int)round($wetShare * 45)) : max(5, (int)round($wetShare * 25));
        $days[$date] = [
            'date' => $date, 't_max' => (float)$n['tmax'][$m], 't_min' => (float)$n['tmin'][$m],
            'rain_mm' => $dayMm, 'rain_probability' => (float)$prob,
            'weather_code' => null,
            'wind_max' => (float)$n['wind'][$m], 'et0' => null, 'humidity' => (float)$n['humidity'][$m],
        ];
    }
    $m0 = (int)date('n', strtotime($today)) - 1;
    return ['days' => $days, 'current' => ['temp' => (float)$n['tmax'][$m0], 'humidity' => (float)$n['humidity'][$m0], 'wind' => (float)$n['wind'][$m0]]];
}

/**
 * Resolve weather for a farm. Options:
 *   network (bool)  allow one upstream request (async endpoint only)
 *   budget  (int)   total seconds across all upstream calls (default 3)
 */
function vayuma_agro_weather(mysqli $conn, array $farm, array $options = []): array
{
    $network = !empty($options['network']);
    $budget = max(1, (int)($options['budget'] ?? VAYUMA_AGRO_WEATHER_BUDGET_S));
    $started = microtime(true);
    $today = vayuma_agro_today();
    $loc = null;
    try {
        $stmt = $conn->prepare('SELECT latitude, longitude, county_id, county_name, village FROM farm_locations WHERE farm_id=? LIMIT 1');
        if ($stmt) {
            $fid = (int)$farm['id'];
            $stmt->bind_param('i', $fid);
            $stmt->execute();
            $loc = $stmt->get_result()->fetch_assoc() ?: null;
            $stmt->close();
        }
    } catch (Throwable $e) {
        $loc = null;
    }
    // Staff onboarding records carry the ward-level location for claimed
    // farmers whose farm setup is not finished yet.
    $recordLoc = null;
    if (($loc === null || ($loc['latitude'] ?? null) === null) && !empty($farm['user_id'])) {
        try {
            require_once __DIR__ . '/../includes/onboarding_location.php';
            $stmt = $conn->prepare('SELECT county,sub_county,ward,latitude,longitude,location_source,farmer_location FROM onboarding_records WHERE claimed_by_user_id=? AND county IS NOT NULL ORDER BY id DESC LIMIT 1');
            if ($stmt) {
                $uid = (int)$farm['user_id'];
                $stmt->bind_param('i', $uid);
                $stmt->execute();
                $recordLoc = $stmt->get_result()->fetch_assoc() ?: null;
                $stmt->close();
            }
        } catch (Throwable $e) { $recordLoc = null; }
    }
    if ($loc === null && $recordLoc) $loc = [];
    if ($recordLoc) {
        $loc['county_name'] = $loc['county_name'] ?? ($recordLoc['county'] ?? '');
        $loc['village'] = $loc['village'] ?? ($recordLoc['farmer_location'] ?? '');
        if (($loc['latitude'] ?? null) === null && ($recordLoc['latitude'] ?? null) !== null) {
            $loc['latitude'] = $recordLoc['latitude'];
            $loc['longitude'] = $recordLoc['longitude'];
        }
    }
    $county = vayuma_agro_county(isset($loc['county_id']) ? (int)$loc['county_id'] : null, (string)($loc['county_name'] ?? ''), $conn);
    $countyName = trim((string)($loc['county_name'] ?? '')) ?: ($county['name'] ?? '');
    $place = trim(implode(', ', array_filter([trim((string)($loc['village'] ?? '')), $countyName])));
    if ($place === '') $place = trim((string)($farm['county_name'] ?? ''));

    $base = ['source' => 'none', 'label' => $place, 'approximate' => true, 'current' => null, 'days' => [], 'fetched_at' => null,
        'needs_refresh' => false, 'attribution' => vayuma_weather_config()['attribution']];

    $candidates = [];
    if ($loc && $loc['latitude'] !== null && $loc['longitude'] !== null) {
        $candidates[] = ['lat' => (float)$loc['latitude'], 'lon' => (float)$loc['longitude'], 'approximate' => false, 'label' => $place ?: vayuma_agro_tr('agro_title', 'Farm weather')];
    }
    if (!function_exists('vayuma_admin_centroid')) { require_once __DIR__ . '/../includes/admin_centroids.php'; }
    if (function_exists('vayuma_admin_centroid')) {
        $wardPoint = vayuma_admin_centroid($countyName, (string)($recordLoc['sub_county'] ?? ''), (string)($recordLoc['ward'] ?? ''));
        if ($wardPoint !== null && ($wardPoint['level'] === 'ward' || $wardPoint['level'] === 'sub_county')) {
            $candidates[] = ['lat' => (float)$wardPoint['lat'], 'lon' => (float)$wardPoint['lon'], 'approximate' => true, 'label' => trim(implode(', ', array_filter([trim((string)($recordLoc['ward'] ?? '')), $countyName]))) ?: $place];
        }
    }
    if ($county && $county['lat'] !== null) {
        $candidates[] = ['lat' => $county['lat'], 'lon' => $county['lon'], 'approximate' => true, 'label' => ($place ?: $county['name'])];
    }

    $staleHit = null;
    foreach ($candidates as $cand) {
        $opts = ['cache_only' => true];
        if ($network) {
            $remaining = $budget - (microtime(true) - $started);
            if ($remaining >= 1) $opts = ['timeout' => (int)floor($remaining), 'attempts' => 1];
        }
        try {
            $fc = vayuma_weather_forecast($conn, $cand['lat'], $cand['lon'], $cand['label'], $cand['approximate'], $opts);
        } catch (Throwable $e) {
            continue;
        }
        if (($fc['status'] ?? '') === 'ok' || ($fc['status'] ?? '') === 'stale') {
            $days = [];
            foreach ((array)$fc['days'] as $d) if (!empty($d['date'])) $days[(string)$d['date']] = $d + ['humidity' => null];
            $hit = array_merge($base, [
                'source' => $fc['status'] === 'ok' ? 'live' : 'cached', 'label' => $cand['label'], 'approximate' => $cand['approximate'],
                'current' => $fc['current'] ? ['temp' => $fc['current']['temperature'], 'humidity' => $fc['current']['humidity'], 'wind' => $fc['current']['wind']] : null,
                'days' => $days, 'fetched_at' => $fc['fetched_at'] ?? null, 'needs_refresh' => !$network && $fc['status'] !== 'ok',
            ]);
            if ($fc['status'] === 'ok') return $hit;
            $staleHit = $staleHit ?? $hit;
        }
    }
    if ($staleHit) return $staleHit;

    if ($county) {
        $norm = vayuma_agro_normals($county['region'], $today);
        if ($norm) {
            return array_merge($base, ['source' => 'normal', 'label' => $place ?: $county['name'], 'current' => $norm['current'], 'days' => $norm['days'],
                'needs_refresh' => !$network && $candidates !== []]);
        }
    }
    return $base;
}

/** WMO weather code -> condition key. The provider's code is the truth; rain
 *  probability alone is unreliable in the tropics (it often reads 60-80% on
 *  days that stay dry), which made older builds say "Rain" almost always. */
function vayuma_agro_wmo_condition(int $code): string
{
    if ($code === 0) return 'clear';
    if ($code <= 2) return 'partly';
    if ($code === 3) return 'cloudy';
    if ($code === 45 || $code === 48) return 'fog';
    if ($code >= 51 && $code <= 57) return 'showers';
    if ($code === 65 || $code === 67 || $code === 82) return 'heavy_rain';
    if (($code >= 61 && $code <= 67) || ($code >= 80 && $code <= 82)) return 'rain';
    if ($code >= 95) return 'heavy_rain';
    return 'cloudy';
}

/** Condition key (wx_*) derived from the provider's daily values. */
function vayuma_agro_condition(?array $day, ?float $humidity = null): string
{
    if (!$day) return 'partly';
    if (isset($day['weather_code']) && $day['weather_code'] !== null && is_numeric($day['weather_code'])) {
        return vayuma_agro_wmo_condition((int)$day['weather_code']);
    }
    $mm = (float)($day['rain_mm'] ?? 0);
    $p = (float)($day['rain_probability'] ?? 0);
    $h = $humidity ?? ($day['humidity'] ?? null);
    if ($mm >= 12) return 'heavy_rain';
    if ($mm >= 4 || ($p >= 80 && $mm >= 1)) return 'rain';
    if ($mm >= 1 || $p >= 55) return 'showers';
    if ($p >= 35 || ($h !== null && $h >= 85)) return 'cloudy';
    if ($p >= 15 || ($h !== null && $h >= 70)) return 'partly';
    return 'clear';
}

function vayuma_agro_condition_label(string $key): string
{
    $en = ['clear' => 'Clear sky', 'partly' => 'Partly cloudy', 'cloudy' => 'Cloudy', 'showers' => 'Showers', 'rain' => 'Rain', 'heavy_rain' => 'Heavy rain', 'fog' => 'Mist'];
    return vayuma_agro_tr('wx_' . $key, $en[$key] ?? 'Partly cloudy');
}

function vayuma_agro_icon(string $key, int $size = 24): string
{
    $paths = [
        'clear' => '<circle cx="12" cy="12" r="4.2"/><path d="M12 2.5v2.2M12 19.3v2.2M4.6 4.6l1.6 1.6M17.8 17.8l1.6 1.6M2.5 12h2.2M19.3 12h2.2M4.6 19.4l1.6-1.6M17.8 6.2l1.6-1.6"/>',
        'partly' => '<path d="M8.5 3.6v1.6M3.6 8.5h1.6M5 5l1.1 1.1M13.4 5.1l-1 1"/><path d="M6.1 11.2a3.6 3.6 0 0 1 6.3-3.4"/><path d="M17.5 20H8.2a3.7 3.7 0 1 1 .9-7.3 5 5 0 0 1 9.6 1.5A2.9 2.9 0 0 1 17.5 20Z"/>',
        'cloudy' => '<path d="M17.8 19H7.6a4.2 4.2 0 1 1 1-8.3 5.6 5.6 0 0 1 10.8 1.7A3.3 3.3 0 0 1 17.8 19Z"/>',
        'showers' => '<path d="M17.6 15.5H7.8a3.9 3.9 0 1 1 1-7.7 5.3 5.3 0 0 1 10.1 1.6 3.1 3.1 0 0 1-1.3 6.1Z"/><path d="M9.5 18.5l-.8 2M14.5 18.5l-.8 2"/>',
        'rain' => '<path d="M17.6 14.5H7.8a3.9 3.9 0 1 1 1-7.7 5.3 5.3 0 0 1 10.1 1.6 3.1 3.1 0 0 1-1.3 6.1Z"/><path d="M8.4 17.2l-1 2.6M12.4 17.2l-1 2.6M16.4 17.2l-1 2.6"/>',
        'heavy_rain' => '<path d="M17.6 13.5H7.8a3.9 3.9 0 1 1 1-7.7 5.3 5.3 0 0 1 10.1 1.6 3.1 3.1 0 0 1-1.3 6.1Z"/><path d="M7.6 16l-1.6 4.5M11.6 16 10 20.5M15.6 16 14 20.5M19 16l-1 2.8"/>',
        'fog' => '<path d="M4 9h16M6 13h12M4 17h16"/>',
    ];
    return '<svg class="vy-wx-icon" viewBox="0 0 24 24" width="' . $size . '" height="' . $size . '" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ($paths[$key] ?? $paths['partly']) . '</svg>';
}

/**
 * Subscription check for JSON/fragment endpoints (no redirects): members on
 * an active plan, trial, free plan or the 24-hour dashboard pass may use the
 * dashboard module. Returns null when allowed, or [httpCode, message].
 */
function vayuma_agro_api_denied(mysqli $conn): ?array
{
    if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) return [401, 'Please sign in again.'];
    if (($_SESSION['role'] ?? '') !== 'farmer') return [403, 'Farmer accounts only.'];
    $enforce = defined('SUBSCRIPTION_ENFORCEMENT') ? SUBSCRIPTION_ENFORCEMENT : getenv('SUBSCRIPTION_ENFORCEMENT') !== '0';
    if (!$enforce) return null;
    require_once __DIR__ . '/subscription_lib.php';
    try {
        $sub = ensure_user_subscription($conn, (int)$_SESSION['user_id'], 'farmer');
    } catch (Throwable $e) {
        return [503, 'Service temporarily unavailable.'];
    }
    if (!$sub || (!subscription_is_accessible($sub) && !subscription_dashboard_day_accessible($sub))) return [402, 'Your plan needs renewing.'];
    return null;
}
