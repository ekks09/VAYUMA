<?php
/**
 * VAYUMA — Weather for farm planning (Step 5 mobile screen).
 * Real forecast for the farm's best available location, clearly labelled by
 * precision (exact coordinates vs county-centre approximate) and freshness
 * (fresh vs cached), with source attribution and weather-connected activity
 * flags from the configurable rule base. Weather failure never blocks the page.
 */
session_start();
require_once __DIR__ . '/includes/language.php';
$simpleShellOnly = true;
$showSidebarMenu = true;
$dashboardShell = true;
$showNav = false;
$mobileNav = true;
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/subscription_guard.php';
require_once __DIR__ . '/includes/subscription_banner.php';
require_once __DIR__ . '/includes/farm_workspace.php';
require_once __DIR__ . '/lib/agronomy_scheduler.php';
require_once __DIR__ . '/lib/weather_service.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: login.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'farmer') { header('Location: dashboard.php'); exit; }

if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

$userId = (int)$_SESSION['user_id'];
$activePage = basename($_SERVER['PHP_SELF']);
$navLinks = [
    'Overview' => 'farmer_dashboard.php',
    'My Farms' => 'my_farms.php',
    'Farm Calendar' => 'calendar.php',
    'Intelligence' => 'intelligence.php',
    'Farm Profile' => 'farm.php',
    'Profile & Settings' => 'profile.php?return_to=weather.php',
];

$farms = vayuma_farmer_farms($conn, $userId);
$dbFailed = $farms === null;
$farms = $farms ?? [];
$selectedFarmId = isset($_GET['farm']) ? (int)$_GET['farm'] : null;
if ($selectedFarmId !== null && $selectedFarmId < 1) $selectedFarmId = null;
if ($selectedFarmId === null && $farms) $selectedFarmId = (int)$farms[0]['id'];
$selectedFarm = null;
foreach ($farms as $farmItem) if ($selectedFarmId !== null && (int)$farmItem['id'] === $selectedFarmId) $selectedFarm = $farmItem;

$weather = null;
$weatherRules = [];
$weatherAlerts = [];
/* Weather-connected activities: pending activities in weather-sensitive
 * categories within the rule window, so each alert names an affected activity. */
