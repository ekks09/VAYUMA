<?php
/**
 * VAYUMA — Farmer Agro-Weather & Crop Calendar module.
 *
 * One data model + one renderer shared by:
 *   • farmer_dashboard.php  — instant render from cache only (never blocks);
 *   • api/farm_agro.php     — async refresh with a strict 3-second upstream
 *                              budget, swapped in place by assets/js/farmer-agro.js.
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
        $days[$date] = [
            'date' => $date, 't_max' => (float)$n['tmax'][$m], 't_min' => (float)$n['tmin'][$m],
            'rain_mm' => round($rain / 30, 1), 'rain_probability' => (float)min(85, round($rain / ($rain + 60) * 100)),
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

/** Condition key (wx_*) derived from the provider's daily values. */
function vayuma_agro_condition(?array $day, ?float $humidity = null): string
{
    if (!$day) return 'partly';
    $mm = (float)($day['rain_mm'] ?? 0);
    $p = (float)($day['rain_probability'] ?? 0);
    $h = $humidity ?? ($day['humidity'] ?? null);
    if ($mm >= 12) return 'heavy_rain';
    if ($p >= 70 || $mm >= 4) return 'rain';
    if ($p >= 40 || $mm >= 1) return 'showers';
    if ($p >= 25 || ($h !== null && $h >= 85)) return 'cloudy';
    if ($p >= 12 || ($h !== null && $h >= 70)) return 'partly';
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

/** Weather-suitability tag for a task on its day: [key, tone] or null. */
function vayuma_agro_task_tag(array $task, ?array $day): ?array
{
    if (!$day) return null;
    $cat = (string)($task['activity_category'] ?? 'general');
    $sensitive = !empty($task['weather_dependency']) || in_array($cat, ['pest_disease', 'fertilisation', 'harvest', 'post_harvest', 'planting', 'establishment', 'land_preparation', 'weed_management', 'irrigation'], true);
    if (!$sensitive) return null;
    $wind = (float)($day['wind_max'] ?? 0);
    $p = (float)($day['rain_probability'] ?? 0);
    $mm = (float)($day['rain_mm'] ?? 0);
    $hot = (float)($day['t_max'] ?? 0) >= 31;
    if ($cat === 'pest_disease') {
        if ($wind > VAYUMA_AGRO_SPRAY_WIND_KMH) return ['wind', 'danger'];
        if ($p >= VAYUMA_AGRO_RAIN_ADVISORY_PCT) return ['rain', 'warn'];
        return ['good', 'ok'];
    }
    if ($cat === 'fertilisation') return $mm >= 20 ? ['rain', 'warn'] : ['good', 'ok'];
    if (in_array($cat, ['planting', 'establishment'], true)) return $hot && $p < 30 ? ['heat', 'warn'] : ['good', 'ok'];
    if ($cat === 'irrigation') return $p >= VAYUMA_AGRO_RAIN_ADVISORY_PCT ? ['rain', 'info'] : ($hot ? ['heat', 'warn'] : ['good', 'ok']);
    if ($p >= VAYUMA_AGRO_RAIN_ADVISORY_PCT || $mm >= 10) return ['rain', 'warn'];
    return ['good', 'ok'];
}

function vayuma_agro_tag_label(string $key): string
{
    $en = ['good' => 'Good window', 'rain' => 'Rain expected', 'wind' => 'Too windy', 'heat' => 'Hot day'];
    return vayuma_agro_tr('agro_tag_' . $key, $en[$key] ?? $key);
}

/* ------------------------------------------------------------------ model */

/**
 * Build the complete module model for one farm.
 * Returns null when the database is unavailable (callers render nothing).
 */
function vayuma_agro_model(mysqli $conn, int $userId, array $farm, array $crops, array $weather, ?int $cropId = null, ?string $dayKey = null): ?array
{
    $today = vayuma_agro_today();
    $farmId = (int)$farm['id'];
    $wxDays = $weather['days'];

    $days = [];
    for ($i = 0; $i < 7; $i++) {
        $date = vayuma_date_add($today, $i);
        $wd = $wxDays[$date] ?? null;
        $days[$date] = [
            'date' => $date, 'dow' => (int)date('N', strtotime($date)), 'num' => (int)date('j', strtotime($date)),
            'weather' => $wd, 'condition' => $wd ? vayuma_agro_condition($wd) : null,
            't_max' => $wd && $wd['t_max'] !== null ? (int)round((float)$wd['t_max']) : null,
        ];
    }

    $cropViews = [];
    foreach ($crops as $c) {
        $cropViews[(int)$c['id']] = [
            'id' => (int)$c['id'], 'name' => (string)$c['crop_name'], 'thumb' => vayuma_agro_crop_thumb((string)$c['crop_name']),
            'stage' => vayuma_agro_crop_stage($c, $today), 'primary' => !empty($c['is_primary']),
        ];
    }

    $rows = vayuma_calendar_activities($conn, $userId, $farmId, null, null, null, null, vayuma_date_add($today, -30), vayuma_date_add($today, 60), 400);
    if ($rows === null) return null;

    $tasksByDay = array_fill_keys(array_keys($days), []);
    $upcoming = [];
    $lastDay = vayuma_date_add($today, 6);
    foreach ($rows as $r) {
        $status = (string)$r['status'];
        if (in_array($status, ['skipped', 'cancelled'], true)) continue;
        $done = $status === 'completed';
        $date = (string)$r['scheduled_date'];
        $overdue = !$done && $date < $today;
        if ($date < $today && $done) continue;
        $cid = isset($r['crop_id']) && $r['crop_id'] !== null && isset($cropViews[(int)$r['crop_id']]) ? (int)$r['crop_id'] : null;
        $slot = $overdue ? $today : $date;
        if (!$done && $date > $today) $upcoming[] = ['title' => (string)$r['title'], 'date' => $date, 'crop_id' => $cid];
        if ($slot > $lastDay) continue;
        $tag = vayuma_agro_task_tag($r, $days[$slot]['weather']);
        $completedAt = !empty($r['completed_at']) ? strtotime((string)$r['completed_at']) : false;
        $tip = trim((string)($r['description'] ?? ''));
        $tasksByDay[$slot][] = [
            'id' => (int)$r['id'], 'title' => (string)$r['title'],
            'tip' => $tip !== '' ? (mb_strlen($tip) > 220 ? mb_substr($tip, 0, 219) . '…' : $tip) : '',
            'category' => vayuma_activity_category_label((string)$r['activity_category']),
            'crop_id' => $cid, 'thumb' => $cid ? $cropViews[$cid]['thumb'] : 'assets/images/agro/botanical.svg',
            'crop_name' => $cid ? $cropViews[$cid]['name'] : vayuma_agro_tr('agro_whole_farm', 'Whole farm'),
            'done' => $done, 'overdue' => $overdue, 'tag' => $tag,
            'urgent' => !$done && ($overdue || ($tag && in_array($tag[1], ['danger', 'warn'], true) && !empty($r['weather_dependency'])) || ($tag && $tag[1] === 'danger')),
            'reopenable' => $done && $completedAt && (time() - $completedAt) < 86400,
            'date' => $date,
        ];
    }
    usort($upcoming, static fn($a, $b) => strcmp($a['date'], $b['date']));

    if ($cropId === null || !isset($cropViews[$cropId])) {
        $cropId = null;
        foreach ($cropViews as $cv) { if ($cv['primary']) { $cropId = $cv['id']; break; } }
        if ($cropId === null && $cropViews) $cropId = (int)array_key_first($cropViews);
    }
    if ($dayKey === null || !isset($days[$dayKey])) $dayKey = $today;

    return ['farm' => $farm, 'weather' => $weather, 'days' => $days, 'crops' => $cropViews, 'tasks' => $tasksByDay,
        'upcoming' => $upcoming, 'crop_id' => $cropId, 'day' => $dayKey, 'today' => $today];
}

/* ------------------------------------------------------------------ render */

function vayuma_agro_render_hero(array $model): string
{
    $w = $model['weather'];
    $h = 'vayuma_ui_h';
    $today = $model['days'][$model['today']]['weather'] ?? null;
    $source = $w['source'];
    if ($source === 'none') {
        return '<article class="vy-agro-hero vy-agro-hero--empty" data-reveal>'
            . '<div class="vy-agro-hero__content"><p class="vy-agro-hero__loc"><span class="vy-live-dot vy-live-dot--muted" aria-hidden="true"></span>' . $h(vayuma_agro_tr('agro_title', 'Farm weather')) . '</p>'
            . '<p class="vy-agro-hero__empty">' . $h(vayuma_agro_tr('agro_location_unset', 'Add your farm location for local weather')) . '</p>'
            . '<a class="va-btn va-btn--primary va-btn--sm" href="farm_edit.php?id=' . (int)$model['farm']['id'] . '">' . $h(vayuma_agro_tr('agro_set_location', 'Set farm location')) . '</a></div></article>';
    }
    $cur = $w['current'] ?? [];
    $temp = $cur['temp'] ?? ($today['t_max'] ?? null);
    $humidity = $cur['humidity'] ?? ($today['humidity'] ?? null);
    $wind = $cur['wind'] ?? null;
    $windMax = $today['wind_max'] ?? null;
    $windShow = $wind ?? $windMax;
    $condition = vayuma_agro_condition($today, $humidity !== null ? (float)$humidity : null);
    $normal = $source === 'normal';
    // Normals are a monthly average, not today's sky: neutral icon and label.
    $conditionLabel = $normal ? vayuma_agro_tr('agro_typical', 'Typical for the season') : vayuma_agro_condition_label($condition);
    if ($normal) $condition = 'partly';
    $rainP = $today['rain_probability'] ?? null;
    $rainMm = $today['rain_mm'] ?? null;
    $sprayBad = ($windShow !== null && (float)$windShow > VAYUMA_AGRO_SPRAY_WIND_KMH) || ($windMax !== null && (float)$windMax > VAYUMA_AGRO_SPRAY_WIND_KMH);
    $rainAdvisory = $rainP !== null && (float)$rainP >= VAYUMA_AGRO_RAIN_ADVISORY_PCT;
    $advisory = $sprayBad || $rainAdvisory;
    $approx = $normal ? '≈' : '';

    // Field status from the next three days of rain and evaporation demand.
    $rain3 = 0.0; $et0 = null;
    $i = 0;
    foreach ($model['days'] as $d) { if ($i++ >= 3) break; $rain3 += (float)($d['weather']['rain_mm'] ?? 0); if ($et0 === null && isset($d['weather']['et0'])) $et0 = $d['weather']['et0']; }
    $field = $rain3 >= 25 ? ['wet', 'warn', 'Waterlogged risk'] : (($rain3 < 2 && (($et0 !== null && (float)$et0 >= 4.5) || (float)($today['t_max'] ?? 0) >= 30)) ? ['dry', 'warn', 'Dry — irrigate'] : ['ready', 'ok', 'Field ready']);

    $dotTone = $normal ? 'muted' : ($advisory ? 'warn' : 'ok');
    $statusText = $normal ? vayuma_agro_tr('agro_live_unknown', 'Seasonal estimate') : ($advisory ? vayuma_agro_tr('agro_live_advisory', 'Weather advisory') : vayuma_agro_tr('agro_live_optimal', 'Good field conditions'));
    $sourceText = $source === 'live' ? vayuma_agro_tr('agro_source_live', 'Live forecast') : ($source === 'cached' ? vayuma_agro_tr('agro_source_cached', 'Cached forecast') : vayuma_agro_tr('agro_source_normal', 'Seasonal norm — live forecast unavailable'));
    $label = (string)$w['label'] . ($w['approximate'] && !$normal ? ' · ' . vayuma_agro_tr('agro_approx', 'county centre') : '');

    $html = '<article class="vy-agro-hero vayuma-media-host vayuma-ambient-glow' . ($advisory && !$normal ? ' vayuma-ambient-glow--amber' : '') . '" data-reveal>'
        . '<div class="vayuma-media-dissolve" aria-hidden="true"><picture><source srcset="assets/images/agro/hero-highland-weather.webp" type="image/webp">'
        . '<img src="assets/images/agro/hero-highland-weather.jpg" alt="" width="1200" height="800" decoding="async" fetchpriority="high"></picture></div>'
        . '<div class="vy-agro-hero__content">'
        . '<p class="vy-agro-hero__loc"><span class="vy-live-dot vy-live-dot--' . $dotTone . '" aria-hidden="true"></span><span class="vy-agro-hero__place">' . $h($label) . '</span></p>'
        . '<div class="vy-agro-hero__now"><span class="vy-agro-hero__temp vy-num">' . ($temp !== null ? $approx . (int)round((float)$temp) . '<span class="vy-deg">°</span>' : '—') . '</span>'
        . '<span class="vy-agro-hero__cond">' . vayuma_agro_icon($condition, 26) . '<span>' . $h($conditionLabel) . '</span></span></div>'
        . '<p class="vy-agro-hero__status"><span class="vy-agro-hero__state vy-agro-hero__state--' . $dotTone . '">' . $h($statusText) . '</span><span class="vy-agro-hero__src">' . $h($sourceText) . '</span></p>'
        . '</div>'
        . '<div class="vy-agro-metrics" role="list">'
        . '<div class="vy-agro-metric" role="listitem"><span class="vy-agro-metric__label">' . $h(vayuma_agro_tr('agro_rain', 'Rain')) . '</span>'
        . '<span class="vy-agro-metric__value vy-num">' . ($rainP !== null ? $approx . (int)round((float)$rainP) . '%' : '—') . '</span>'
        . '<span class="vy-agro-metric__sub vy-num">' . ($rainMm !== null ? $approx . number_format((float)$rainMm, 1) . ' mm' : '— mm') . '</span></div>'
        . '<div class="vy-agro-metric" role="listitem"><span class="vy-agro-metric__label">' . $h(vayuma_agro_tr('agro_humidity', 'Humidity')) . '</span>'
        . '<span class="vy-agro-metric__value vy-num">' . ($humidity !== null ? $approx . (int)round((float)$humidity) . '%' : '—') . '</span>'
        . '<span class="vy-agro-metric__sub vy-agro-metric__sub--' . $field[1] . '">' . $h(vayuma_agro_tr('agro_field_' . $field[0], $field[2])) . '</span></div>'
        . '<div class="vy-agro-metric' . ($sprayBad ? ' vy-agro-metric--warn' : '') . '" role="listitem"><span class="vy-agro-metric__label">' . $h(vayuma_agro_tr('agro_wind', 'Wind')) . '</span>'
        . '<span class="vy-agro-metric__value vy-num">' . ($windShow !== null ? $approx . (int)round((float)$windShow) . '<small> km/h</small>' : '—') . '</span>'
        . '<span class="vy-agro-metric__sub vy-agro-metric__sub--' . ($sprayBad ? 'warn' : 'ok') . '">' . $h($sprayBad ? vayuma_agro_tr('agro_avoid_spray', 'Avoid spraying') : vayuma_agro_tr('agro_spray_ok', 'OK to spray')) . '</span></div>'
        . '</div></article>';
    return $html;
}

function vayuma_agro_render_task(array $t, string $dayKey, int $cropKey): string
{
    $h = 'vayuma_ui_h';
    $pid = 'vyt-' . $cropKey . '-' . str_replace('-', '', $dayKey) . '-' . $t['id'];
    $classes = 'vy-task' . ($t['done'] ? ' is-done' : '') . ($t['overdue'] ? ' is-overdue' : '');
    $tag = '';
    if ($t['overdue']) $tag .= '<span class="vy-chip vy-chip--danger">' . $h(vayuma_agro_tr('agro_overdue', 'Overdue')) . '</span>';
    if ($t['tag']) $tag .= '<span class="vy-chip vy-chip--' . $h($t['tag'][1]) . '">' . $h(vayuma_agro_tag_label($t['tag'][0])) . '</span>';
    $checkLabel = $t['done'] ? vayuma_agro_tr('agro_mark_open', 'Mark as not done') : vayuma_agro_tr('agro_mark_done', 'Mark as done');
    $disabled = $t['done'] && !$t['reopenable'] ? ' disabled' : '';
    return '<li class="' . $classes . '" data-task-id="' . (int)$t['id'] . '" data-urgent="' . ($t['urgent'] ? '1' : '0') . '">'
        . '<div class="vy-task__row">'
        . '<label class="vy-check"><input type="checkbox" data-task-check value="' . (int)$t['id'] . '"' . ($t['done'] ? ' checked' : '') . $disabled . '>'
        . '<span class="vy-check__box" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.2 4.2L19 7"/></svg></span>'
        . '<span class="vy-sr">' . $h($checkLabel . ': ' . $t['title']) . '</span></label>'
        . '<img class="vayuma-inline-thumb" src="' . $h($t['thumb']) . '" alt="" width="34" height="34" loading="lazy" decoding="async">'
        . '<button type="button" class="vy-task__toggle" data-accordion-toggle aria-expanded="false" aria-controls="' . $pid . '">'
        . '<span class="vy-task__text"><span class="vy-task__title">' . $h($t['title']) . '</span>'
        . '<span class="vy-task__meta">' . $h($t['crop_name'] . ' · ' . $t['category']) . '</span>'
        . ($tag !== '' ? '<span class="vy-task__tags">' . $tag . '</span>' : '') . '</span>'
        . '<svg class="vy-chevron" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>'
        . '</button></div>'
        . '<div class="vayuma-accordion" id="' . $pid . '" aria-hidden="true" inert><div class="vayuma-accordion__inner"><div class="vy-task__detail">'
        . ($t['tip'] !== '' ? '<p class="vy-task__tip">' . $h($t['tip']) . '</p>' : '')
        . '<a class="vy-task__link" href="calendar.php?view=day&amp;date=' . $h($t['date']) . '&amp;activity=' . (int)$t['id'] . '">' . $h(vayuma_agro_tr('agro_open_calendar', 'Open calendar')) . vayuma_agro_arrow() . '</a>'
        . '</div></div></div></li>';
}

function vayuma_agro_day_tasks(array $model, string $dayKey, int $cropId): array
{
    return array_values(array_filter($model['tasks'][$dayKey] ?? [], static fn($t) => $t['crop_id'] === null || $t['crop_id'] === $cropId));
}

function vayuma_agro_render_calendar(array $model): string
{
    $h = 'vayuma_ui_h';
    $html = '<div class="vy-agro-cal" data-reveal>';
    $html .= '<div class="vy-agro-cal__head"><h2 class="vy-agro-cal__title">' . $h(vayuma_agro_tr('agro_cal_title', 'Crop calendar')) . '</h2>'
        . '<a class="vy-agro-cal__more" href="calendar.php">' . $h(vayuma_agro_tr('agro_open_calendar', 'Open calendar')) . vayuma_agro_arrow() . '</a></div>';

    // B1 — crop selector pills.
    $html .= '<div class="vy-crop-pills" role="tablist" aria-label="' . $h(vayuma_agro_tr('agro_crop_select', 'Choose a crop')) . '">';
    foreach ($model['crops'] as $c) {
        $sel = $c['id'] === $model['crop_id'];
        $st = $c['stage'];
        if ($st['day'] !== null) {
            $line = vayuma_agro_tr('agro_day_n', 'Day %d', $st['day']) . ($st['key'] ? ' (' . vayuma_agro_stage_label($st['key']) . ')' : '');
        } elseif ($st['has_date']) {
            $line = vayuma_agro_stage_label('not_planted');
        } elseif (($st['type'] ?? '') === 'enterprise') {
            // Livestock and other enterprises never need a planting date.
            $line = '';
        } else {
            $line = vayuma_agro_tr('agro_no_date', 'Planting date not set');
        }
        $html .= '<button type="button" role="tab" class="vy-crop-pill" id="vy-crop-tab-' . $c['id'] . '" data-crop-id="' . $c['id'] . '" aria-selected="' . ($sel ? 'true' : 'false') . '" aria-controls="vy-crop-panel-' . $c['id'] . '"' . ($sel ? '' : ' tabindex="-1"') . '>'
            . '<img class="vayuma-inline-thumb" src="' . $h($c['thumb']) . '" alt="" width="34" height="34" decoding="async">'
            . '<span class="vy-crop-pill__text"><span class="vy-crop-pill__name">' . $h($c['name']) . '</span><span class="vy-crop-pill__stage vy-num">' . $h($line) . '</span>'
            . ($st['pct'] !== null ? '<span class="vy-crop-pill__bar" aria-hidden="true"><span style="width:' . (int)$st['pct'] . '%"></span></span>' : '')
            . '</span></button>';
    }
    $html .= '</div>';

    // Per-crop panels: 7-day strip + one checklist per day.
    foreach ($model['crops'] as $c) {
        $selCrop = $c['id'] === $model['crop_id'];
        $html .= '<div class="vy-crop-panel" role="tabpanel" id="vy-crop-panel-' . $c['id'] . '" data-crop-panel="' . $c['id'] . '" aria-labelledby="vy-crop-tab-' . $c['id'] . '"' . ($selCrop ? '' : ' hidden') . '>';
        // A missing planting date is prompted once, by the dashboard's
        // "Today & Next 7 Days" timeline / Farm Setup Progress card — the crop
        // pill above already reads "Planting date not set".
        $html .= '<div class="vy-days" role="tablist" aria-label="' . $h(vayuma_agro_tr('agro_days_select', 'Choose a day')) . '">';
        foreach ($model['days'] as $key => $d) {
            $sel = $key === $model['day'];
            $tasks = vayuma_agro_day_tasks($model, $key, $c['id']);
            $dots = vayuma_agro_dots($tasks);
            $dow = $key === $model['today'] ? vayuma_agro_tr('agro_today', 'Today') : vayuma_agro_tr('day_short_' . $d['dow'], strtoupper(date('D', strtotime($key))));
            $openN = count(array_filter($tasks, static fn($t) => !$t['done']));
            // Day chips carry scheduled farm items only — weather lives in the
            // single Weather & Spray Advisory block.
            $html .= '<button type="button" role="tab" class="vy-day" data-day="' . $h($key) . '" data-items="' . count($tasks) . '" aria-selected="' . ($sel ? 'true' : 'false') . '" aria-controls="vy-day-' . $c['id'] . '-' . $h($key) . '"' . ($sel ? '' : ' tabindex="-1"') . '>'
                . '<span class="vy-day__dow">' . $h($dow) . '</span>'
                . '<span class="vy-day__num vy-num">' . (int)$d['num'] . '</span>'
                . '<span class="vy-day__count vy-num">' . ($openN > 0 ? $openN : '') . '</span>'
                . '<span class="vy-day__dots" aria-hidden="true">' . $dots . '</span>'
                . '</button>';
        }
        $html .= '</div>';
        foreach ($model['days'] as $key => $d) {
            $sel = $key === $model['day'];
            $tasks = vayuma_agro_day_tasks($model, $key, $c['id']);
            $doneN = count(array_filter($tasks, static fn($t) => $t['done']));
            $total = count($tasks);
            $dateLabel = date('j M', strtotime($key));
            $html .= '<div class="vy-day-panel" role="tabpanel" id="vy-day-' . $c['id'] . '-' . $h($key) . '" data-day-panel="' . $h($key) . '"' . ($sel ? '' : ' hidden') . '>';
            if ($total > 0) {
                $pct = (int)round($doneN / $total * 100);
                $html .= '<div class="vy-agro-progress"><div class="vy-agro-progress__row"><span class="vy-agro-progress__label">' . $h(vayuma_agro_tr('agro_tasks_for', 'Tasks · %s', $dateLabel)) . '</span>'
                    . '<span class="vy-agro-progress__count vy-num" data-progress-text data-tpl="' . $h(vayuma_agro_tr('agro_progress', '%1$d of %2$d done', 111, 222)) . '">' . $h(vayuma_agro_tr('agro_progress', '%1$d of %2$d done', $doneN, $total)) . '</span></div>'
                    . '<div class="vy-agro-progress__bar" role="progressbar" aria-valuemin="0" aria-valuemax="' . $total . '" aria-valuenow="' . $doneN . '"><span style="width:' . $pct . '%"></span></div></div>';
                $html .= '<ul class="vy-tasks">';
                foreach ($tasks as $t) $html .= vayuma_agro_render_task($t, $key, $c['id']);
                $html .= '</ul>';
            } else {
                $next = null;
                foreach ($model['upcoming'] as $u) {
                    if ($u['date'] > $key && ($u['crop_id'] === null || $u['crop_id'] === $c['id'])) { $next = $u; break; }
                }
                $html .= '<div class="vy-rest-card"><span class="vy-rest-card__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 21V11"/><path d="M12 14c-4.5 0-7-3-7-7.5 4.5 0 7 3 7 7.5Z"/><path d="M12 11c0-4.5 2.5-7.5 7-7.5 0 4.5-2.5 7.5-7 7.5Z"/></svg></span>'
                    . '<div><h3 class="vy-rest-card__title">' . $h(vayuma_agro_tr('agro_rest_title', 'Rest day')) . '</h3><p class="vy-rest-card__body">'
                    . $h($next ? vayuma_agro_tr('agro_rest_body', 'Nothing is scheduled. Next up: %1$s on %2$s.', $next['title'], date('j M', strtotime($next['date']))) : vayuma_agro_tr('agro_rest_none', 'Nothing is scheduled in the next 30 days. Plan activities from the calendar.'))
                    . '</p>' . ($next ? '' : '<a class="vy-rest-card__link" href="calendar.php">' . $h(vayuma_agro_tr('agro_plan_week', 'Plan activities')) . vayuma_agro_arrow() . '</a>') . '</div></div>';
            }
            $html .= '</div>';
        }
        $html .= '</div>';
    }
    return $html . '</div>';
}

function vayuma_agro_dots(array $tasks): string
{
    $done = $pending = $urgent = 0;
    foreach ($tasks as $t) {
        if ($t['done']) $done++;
        elseif ($t['urgent']) $urgent++;
        else $pending++;
    }
    return ($done ? '<i class="is-done"></i>' : '') . ($pending ? '<i class="is-pending"></i>' : '') . ($urgent ? '<i class="is-urgent"></i>' : '');
}

/**
 * Full module markup. $options: csrf (string), endpoint (string), fragment (bool).
 */
function vayuma_agro_render(array $model, array $options = []): string
{
    $h = 'vayuma_ui_h';
    $farmId = (int)$model['farm']['id'];
    $attrs = ' class="vy-agro" id="vy-agro" data-agro data-farm="' . $farmId . '" data-crop="' . (int)$model['crop_id'] . '" data-day="' . $h($model['day']) . '"'
        . ' data-refresh="' . (!empty($model['weather']['needs_refresh']) && empty($options['fragment']) ? '1' : '0') . '"'
        . ' data-csrf="' . $h($options['csrf'] ?? '') . '"'
        . ' data-msg-done="' . $h(vayuma_agro_tr('agro_done_toast', 'Task done — nice work!')) . '"'
        . ' data-msg-undo="' . $h(vayuma_agro_tr('agro_undo_toast', 'Task reopened')) . '"'
        . ' data-msg-fail="' . $h(vayuma_agro_tr('agro_save_failed', 'Could not save. Check your connection and try again.')) . '"'
        . ' aria-label="' . $h(vayuma_agro_tr('agro_title', 'Farm weather')) . '"';
    /* The dashboard has ONE Weather & Spray Advisory block (lib/today_hub.php).
       This module is the crop calendar only: no second weather hero or
       "seasonal norm" source strip. vayuma_agro_render_hero() stays available
       for callers that explicitly ask for it (options['hero'] = true). */
    $html = '<section' . $attrs . '>';
    if (!empty($options['hero'])) $html .= vayuma_agro_render_hero($model);
    if (!$model['crops']) {
        $html .= vayuma_agro_onboard_card(
            'assets/images/agro/crop-maize.webp',
            vayuma_agro_tr('agro_no_crops_title', 'Start your first crop cycle'),
            vayuma_agro_tr('agro_no_crops_body', 'Add what you grow and VAYUMA plans a weather-aware task for every day of the season.'),
            'crops_enterprises.php?farm_id=' . $farmId . '&add=1',
            vayuma_agro_tr('agro_no_crops_cta', 'Start first crop cycle')
        );
    } else {
        $html .= vayuma_agro_render_calendar($model);
    }
    $w = $model['weather'];
    if (!empty($options['hero']) && $w['source'] !== 'none') {
        $html .= '<p class="vy-agro-source">' . $h($w['source'] === 'normal' ? vayuma_agro_tr('agro_source_normal', 'Seasonal norm — live forecast unavailable') : (string)$w['attribution'])
            . ($w['fetched_at'] ? ' · <span class="vy-num">' . $h(substr((string)$w['fetched_at'], 0, 16)) . '</span>' : '') . ' · <a href="weather.php">' . $h(vayuma_agro_tr('agro_full_forecast', 'Full forecast')) . vayuma_agro_arrow() . '</a></p>';
    }
    return $html . '</section>';
}

/** Zero-farm onboarding card (no farm registered yet). */
function vayuma_agro_render_no_farm(): string
{
    return '<section class="vy-agro" aria-label="' . vayuma_ui_h(vayuma_agro_tr('agro_title', 'Farm weather')) . '">'
        . vayuma_agro_onboard_card(
            'assets/images/agro/crop-tea.webp',
            vayuma_agro_tr('agro_no_farm_title', 'Register your farm to begin'),
            vayuma_agro_tr('agro_no_farm_body', 'Three minutes. Saves at every step.'),
            'farm_setup.php?step=identity&start=1',
            vayuma_agro_tr('agro_no_farm_cta', 'Start farm setup')
        )
        . '</section>';
}

/**
 * Onboarding Bento card for the calendar slot: a Kenyan highland plantation
 * photo (no people) dissolves in from the right behind a scrimmed text
 * column, so copy never sits on raw photo pixels. The image box has fixed
 * dimensions (no layout shift) and falls back to the local botanical SVG
 * through assets/js/vayuma-motion.js when the photo cannot load.
 */
function vayuma_agro_onboard_card(string $thumb, string $title, string $body, string $href, string $cta): string
{
    $h = 'vayuma_ui_h';
    return '<article class="vy-agro-empty vy-agro-onboard vayuma-media-host vayuma-ambient-glow" data-reveal>'
        . '<div class="vayuma-media-dissolve" aria-hidden="true"><picture><source srcset="assets/images/agro/hero-highland-weather.webp" type="image/webp">'
        . '<img src="assets/images/agro/hero-highland-weather.jpg" alt="" width="1200" height="800" loading="lazy" decoding="async" data-fallback="assets/images/agro/botanical.svg"></picture></div>'
        . '<div class="vy-agro-onboard__content">'
        . '<h2 class="vy-agro-empty__title"><img class="vayuma-inline-thumb" src="' . $h($thumb) . '" alt="" width="34" height="34" decoding="async" data-fallback="assets/images/agro/botanical.svg">' . $h($title) . '</h2>'
        . '<p class="vy-agro-empty__body">' . $h($body) . '</p>'
        . '<a class="va-btn va-btn--primary vy-agro-onboard__cta" href="' . $h($href) . '">' . $h($cta) . vayuma_agro_arrow() . '</a>'
        . '</div></article>';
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
