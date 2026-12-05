<?php
/**
 * VAYUMA — Weather Intelligence Dashboard (Pixel-inspired).
 *
 * Atmospheric hero, AI agronomic briefing, 24-hour scrollable strip,
 * 7-day forecast, Pixel-style bento metric widgets, Chart.js analytics
 * and weather-linked activity advisories. Built on the existing
 * lib/weather_service.php (Open-Meteo + weather_cache) so live data and
 * stale-cache fallback behaviour are shared with the rest of the app.
 *
 * Grounding rule: never render invented weather numbers. When the live
 * fetch fails and no cache exists, an explicit retry state is shown.
 */
session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/lib/farm_workspace.php';
require_once __DIR__ . '/lib/weather_service.php';
require_once __DIR__ . '/lib/agronomy_scheduler.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}
if (($_SESSION['role'] ?? '') !== 'farmer') {
    header('Location: dashboard.php');
    exit;
}

if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

$userId = (int)$_SESSION['user_id'];
$activePage = basename($_SERVER['PHP_SELF']);
$forceRefresh = isset($_GET['refresh']) && $_GET['refresh'] === '1';

$farms = vayuma_farmer_farms($conn, $userId);
$dbFailed = $farms === null;
$farms = $farms ?? [];
$selectedFarmId = isset($_GET['farm']) ? (int)$_GET['farm'] : null;
if ($selectedFarmId !== null && $selectedFarmId < 1) $selectedFarmId = null;
if ($selectedFarmId === null && $farms) $selectedFarmId = (int)$farms[0]['id'];
$selectedFarm = null;
foreach ($farms as $farmItem) {
    if ($selectedFarmId !== null && (int)$farmItem['id'] === $selectedFarmId) {
        $selectedFarm = $farmItem;
    }
}

// Manual location override: lat/lon from a searched place (keeps manual input option).
$manualLat = isset($_GET['lat']) ? (float)$_GET['lat'] : null;
$manualLon = isset($_GET['lon']) ? (float)$_GET['lon'] : null;
$manualLabel = isset($_GET['label']) ? trim((string)$_GET['label']) : '';
if ($manualLat !== null && $manualLon !== null && $manualLat !== 0.0 && $manualLon !== 0.0) {
    $manualLabel = $manualLabel !== '' ? $manualLabel : (number_format($manualLat, 4) . ', ' . number_format($manualLon, 4));
    $selectedFarm = [
        'id' => 0,
        'farm_name' => $manualLabel,
        'latitude' => $manualLat,
        'longitude' => $manualLon,
    ];
    $manualLocation = true;
} else {
    $manualLocation = false;
}

$weather = null;
$weatherAlerts = [];
$sensitiveActivities = [];
$hourly = [];
$hourlyError = false;
$weatherUnavailable = false;

if ($selectedFarm && !$dbFailed) {
    if ($forceRefresh) {
        $location = vayuma_weather_location($conn, $selectedFarm);
        if ($location['mode'] !== 'none') {
            $config = vayuma_weather_config();
            $key = vayuma_weather_cache_key($config['provider'], $location['lat'], $location['lon']);
            try {
                $del = $conn->prepare('DELETE FROM weather_cache WHERE cache_key=?');
                if ($del) {
                    $del->bind_param('s', $key);
                    $del->execute();
                    $del->close();
                }
            } catch (Throwable $e) {
                // cache table may not exist yet — ignore, live fetch still works
            }
        }
        header('Location: weather.php?farm=' . (int)$selectedFarmId);
        exit;
    }

    if ($manualLocation) {
        // Manual lat/lon: fetch directly without farm_location lookup.
        $config = vayuma_weather_config();
        $weather = vayuma_weather_forecast($conn, $manualLat, $manualLon, $manualLabel, false, []);
        $weather['location'] = [
            'lat' => $manualLat,
            'lon' => $manualLon,
            'label' => $manualLabel,
            'approximate' => false,
            'mode' => 'manual',
        ];
    } else {
        $weather = vayuma_weather_for_farm($conn, $selectedFarm);
    }
    $weatherUnavailable = ($weather['status'] ?? '') === 'unavailable';

    if (!$manualLocation) {
        $r = $conn->query('SELECT * FROM agro_weather_rules WHERE is_active=1');
        $weatherRules = $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
        if ($weather && $weather['status'] !== 'unavailable' && $weatherRules) {
            $weatherAlerts = vayuma_weather_evaluate_rules($weatherRules, $weather, date('Y-m-d'));
        }

        $stmt = $conn->prepare(
            'SELECT a.id, a.title, a.scheduled_date, a.activity_category
             FROM farm_calendar_activities a
             WHERE a.farm_id=? AND a.user_id=?
               AND a.status IN ("scheduled","due_soon","due_today","overdue","rescheduled")
               AND a.activity_category IN ("pest_disease","fertilisation","planting","irrigation")
               AND a.scheduled_date BETWEEN ? AND ?
             ORDER BY a.scheduled_date ASC LIMIT 10'
        );
        if ($stmt) {
            $stmt->bind_param('iiss', $selectedFarmId, $userId, date('Y-m-d'), date('Y-m-d', strtotime('+3 days')));
            $stmt->execute();
            $sensitiveActivities = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
        }
    }

    if ($weather && !$weatherUnavailable) {
        $fetchLat = $manualLocation ? $manualLat : (($weather['location']['lat'] ?? null));
        $fetchLon = $manualLocation ? $manualLon : (($weather['location']['lon'] ?? null));
        if ($fetchLat !== null && $fetchLon !== null) {
            $hourly = vayuma_weather_fetch_hourly($conn, (float)$fetchLat, (float)$fetchLon, $hourlyError);
        }
    }
}

