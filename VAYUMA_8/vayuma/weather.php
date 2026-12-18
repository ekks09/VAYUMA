<?php
declare(strict_types=1);

/**
 * VAYUMA — Agronomic Weather Intelligence Dashboard (`weather.php`).
 *
 * Modules:
 *   A. Atmospheric Hero with Farm Location Selector pill `[Farm Name · County v]`,
 *      condition label, oversized 4.5rem tabular temperature + dimensional SVG glyph,
 *      `Feels like · High · Low`, and micro-status strip (`Humidity %`, `Wind & compass`,
 *      `Updated X mins ago` + manual Refresh).
 *   B. AI Agronomic Weather Briefing Card (20px radius, deterministic 2-sentence
 *      crop-aware summary + expandable guidance drawer).
 *   C. 24-Hour Horizontally Scrollable Forecast Strip (`Now` highlighted in `#A3E635`
 *      pill) + Interactive Precipitation / Radar Timeline Bar (`Play/Pause`).
 *   D. 7-Day Forecast Card with dynamic thermal range bar.
 *   E. 6 Pixel-Style Bento Metric Widgets (2-col mobile, 3-col desktop) with custom
 *      silhouettes & motifs: Precipitation, Wind, Sunrise/Sunset Solar Arc, ET₀ Rosette,
 *      Soil & Surface Gauge, and Humidity & Dew Point.
 *   F. Chart.js Agronomic Analytics (Rainfall mm bar + % line; 2m Temp + Apparent + ET₀).
 *   G. Actionable Weather-Linked Activity Advisories (`Reschedule Task` / `Dismiss`).
 *
 * Grounding contract: Never renders mock or fabricated weather numbers. If live Open-Meteo
 * fetch fails and no cache exists in `farm_weather_cache`, displays an explicit retry state.
 */

session_start();
header('Cache-Control: private, no-store, max-age=0');
header('Cache-Control: private, no-store');

require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/subscription_banner.php';
require_once __DIR__ . '/app/Repositories/WeatherRepository.php';
require_once __DIR__ . '/app/Services/WeatherService.php';
require_once __DIR__ . '/includes/weather_classifier.php';

use Vayuma\Repositories\WeatherRepository;
use Vayuma\Services\WeatherService;

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}
if (($_SESSION['role'] ?? '') !== 'farmer') {
    header('Location: dashboard.php');
    exit;
}