$sensitiveActivities = [];
if ($selectedFarm && !$dbFailed) {
    $weather = vayuma_weather_for_farm($conn, $selectedFarm);
    $r = $conn->query('SELECT * FROM agro_weather_rules WHERE is_active=1');
    $weatherRules = $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
    if ($weather && $weather['status'] !== 'unavailable' && $weatherRules) {
        $weatherAlerts = vayuma_weather_evaluate_rules($weatherRules, $weather, date('Y-m-d'));
    }
    $stmt = $conn->prepare('SELECT a.id, a.title, a.scheduled_date, a.activity_category FROM farm_calendar_activities a WHERE a.farm_id=? AND a.user_id=? AND a.status IN ("scheduled","due_soon","due_today","overdue","rescheduled") AND a.activity_category IN ("pest_disease","fertilisation","planting","irrigation") AND a.scheduled_date BETWEEN ? AND ? ORDER BY a.scheduled_date ASC LIMIT 10');
    if ($stmt) {
        $stmt->bind_param('iiss', $selectedFarmId, $userId, date('Y-m-d'), date('Y-m-d', strtotime('+3 days')));
        $stmt->execute();
        $sensitiveActivities = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
}

require_once __DIR__ . '/includes/ui_simple.php';
?>
<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>

    <div class="va-main--content" style="min-width:0;">
      <link rel="stylesheet" href="frontend/css/farm-calendar.css?v=1">

      <nav class="fw-subnav" aria-label="Workspace sections">
        <?php foreach ($navLinks as $label => $href): ?>
          <a href="<?= h($href) ?>" class="<?= $activePage === strtok((string)$href, '?') ? 'is-active' : '' ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
      </nav>

      <header class="fc-head">
        <div>
          <h1 class="va-text-xl va-font-semibold">Weather for planning</h1>
          <p class="va-text-muted va-text-sm">Model estimates for decision support — never a guarantee, and never a measurement from your field.</p>
        </div>
      </header>

      <?php if ($dbFailed || !$farms): ?>
        <div class="m-intel-card"><p class="va-text-sm va-text-muted" style="margin:0;">Create a farm to see its weather. <a href="my_farms.php">Go to My Farms</a>.</p></div>
      <?php else: ?>
        <form method="get" action="weather.php" class="m-glassbar" aria-label="Choose farm">
          <label class="sr-only" for="w-farm">Farm</label>
          <select id="w-farm" name="farm" onchange="this.form.submit()" style="flex:1;max-width:70%;">
            <?php foreach ($farms as $farmItem): ?>
              <option value="<?= (int)$farmItem['id'] ?>" <?= $selectedFarmId === (int)$farmItem['id'] ? 'selected' : '' ?>><?= h((string)$farmItem['farm_name']) ?></option>
            <?php endforeach; ?>
          </select>
          <noscript><button type="submit" class="va-btn va-btn--outline va-btn--sm">Switch</button></noscript>
        </form>

        <?php if ($weather === null || ($weather['status'] ?? '') === 'unavailable'): ?>
          <div class="m-intel-card" style="margin-top:12px;">
            <p class="va-text-sm va-text-muted" style="margin:0;">Weather is not available for this farm right now. Your calendar, records and schedules are unaffected. To enable farm-level weather, save exact coordinates in <a href="farm_edit.php?farm_id=<?= (int)$selectedFarmId ?>">Farm Profile</a> — otherwise the county-centre estimate is used where a county is set.</p>
          </div>
        <?php else: ?>
          <div class="m-weather" style="margin-top:12px;">
            <div class="m-weather--now">
              <span class="m-weather--temp"><?= $weather['current']['temperature'] !== null ? (int)round($weather['current']['temperature']) . '°' : '—' ?></span>
              <span class="va-text-sm" style="color:rgba(255,255,255,.9);"><?= h((string)$weather['label']) ?></span>
            </div>
            <?php if (!empty($weather['approximate_location'])): ?>
              <span class="m-weather--approx">Approximate location — county centre, not exact farm weather</span>
            <?php else: ?>
              <span class="m-weather--approx" style="background:rgba(255,255,255,.12);border-color:rgba(255,255,255,.35);color:#fff;">Exact saved farm coordinates</span>
            <?php endif; ?>
            <div class="m-weather--meta">
              <?php $current = $weather['current']; ?>
              <?php if ($current['humidity'] !== null): ?><span>Humidity <?= (int)round($current['humidity']) ?>%</span><?php endif; ?>
              <?php if ($current['wind'] !== null): ?><span>Wind <?= (int)round($current['wind']) ?> km/h</span><?php endif; ?>
              <?php $d0 = $weather['days'][0] ?? null; ?>
              <?php if ($d0): ?>
                <span>Rain today <?= $d0['rain_probability'] !== null ? (int)$d0['rain_probability'] . '%' : '—' ?> · <?= $d0['rain_mm'] !== null ? (string)round($d0['rain_mm'], 1) . ' mm' : '—' ?></span>
              <?php endif; ?>
            </div>
            <div class="m-weather--days" role="list" aria-label="Seven day forecast">
              <?php foreach (array_slice($weather['days'], 0, 7) as $day): ?>
                <div class="m-weather--day" role="listitem">
                  <span><?= h(date('D', strtotime($day['date']))) ?></span>
                  <span style="font-weight:700;"><?= $day['rain_probability'] !== null ? (int)$day['rain_probability'] . '%' : '—' ?></span>
                  <span><?= $day['rain_mm'] !== null ? (string)round($day['rain_mm'], 1) . 'mm' : '—' ?></span>
                  <span><?= $day['t_max'] !== null ? (int)round($day['t_max']) . '°' : '—' ?>/<?= $day['t_min'] !== null ? (int)round($day['t_min']) . '°' : '—' ?></span>
                </div>
              <?php endforeach; ?>
            </div>
            <p class="m-weather--note">
              <?= $weather['status'] === 'stale' ? 'Cached forecast — the latest refresh failed; values may be out of date. ' : '' ?>
              Retrieved <?= h(substr((string)$weather['fetched_at'], 0, 16)) ?> · <?= h((string)$weather['attribution']) ?>
              <?= !empty($weather['licence_note']) ? ' ' . h((string)$weather['licence_note']) : '' ?>
            </p>
          </div>

          <?php /* ---- Weather connected to real planned activities ---- */ ?>
          <div class="m-sec"><h2>Checks against your plan</h2></div>
          <?php if (!$weatherAlerts): ?>
            <div class="m-intel-card"><p class="va-text-sm va-text-muted" style="margin:0;">No weather checks are flagged for the next few days. Checks appear when the forecast crosses a configured threshold that can affect a planned activity.</p></div>
          <?php else: ?>
            <div style="display:grid;gap:10px;">
              <?php foreach ($weatherAlerts as $alert): ?>
                <?php
                $matched = array_values(array_filter($sensitiveActivities, static fn($a) => $a['activity_category'] === $alert['applies_category']));
                ?>
                <div class="m-intel-card">
                  <span class="fc-chip fc-chip--weather">Forecast check</span>
                  <strong class="va-text-sm"><?= h((string)$alert['title']) ?></strong>
                  <p class="va-text-sm" style="margin:0;"><?= h((string)$alert['message']) ?></p>
                  <?php if ($matched): ?>
                    <p class="va-text-sm" style="margin:0;"><strong>Affected planned activit<?= count($matched) === 1 ? 'y' : 'ies' ?>:</strong>
                      <?php foreach (array_slice($matched, 0, 3) as $match): ?>
                        <a href="<?= h('calendar.php?view=day&date=' . $match['scheduled_date'] . '&activity=' . (int)$match['id']) ?>"><?= h((string)$match['title']) ?> (<?= h(date('j M', strtotime((string)$match['scheduled_date']))) ?>)</a><?= $match === $matched[count($matched) - 1] || $match === $matched[2] ? '' : ', ' ?>
                      <?php endforeach; ?>
                    </p>
                  <?php endif; ?>
                  <p class="va-text-xs va-text-muted" style="margin:0;">Trigger: <?= h((string)$alert['rule_key']) ?> (<?= h((string)$alert['value']) ?> <?= h((string)$alert['unit']) ?>) · Period: <?= h((string)$alert['period']) ?> · <?= h((string)$alert['confidence']) ?></p>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>

          <?php if ($sensitiveActivities): ?>
            <div class="m-sec"><h2>Weather-sensitive activities ahead</h2><a href="calendar.php?view=agenda">Calendar <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a></div>
            <div style="display:grid;gap:8px;">
              <?php foreach ($sensitiveActivities as $activity): ?>
                <a class="m-priorities--row m-priorities" style="border-radius:12px;" href="<?= h('calendar.php?view=day&date=' . $activity['scheduled_date'] . '&activity=' . (int)$activity['id']) ?>">
                  <span class="m-priorities--num is-alert">
                    <svg class="va-icon" width="16" height="16" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261201#va-icon-weather"/></svg>
                  </span>
                  <span><strong><?= h((string)$activity['title']) ?></strong><span><?= h(date('D j M', strtotime((string)$activity['scheduled_date']))) ?> · <?= h(vayuma_activity_category_label((string)$activity['activity_category'])) ?></span></span>
                </a>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
</main>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