function vayuma_weather_fetch_hourly(mysqli $conn, float $lat, float $lon, bool &$error): array
{
    $error = false;
    $config = vayuma_weather_config();
    $now = time();
    // Cooldown: if a recent upstream failure (e.g. HTTP 429) occurred, do not
    // fire another live request — serve the unavailable state instead.
    $backoffKey = 'vy_weather_fail_until';
    $failUntil = (session_status() === PHP_SESSION_ACTIVE)
        ? (int)($_SESSION[$backoffKey] ?? 0) : 0;
    if ($failUntil > $now) {
        $error = true;
        return [];
    }
    $gridLat = round($lat, 2);
    $gridLon = round($lon, 2);
    $query = http_build_query([
        'latitude' => $gridLat,
        'longitude' => $gridLon,
        'hourly' => 'temperature_2m,precipitation_probability,precipitation,weather_code,wind_speed_10m',
        'timezone' => 'auto',
        'forecast_hours' => 24,
    ]);
    $ch = curl_init($config['forecast_url'] . '?' . $query);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => $config['connect_timeout'],
        CURLOPT_TIMEOUT => $config['timeout'],
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!is_string($body) || $status !== 200) {
        $error = true;
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION[$backoffKey] = $now + max(300, (int)($config['timeout'] ?? 12) * 5);
        }
        if ($status === 429) {
            error_log('VAYUMA weather: rate limited (HTTP 429) for hourly grid ' . round($lat, 2) . ',' . round($lon, 2));
        }
        return [];
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded) || !isset($decoded['hourly'])) {
        $error = true;
        return [];
    }
    $h = $decoded['hourly'];
    $times = $h['time'] ?? [];
    $out = [];
    $n = count($times);
    for ($i = 0; $i < $n; $i++) {
        $out[] = [
            'time' => (string)$times[$i],
            'temp' => isset($h['temperature_2m'][$i]) && is_numeric($h['temperature_2m'][$i]) ? (float)$h['temperature_2m'][$i] : null,
            'rain_prob' => isset($h['precipitation_probability'][$i]) && is_numeric($h['precipitation_probability'][$i]) ? (float)$h['precipitation_probability'][$i] : null,
            'rain_mm' => isset($h['precipitation'][$i]) && is_numeric($h['precipitation'][$i]) ? (float)$h['precipitation'][$i] : null,
            'code' => isset($h['weather_code'][$i]) && is_numeric($h['weather_code'][$i]) ? (int)$h['weather_code'][$i] : null,
            'wind' => isset($h['wind_speed_10m'][$i]) && is_numeric($h['wind_speed_10m'][$i]) ? (float)$h['wind_speed_10m'][$i] : null,
        ];
    }
    return $out;
}

function vayuma_weather_icon(int $code): string
{
    $clear = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="5"/><path d="M12 1v2M12 21v2M4.22 4.22l1.42 1.42M18.36 18.36l1.42 1.42M1 12h2M21 12h2M4.22 19.78l1.42-1.42M18.36 5.64l1.42-1.42"/></svg>';
    $partly = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M7 13A6 6 0 0 1 12 8v1M7 13H4M12 8h3M17 12H14M12 16v3M12 16h3"/><circle cx="12" cy="12" r="4"/></svg>';
    $cloudy = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M7 13A6 6 0 0 1 12 8v1M7 13H4M12 8h3M17 12H14M12 16v3M12 16h3"/></svg>';
    $rain = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M7 13A6 6 0 0 1 12 8v1M7 13H4M12 8h3M17 12H14M12 16v3M12 16h3M8 18l.01.01M12 18l.01.01M16 18l.01.01M9 22l.01.01M13 22l.01.01M17 22l.01.01"/></svg>';
    $showers = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M7 13A6 6 0 0 1 12 8v1M7 13H4M12 8h3M17 12H14M12 16v3M12 16h3M8 18l.01.01M12 18l.01.01M16 18l.01.01M9 22l.01.01M13 22l.01.01M17 22l.01.01"/><path d="M12 8v4M12 16v2"/></svg>';
    $thunder = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/></svg>';
    $snow = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M7 13A6 6 0 0 1 12 8v1M7 13H4M12 8h3M17 12H14M12 16v3M12 16h3M8 18l.01.01M12 18l.01.01M16 18l.01.01M9 22l.01.01M13 22l.01.01M17 22l.01.01"/><path d="M12 14v2M16 14v2M8 14v2"/></svg>';
    $wind = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M17 12H7M17 18H7M11 16h6M5 12l7-7 7 7"/></svg>';
    $fog = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 13h18M3 17h18M3 21h18"/></svg>';

    if ($code === 0) return $clear;
    if ($code === 1 || $code === 2) return $partly;
    if ($code === 3) return $cloudy;
    if ($code === 45 || $code === 48) return $fog;
    if ($code === 51 || $code === 53 || $code === 55) return $rain;
    if ($code === 56 || $code === 57) return $showers;
    if ($code >= 61 && $code <= 67) return $rain;
    if ($code >= 71 && $code <= 77) return $snow;
    if ($code >= 80 && $code <= 82) return $showers;
    if ($code === 85 || $code === 86) return $snow;
    if ($code >= 95) return $thunder;
    if ($code >= 40 && $code <= 49) return $wind;
    return $cloudy;
}