if (!function_exists('h')) {
    function h(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

require_once __DIR__ . '/includes/weather_anim.php';

/**
 * Compute solar progress ratio (0..1) along the horizon arc in the farm's timezone.
 */
function vayuma_wx_solar_progress(?string $sunrise, ?string $sunset, string $timezone): float
{
    if ($sunrise === null || $sunset === null || $sunrise === '' || $sunset === '') {
        return 0.5;
    }
    try {
        $tz = new DateTimeZone($timezone !== '' ? $timezone : 'Africa/Nairobi');
        $now = (new DateTimeImmutable('now', $tz))->getTimestamp();
        $riseTs = (new DateTimeImmutable($sunrise, $tz))->getTimestamp();
        $setTs = (new DateTimeImmutable($sunset, $tz))->getTimestamp();
        if ($setTs <= $riseTs) {
            return 0.5;
        }
        return max(0.0, min(1.0, ($now - $riseTs) / ($setTs - $riseTs)));
    } catch (Throwable $e) {
        return 0.5;
    }
}

$userId = (int)$_SESSION['user_id'];
$pageTitle = 'Weather Intelligence';
$simpleShellOnly = true;
$showSidebarMenu = true;
$dashboardShell = true;
$showNav = false;
$mobileNav = true;
$bootSkeleton = 'farmer';
$activePage = 'weather.php';

$weatherRepo = new WeatherRepository($conn);
$weatherService = new WeatherService($conn, $weatherRepo);

$ownedFarms = $weatherRepo->getOwnedFarms($userId);
$requestedFarmId = isset($_GET['farm']) ? (int)$_GET['farm'] : (isset($_GET['farm_id']) ? (int)$_GET['farm_id'] : 0);
$forceRefresh = isset($_GET['refresh']) && $_GET['refresh'] === '1';

$manualLat = isset($_GET['lat']) && is_numeric($_GET['lat']) ? (float)$_GET['lat'] : null;
$manualLon = isset($_GET['lon']) && is_numeric($_GET['lon']) ? (float)$_GET['lon'] : null;
$manualLabel = trim((string)($_GET['label'] ?? ''));

$selectedFarmId = 0;
if ($requestedFarmId > 0) {
    foreach ($ownedFarms as $f) {
        if ((int)$f['id'] === $requestedFarmId) {
            $selectedFarmId = $requestedFarmId;
            break;
        }
    }
} else {
    $preferredFarmId = (int)($_SESSION['active_farm_id'] ?? $_SESSION['fw_farm_id'] ?? 0);
    if ($preferredFarmId < 1) {
        try {
            $activeStmt = $conn->prepare('SELECT active_farm_id FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1');
            if ($activeStmt) { $activeStmt->bind_param('i', $userId); $activeStmt->execute(); $preferredFarmId = (int)(($activeStmt->get_result()->fetch_assoc() ?: [])['active_farm_id'] ?? 0); $activeStmt->close(); }
        } catch (Throwable $activeFarmError) { $preferredFarmId = 0; }
    }
    if ($preferredFarmId < 1) {
        try {
            $primaryStmt = $conn->prepare('SELECT primary_farm_id FROM farmer_intelligence_profiles WHERE user_id=? LIMIT 1');
            if ($primaryStmt) { $primaryStmt->bind_param('i', $userId); $primaryStmt->execute(); $preferredFarmId = (int)(($primaryStmt->get_result()->fetch_assoc() ?: [])['primary_farm_id'] ?? 0); $primaryStmt->close(); }
        } catch (Throwable $primaryFarmError) { $preferredFarmId = 0; }
    }
    foreach ($ownedFarms as $f) if ((int)$f['id'] === $preferredFarmId) { $selectedFarmId = $preferredFarmId; break; }
}
if ($selectedFarmId === 0 && $requestedFarmId === 0 && $ownedFarms !== []) $selectedFarmId = (int)$ownedFarms[0]['id'];
if ($selectedFarmId > 0) { $_SESSION['active_farm_id'] = $selectedFarmId; $_SESSION['fw_farm_id'] = $selectedFarmId; }

$bundle = null;
$accessError = null;

if ($manualLat !== null && $manualLon !== null && $manualLat >= -90.0 && $manualLat <= 90.0 && $manualLon >= -180.0 && $manualLon <= 180.0) {
    $bundle = $weatherService->getWeatherForCoordinates($manualLat, $manualLon, $manualLabel);
} elseif ($requestedFarmId > 0 && $selectedFarmId === 0) {
    // Explicit ownership guard when farmer requests an unowned farm ID
    http_response_code(403);
    $accessError = 'That farm does not belong to your account.';
} elseif ($selectedFarmId > 0) {
    if ($forceRefresh) {
        $weatherService->getWeatherForFarm($selectedFarmId, $userId, true);
        header('Location: weather.php?farm=' . $selectedFarmId);
        exit;
    }
    $bundle = $weatherService->getWeatherForFarm($selectedFarmId, $userId, false);
}

$csrfToken = (string)($_SESSION['vayuma_csrf_token'] ?? '');

require_once __DIR__ . '/includes/ui_simple.php';
?>
<link rel="stylesheet" href="assets/css/components-weather.css?v=weather-5">
<link rel="stylesheet" href="assets/css/weather-ground-observations.css?v=1">
<script src="assets/vendor/lucide.min.js?v=0.469" defer></script>
<script src="assets/vendor/chart.umd.min.js?v=4.4.8" defer></script>
<script src="assets/js/vayuma-offline-store.js?v=1" defer></script>
<script src="assets/js/weather-intelligence.js?v=2" defer></script>

<main class="va-page-main" id="va-main-content" style="background: var(--wx-canvas);">
  <div class="va-container va-simple-dashboard-grid">
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>

    <div class="va-main--content" style="min-width:0;">
      <?= render_subscription_banner($conn, $userId) ?>

      <?php /* No in-content subnav: the sidebar + mobile dock already link every workspace section. */ ?>

      <div
        class="va-weather-suite"
        id="wxDashboardRoot"
        data-user-id="<?= $userId ?>"
        data-farm-id="<?= $selectedFarmId ?>"
        data-csrf="<?= h($csrfToken) ?>"
        data-is-stale="<?= !empty($bundle['is_stale']) ? '1' : '0' ?>"
      >
        <?php if ($accessError !== null): ?>
          <section class="wx-empty-state" role="alert">
            <i data-lucide="shield-alert" aria-hidden="true"></i>
            <h2>Farm access denied</h2>
            <p><?= h($accessError) ?></p>
            <a href="weather.php" class="wx-refresh-btn" style="margin:0;text-decoration:none;">Return to your farm weather</a>
          </section>
        <?php elseif ($ownedFarms === [] && $manualLat === null): ?>
          <section class="wx-empty-state">
            <i data-lucide="sprout" aria-hidden="true"></i>
            <h2>Register a farm to unlock Weather Intelligence</h2>
            <p>Add your farm plot with GPS coordinates or a Kenyan county so VAYUMA can compute ET₀ crop water demand, spray windows, and 7-day forecasts.</p>
            <a href="my_farms.php" class="wx-refresh-btn" style="margin:0;text-decoration:none;">Set up your farm</a>
          </section>
        <?php else: ?>
          <!-- Offline / Stale Cache Banner -->
          <div
            class="wx-sync-banner"
            id="wxOfflineBanner"
            role="status"
            <?= empty($bundle['is_stale']) ? 'hidden' : '' ?>
          >
            <div>
              <span class="wx-sync-banner__dot" aria-hidden="true"></span>
              <span id="wxOfflineBannerText">
                <?php if (!empty($bundle['is_stale'])): ?>
                  <?php
                    $wxCachedAt = null;
                    try {
                        $wxCachedDate = new DateTimeImmutable((string)($bundle['fetched_at'] ?? ''), new DateTimeZone('UTC'));
                        $wxCachedAt = $wxCachedDate->setTimezone(new DateTimeZone('Africa/Nairobi'))->format('d M Y, H:i');
                    } catch (Throwable $e) { /* timestamp is unavailable; do not invent one */ }
                    $wxIsSwahili = strtolower((string)($GLOBALS['current_language'] ?? 'en')) === 'sw';
                  ?>
                  <?php if ($wxCachedAt !== null): ?>
                    <?= $wxIsSwahili ? 'Tunaonyesha utabiri uliohifadhiwa wa mwisho, uliosasishwa' : 'Showing your last saved forecast, updated' ?> <?= h($wxCachedAt) ?> EAT.
                  <?php else: ?>
                    <?= $wxIsSwahili ? 'Tunaonyesha utabiri uliohifadhiwa wa mwisho; muda wa sasisho haupatikani.' : 'Showing your last saved forecast; its update time is unavailable.' ?>
                  <?php endif; ?>
                <?php else: ?>
                  <?= strtolower((string)($GLOBALS['current_language'] ?? 'en')) === 'sw' ? 'Huna mtandao. Tunaonyesha utabiri wako uliohifadhiwa.' : 'You’re offline. Showing your last saved forecast.' ?>
                <?php endif; ?>
              </span>
            </div>
            <?php if ($selectedFarmId > 0): ?>
              <a href="weather.php?farm=<?= $selectedFarmId ?>&amp;refresh=1" class="wx-back-pill" data-wx-refresh><?= strtolower((string)($GLOBALS['current_language'] ?? 'en')) === 'sw' ? 'Sasisha utabiri' : 'Refresh forecast' ?></a>
            <?php endif; ?>
          </div>

          <?php if ($bundle === null || empty($bundle['ok'])): ?>
            <!-- Explicit Honest Unavailable / Missing Coordinates State (Zero Mock Numbers) -->
            <section class="wx-empty-state" role="status">
              <i data-lucide="cloud-off" aria-hidden="true"></i>
              <?php $wxPageSw = strtolower((string)($GLOBALS['current_language'] ?? 'en')) === 'sw'; ?>
              <h2><?= ($bundle['code'] ?? '') === 'missing_coordinates'
                    ? ($wxPageSw ? 'Hifadhi eneo la shamba lako ili kupata utabiri' : 'Add your farm location to get a forecast')
                    : ($wxPageSw ? 'Utabiri wa hali ya hewa haupatikani kwa sasa' : 'Weather information is unavailable right now') ?></h2>
              <p><?= ($bundle['code'] ?? '') === 'missing_coordinates'
                    ? ($wxPageSw ? 'Weka eneo la shamba ili kuona hali ya hewa ya eneo lako.' : 'Add a location for your farm to see local weather information.')
                    : ($wxPageSw ? 'Hakuna utabiri uliohifadhiwa kwa sasa. Jaribu tena baadaye.' : 'No saved forecast is available right now. Please try again later.') ?></p>
              <div style="display:flex;gap:10px;flex-wrap:wrap;justify-content:center;margin-top:6px;">
                <?php if (($bundle['code'] ?? '') === 'missing_coordinates' && $selectedFarmId > 0): ?>
                  <a href="farm_edit.php?id=<?= $selectedFarmId ?>" class="wx-refresh-btn" style="margin:0;text-decoration:none;">Set Farm Coordinates</a>
                <?php elseif ($selectedFarmId > 0): ?>
                  <a href="weather.php?farm=<?= $selectedFarmId ?>&amp;refresh=1" class="wx-refresh-btn" style="margin:0;text-decoration:none;" data-wx-refresh>Retry Forecast</a>
                <?php endif; ?>
                <a href="calendar.php" class="wx-back-pill">Open Smart Calendar</a>
              </div>
            </section>
          <?php else: ?>
            <?php
            $cur = $bundle['current'] ?? [];
            $hourly24 = $bundle['hourly_24h'] ?? [];
            $daily7 = $bundle['daily_7d'] ?? [];
            $briefing = $bundle['briefing'] ?? [];
            $advisories = $bundle['advisories'] ?? [];
            $farmMeta = $bundle['farm'] ?? [];
            $tz = (string)($bundle['timezone'] ?? 'Africa/Nairobi');

            $tempNow = isset($cur['temp_c']) && is_numeric($cur['temp_c']) ? (int)round((float)$cur['temp_c']) : null;
            $feelsLike = isset($cur['feels_like_c']) && is_numeric($cur['feels_like_c']) ? (int)round((float)$cur['feels_like_c']) : $tempNow;
            $highToday = isset($cur['high_c']) && is_numeric($cur['high_c']) ? (int)round((float)$cur['high_c']) : null;
            $lowToday = isset($cur['low_c']) && is_numeric($cur['low_c']) ? (int)round((float)$cur['low_c']) : null;
            $wmoNow = is_numeric($cur['weather_code'] ?? null) ? (int)$cur['weather_code'] : 0;
            $currentPrecipRaw = $cur['precipitation_mm'] ?? $cur['rain_mm'] ?? null;
            $currentPrecipMm = is_numeric($currentPrecipRaw) ? (float)$currentPrecipRaw : null;
            $groundVerified = !empty($cur['is_ground_verified']);
            $groundRainObserved = array_key_exists('ground_rain_observed', $cur) ? (bool)$cur['ground_rain_observed'] : null;
            $currentCondition = vayuma_classify_weather(
                $wmoNow, $currentPrecipMm,
                is_numeric($cur['rain_prob_pct'] ?? null) ? (int)$cur['rain_prob_pct'] : 0,
                isset($cur['wind_kmh']) && is_numeric($cur['wind_kmh']) ? (float)$cur['wind_kmh'] : null,
                isset($cur['wind_gusts_kmh']) && is_numeric($cur['wind_gusts_kmh']) ? (float)$cur['wind_gusts_kmh'] : null,
                isset($cur['soil_temp_0cm_c']) && is_numeric($cur['soil_temp_0cm_c']) ? (float)$cur['soil_temp_0cm_c'] : null,
                $groundVerified, $groundRainObserved
            );
            $condNow = (string)$currentCondition['label'];
            if (function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw()) {
                $condNow = vayuma_classify_weather_sw($condNow);
            }
            $humNow = isset($cur['humidity_pct']) && is_numeric($cur['humidity_pct']) ? (int)round((float)$cur['humidity_pct']) : null;
            $dewNow = isset($cur['dew_point_c']) && is_numeric($cur['dew_point_c']) ? round((float)$cur['dew_point_c'], 1) : null;
            $windNow = isset($cur['wind_kmh']) && is_numeric($cur['wind_kmh']) ? (int)round((float)$cur['wind_kmh']) : null;
            $windGusts = isset($cur['wind_gusts_kmh']) && is_numeric($cur['wind_gusts_kmh']) ? (int)round((float)$cur['wind_gusts_kmh']) : null;
            $windDeg = isset($cur['wind_dir_deg']) && is_numeric($cur['wind_dir_deg']) ? (int)$cur['wind_dir_deg'] : 0;
            $windCompass = (string)($cur['wind_compass'] ?? '—');
            $minsAgo = (int)($bundle['minutes_ago'] ?? 0);

            $d0 = $daily7[0] ?? [];
            $rainTodayMm = isset($d0['rain_mm']) && is_numeric($d0['rain_mm']) ? round((float)$d0['rain_mm'], 1) : null;
            $rainTodayProb = isset($d0['rain_prob_pct']) && is_numeric($d0['rain_prob_pct']) ? (int)round((float)$d0['rain_prob_pct']) : null;
            $et0Today = isset($d0['et0_mm']) && is_numeric($d0['et0_mm']) ? round((float)$d0['et0_mm'], 1) : null;
            $soilTemp = isset($cur['soil_temp_0cm_c']) && is_numeric($cur['soil_temp_0cm_c']) ? round((float)$cur['soil_temp_0cm_c'], 1) : null;
            $soilMoist = isset($cur['soil_moisture_m3']) && is_numeric($cur['soil_moisture_m3']) ? round((float)$cur['soil_moisture_m3'], 2) : null;
            $sunriseStr = isset($cur['sunrise']) ? (string)$cur['sunrise'] : null;
            $sunsetStr = isset($cur['sunset']) ? (string)$cur['sunset'] : null;
            $solarProgress = vayuma_wx_solar_progress($sunriseStr, $sunsetStr, $tz);

            // Compute weekly global min/max for dynamic 7-day thermal range bar
            $weekMin = 999.0;
            $weekMax = -999.0;
            foreach ($daily7 as $dItem) {
                if (is_numeric($dItem['temp_min_c'] ?? null)) {
                    $weekMin = min($weekMin, (float)$dItem['temp_min_c']);
                }
                if (is_numeric($dItem['temp_max_c'] ?? null)) {
                    $weekMax = max($weekMax, (float)$dItem['temp_max_c']);
                }
            }
            $weekSpan = max(1.0, $weekMax - $weekMin);
            ?>

            <script type="application/json" id="wxInitialBundle"><?= json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>

            <!-- ==================== MODULE A: ATMOSPHERIC HERO ==================== -->
            <section class="wx-hero" aria-label="Current farm weather">
              <div class="wx-hero__topbar">
                <a href="farmer_dashboard.php" class="wx-back-pill">
                  <i data-lucide="arrow-left" width="15" height="15" aria-hidden="true"></i>
                  <span>Dashboard</span>
                </a>

                <?php if ($ownedFarms !== []): ?>
                  <form method="get" action="weather.php" class="wx-farm-pill-wrap" aria-label="Select farm location">
                    <span class="wx-farm-pill__pin" aria-hidden="true">
                      <i data-lucide="map-pin" width="15" height="15"></i>
                    </span>
                    <label class="sr-only" for="wxFarmSelect">Active farm</label>
                    <select id="wxFarmSelect" name="farm" class="wx-farm-pill" onchange="this.form.submit()">
                      <?php foreach ($ownedFarms as $fRow): ?>
                        <?php
                        $fId = (int)$fRow['id'];
                        $fCounty = trim((string)($fRow['county_name'] ?? ''));
                        $pillText = (string)$fRow['farm_name'] . ($fCounty !== '' ? ' · ' . $fCounty : '');
                        ?>
                        <option value="<?= $fId ?>" <?= ($manualLat === null && $selectedFarmId === $fId) ? 'selected' : '' ?>>
                          <?= h($pillText) ?>
                        </option>
                      <?php endforeach; ?>
                    </select>
                    <span class="wx-farm-pill__chev" aria-hidden="true">
                      <i data-lucide="chevron-down" width="15" height="15"></i>
                    </span>
                  </form>
                <?php endif; ?>
              </div>

              <div class="wx-hero__main">
                <div>
                  <div class="wx-hero__condition">
                    <span><?= h($condNow) ?></span>
                    <span class="wx-precision-tag">
                      <?= !empty($farmMeta['approximate']) ? 'County centroid' : (($farmMeta['mode'] ?? '') === 'manual' ? h((string)$farmMeta['name']) : 'Exact farm GPS') ?>
                    </span>
                  </div>

                  <div class="wx-hero__temp-row" data-wx-open-week role="button" tabindex="0" aria-expanded="false" aria-controls="wxWeekPanel" title="Open the full week forecast">
                    <div class="wx-hero__temp"><?= $tempNow !== null ? $tempNow : '—' ?><span class="wx-hero__temp-unit">°C</span></div>
                    <div class="wx-hero__glyph">
                      <?= vayuma_wx_dimensional_glyph($wmoNow, false, ($solarProgress <= 0.03 || $solarProgress >= 0.97), $windNow !== null ? (float)$windNow : null) ?>
                    </div>
                  </div>

                  <div class="wx-hero__sub">
                    Feels like <?= $feelsLike !== null ? $feelsLike . '°C' : '—' ?>
                    &nbsp;·&nbsp; High <?= $highToday !== null ? $highToday . '°C' : '—' ?>
                    &nbsp;·&nbsp; Low <?= $lowToday !== null ? $lowToday . '°C' : '—' ?>
                  </div>

                  <div class="wx-hero__cal-row">
                    <a class="wx-cal-cta" href="calendar.php?focus=weather">
                      <i data-lucide="calendar-plus" width="16" height="16" aria-hidden="true"></i>
                      <span>Plan with Smart Calendar</span>
                    </a>
                    <a class="wx-day-add" href="calendar.php?wx_date=<?= h(date('Y-m-d')) ?>&wx_title=<?= h('Farm plan — ' . $condNow) ?>&wx_cat=scouting&wx_reminder=60">
                      <i data-lucide="plus" width="13" height="13" aria-hidden="true"></i>
                      <span>Add today to calendar</span>
                    </a>
                  </div>

                  <div class="wx-hero-hours" aria-label="Today hour by hour">
                    <div class="wx-hero-hours__head">
                      <span class="wx-hero-hours__title">Today, hour by hour</span>
                      <div class="wx-hero-seg" role="group" aria-label="Forecast view">
                        <button type="button" class="wx-hero-seg__btn is-active" data-wx-view="hourly">Hourly</button>
                        <button type="button" class="wx-hero-seg__btn" data-wx-open-week aria-expanded="false" aria-controls="wxWeekPanel">Full week</button>
                      </div>
                    </div>
                    <div class="wx-hero-hours__track" role="list">
                      <?php foreach (array_slice($hourly24, 0, 10) as $hSlot): ?>
                        <?php
                          $hLabel = !empty($hSlot['is_now']) ? 'Now' : date('g A', strtotime((string)$hSlot['time']));
                          $hTemp = isset($hSlot['temp_c']) && is_numeric($hSlot['temp_c']) ? (int)round((float)$hSlot['temp_c']) : null;
                          $hPop = isset($hSlot['rain_prob_pct']) && is_numeric($hSlot['rain_prob_pct']) ? (int)round((float)$hSlot['rain_prob_pct']) : null;
                        ?>
                        <div class="wx-hero-hour<?= !empty($hSlot['is_now']) ? ' is-now' : '' ?>" role="listitem">
                          <span class="wx-hero-hour__t"><?= h($hLabel) ?></span>
                          <?= vayuma_wx_dimensional_glyph((int)($hSlot['weather_code'] ?? 0), true) ?>
                          <span class="wx-hero-hour__temp"><?= $hTemp !== null ? $hTemp . '°C' : '—' ?></span>
                          <span class="wx-hero-hour__pop"><?= $hPop !== null ? $hPop . '%' : '' ?></span>
                        </div>
                      <?php endforeach; ?>
                    </div>
                    <p class="wx-hero-hours__hint">Tap the temperature or “Full week” to open the 7-day forecast below.</p>
                  </div>
                </div>

                <?php if (!empty($bundle['crops'])): ?>
                  <div class="wx-hero__crops" aria-label="Monitored farm crops">
                    <?php foreach (array_slice($bundle['crops'], 0, 4) as $cBadge): ?>
                      <span class="wx-crop-tag">
                        <i data-lucide="sprout" width="13" height="13" aria-hidden="true"></i>
                        <?= h((string)$cBadge['name']) ?>
                      </span>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </div>

              <div class="wx-hero__strip">
                <span class="wx-strip-item">
                  <i data-lucide="droplets" width="15" height="15" aria-hidden="true"></i>
                  Humidity <?= $humNow !== null ? $humNow . '%' : '—' ?>
                </span>
                <span class="wx-strip-item">
                  <i data-lucide="wind" width="15" height="15" aria-hidden="true"></i>
                  Wind <?= $windNow !== null ? $windNow . ' km/h ' . h($windCompass) : '—' ?>
                </span>
                <span class="wx-strip-item">
                  <i data-lucide="clock" width="15" height="15" aria-hidden="true"></i>
                  Updated <?= $minsAgo === 0 ? 'just now' : $minsAgo . ' min' . ($minsAgo === 1 ? '' : 's') . ' ago' ?>
                </span>
                <?php if ($selectedFarmId > 0): ?>
                  <button type="button" class="wx-refresh-btn" data-wx-refresh aria-label="Refresh weather">
                    <i data-lucide="refresh-cw" width="14" height="14" aria-hidden="true"></i>
                    <span>Refresh</span>
                  </button>
                <?php endif; ?>
              </div>
              <?php if ($selectedFarmId > 0 && $manualLat === null): ?>
                <?php $latestGroundObservation = $bundle['ground_observation'] ?? null; ?>
                <section class="wx-ground-report" data-wx-ground-report aria-label="Report what you observe at this farm">
                  <div class="wx-ground-report__copy">
                    <strong>What is happening at your farm right now?</strong>
                    <span data-wx-ground-status role="status">
                      <?= is_array($latestGroundObservation)
                          ? 'Latest farmer observation: ' . (!empty($latestGroundObservation['rain_observed']) ? 'rain observed' : 'no rain observed') . ' at ' . h((string)$latestGroundObservation['reported_at']) . ' UTC.'
                          : 'No recent ground observation. Your report is used for two hours and kept separate from the forecast.' ?>
                    </span>
                  </div>
                  <div class="wx-ground-report__actions">
                    <button type="button" data-wx-rain-observed="1">It is raining here</button>
                    <button type="button" data-wx-rain-observed="0">No rain here</button>
                  </div>
                </section>
              <?php endif; ?>
            </section>

            <!-- Optional quick town lookup bar -->
            <div class="wx-place-bar" role="search" aria-label="Check another Kenyan town or market">
              <i data-lucide="search" width="16" height="16" style="color:var(--wx-text-sub);" aria-hidden="true"></i>
              <label class="sr-only" for="wxPlaceSearchInput">Check another town or market</label>
              <input
                type="search"
                id="wxPlaceSearchInput"
                class="wx-place-bar__input"
                placeholder="Inspect another market town or ward (e.g. Nakuru, Eldoret, Meru)…"
                autocomplete="off"
              >
              <button type="button" id="wxPlaceSearchBtn" class="wx-back-pill">Check place</button>
              <?php if ($manualLat !== null && $selectedFarmId > 0): ?>
                <a href="weather.php?farm=<?= $selectedFarmId ?>" class="wx-back-pill">Back to saved farm</a>
              <?php endif; ?>
              <div id="wxPlaceSearchResults" class="wx-place-results" hidden></div>
              <p id="wxPlaceSearchStatus" class="wx-place-search-status" role="status" aria-live="polite" hidden></p>
            </div>

            <!-- ==================== MODULE B: AI AGRONOMIC WEATHER BRIEFING ==================== -->
            <section class="wx-briefing" aria-labelledby="wxBriefingTitle">
              <div class="wx-briefing__top">
                <div class="wx-briefing__spark" aria-hidden="true">
                  <i data-lucide="sparkles" width="19" height="19"></i>
                </div>
                <div class="wx-briefing__content">
                  <div class="wx-briefing__eyebrow" id="wxBriefingTitle">
                    <span>Agronomic Weather Briefing</span>
                    <?php if (!empty($briefing['headline'])): ?>
                      <span>· <?= h((string)$briefing['headline']) ?></span>
                    <?php endif; ?>
                  </div>
                  <p class="wx-briefing__summary"><?= h((string)($briefing['summary'] ?? '')) ?></p>
                </div>
                <button
                  type="button"
                  class="wx-briefing__chev-btn"
                  id="wxBriefingToggle"
                  aria-expanded="false"
                  aria-controls="wxBriefingDrawer"
                  aria-label="Toggle detailed agronomic thresholds"
                >
                  <i data-lucide="chevron-down" width="18" height="18" aria-hidden="true"></i>
                </button>
              </div>
              <div class="wx-briefing__drawer" id="wxBriefingDrawer" hidden>
                <?php foreach (($briefing['details'] ?? []) as $detailLine): ?>
                  <div class="wx-briefing__bullet"><?= h((string)$detailLine) ?></div>
                <?php endforeach; ?>
              </div>
            </section>

            <!-- ==================== MODULE B2: SOIL INTELLIGENCE + PRACTICE OF THE DAY ==================== -->
            <?php
              require_once __DIR__ . '/lib/farm_soil_intelligence.php';
              $soilInsights = vayuma_soil_intel(
                  isset($cur['soil_temp_0cm_c']) && is_numeric($cur['soil_temp_0cm_c']) ? (float)$cur['soil_temp_0cm_c'] : null,
                  isset($cur['soil_moisture_m3']) && is_numeric($cur['soil_moisture_m3']) ? (float)$cur['soil_moisture_m3'] : null,
                  $daily7
              );
              $soilLabRows = [];
              try {
                  $labStmt = $conn->prepare('SELECT sample_date, location, depth_cm, laboratory, method, results_json FROM soil_test_records WHERE user_id = ? ORDER BY sample_date DESC, id DESC LIMIT 1');
                  if ($labStmt) {
                      $labUid = (int)($_SESSION['user_id'] ?? 0);
                      $labStmt->bind_param('i', $labUid);
                      $labStmt->execute();
                      $labRow = $labStmt->get_result()->fetch_assoc();
                      $labStmt->close();
                      if ($labRow) {
                          $labRow['results'] = json_decode((string)$labRow['results_json'], true);
                          unset($labRow['results_json']);
                          $soilLabRows = vayuma_soil_lab_intel($labRow);
                      }
                  }
              } catch (Throwable $soilLabError) { $soilLabRows = []; }
              $practiceRow = vayuma_practice_of_day($conn, [
                  'crop' => trim((string)($bundle['crops'][0]['name'] ?? '')),
              ]);
            ?>
            <section class="wx-card wx-soil-intel" aria-labelledby="wxSoilIntelTitle">
              <div class="wx-card__head">
                <div class="wx-card__label" id="wxSoilIntelTitle">
                  <i data-lucide="sprout" width="15" height="15" aria-hidden="true"></i>
                  <span>Soil intelligence &amp; practice of the day</span>
                </div>
                <a class="wx-day-add" href="intelligence.php">
                  <span>Open Intelligence</span>
                  <i data-lucide="arrow-right" width="12" height="12" aria-hidden="true"></i>
                </a>
              </div>
              <?php foreach (array_merge($soilInsights, $soilLabRows) as $soilItem): ?>
                <div class="wx-soil-row wx-soil-row--<?= h($soilItem['level']) ?>">
                  <span class="wx-soil-dot" aria-hidden="true"></span>
                  <div>
                    <strong><?= h($soilItem['title']) ?></strong>
                    <p><?= h($soilItem['detail']) ?></p>
                    <?php if (!empty($soilItem['kb'])): ?>
                      <a class="wx-day-add" href="intelligence.php?kq=<?= h($soilItem['kb']) ?>"><span>Guidance</span></a>
                    <?php endif; ?>
                  </div>
                </div>
              <?php endforeach; ?>
              <?php if ($practiceRow): ?>
                <div class="wx-practice">
                  <div class="wx-practice__eyebrow">Practice of the day</div>
                  <strong><?= h((string)$practiceRow['title']) ?></strong>
                  <p><?= h(mb_substr((string)$practiceRow['content'], 0, 260)) ?>…</p>
                  <?php if (!empty($practiceRow['recommendation'])): ?>
                    <p class="wx-practice__rec"><?= h(mb_substr((string)$practiceRow['recommendation'], 0, 200)) ?></p>
                  <?php endif; ?>
                  <div class="wx-practice__src">
                    <?= h((string)$practiceRow['source_institution']) ?> · <?= h(vayuma_knowledge_status_label((string)$practiceRow['verification_status'])) ?>
                    <?php if (!empty($practiceRow['source_url'])): ?>
                      · <a href="<?= h((string)$practiceRow['source_url']) ?>" rel="noopener" target="_blank">source</a>
                    <?php endif; ?>
                    · <a href="intelligence.php?kq=<?= h((string)$practiceRow['slug']) ?>">read in Intelligence</a>
                  </div>
                </div>
              <?php endif; ?>
            </section>

            <!-- ==================== MODULES C & D: 24H STRIP + 7-DAY FORECAST ==================== -->
            <div class="wx-forecast-split">
              <!-- Module C: 24-Hour Scrollable Strip + Interactive Precipitation Timeline -->
              <section class="wx-card" aria-labelledby="wxHourlyTitle">
                <div class="wx-card__head">
                  <div class="wx-card__label" id="wxHourlyTitle">
                    <i data-lucide="clock-3" width="15" height="15" aria-hidden="true"></i>
                    <span>24-Hour Forecast</span>
                  </div>
                  <span style="font-size:0.75rem;color:var(--wx-text-muted);"><?= h($tz) ?></span>
                </div>

                <div class="wx-hourly-track" role="list" aria-label="Next 24 hours">
                  <?php foreach ($hourly24 as $hSlot): ?>
                    <?php
                    $isNow = !empty($hSlot['is_now']);
                    $slotTimeLabel = $isNow ? 'Now' : date('g A', strtotime((string)$hSlot['time']));
                    $slotTemp = isset($hSlot['temp_c']) && is_numeric($hSlot['temp_c']) ? (int)round((float)$hSlot['temp_c']) . '°' : '—';
                    $slotPop = isset($hSlot['rain_prob_pct']) && is_numeric($hSlot['rain_prob_pct']) ? (int)round((float)$hSlot['rain_prob_pct']) : null;
                    $slotMm = isset($hSlot['rain_mm']) && is_numeric($hSlot['rain_mm']) ? round((float)$hSlot['rain_mm'], 1) : 0.0;
                    ?>
                    <div class="wx-hour-slot<?= $isNow ? ' wx-hour-slot--now' : '' ?>" role="listitem">
                      <span class="wx-hour-slot__time"><?= h($slotTimeLabel) ?></span>
                      <span class="wx-hour-slot__icon"><?= vayuma_wx_dimensional_glyph((int)($hSlot['weather_code'] ?? 0), true) ?></span>
                      <span class="wx-hour-slot__temp"><?= h($slotTemp) ?></span>
                      <span class="wx-hour-slot__pop"><?= $slotPop !== null ? $slotPop . '%' : '0%' ?></span>
                      <?php if ($slotMm > 0): ?>
                        <span class="wx-hour-slot__mm"><?= number_format($slotMm, 1) ?> mm</span>
                      <?php endif; ?>
                    </div>
                  <?php endforeach; ?>
                </div>

                <!-- Interactive Precipitation / Radar Timeline Bar -->
                <?php if ($hourly24 !== []): ?>
                  <div class="wx-radar-bar" aria-label="24-hour precipitation timeline">
                    <div class="wx-radar-bar__head">
                      <span style="font-weight:600;color:var(--wx-text-sub);">Precipitation Intensity Timeline</span>
                      <span id="wxRadarReadout" style="color:var(--wx-text-muted);font-variant-numeric:tabular-nums;">
                        Tap a bar or press Play
                      </span>
                      <button type="button" class="wx-radar-play" id="wxRadarPlay" aria-pressed="false">
                        <i data-lucide="play" width="12" height="12" aria-hidden="true"></i>
                        <span id="wxRadarPlayLabel">Play 24h</span>
                      </button>
                    </div>
                    <div class="wx-radar-bars">
                      <?php foreach ($hourly24 as $idx => $hSlot): ?>
                        <?php
                        $mmVal = isset($hSlot['rain_mm']) && is_numeric($hSlot['rain_mm']) ? (float)$hSlot['rain_mm'] : 0.0;
                        $popVal = isset($hSlot['rain_prob_pct']) && is_numeric($hSlot['rain_prob_pct']) ? (int)round((float)$hSlot['rain_prob_pct']) : 0;
                        $heightPct = max(12, min(100, (int)round($mmVal > 0 ? (22 + $mmVal * 11) : (12 + $popVal * 0.45))));
                        $timeLabel = !empty($hSlot['is_now']) ? 'Now' : date('g A', strtotime((string)$hSlot['time']));
                        ?>
                        <div
                          class="wx-radar-col<?= ($mmVal > 0 || $popVal >= 50) ? ' is-wet' : '' ?>"
                          style="height: <?= $heightPct ?>%;"
                          data-time="<?= h($timeLabel) ?>"
                          data-mm="<?= number_format($mmVal, 1) ?>"
                          data-pop="<?= $popVal ?>"
                          title="<?= h($timeLabel . ': ' . number_format($mmVal, 1) . ' mm (' . $popVal . '%)') ?>"
                        ></div>
                      <?php endforeach; ?>
                    </div>
                  </div>
                <?php endif; ?>
              </section>

              <!-- Module D: 7-Day Forecast Card (revealed in place by the widget Full week control) -->
              <section class="wx-card wx-week-panel" id="wxWeekPanel" aria-labelledby="wxDailyTitle">
                <div class="wx-card__head">
                  <div class="wx-card__label" id="wxDailyTitle">
                    <i data-lucide="calendar-range" width="15" height="15" aria-hidden="true"></i>
                    <span>7-Day Agronomic Outlook</span>
                  </div>
                </div>
                <div class="wx-daily-list" role="list">
                  <?php foreach ($daily7 as $dIdx => $dRow): ?>
                    <?php
                    $isToday = ($dIdx === 0);
                    $dLabel = $isToday ? 'Today' : date('D j', strtotime((string)$dRow['date']));
                    $dMin = isset($dRow['temp_min_c']) && is_numeric($dRow['temp_min_c']) ? (float)$dRow['temp_min_c'] : null;
                    $dMax = isset($dRow['temp_max_c']) && is_numeric($dRow['temp_max_c']) ? (float)$dRow['temp_max_c'] : null;
                    $dPop = isset($dRow['rain_prob_pct']) && is_numeric($dRow['rain_prob_pct']) ? (int)round((float)$dRow['rain_prob_pct']) : null;
                    $leftPct = $dMin !== null ? max(0, min(88, (int)round((($dMin - $weekMin) / $weekSpan) * 100))) : 10;
                    $widthPct = ($dMin !== null && $dMax !== null) ? max(12, min(100 - $leftPct, (int)round((($dMax - $dMin) / $weekSpan) * 100))) : 50;
                    ?>
                    <div class="wx-day-row<?= $isToday ? ' wx-day-row--today' : '' ?>" role="listitem">
                      <span class="wx-day-row__name"><?= h($dLabel) ?></span>
                      <span><?= vayuma_wx_dimensional_glyph((int)($dRow['weather_code'] ?? 0), true) ?></span>
                      <span class="wx-day-row__pop"><?= $dPop !== null ? $dPop . '%' : '—' ?></span>
                      <span class="wx-day-row__min"><?= $dMin !== null ? (int)round($dMin) . '°' : '—' ?></span>
                      <div class="wx-thermal-track" aria-hidden="true">
                        <div class="wx-thermal-fill" style="left: <?= $leftPct ?>%; width: <?= $widthPct ?>%;"></div>
                      </div>
                      <span class="wx-day-row__max"><?= $dMax !== null ? (int)round($dMax) . '°' : '—' ?></span>
                      <?php
                        // Smart prefill: suggest the task type the forecast calls for.
                        $dCondLabel = (string)($dRow['condition'] ?? 'Farm task');
                        if (($dPop ?? 0) >= 60) { $dSugCat = 'irrigation'; $dSugTitle = 'Water management — rain expected (' . $dCondLabel . ')'; }
                        elseif (($dMax ?? 0) >= 28) { $dSugCat = 'irrigation'; $dSugTitle = 'Irrigation — hot day forecast (' . $dCondLabel . ')'; }
                        else { $dSugCat = 'scouting'; $dSugTitle = 'Scout fields — ' . $dCondLabel; }
                      ?>
                      <a class="wx-day-add" role="listitem" href="calendar.php?wx_date=<?= h((string)$dRow['date']) ?>&wx_title=<?= h($dSugTitle) ?>&wx_cat=<?= h($dSugCat) ?>&wx_reminder=60" aria-label="Add <?= h($dLabel) ?> to calendar">
                        <i data-lucide="calendar-plus" width="12" height="12" aria-hidden="true"></i>
                        <span>Add</span>
                      </a>
                    </div>
                  <?php endforeach; ?>
                </div>
              </section>
            </div>

            <!-- ==================== MODULE E: PIXEL-STYLE BENTO METRIC GRID ==================== -->
            <section class="wx-bento-grid" aria-label="Agronomic weather metrics">
              <!-- 1. Precipitation Tile (rounded squircle + droplet pill bars) -->
              <article class="wx-tile wx-tile--precip">
                <div class="wx-tile__head">
                  <span>Precipitation</span>
                  <i data-lucide="cloud-rain" width="17" height="17" aria-hidden="true"></i>
                </div>
                <div>
                  <div class="wx-tile__metric">
                    <?= $rainTodayMm !== null ? number_format($rainTodayMm, 1) : '—' ?><span class="wx-tile__unit">mm</span>
                  </div>
                  <div class="wx-droplet-bars" aria-hidden="true">
                    <span class="wx-droplet-pill<?= ($rainTodayMm ?? 0) >= 0.5 ? ' is-on' : '' ?>"></span>
                    <span class="wx-droplet-pill<?= ($rainTodayMm ?? 0) >= 3.0 ? ' is-on' : '' ?>"></span>
                    <span class="wx-droplet-pill<?= ($rainTodayMm ?? 0) >= 8.0 ? ' is-on' : '' ?>"></span>
                    <span class="wx-droplet-pill<?= ($rainTodayMm ?? 0) >= 16.0 ? ' is-on' : '' ?>"></span>
                  </div>
                </div>
                <div class="wx-tile__foot">
                  <?= $rainTodayProb !== null ? $rainTodayProb . '% probability today' : 'No rain probability reported' ?>
                </div>
              </article>

              <!-- 2. Wind Tile (scalloped organic frame + compass arrow rotated by live degrees) -->
              <article class="wx-tile wx-tile--wind">
                <div class="wx-tile__head">
                  <span>Wind &amp; Spray Drift</span>
                  <div class="wx-compass-dial" title="Direction <?= $windDeg ?>° (<?= h($windCompass) ?>)">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" style="transform: rotate(<?= $windDeg ?>deg);" aria-hidden="true">
                      <path d="M12 19V5M5 12l7-7 7 7"/>
                    </svg>
                  </div>
                </div>
                <div class="wx-tile__metric">
                  <?= $windNow !== null ? $windNow : '—' ?><span class="wx-tile__unit">km/h</span>
                </div>
                <div class="wx-tile__foot">
                  <?= h($windCompass) ?><?= $windGusts !== null ? ' · Gusts ' . $windGusts . ' km/h' : '' ?>
                  · <?= ($windNow !== null && $windNow > 15) ? 'Drift risk' : 'Calm spray window' ?>
                </div>
                <svg class="wx-tile__motif" width="76" height="44" viewBox="0 0 76 44" fill="none" aria-hidden="true">
                  <path d="M4 14h48a8 8 0 1 0-8-8M10 26h54a7 7 0 1 1-7 7M4 36h34" stroke="#A7F3D0" stroke-width="2.5" stroke-linecap="round"/>
                </svg>
              </article>

              <!-- 3. Sunrise & Sunset Tile (golden solar horizon arc + sun progress dot) -->
              <article class="wx-tile wx-tile--solar">
                <div class="wx-tile__head">
                  <span>Sunrise &amp; Sunset</span>
                  <i data-lucide="sun" width="17" height="17" style="color:var(--wx-gold);" aria-hidden="true"></i>
                </div>
                <?php
                // Quadratic Bezier point at t = $solarProgress from (12,48) via (90,-6) to (168,48)
                $tProg = $solarProgress;
                $inv = 1.0 - $tProg;
                $dotX = round(($inv * $inv * 12) + (2 * $inv * $tProg * 90) + ($tProg * $tProg * 168), 1);
                $dotY = round(($inv * $inv * 48) + (2 * $inv * $tProg * -4) + ($tProg * $tProg * 48), 1);
                ?>
                <svg class="wx-solar-arc" viewBox="0 0 180 58" fill="none" aria-hidden="true">
                  <line x1="6" y1="48" x2="174" y2="48" stroke="rgba(251,191,36,0.28)" stroke-width="1.5" stroke-dasharray="3 3"/>
                  <path d="M12 48 Q90 -4 168 48" stroke="#FBBF24" stroke-width="2.4" stroke-linecap="round" fill="none"/>
                  <circle cx="<?= $dotX ?>" cy="<?= $dotY ?>" r="5.5" fill="#FBBF24"/>
                  <circle cx="<?= $dotX ?>" cy="<?= $dotY ?>" r="9.5" fill="rgba(251,191,36,0.28)"/>
                </svg>
                <div class="wx-tile__foot" style="display:flex;justify-content:space-between;color:#FDE68A;">
                  <span>Rise <?= $sunriseStr ? h(date('g:i A', strtotime($sunriseStr))) : '—' ?></span>
                  <span>Set <?= $sunsetStr ? h(date('g:i A', strtotime($sunsetStr))) : '—' ?></span>
                </div>
              </article>

              <!-- 4. Evapotranspiration ET0 Tile (12-lobe scalloped rosette badge) -->
              <article class="wx-tile wx-tile--et0">
                <div class="wx-tile__head">
                  <span>Evapotranspiration (ET₀)</span>
                  <i data-lucide="sprout" width="17" height="17" aria-hidden="true"></i>
                </div>
                <div class="wx-tile__metric">
                  <?= $et0Today !== null ? number_format($et0Today, 1) : '—' ?><span class="wx-tile__unit">mm/d</span>
                </div>
                <div class="wx-tile__foot">
                  <?= h((string)($briefing['irrigation_demand'] ?? 'FAO Penman-Monteith water demand')) ?>
                </div>
                <svg class="wx-tile__motif" width="68" height="68" viewBox="0 0 68 68" fill="none" aria-hidden="true">
                  <path d="M34 4l6 7 9-3 2 9 9 2-3 9 7 6-7 6 3 9-9 2-2 9-9-3-6 7-6-7-9 3-2-9-9-2 3-9-7-6 7-6-3-9 9-2 2-9 9 3 6-7Z" stroke="#A3E635" stroke-width="2"/>
                </svg>
              </article>

              <!-- 5. Soil & Surface Tile (segmented germination gauge bar) -->
              <article class="wx-tile wx-tile--soil">
                <div class="wx-tile__head">
                  <span>Soil &amp; Surface (0 cm)</span>
                  <i data-lucide="thermometer-sun" width="17" height="17" aria-hidden="true"></i>
                </div>
                <div>
                  <div class="wx-tile__metric">
                    <?= $soilTemp !== null ? number_format($soilTemp, 1) : '—' ?><span class="wx-tile__unit">°C</span>
                  </div>
                  <div class="wx-soil-gauge" aria-hidden="true">
                    <span class="wx-soil-seg<?= ($soilTemp !== null && $soilTemp < 13.0) ? ' is-cool' : '' ?>"></span>
                    <span class="wx-soil-seg<?= ($soilTemp !== null && $soilTemp >= 13.0 && $soilTemp <= 28.0) ? ' is-opt' : '' ?>"></span>
                    <span class="wx-soil-seg<?= ($soilTemp !== null && $soilTemp > 28.0 && $soilTemp <= 34.0) ? ' is-warm' : '' ?>"></span>
                    <span class="wx-soil-seg<?= ($soilTemp !== null && $soilTemp > 34.0) ? ' is-hot' : '' ?>"></span>
                  </div>
                </div>
                <div class="wx-tile__foot">
                  <?= h((string)($briefing['soil_zone'] ?? 'Surface soil thermal zone')) ?>
                  <?= $soilMoist !== null ? ' · Moisture ' . number_format($soilMoist, 2) . ' m³/m³' : '' ?>
                </div>
              </article>

              <!-- 6. Humidity & Dew Point Tile (tinted sage-emerald highlight card) -->
              <article class="wx-tile wx-tile--humidity">
                <div class="wx-tile__head">
                  <span>Humidity &amp; Dew Point</span>
                  <i data-lucide="droplet" width="17" height="17" aria-hidden="true"></i>
                </div>
                <div class="wx-tile__metric">
                  <?= $humNow !== null ? $humNow : '—' ?><span class="wx-tile__unit">%</span>
                </div>
                <div class="wx-dew-pill">
                  <span>Dew point <?= $dewNow !== null ? number_format($dewNow, 1) . '°C' : '—' ?></span>
                  <span>· <?= ($humNow !== null && $humNow >= 82) ? 'Fungal spore caution' : 'Normal leaf wetness' ?></span>
                </div>
              </article>
            </section>

            <!-- ==================== MODULE F: AGRONOMIC CHARTS (CHART.JS) ==================== -->
            <section class="wx-charts-grid" aria-label="7-day agronomic weather charts">
              <div class="wx-card">
                <div class="wx-card__head">
                  <div class="wx-card__label">
                    <i data-lucide="bar-chart-3" width="15" height="15" aria-hidden="true"></i>
                    <span>Rainfall Accumulation (mm) &amp; Probability (%)</span>
                  </div>
                </div>
                <div class="wx-chart-box">
                  <canvas id="wxChartRain" aria-label="7-day rainfall accumulation and probability chart"></canvas>
                </div>
              </div>

              <div class="wx-card">
                <div class="wx-card__head">
                  <div class="wx-card__label">
                    <i data-lucide="activity" width="15" height="15" aria-hidden="true"></i>
                    <span>2m Temp, Apparent Temp &amp; Daily ET₀ Trend</span>
                  </div>
                </div>
                <div class="wx-chart-box">
                  <canvas id="wxChartTempEt0" aria-label="7-day temperature and evapotranspiration trend chart"></canvas>
                </div>
              </div>
            </section>

            <!-- ==================== MODULE G: ACTIONABLE WEATHER ADVISORIES ==================== -->
            <section class="wx-card" aria-labelledby="wxAdvisoriesTitle">
              <div class="wx-card__head">
                <div class="wx-card__label" id="wxAdvisoriesTitle">
                  <i data-lucide="shield-check" width="15" height="15" aria-hidden="true"></i>
                  <span>Weather-Linked Task Advisories</span>
                </div>
                <a href="calendar.php?farm=<?= $selectedFarmId ?>" class="wx-back-pill">Open Smart Calendar</a>
              </div>

              <?php if ($advisories === []): ?>
                <p style="margin:0;font-size:0.875rem;color:var(--wx-text-muted);">
                  No weather advisory was triggered from the available forecast inputs. This is not a guarantee of safe conditions; check the latest local weather and observe the field before applying inputs.
                </p>
              <?php else: ?>
                <div class="wx-advisory-list">
                  <?php foreach ($advisories as $adv): ?>
                    <?php $sev = (string)($adv['severity'] ?? 'medium'); ?>
                    <article class="wx-advisory-card wx-advisory-card--<?= h($sev) ?>">
                      <div style="flex:1;min-width:240px;">
                        <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;flex-wrap:wrap;">
                          <span class="wx-advisory-badge"><?= h($sev) ?></span>
                          <?php if (!empty($adv['metric_summary'])): ?>
                            <span style="font-size:0.75rem;color:var(--wx-text-sub);font-variant-numeric:tabular-nums;">
                              <?= h((string)$adv['metric_summary']) ?>
                            </span>
                          <?php endif; ?>
                        </div>
                        <h3 style="margin:0 0 4px;font-size:0.95rem;color:var(--wx-text-main);"><?= h((string)$adv['title']) ?></h3>
                        <p style="margin:0;font-size:0.835rem;color:var(--wx-text-muted);line-height:1.5;"><?= h((string)$adv['advisory_text']) ?></p>
                      </div>

                      <div class="wx-advisory-actions">
                        <?php if (!empty($adv['event_id']) && !empty($adv['suggested_date'])): ?>
                          <button
                            type="button"
                            class="wx-btn-reschedule"
                            data-wx-reschedule-adv
                            data-event-id="<?= (int)$adv['event_id'] ?>"
                            data-suggested-date="<?= h((string)$adv['suggested_date']) ?>"
                            data-rec-id="<?= (int)($adv['id'] ?? 0) ?>"
                            data-dedupe-key="<?= h((string)$adv['dedupe_key']) ?>"
                          >
                            Reschedule Task (<?= h(date('j M', strtotime((string)$adv['suggested_date']))) ?>)
                          </button>
                        <?php elseif (!empty($adv['legacy_activity_id']) && !empty($adv['event_date'])): ?>
                          <a
                            class="wx-btn-reschedule"
                            href="calendar.php?date=<?= h((string)$adv['event_date']) ?>&amp;farm=<?= $selectedFarmId ?>"
                          >
                            Reschedule Task
                          </a>
                        <?php else: ?>
                          <a
                            class="wx-btn-reschedule"
                            href="calendar.php?date=<?= h((string)($adv['suggested_date'] ?? date('Y-m-d'))) ?>&amp;farm=<?= $selectedFarmId ?>"
                          >
                            Plan Protective Task
                          </a>
                        <?php endif; ?>

                        <button
                          type="button"
                          class="wx-btn-dismiss"
                          data-wx-dismiss-adv
                          data-rec-id="<?= (int)($adv['id'] ?? 0) ?>"
                          data-dedupe-key="<?= h((string)$adv['dedupe_key']) ?>"
                        >
                          Dismiss
                        </button>
                      </div>
                    </article>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </section>

            <!-- Visible Open-Meteo CC BY 4.0 Attribution & Licence Note -->
            <footer class="wx-attribution">
              <span><?= h((string)$bundle['attribution']) ?> (Open-Meteo CC BY 4.0)</span>
              <span>Retrieved <?= h((string)$bundle['fetched_at']) ?> UTC · <?= h((string)$bundle['licence_note']) ?></span>
            </footer>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
  </div>
<script>
(function () {
  var panel = document.getElementById('wxWeekPanel');
  if (!panel) return;
  var triggers = document.querySelectorAll('[data-wx-open-week]');
  var segHourly = document.querySelector('[data-wx-view="hourly"]');
  function setOpen(open) {
    panel.hidden = !open;
    triggers.forEach(function (el) {
      el.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (el.classList.contains('wx-hero-seg__btn')) el.classList.toggle('is-active', open);
    });
    if (segHourly) segHourly.classList.toggle('is-active', !open);
    if (open) panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
  triggers.forEach(function (el) {
    el.addEventListener('click', function () { setOpen(panel.hidden); });
    el.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); setOpen(panel.hidden); }
    });
  });
  if (window.location.hash !== '#week') setOpen(false);
  if (window.location.hash === '#week') setOpen(true);
})();
</script>
</main>

<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