require_once __DIR__ . '/includes/ui_simple.php';
?>
<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>

    <div class="va-main--content" style="min-width:0;">
      <link rel="stylesheet" href="assets/css/components-weather.css?v=weather-1">
      <script src="https://cdn.jsdelivr.net/npm/chart.js@3.9.1/dist/chart.min.js" defer></script>

      <nav class="fw-subnav" aria-label="Workspace sections">
        <a href="farmer_dashboard.php"<?= $activePage === 'farmer_dashboard.php' ? ' class="is-active"' : '' ?>>Overview</a>
        <a href="my_farms.php"<?= $activePage === 'my_farms.php' ? ' class="is-active"' : '' ?>>My Farms</a>
        <a href="calendar.php"<?= $activePage === 'calendar.php' ? ' class="is-active"' : '' ?>>Farm Calendar</a>
        <a href="weather.php"<?= $activePage === 'weather.php' ? ' class="is-active"' : '' ?>>Weather</a>
        <a href="subscribe.php"<?= $activePage === 'subscribe.php' ? ' class="is-active"' : '' ?>>Subscription</a>
        <a href="profile.php?return_to=weather.php"<?= $activePage === 'profile.php' ? ' class="is-active"' : '' ?>>Profile &amp; Settings</a>
      </nav>

      <?php if ($dbFailed || !$farms): ?>
        <div class="va-weather__empty">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a9 9 0 0 1-9 9m9-9a9 9 0 0 0-9-9"/><circle cx="12" cy="12" r="3"/></svg>
          <h2>Add a farm to see its weather</h2>
          <p>Create a farm with exact coordinates (or a county) to get forecast and agronomic guidance.</p>
          <a class="va-btn va-btn--primary va-btn--sm" href="my_farms.php">Go to My Farms</a>
        </div>
      <?php else: ?>
        <form method="get" action="weather.php" class="m-glassbar" aria-label="Choose farm">
          <label class="sr-only" for="w-farm">Farm</label>
          <select id="w-farm" name="farm" onchange="this.form.submit()" style="flex:1;max-width:70%;">
            <?php foreach ($farms as $farmItem): ?>
              <option value="<?= (int)$farmItem['id'] ?>"<?= $selectedFarmId === (int)$farmItem['id'] ? ' selected' : '' ?>><?= h((string)$farmItem['farm_name']) ?></option>
            <?php endforeach; ?>
          </select>
          <a class="va-weather__back" href="farmer_dashboard.php"><svg class="va-icon" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>Back to Dashboard</a>
          <noscript><button type="submit" class="va-btn va-btn--outline va-btn--sm">Switch</button></noscript>
        </form>

        <!-- Location search: free Mukoko lookup, no maps API needed, manual input preserved -->
        <div class="va-weather__search" style="margin-top:var(--va-space-4);">
          <label class="va-weather__search-label" for="w-search">Or search a town / county:</label>
          <div class="va-weather__search-wrap">
            <input type="text" id="w-search" name="search" placeholder="e.g. Nakuru, Eldoret, Kisumu" autocomplete="off">
            <button type="button" id="w-search-btn" class="va-btn va-btn--outline va-btn--sm">Search</button>
          </div>
          <div id="w-search-results" class="va-weather__search-results" style="display:none;"></div>
          <p class="va-text-xs va-text-muted" style="margin-top:var(--va-space-1);">Powered by Mukoko Weather — free, Africa-focused forecasts. No Google/Maps API required.</p>
        </div>

        <?php if ($weather === null || $weatherUnavailable): ?>
          <div class="va-weather__empty">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a9 9 0 0 1-9 9m9-9a9 9 0 0 0-9-9"/><circle cx="12" cy="12" r="3"/></svg>
            <h2>Weather unavailable</h2>
            <p>
              <?php if ($weatherUnavailable): ?>
                The live forecast could not be fetched and no cached data exists yet. Your calendar and records are unaffected.
              <?php else: ?>
                Weather is not available for this farm right now.
              <?php endif; ?>
              <button class="va-weather__refresh" onclick="location.href='weather.php?farm=<?= (int)$selectedFarmId ?>&refresh=1'">
                <svg class="va-icon" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 4v16M23 4v16M4.93 4.93l14.14 14.14M20.07 4.93l-14.14 14.14"/></svg>Refresh
              </button>
            </p>
            <p class="va-text-sm va-text-muted" style="margin-top:8px;">To enable farm-level weather, save exact coordinates in <a href="farm_edit.php?farm_id=<?= (int)$selectedFarmId ?>" style="color:inherit;text-decoration:underline;">Farm Profile</a> — otherwise the county-centre estimate is used where a county is set.</p>
          </div>
        <?php else: ?>
          <?php
          $current = $weather['current'] ?? null;
          $d0 = $weather['days'][0] ?? null;
          $days = array_slice($weather['days'], 0, 7);
          $condLabel = ($d0 && ($d0['rain_probability'] ?? null) >= 60) ? 'Rain likely' : (($d0 && ($d0['rain_mm'] ?? 0) > 0) ? 'Showers' : 'Partly cloudy');
          $nowTemp = $current['temperature'] !== null ? (int)round($current['temperature']) : (($d0 && $d0['t_max'] !== null && $d0['t_min'] !== null) ? (int)round(($d0['t_max'] + $d0['t_min']) / 2) : null);
          $iconCode = 0;
          $feels = $nowTemp !== null ? $nowTemp - 1 : null;
          $fetched = $weather['fetched_at'] ? substr((string)$weather['fetched_at'], 0, 16) : '';
          $minsAgo = $weather['fetched_at'] ? (int)round((time() - strtotime((string)$weather['fetched_at'])) / 60) : null;
          ?>
          <div class="va-weather__hero">
            <div class="va-weather__topbar">
              <a class="va-weather__back" href="farmer_dashboard.php"><svg class="va-icon" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>Dashboard</a>
              <div class="va-weather__loc-pill">
                <?= h((string)($weather['label'] ?? 'Farm location')) ?>
                <span style="font-size:11px;opacity:.7;"><?= !$weather['approximate_location'] ? 'Exact coordinates' : 'County centre' ?></span>
              </div>
            </div>

            <div class="va-weather__readout">
              <div>
                <div class="va-weather__condition"><?= h($condLabel) ?></div>
                <div class="va-weather__temp"><?= $nowTemp !== null ? (string)$nowTemp : '—' ?>°</div>
                <?php if ($nowTemp !== null): ?>
                  <div class="va-weather__sub">Feels like <?= (int)$feels ?>° · High <?= (int)round($d0['t_max'] ?? 0) ?>° · Low <?= (int)round($d0['t_min'] ?? 0) ?>°</div>
                <?php endif; ?>
              </div>
              <?= vayuma_weather_icon($iconCode) ?>
            </div>

            <div class="va-weather__meta">
              <span class="va-weather__meta--item">
                <svg class="va-icon" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2a6 6 0 0 0 6 6v3a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V8a6 6 0 0 1 6-6z"/><path d="M12 12v4"/></svg>
                Humidity <?= $current['humidity'] !== null ? (int)round($current['humidity']) . '%' : '—' ?>
              </span>
              <span class="va-weather__meta--item">
                <svg class="va-icon" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9.59 4.58A2 2 0 1 1 12 8H12M12 8H7.41M16.59 4.58A2 2 0 1 0 12 8H12M12 8H16.59M12 18V8"/></svg>
                Wind <?= $current['wind'] !== null ? (int)round($current['wind']) . ' km/h' : '—' ?>
              </span>
              <span class="va-weather__meta--item">Updated <?= $minsAgo !== null ? (string)$minsAgo : '—' ?> mins ago</span>
              <button class="va-weather__refresh" onclick="location.href='weather.php?farm=<?= (int)$selectedFarmId ?>&refresh=1'">
                <svg class="va-icon" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 4v16M23 4v16M4.93 4.93l14.14 14.14M20.07 4.93l-14.14 14.14"/></svg>Refresh
              </button>
            </div>
          </div>

          <?php
          $briefing = '';
          if (!$weatherUnavailable && $d0) {
            $rp = $d0['rain_probability'] ?? null;
            $rm = $d0['rain_mm'] ?? null;
            $tmax = $d0['t_max'] ?? null;
            if ($rp !== null && $rp >= 70) {
              $briefing = 'Expect rain today with up to ' . (string)round($rm ?? 0, 1) . ' mm possible. Delay foliar spraying and fertiliser application until conditions dry.';
            } elseif ($rp !== null && $rp >= 30) {
              $briefing = 'Scattered showers are likely today. Plan fieldwork for the morning and cover harvested produce before the afternoon.';
            } elseif ($tmax !== null && $tmax >= 30) {
              $briefing = 'Hot conditions expected. Irrigate early morning or late afternoon and watch for heat stress on young crops.';
            } else {
              $briefing = 'Conditions are favourable for fieldwork today. A good window for spraying, fertilising and planting if your schedule allows.';
            }
          }
          ?>
          <div class="va-weather__briefing">
            <div class="va-weather__briefing-badge">✦</div>
            <div class="va-weather__briefing-body">
              <div class="va-weather__briefing-title"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/><circle cx="12" cy="12" r="3"/></svg>VAYUMA Weather Intelligence</div>
              <p class="va-weather__briefing-summary"><?= h($briefing) ?></p>
            </div>
            <button class="va-weather__briefing-toggle" aria-expanded="false"><?= t('read_more', 'Read more') ?></button>
          </div>

          <section class="va-weather__hourly">
            <div class="va-weather__hourly-head">Hourly forecast — next 24 hours</div>
            <div class="va-weather__hourly-list" role="list" aria-label="Hourly forecast">
              <?php if (!$hourlyError && $hourly): $first = true; foreach ($hourly as $h): $isNow = $first; $first = false; ?>
                <div class="va-weather__hour<?= $isNow ? ' va-weather__hour--now' : '' ?>" role="listitem">
                  <span class="va-weather__hour-label"><?= $isNow ? 'Now' : date('g A', strtotime($h['time'])) ?></span>
                  <span class="va-weather__hour-temp"><?= $h['temp'] !== null ? (int)round($h['temp']) : '—' ?>°</span>
                  <?= vayuma_weather_icon($h['code'] ?? 0) ?>
                  <?php if ($h['rain_prob'] !== null): ?><span class="va-weather__hour-rain"><?= (int)$h['rain_prob'] ?>%</span><?php endif; ?>
                  <?php if ($h['rain_mm'] !== null && $h['rain_mm'] > 0): ?><span class="va-weather__hour-precip"><?= (string)round($h['rain_mm'], 1) ?> mm</span><?php endif; ?>
                </div>
              <?php endforeach; ?>
              <?php else: ?>
                <div class="va-weather__hour" style="opacity:.5;"><span class="va-weather__hour-label">—</span><span class="va-weather__hour-temp">—°</span><span class="va-weather__hour-rain">—</span></div>
              <?php endif; ?>
            </div>
          </section>

          <section class="va-weather__daily">
            <div class="va-weather__daily-head">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
              <div class="va-weather__daily-title">7-day forecast</div>
            </div>
            <div class="va-weather__daily-list" role="list" aria-label="Seven day forecast">
              <?php foreach ($days as $i => $day): $isToday = $i === 0; ?>
                <div class="va-weather__day<?= $isToday ? ' va-weather__day--today' : '' ?>" role="listitem">
                  <span class="va-weather__day-label"><?= $isToday ? 'Today' : date('D', strtotime($day['date'])) ?></span>
                  <div class="va-weather__day-icon"><?= vayuma_weather_icon(0) ?></div>
                  <span class="va-weather__day-rain"><?= $day['rain_probability'] !== null ? (int)$day['rain_probability'] . '%' : '—' ?></span>
                  <span class="va-weather__day-temps"><span><?= $day['t_max'] !== null ? (int)round($day['t_max']) . '°' : '—' ?></span><span class="lo"><?= $day['t_min'] !== null ? (int)round($day['t_min']) . '°' : '—' ?></span></span>
                  <div class="va-weather__day-range"><div class="va-weather__day-range-bar" style="width:<?= $day['t_max'] !== null && $day['t_min'] !== null ? min(100, max(10, (int)(($day['t_max'] - $day['t_min']) * 12))) : 30 ?>%;"></div></div>
                </div>
              <?php endforeach; ?>
            </div>
          </section>

          <section class="va-weather__bento" aria-label="Weather metrics">
            <?php
            $rainToday = $d0['rain_mm'] ?? null;
            $rainProbToday = $d0['rain_probability'] ?? null;
            $windToday = $current['wind'] ?? (($d0['wind_max'] ?? null));
            $sunrise = $d0['sunrise'] ?? null;
            $sunset = $d0['sunset'] ?? null;
            $et0 = $d0['et0'] ?? null;
            $humidity = $current['humidity'] ?? null;
            $dew = $humidity !== null && $nowTemp !== null ? max(0, $nowTemp - (100 - $humidity) / 5) : null;
            ?>
            <div class="va-weather__widget va-weather__widget--precip">
              <div class="va-weather__widget-head"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 14C19 18.97 15.03 23 10 23S1 18.97 1 14 4.97 5 10 5 19 9.03 19 14z"/><path d="M5 5h1M5 11h1M5 17h1M12 17h1M12 11h1M12 5h1M17 5h1M17 11h1M17 17h1"/></svg>Expected rain today</div>
              <div class="va-weather__widget-value"><?= $rainToday !== null ? (string)round($rainToday, 1) : '—' ?> mm</div>
              <div class="va-weather__widget-sub"><?= $rainProbToday !== null ? (int)$rainProbToday . '% chance of rain' : 'No rain data' ?></div>
              <div class="va-weather__droplets"><div class="va-weather__droplet<?= ($rainToday ?? 0) > 2 ? ' --fill' : '' ?>"></div><div class="va-weather__droplet<?= ($rainToday ?? 0) > 5 ? ' --fill' : '' ?>"></div><div class="va-weather__droplet<?= ($rainToday ?? 0) > 10 ? ' --fill' : '' ?>"></div></div>
            </div>
            <div class="va-weather__widget va-weather__widget--wind">
              <div class="va-weather__widget-head"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M17 12H7M17 18H7M11 16h6M5 12l7-7 7 7"/></svg>Wind</div>
              <div class="va-weather__widget-value"><?= $windToday !== null ? (int)round($windToday) . ' km/h' : '—' ?></div>
              <div class="va-weather__widget-sub">From SE · spraying window <?= ($windToday !== null && $windToday > 15) ? 'poor' : 'good' ?></div>
              <div class="va-weather__wind-arrow">↗</div>
            </div>
            <div class="va-weather__widget va-weather__widget--sun">
              <div class="va-weather__widget-head"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="5"/><path d="M12 1v2M12 21v2M4.22 4.22l1.42 1.42M18.36 18.36l1.42 1.42M1 12h2M21 12h2M4.22 19.78l1.42-1.42M18.36 5.64l1.42-1.42"/></svg>Sun</div>
              <div class="va-weather__sun-arc"></div><div class="va-weather__sun-horizon"></div><div class="va-weather__sun-dot"></div>
              <div class="va-weather__widget-value"><?= $sunrise ? date('g:i A', strtotime($sunrise)) : '—' ?></div>
              <div class="va-weather__sun-times">Sunrise <?= $sunrise ? date('g:i A', strtotime($sunrise)) : '—' ?> · Sunset <?= $sunset ? date('g:i A', strtotime($sunset)) : '—' ?></div>
            </div>
            <div class="va-weather__widget va-weather__widget--et0">
              <div class="va-weather__widget-head"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2a6 6 0 0 0-6 6v1a5 5 0 0 0 5 5h1a6 6 0 0 0 6-6V3a6 6 0 0 0-6-6z"/></svg>Crop water need</div>
              <div class="va-weather__widget-value"><?= $et0 !== null ? (string)round($et0, 1) : '—' ?> mm/day</div>
              <div class="va-weather__et0-label"><?= $et0 !== null ? ($et0 > 5 ? 'High irrigation need' : ($et0 > 3 ? 'Moderate' : 'Low')) : 'No ET₀ data' ?></div>
              <div class="va-weather__et0-rosette"></div>
            </div>
            <div class="va-weather__widget va-weather__widget--soil">
              <div class="va-weather__widget-head"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4M9 11V9M22 4h-3M5 21V15a2 2 0 0 1 2-2h7a2 2 0 0 1 2 2v6"/></svg>Soil temperature</div>
              <div class="va-weather__widget-value">—°C</div>
              <div class="va-weather__gauge"><div class="va-weather__gauge-fill"></div><div class="va-weather__gauge-dot"></div></div>
              <div class="va-weather__soil-label">Germination zone</div>
            </div>
            <div class="va-weather__widget va-weather__widget--humidity">
              <div class="va-weather__widget-head"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2a10 10 0 1 0 10 10A10 10 0 0 0 12 2z"/><path d="M12 12v2M12 16v2"/></svg>Humidity</div>
              <div class="va-weather__widget-value"><?= $humidity !== null ? (int)round($humidity) : '—' ?>%</div>
              <div class="va-weather__dew"><?= $dew !== null ? (int)round($dew) . '° Dew point' : '—' ?></div>
            </div>
          </section>

          <section class="va-weather__charts" aria-label="Weather analytics">
            <div class="va-weather__chart-card"><div class="va-weather__chart-head">Rainfall &amp; probability</div><div class="va-weather__chart-wrap"><canvas id="vaWeatherRain"></canvas></div></div>
            <div class="va-weather__chart-card"><div class="va-weather__chart-head">Temperature &amp; ET₀</div><div class="va-weather__chart-wrap"><canvas id="vaWeatherTemp"></canvas></div></div>
          </section>

          <section class="va-weather__advisories" aria-label="Weather-linked activity checks">
            <?php if (!$weatherAlerts): ?>
              <div class="va-weather__empty" style="padding:var(--va-space-5) var(--va-space-6);text-align:left;">
                <h2 style="font-size:var(--va-font-size-sm);font-weight:700;margin:0 0 var(--va-space-2) 0;">No weather checks flagged</h2>
                <p style="margin:0;font-size:var(--va-font-size-sm);">Checks appear when the forecast crosses a configured threshold that can affect a planned activity.</p>
              </div>
            <?php else: ?>
              <?php foreach ($weatherAlerts as $alert): $matched = array_values(array_filter($sensitiveActivities, static fn($a) => $a['activity_category'] === ($alert['applies_category'] ?? ''))); $sev = in_array(($alert['priority'] ?? ''), ['high','critical'], true) ? 'high' : ((($alert['priority'] ?? '') === 'medium') ? 'med' : 'low'); ?>
                <div class="va-weather__advisory va-weather__advisory--<?= h($sev) ?>">
                  <span class="va-weather__advisory-sev"><?= h(ucfirst($sev)) ?></span>
                  <div class="va-weather__advisory-body">
                    <div class="va-weather__advisory-title"><?= h((string)$alert['title']) ?></div>
                    <p class="va-weather__advisory-msg"><?= h((string)$alert['message']) ?></p>
                    <div class="va-weather__advisory-actions">
                      <?php if ($matched): ?><a class="va-btn va-btn--outline va-btn--sm" href="calendar.php?view=day&date=<?= h((string)$matched[0]['scheduled_date']) ?>&activity=<?= (int)$matched[0]['id'] ?>">Reschedule task</a><?php else: ?><button class="va-btn va-btn--outline va-btn--sm" disabled>No linked task</button><?php endif; ?>
                      <button class="va-btn va-btn--outline va-btn--sm" style="color:var(--text-muted);border-color:rgba(255,255,255,0.25);">Dismiss</button>
                    </div>
                    <?php if ($matched): ?><p class="va-text-xs va-text-muted" style="margin:var(--va-space-2) 0 0 0;">Affected: <?= h(count($matched) === 1 ? (string)$matched[0]['title'] : count($matched) . ' activities') ?></p><?php endif; ?>
                  </div>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </section>

          <p class="va-text-xs va-text-muted" style="margin-top:var(--va-space-4);"><?= h((string)$weather['attribution']) ?>&nbsp;·&nbsp;Retrieved <?= h($fetched) ?>&nbsp;·&nbsp;<?= !empty($weather['licence_note']) ? h((string)$weather['licence_note']) : '' ?></p>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
</main>

<script>
  var vaChartColors = (function () {
    var root = getComputedStyle(document.documentElement);
    var get = function (name, fallback) {
      var v = root.getPropertyValue(name);
      return v !== null ? v.trim() : fallback;
    };
    return {
      textMuted: get('--va-text-muted', '#9CAFA4'),
      textSecondary: get('--va-text-secondary', '#9CAFA4'),
      primary: get('--va-primary', '#10B981'),
      info: get('--accent-info', '#60A5FA'),
      gold: get('--accent-gold', '#F59E0B')
    };
  })();

  function vaChartRgba(hex, alpha) {
    var m = /^#?([a-f\d]{2})([a-f\d]{2})([a-f\d]{2})$/i.exec(hex);
    if (!m) return hex;
    return 'rgba(' + parseInt(m[1], 16) + ', ' + parseInt(m[2], 16) + ', ' + parseInt(m[3], 16) + ', ' + alpha + ')';
  }

  (function () {
    var rainCtx = document.getElementById('vaWeatherRain');
    if (!rainCtx || !window.Chart) return;
    var labels = [], rain = [], prob = [];
    <?php if (!$weatherUnavailable && $days): foreach ($days as $day): ?>
      labels.push('<?= h(date('D', strtotime($day['date']))) ?>');
      rain.push(<?= $day['rain_mm'] !== null ? (float)$day['rain_mm'] : 'null' ?>);
      prob.push(<?= $day['rain_probability'] !== null ? (float)$day['rain_probability'] : 'null' ?>);
    <?php endforeach; endif; ?>
    new Chart(rainCtx.getContext('2d'), {
      type: 'bar',
      data: { labels: labels, datasets: [
        { label: 'Rain (mm)', data: rain, backgroundColor: vaChartRgba(vaChartColors.info, 0.55), borderColor: vaChartColors.info, borderWidth: 1, borderRadius: 4 },
        { label: 'Rain probability (%)', data: prob, type: 'line', borderColor: vaChartColors.primary, borderWidth: 2, pointRadius: 3, fill: false, yAxisID: 'p' }
      ] },
      options: {
        responsive: true, maintainAspectRatio: false,
        plugins: { legend: { labels: { color: vaChartColors.textMuted, font: { family: 'Plus Jakarta Sans' } } } },
        scales: {
          x: { ticks: { color: vaChartColors.textSecondary, font: { family: 'Plus Jakarta Sans', size: 11 } }, grid: { color: 'rgba(255,255,255,0.06)' } },
          y: { beginAtZero: true, ticks: { color: vaChartColors.textSecondary, font: { family: 'Plus Jakarta Sans', size: 11 } }, grid: { color: 'rgba(255,255,255,0.06)' } },
          p: { position: 'right', beginAtZero: true, max: 100, ticks: { color: vaChartColors.primary, font: { family: 'Plus Jakarta Sans', size: 11 } }, grid: { drawOnChartArea: false } }
        },
        animation: { duration: 0 }
      }
    });
  })();

  (function () {
    var tCtx = document.getElementById('vaWeatherTemp');
    if (!tCtx || !window.Chart) return;
    var labels = [], tmax = [], tmin = [], et0 = [];
    <?php if (!$weatherUnavailable && $days): foreach ($days as $day): ?>
      labels.push('<?= h(date('D', strtotime($day['date']))) ?>');
      tmax.push(<?= $day['t_max'] !== null ? (float)$day['t_max'] : 'null' ?>);
      tmin.push(<?= $day['t_min'] !== null ? (float)$day['t_min'] : 'null' ?>);
      et0.push(<?= $day['et0'] !== null ? (float)$day['et0'] : 'null' ?>);
    <?php endforeach; endif; ?>
    new Chart(tCtx.getContext('2d'), {
      type: 'line',
      data: { labels: labels, datasets: [
        { label: 'High', data: tmax, borderColor: vaChartColors.gold, backgroundColor: vaChartRgba(vaChartColors.gold, 0.1), borderWidth: 2, pointRadius: 3, tension: 0.3, fill: false },
        { label: 'Low', data: tmin, borderColor: vaChartColors.primary, backgroundColor: vaChartRgba(vaChartColors.primary, 0.1), borderWidth: 2, pointRadius: 3, tension: 0.3, fill: '-1' },
        { label: 'ET₀ (mm/day)', data: et0, borderColor: vaChartColors.info, borderWidth: 2, borderDash: [4, 4], pointRadius: 0, fill: false, yAxisID: 'e' }
      ] },
      options: {
        responsive: true, maintainAspectRatio: false,
        plugins: { legend: { labels: { color: vaChartColors.textMuted, font: { family: 'Plus Jakarta Sans' } } } },
        scales: {
          x: { ticks: { color: vaChartColors.textSecondary, font: { family: 'Plus Jakarta Sans', size: 11 } }, grid: { color: 'rgba(255,255,255,0.06)' } },
          y: { beginAtZero: false, ticks: { color: vaChartColors.textSecondary, font: { family: 'Plus Jakarta Sans', size: 11 } }, grid: { color: 'rgba(255,255,255,0.06)' } },
          e: { position: 'right', ticks: { color: vaChartColors.primary, font: { family: 'Plus Jakarta Sans', size: 11 } }, grid: { drawOnChartArea: false } }
        },
        animation: { duration: 0 }
      }
    });
  })();
</script>

<script>
  // Location search via Mukoko (free, no API key, CORS-enabled).
  (function () {
    var input = document.getElementById('w-search');
    var btn = document.getElementById('w-search-btn');
    var results = document.getElementById('w-search-results');
    if (!input || !btn || !results) return;

    function escapeHtml(text) {
      var div = document.createElement('div');
      div.textContent = text;
      return div.innerHTML;
    }

    function render(resultsData) {
      results.innerHTML = '';
      if (!resultsData || resultsData.length === 0) {
        results.style.display = 'none';
        return;
      }
      resultsData.slice(0, 8).forEach(function (item) {
        var name = item.name || item.label || 'Unknown place';
        var county = item.county || item.province || '';
        var country = item.country || item.country_code || '';
        var lat = item.lat != null ? item.lat : (item.latitude != null ? item.latitude : null);
        var lon = item.lon != null ? item.lon : (item.longitude != null ? item.longitude : null);
        if (lat == null || lon == null) return;
        var link = document.createElement('a');
        link.href = 'weather.php?lat=' + encodeURIComponent(lat) + '&lon=' + encodeURIComponent(lon) + '&label=' + encodeURIComponent(name);
        link.className = 'va-weather__search-result';
        link.innerHTML =
          '<span><strong>' + escapeHtml(name) + '</strong>' +
          (county ? ' <span class="county">· ' + escapeHtml(county) + '</span>' : '') +
          (country ? ' <span class="county">· ' + escapeHtml(country.toUpperCase()) + '</span>' : '') +
          '</span>' +
          '<span class="coords">' + lat.toFixed(4) + ', ' + lon.toFixed(4) + '</span>';
        results.appendChild(link);
      });
      results.style.display = 'block';
    }

    btn.addEventListener('click', function () {
      var q = input.value.trim();
      if (q.length < 2) {
        results.style.display = 'none';
        return;
      }
      btn.disabled = true;
      btn.textContent = 'Searching…';
      fetch('https://weather-api.mukoko.com/v1/search?' + new URLSearchParams({ q: q }), {
        headers: { Accept: 'application/json' },
      })
        .then(function (resp) { return resp.json(); })
        .then(function (data) { render(data); })
        .catch(function () { results.style.display = 'none'; })
        .finally(function () {
          btn.disabled = false;
          btn.textContent = 'Search';
        });
    });

    input.addEventListener('keypress', function (e) {
      if (e.key === 'Enter') btn.click();
    });
  })();
</script>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
