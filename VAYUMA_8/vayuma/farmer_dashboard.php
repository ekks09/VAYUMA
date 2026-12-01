<?php
/**
 * VAYUMA — Farmer Dashboard (clean design).
 */
session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
$simpleShellOnly = true;
$showSidebarMenu = true;
$dashboardShell = true;
$showNav = false;
$mobileNav = true;
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/subscription_guard.php';
require_once __DIR__ . '/includes/subscription_banner.php';
require_once __DIR__ . '/includes/activation_checklist.php';
require_once __DIR__ . '/lib/next_steps.php';
require_once __DIR__ . '/lib/trial_reminders.php';
require_once __DIR__ . '/lib/ai/evaluators.php';
require_once __DIR__ . '/lib/ai/marketplace_signals.php';
require_once __DIR__ . '/includes/farm_workspace.php';
require_once __DIR__ . '/includes/workspace_components.php';

if (!isset($_SESSION["user_id"]) || $_SESSION["logged_in"] !== true) {
    header("Location: login.php");
    exit;
}
if (!isset($_SESSION["role"]) || $_SESSION["role"] !== "farmer") {
    header("Location: dashboard.php");
    exit;
}

$userId = (int)$_SESSION["user_id"];
$full_name = $_SESSION["full_name"] ?? "Farmer";
$userRole = (string)$_SESSION["role"];
$activePage = basename($_SERVER['PHP_SELF']);

$navLinks = [
    'Overview' => 'farmer_dashboard.php',
    'My Farms' => 'my_farms.php',
    'Farm Calendar' => 'calendar.php',
    'Crops & Enterprises' => 'crops_enterprises.php',
    'Farm Profile' => 'farm.php',
    'Agricultural Services' => 'services.php',
    'AI Preferences' => 'ai_preferences.php',
    'Help & Support' => 'help_support.php',
    'Profile & Settings' => 'profile.php?return_to=farmer_dashboard.php',
];

// ── Category stats for farmer tabs ──
$categoryStats = [];
$totalListings = 0;
try {
$stmt = $conn->prepare(
    'SELECT pc.id, pc.name, pc.color_hex, pc.slug, COUNT(pl.id) AS listing_count
     FROM produce_categories pc
     LEFT JOIN produce_listings pl ON pl.category_id = pc.id AND pl.farmer_id = ? AND pl.status = "available"
     WHERE pc.is_active = 1
     GROUP BY pc.id
     ORDER BY pc.sort_order ASC, pc.name ASC'
);
if (!$stmt) throw new RuntimeException('Category prepare failed');
$stmt->bind_param('i', $userId);
if (!$stmt->execute()) throw new RuntimeException('Category query failed');
$catResult = $stmt->get_result();
if (!$catResult) throw new RuntimeException('Category results unavailable');
while ($row = $catResult->fetch_assoc()) {
    $categoryStats[] = $row;
    $totalListings += (int)($row['listing_count'] ?? 0);
}
$stmt->close();

} catch (Throwable $e) { error_log('Farmer listing metrics unavailable: '.$e->getMessage()); $categoryStats=[]; $totalListings=null; }

$bootSkeleton = 'farmer';
require_once __DIR__ . '/includes/ui_simple.php';

/* ---------- Workspace data (real records only) ---------- */
$farms = vayuma_farmer_farms($conn, $userId);
$dbFailed = $farms === null;
$farms = $farms ?? [];
$ownedIds = array_map(static fn($f) => (int)$f['id'], $farms);

$farmId = (int)($_GET['farm_id'] ?? 0);
if ($farmId < 1 || !in_array($farmId, $ownedIds, true)) $farmId = (int)($_SESSION['fw_farm_id'] ?? 0);
if ($farmId < 1 || !in_array($farmId, $ownedIds, true)) $farmId = $ownedIds[0] ?? 0;
if ($farmId > 0) $_SESSION['fw_farm_id'] = $farmId;
$selectedFarm = null;
foreach ($farms as $f) if ((int)$f['id'] === $farmId) $selectedFarm = $f;

$crops = $farmId > 0 ? vayuma_farm_crops($conn, $farmId) : [];
$progress = null;
try {
    $stmt = $conn->prepare('SELECT current_step, identity_done, location_done, baseline_done, review_done, active_farm_id, agronomic_consent_at FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $userId); $stmt->execute();
        $progress = $stmt->get_result()->fetch_assoc() ?: null; $stmt->close();
    }
} catch (Throwable $e) { $progress = null; }
$completeness = $selectedFarm ? vayuma_farm_completeness($selectedFarm, null, [], $progress) : null;
/* Recompute with the real location row for the selected farm. */
if ($selectedFarm) {
    try {
        $locStmt = $conn->prepare('SELECT farm_id, county_id, county_name, sub_county_name, ward_name, village, location_source FROM farm_locations WHERE farm_id=? LIMIT 1');
        if ($locStmt) {
            $locStmt->bind_param('i', $farmId); $locStmt->execute();
            $selLoc = $locStmt->get_result()->fetch_assoc() ?: null; $locStmt->close();
            $completeness = vayuma_farm_completeness($selectedFarm, $selLoc, $crops, $progress);
        }
    } catch (Throwable $e) { /* completeness stays partial rather than lying */ }
}
$activities = vayuma_recent_farm_activities($conn, $userId, 8);
$marketSummary = ['listings' => null, 'requests' => null];
$recentNotifications = [];
if (!$dbFailed) {
    $marketSummary = vayuma_farmer_marketplace_summary($conn, $userId);
    try { $recentNotifications = vayuma_notifications_list($conn, $userId, 3) ?: []; } catch (Throwable $e) { $recentNotifications = []; }
}

/* Step 5 mobile dashboard: today's priorities, weather snapshot, recommendations preview. */
require_once __DIR__ . '/lib/agronomy_scheduler.php';
require_once __DIR__ . '/lib/weather_service.php';
$priorities = ['due_today' => [], 'overdue' => [], 'upcoming' => []];
$dashWeather = null;
$dashRecs = [];
$unread = 0;
if (!$dbFailed && $farmId > 0) {
    /* Each widget loads on its own: a missing or older table behind one card
       (calendar, weather, notifications, recommendations) is logged and that
       card shows its empty state — it never takes the whole dashboard down. */
    try {
        $cal = vayuma_calendar_activities($conn, $userId, $farmId, null, null, null, null, date('Y-m-d', strtotime('-30 days')), date('Y-m-d', strtotime('+7 days')), 300) ?? [];
        foreach ($cal as $a) {
            $st = $a['effective_status'];
            if ($st === 'overdue') $priorities['overdue'][] = $a;
            elseif ($st === 'due_today') $priorities['due_today'][] = $a;
            elseif ($st === 'due_soon' || ($st === 'scheduled' && $a['scheduled_date'] <= date('Y-m-d', strtotime('+7 days')))) $priorities['upcoming'][] = $a;
        }
    } catch (Throwable $e) {
        error_log('VAYUMA dashboard calendar card skipped: ' . substr($e->getMessage(), 0, 160));
    }
    // Cache-only: the page never waits on the upstream provider. The agro
    // module refreshes itself asynchronously within a 3-second budget.
    try {
        if ($selectedFarm) $dashWeather = vayuma_weather_for_farm($conn, $selectedFarm, ['cache_only' => true]);
    } catch (Throwable $e) {
        error_log('VAYUMA dashboard weather (cache) skipped: ' . substr($e->getMessage(), 0, 160));
    }
    /* Nothing cached yet (e.g. right after farm setup): one live lookup with a
       strict 3-second budget so current farm weather shows on first visit.
       Later visits are served from the shared cache again. */
    if ($selectedFarm && !in_array($dashWeather['status'] ?? '', ['ok', 'stale'], true)) {
        try {
            $dashWeather = vayuma_weather_for_farm($conn, $selectedFarm, ['timeout' => 3, 'attempts' => 1]);
        } catch (Throwable $e) {
            error_log('VAYUMA dashboard weather lookup skipped: ' . get_class($e));
        }
    }
    try {
        $unread = vayuma_notifications_unread_count($conn, $userId);
    } catch (Throwable $e) {
        error_log('VAYUMA dashboard unread count skipped: ' . substr($e->getMessage(), 0, 160));
    }
    try {
        $recsStmt = $conn->prepare('SELECT id, title, body, suggested_action, basis, confidence FROM farm_recommendations WHERE user_id=? AND status="pending" ORDER BY created_at DESC LIMIT 2');
        if ($recsStmt) {
            $recsStmt->bind_param('i', $userId); $recsStmt->execute();
            $dashRecs = $recsStmt->get_result()->fetch_all(MYSQLI_ASSOC); $recsStmt->close();
        }
    } catch (Throwable $e) {
        error_log('VAYUMA dashboard recommendations card skipped: ' . substr($e->getMessage(), 0, 160));
    }
}

/* Tranche 3: opt-in location weather (session-held, 12 h) — the member can
   always return to farm weather. Coordinates are used for one lookup plus a
   rounded-grid cache entry; they are never stored with the profile. */
if (isset($_GET['weather_here']) && $_GET['weather_here'] === 'clear') {
    unset($_SESSION['vayuma_here_weather']); // page continues rendering with farm weather
}
if (empty($_SESSION['vayuma_csrf_token'])) $_SESSION['vayuma_csrf_token'] = bin2hex(random_bytes(32));
$hereWeather = null;
if (isset($_SESSION['vayuma_here_weather']['data']) && (time() - (int)$_SESSION['vayuma_here_weather']['saved_at']) < 43200) {
    $hereWeather = $_SESSION['vayuma_here_weather']['data'];
}
$geoCsrf = h((string)$_SESSION['vayuma_csrf_token']);

$greetName = trim($full_name) !== '' ? $full_name : 'there';
?>

<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php if ($userId > 0): ?>
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <?php endif; ?>

    <div class="va-main--content" style="min-width:0;">
      <link rel="stylesheet" href="frontend/css/farm-workspace.css?v=1">
      <link rel="stylesheet" href="frontend/css/elevate.css?v=3">
      <link rel="stylesheet" href="assets/css/daily-plan.css?v=1">

      <nav class="fw-subnav" aria-label="Workspace sections">
        <a href="farmer_dashboard.php" aria-current="page">Overview</a>
        <a href="my_farms.php">My Farms</a>
        <a href="crops_enterprises.php">Crops &amp; Enterprises</a>
        <a href="farm.php">Farm Profile</a>
        <a href="services.php">Services</a>
        <a href="help_support.php">Help</a>
        <a href="profile.php?return_to=farmer_dashboard.php">Settings</a>
      </nav>

      <header class="fw-header va-mb-4">
        <h1 class="fw-greet"><?= htmlspecialchars(vayuma_greeting(), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars($greetName, ENT_QUOTES, 'UTF-8') ?></h1>
        <p class="fw-greet-sub">This is your farm workspace. Your farms, what you grow, and the VAYUMA services for your account — all in one place.</p>
        <div class="fw-headerrow">
          <?php if (count($farms) > 1): ?>
          <form method="GET" action="farmer_dashboard.php" class="fw-farmselect">
            <label for="fwFarmSelect">Selected farm</label>
            <select id="fwFarmSelect" name="farm_id" data-base="farmer_dashboard.php">
              <?php foreach ($farms as $f): ?>
              <option value="<?= (int)$f['id'] ?>" <?= (int)$f['id'] === $farmId ? 'selected' : '' ?>><?= htmlspecialchars((string)$f['farm_name'], ENT_QUOTES, 'UTF-8') ?></option>
              <?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="va-btn va-btn--outline va-btn--sm">Switch</button></noscript>
          </form>
          <?php endif; ?>
          <a class="m-header--action" href="notifications.php" aria-label="Notifications<?= $unread ? ', ' . (int)$unread . ' unread' : '' ?>" title="Notifications">
            <svg class="va-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-bell"/></svg>
            <?php if (!empty($unread)): ?><span class="m-header--badge"><?= (int)$unread ?></span><?php endif; ?>
          </a>
          <a class="va-btn va-btn--outline va-btn--sm" href="farm_setup.php?step=identity&intent=new">+ Add another farm</a>
        </div>
        <nav class="vy-quick" aria-label="Quick links">
          <a class="vy-quick__item" href="my_farms.php"><span class="vy-quick__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21h18"/><path d="M5 21V10l7-5 7 5v11"/><path d="M9 21v-6h6v6"/></svg></span><span>My farms</span></a>
          <a class="vy-quick__item" href="calendar.php"><span class="vy-quick__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M16 3v4M8 3v4M3 11h18"/></svg></span><span>Calendar</span></a>
          <a class="vy-quick__item" href="add_produce.php"><span class="vy-quick__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M5 12h14"/></svg></span><span>List produce</span></a>
          <a class="vy-quick__item" href="market_connect.php"><span class="vy-quick__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l1.5-5h15L21 9"/><path d="M4 9v11h16V9"/><path d="M3 9h18"/><path d="M9 20v-6h6v6"/></svg></span><span>Marketplace</span></a>
          <a class="vy-quick__item" href="weather.php"><span class="vy-quick__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.5 19a4.5 4.5 0 1 0-.9-8.9 7 7 0 1 0-11 8.4"/></svg></span><span>Weather</span></a>
        </nav>
      </header>

      <?php /* ---- Today hub: date strip + calendar drawer, weather places and
         forecast, "How to read this weather" (lib/today_hub.php). Cache-only
         render; never asks for GPS; the browser refreshes after paint. ---- */
      $todayHubHtml = '';
      if (!$dbFailed) {
          try {
              require_once __DIR__ . '/lib/today_hub.php';
              $todayHubHtml = vayuma_td_render_hub(vayuma_td_hub_state($conn, $userId, $current_language ?? null, ['csrf' => (string)$_SESSION['vayuma_csrf_token']]));
          } catch (Throwable $e) {
              error_log('VAYUMA today hub unavailable: ' . get_class($e));
              $todayHubHtml = '';
          }
      }
      if ($todayHubHtml !== ''): ?>
      <link rel="stylesheet" href="assets/css/today-hub.css?v=2">
      <?= $todayHubHtml ?>
      <script src="assets/js/today-hub.js?v=2" defer></script>
      <?php endif; ?>

      <?php /* ---- Farm setup just finished (auth/save_farm_step.php review) ---- */
      if (($_GET['setup'] ?? '') === 'done' && !$dbFailed && $farms): ?>
      <div class="vy-setup-done" role="status"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.8 2.8L16.5 9.5"/></svg><div><strong><?= h(t('dash_setup_done_title')) ?></strong><p><?= h(t('dash_setup_done_body')) ?></p></div></div>
      <?php endif; ?>

      <?php echo render_subscription_banner($conn, $userId);
      $vayumaActivation = vayuma_activation_steps($conn, $userId, (string)($_SESSION['role'] ?? 'farmer'));
      $vayumaChecklistOpen = $vayumaActivation && !$vayumaActivation['all_done'];
      if ($vayumaChecklistOpen) {
          echo vayuma_activation_checklist_render($vayumaActivation['steps']);
      }
      /* Next step (lib/next_steps.php): one primary action + at most two
         follow-ups from real records; setup steps the checklist already shows
         and the farm-registration step (empty state below) are skipped. */
      if (!$dbFailed) {
          echo vayuma_ns_render(vayuma_ns_steps($conn, $userId, 'farmer', [
              'lang' => $current_language ?? null,
              'skip' => array_merge(['farm'], $vayumaChecklistOpen ? VAYUMA_NS_CHECKLIST_KEYS : []),
          ]));
      }
      vayuma_trial_reminders_sync($conn, $userId);
      vayuma_ai_evaluator_sync($conn, $userId, (string)($_SESSION['role'] ?? 'farmer'));
      vayuma_ai_marketplace_signals($conn, $userId); ?>


      <?php if ($dbFailed): ?>
        <div class="fw-errorbox va-mb-6" role="alert">
          We could not load your farm information right now. Check your connection and <a href="farmer_dashboard.php" style="color:inherit;">refresh</a> — your records are safe on the server.
        </div>
      <?php elseif (!$farms): ?>
        <div class="fw-empty va-mb-6">
          <h3>Welcome — start by registering your farm</h3>
          <p>Your farm record powers VAYUMA's guidance, planning and market tools. Setup takes about three minutes and saves at every step, so you can come back anytime.</p>
          <a class="va-btn va-btn--primary" href="farm_setup.php?step=identity&start=1">Start farm setup <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
        </div>
      <?php else: ?>
        <?php /* ---- Finish-setup nudge (real onboarding state) ---- */
        if ($progress && !(int)$progress['review_done']): ?>
        <div class="va-section va-mb-4" style="border:1px solid #bcd9c6;background:#f2fbf5;border-radius:14px;padding:16px 18px;">
          <div class="va-d-flex va-justify-between va-items-center" style="gap:12px;flex-wrap:wrap;">
            <div>
              <strong style="color:#173D2A;">Finish setting up your farm</strong>
              <p class="va-section--sub" style="margin:4px 0 0;">Your progress is saved — continue where you left off.</p>
            </div>
            <a href="farm_setup.php" class="va-btn va-btn--primary va-btn--sm">Continue farm setup <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
          </div>
        </div>
        <?php endif; ?>

        <div class="vy-dash-group" id="dash-farms">
        <h2 class="vy-dash-group__title"><?= h(t('dash_my_farms')) ?></h2>
        <?php if ($selectedFarm): ?>
        <section class="fw-section">
          <div class="fw-section--head">
            <div>
              <h2><?= htmlspecialchars((string)$selectedFarm['farm_name'], ENT_QUOTES, 'UTF-8') ?></h2>
              <p><?= count($farms) > 1 ? 'Selected farm' : 'Your farm' ?> — open it for the full profile.</p>
            </div>
            <a class="fw-more" href="farm.php?id=<?= $farmId ?>">Open farm <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
          </div>
          <div class="fw-focus">
            <dl class="fw-focus--grid">
              <div><dt>Location</dt><dd><?= htmlspecialchars((string)($selectedFarm['county_name'] ?? ($selectedFarm['village'] ?? 'Not set')), ENT_QUOTES, 'UTF-8') ?><?= ($selectedFarm['location_source'] ?? '') === 'manual' ? ' <em style="font-size:11px;color:#6d5310;">(manual entry)</em>' : '' ?></dd></div>
              <div><dt>Size</dt><dd><?= $selectedFarm['farm_size'] !== null ? htmlspecialchars(rtrim(rtrim((string)$selectedFarm['farm_size'], '0'), '.') . ' ' . (string)$selectedFarm['farm_size_unit'], ENT_QUOTES, 'UTF-8') : 'Not set' ?></dd></div>
              <div><dt>Tenure</dt><dd><?= htmlspecialchars((string)($selectedFarm['land_tenure'] ?? 'Not set'), ENT_QUOTES, 'UTF-8') ?></dd></div>
              <div><dt>Enterprises</dt><dd><?= (int)$selectedFarm['crop_count'] ?> recorded</dd></div>
              <div><dt>Main</dt><dd><?= $selectedFarm['primary_crop'] ? htmlspecialchars((string)$selectedFarm['primary_crop'], ENT_QUOTES, 'UTF-8') : 'Not set' ?></dd></div>
            </dl>
            <div class="fw-focus--actions">
              <a class="va-btn va-btn--outline va-btn--sm" href="farm_edit.php?id=<?= $farmId ?>">Update farm details</a>
              <a class="va-btn va-btn--outline va-btn--sm" href="crops_enterprises.php?farm_id=<?= $farmId ?>">Manage crops &amp; enterprises</a>
            </div>
          </div>
        </section>

        <?php if ($completeness): ?>
        <section class="fw-section">
          <div class="fw-section--head">
            <div><h2>Farm profile completeness</h2><p>What is recorded for <?= htmlspecialchars((string)$selectedFarm['farm_name'], ENT_QUOTES, 'UTF-8') ?> — not a farm performance score.</p></div>
          </div>
          <div class="fw-complete">
            <div class="fw-complete--top">
              <strong><?= $completeness['done_count'] ?> of <?= $completeness['total'] ?> records complete</strong>
              <span class="fw-complete--pct"><?= $completeness['percent'] ?>%</span>
            </div>
            <div class="fw-bar" role="img" aria-label="Profile completeness: <?= $completeness['percent'] ?> percent"><span style="width:<?= $completeness['percent'] ?>%;"></span></div>
            <ul class="fw-checklist">
              <?php foreach ($completeness['items'] as $item): ?>
              <li class="<?= $item['done'] ? 'is-done' : 'is-todo' ?>">
                <span class="fw-dot" aria-hidden="true"><?= $item['done'] ? '<svg class="va-icon" width="12" height="12"><use href="frontend/images/icons.svg?v=20261202#va-icon-checkmark"/></svg>' : '!' ?></span>
                <span><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></span>
                <?php if (!$item['done']): ?><a href="<?= htmlspecialchars($item['href'], ENT_QUOTES, 'UTF-8') ?>">Complete <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a><?php endif; ?>
              </li>
              <?php endforeach; ?>
            </ul>
          </div>
        </section>
        <?php endif; ?>

        <?php if (count($farms) > 1): ?>
        <section class="fw-section">
          <div class="fw-section--head"><div><h2>All my farms</h2></div><a class="fw-more" href="my_farms.php">Manage farms <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a></div>
          <div class="fw-farmgrid">
            <?php foreach ($farms as $f): ?>
            <a class="fw-farmcard" href="farmer_dashboard.php?farm_id=<?= (int)$f['id'] ?>">
              <div class="fw-farmcard--head">
                <strong><?= htmlspecialchars((string)$f['farm_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                <?php if ((int)$f['id'] === $farmId): ?><span class="fw-tag">Selected</span><?php endif; ?>
              </div>
              <p class="fw-farmcard--meta">
                <?= $f['farm_size'] !== null ? htmlspecialchars(rtrim(rtrim((string)$f['farm_size'], '0'), '.') . ' ' . (string)$f['farm_size_unit'], ENT_QUOTES, 'UTF-8') . ' · ' : '' ?>
                <?= htmlspecialchars((string)($f['county_name'] ?? 'Location not set'), ENT_QUOTES, 'UTF-8') ?> · <?= (int)$f['crop_count'] ?> enterprises
              </p>
            </a>
            <?php endforeach; ?>
          </div>
        </section>
        <?php endif; ?>

        <section class="fw-section">
          <div class="fw-section--head">
            <div><h2>Enterprises on <?= htmlspecialchars((string)$selectedFarm['farm_name'], ENT_QUOTES, 'UTF-8') ?></h2><p>From your farm records — nothing is estimated here.</p></div>
            <a class="fw-more" href="crops_enterprises.php?farm_id=<?= $farmId ?>">Manage <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
          </div>
          <?php if (!$crops): ?>
            <div class="fw-empty">
              <h3>No enterprises recorded yet</h3>
              <p>Add your main crop or livestock so recommendations and market matching fit what you actually grow.</p>
              <a class="va-btn va-btn--primary va-btn--sm" href="crops_enterprises.php?farm_id=<?= $farmId ?>&add=1">Add an enterprise <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
            </div>
          <?php else: ?>
          <div class="fw-entlist">
            <?php $shown = 0; foreach ($crops as $c): if ($shown >= 6) break; $shown++; ?>
            <?php $cropStatus = vayuma_crop_display_status($c); ?>
            <div class="fw-ent">
              <span class="fw-ent--icon"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-<?= htmlspecialchars(vayuma_enterprise_icon((string)$c['crop_name'], (string)$c['crop_category']), ENT_QUOTES, 'UTF-8') ?>"/></svg></span>
              <div class="fw-ent--body">
                <strong><?= htmlspecialchars((string)$c['crop_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                <span>
                  <?= $c['crop_category'] === 'livestock' ? 'Livestock' : ($c['production_type'] === 'perennial' ? 'Perennial crop' : 'Seasonal crop') ?>
                  <?= !empty($c['planting_date']) ? ' · planted ' . htmlspecialchars((string)$c['planting_date'], ENT_QUOTES, 'UTF-8') : '' ?>
                  <?= !empty($c['establishment_date']) ? ' · established ' . htmlspecialchars((string)$c['establishment_date'], ENT_QUOTES, 'UTF-8') : '' ?>
                </span>
              </div>
              <span class="fw-ent--side"><?= (int)$c['is_primary'] === 1 ? '<span class="fw-tag">Main</span>' : '' ?><?= vayuma_workspace_status_chip($cropStatus['label'], $cropStatus['tone']) ?></span>
            </div>
            <?php endforeach; ?>
            <?php if (count($crops) > 6): ?><a class="fw-more" style="font-size:13px;font-weight:700;color:var(--va-primary);text-decoration:none;" href="crops_enterprises.php?farm_id=<?= $farmId ?>">View all <?= count($crops) ?> enterprises <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a><?php endif; ?>
          </div>
          <?php endif; ?>
        </section>
        <?php endif; ?>
        </div>

        <div class="vy-dash-group" id="dash-calendar">
        <h2 class="vy-dash-group__title"><?= h(t('dash_calendar')) ?></h2>
        <?php /* ---- Today's checklist: calendar + weather + crop stages + AI (lib/farm_daily_plan.php) ---- */
        require_once __DIR__ . '/lib/farm_daily_plan.php';
        $planHtml = '';
        if ($selectedFarm) {
            try {
                $planState = vayuma_daily_plan_ensure($conn, $userId, $farmId, ['farm' => $selectedFarm, 'crops' => $crops, 'lang' => (string)($current_language ?? 'en')]);
                if ($planState['ok']) {
                    $planHtml = vayuma_daily_plan_render($planState, ['csrf' => (string)$_SESSION['vayuma_csrf_token'], 'ai' => vayuma_dp_ai_available() && vayuma_dp_has_consent($conn, $userId)]);
                }
            } catch (Throwable $e) {
                error_log('VAYUMA daily checklist unavailable: ' . get_class($e));
                $planHtml = '';
            }
        }
        if ($planHtml !== ''): ?>
        <?= $planHtml ?>
        <script src="assets/js/daily-plan.js?v=1" defer></script>
        <?php endif; ?>

      <?php /* ---- Today's farm priorities (real calendar state) ---- */ ?>
      <div class="m-sec"><h2>Today on the farm</h2><a href="calendar.php">Calendar <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a></div>
      <div class="m-priorities">
        <?php $priorityTotal = count($priorities['due_today']) + count($priorities['overdue']) + count($priorities['upcoming']); ?>
        <?php if ($priorityTotal === 0): ?>
          <p class="va-text-sm va-text-muted" style="margin:0;">Nothing is due today and nothing is overdue for this farm. A clear day — use it well.</p>
        <?php else: ?>
          <?php if ($priorities['overdue']): ?>
            <a class="m-priorities--row" href="calendar.php?view=day&status=overdue">
              <span class="m-priorities--num is-overdue"><?= count($priorities['overdue']) ?></span>
              <span><strong>Overdue activit<?= count($priorities['overdue']) === 1 ? 'y' : 'ies' ?></strong><span>Planned earlier and still open — review and update them.</span></span>
            </a>
          <?php endif; ?>
          <?php if ($priorities['due_today']): ?>
            <a class="m-priorities--row" href="calendar.php?view=day&date=<?= date('Y-m-d') ?>">
              <span class="m-priorities--num is-due"><?= count($priorities['due_today']) ?></span>
              <span><strong>Due today</strong><span><?= h((string)$priorities['due_today'][0]['title']) ?><?= count($priorities['due_today']) > 1 ? ' and ' . (count($priorities['due_today']) - 1) . ' more' : '' ?></span></span>
            </a>
          <?php endif; ?>
          <?php if ($priorities['upcoming']): ?>
            <a class="m-priorities--row" href="calendar.php?view=agenda">
              <span class="m-priorities--num is-upcoming"><?= count($priorities['upcoming']) ?></span>
              <span><strong>Coming up (7 days)</strong><span>Next: <?= h((string)$priorities['upcoming'][0]['title']) ?> on <?= h(date('j M', strtotime((string)$priorities['upcoming'][0]['scheduled_date']))) ?></span></span>
            </a>
          <?php endif; ?>
        <?php endif; ?>
      </div>

      <?php /* ---- Working plan: next 7 days stacked (real calendar rows) ---- */
      $agendaRows = array_merge($priorities['overdue'], $priorities['due_today'], $priorities['upcoming']);
      usort($agendaRows, static fn($a, $b) => strcmp((string)$a['scheduled_date'], (string)$b['scheduled_date']));
      $agendaRows = array_slice($agendaRows, 0, 6);
      ?>
      <div class="m-sec"><h2>Working plan — next 7 days</h2><a href="calendar.php">Open calendar <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a></div>
      <?php if (!$agendaRows): ?>
        <div class="m-priorities"><p class="va-text-sm va-text-muted" style="margin:0;">No scheduled activities in the next 7 days for this farm. Use Plan activities on the calendar to build the week from verified rules.</p></div>
      <?php else: ?>
        <div class="va-agenda">
          <?php foreach ($agendaRows as $agendaRow): $agStatus = (string)$agendaRow['effective_status']; ?>
            <a class="va-agenda--row<?= $agStatus === 'overdue' ? ' is-overdue' : '' ?>" href="calendar.php?view=day&date=<?= h((string)$agendaRow['scheduled_date']) ?>">
              <span class="va-agenda--date"><?= h(date('D j M', strtotime((string)$agendaRow['scheduled_date']))) ?></span>
              <span class="va-agenda--body">
                <strong><?= h((string)$agendaRow['title']) ?></strong>
                <span class="va-text-xs va-text-muted"><?= h(vayuma_activity_category_label((string)$agendaRow['activity_category'])) ?><?= !empty($agendaRow['farm_name']) ? ' · ' . h((string)$agendaRow['farm_name']) : '' ?><?= (int)($agendaRow['priority'] ?? 0) === 1 ? ' · high priority' : '' ?></span>
              </span>
              <span class="fc-chip <?= $agStatus === 'overdue' ? 'fc-chip--overdue' : ($agStatus === 'due_today' ? 'fc-status--scheduled' : 'fc-status--upcoming') ?>"><?= h(ucfirst(str_replace('_', ' ', $agStatus))) ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
        </div>

        <div class="vy-dash-group" id="dash-weather">
        <h2 class="vy-dash-group__title"><?= h(t('dash_weather')) ?></h2>
      <?php /* ---- Free Weather (Live + 7-Day) + AI Suggestions & Alerts ----
         Registered farm location only (never live GPS); cache-only render, the
         browser refreshes live weather + backend triggers after paint. */
      if (!$dbFailed) {
          try {
              require_once __DIR__ . '/includes/ai_dashboard_cards.php';
              echo '<link rel="stylesheet" href="assets/css/ai-prefs.css?v=1">';
              echo vayuma_aic_render(vayuma_aic_state($conn, $userId, ['lang' => $current_language ?? null]));
              echo '<script src="assets/js/ai-prefs.js?v=1" defer></script>';
          } catch (Throwable $e) {
              error_log('VAYUMA AI cards skipped: ' . get_class($e));
          }
      } ?>
      <?php /* ---- Flagship: agro-weather hero + crop calendar (real records only) ---- */
      require_once __DIR__ . '/lib/farm_agro.php';
      $agroHtml = '';
      if (!$dbFailed) {
          try {
              if ($selectedFarm) {
                  $agroWeather = vayuma_agro_weather($conn, $selectedFarm, ['network' => false]);
                  $agroModel = vayuma_agro_model($conn, $userId, $selectedFarm, $crops, $agroWeather,
                      isset($_GET['crop']) ? (int)$_GET['crop'] : null,
                      isset($_GET['day']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET['day']) ? (string)$_GET['day'] : null);
                  if ($agroModel) $agroHtml = vayuma_agro_render($agroModel, ['csrf' => (string)$_SESSION['vayuma_csrf_token']]);
              }
              // No farm yet: the existing "register your farm" card below owns that state.
          } catch (Throwable $e) {
              error_log('VAYUMA farmer agro module unavailable: ' . get_class($e));
              $agroHtml = '';
          }
      }
      if ($agroHtml !== ''): ?>
      <link rel="stylesheet" href="assets/css/farmer-agro.css?v=3">
      <?= $agroHtml ?>
      <script src="assets/js/farmer-agro.js?v=1" defer></script>
      <?php endif; ?>

      <?php /* ---- Weather snapshot (real forecast; precision labelled) ---- */ ?>
      <div class="m-sec"><h2>Weather for planning</h2><a href="weather.php">Full forecast <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a></div>
      <?php if ($hereWeather && in_array($hereWeather['status'] ?? '', ['ok', 'stale'], true)): ?>
        <div class="m-weather m-weather--v2">
          <div class="mw-now">
            <span class="mw-now--icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="34" height="34" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 21s-6-5.2-6-11a6 6 0 1 1 12 0c0 5.8-6 11-6 11Z"/><circle cx="12" cy="10" r="2.2"/></svg></span>
            <span class="mw-now--temp"><?= $hereWeather['current']['temperature'] !== null ? (int)round($hereWeather['current']['temperature']) . '°' : '—' ?></span>
            <span class="mw-now--meta">
              <strong>Using your current device location</strong>
              <span class="va-text-sm" style="opacity:.9;">Coordinates are used only for this weather lookup — never stored with your profile.</span>
            </span>
          </div>
          <div class="mw-days" role="list" aria-label="Rain outlook at your location, next three days">
            <?php foreach (array_slice($hereWeather['days'], 0, 3) as $wDay): ?>
              <div class="mw-day" role="listitem">
                <span class="mw-day--name"><?= $wDay['date'] ? h(date('D', strtotime((string)$wDay['date']))) : '—' ?></span>
                <span class="mw-day--rain"><?= $wDay['rain_probability'] !== null ? (int)$wDay['rain_probability'] . '%' : '—' ?></span>
                <span class="mw-day--bar" aria-hidden="true"><span style="width:<?= $wDay['rain_probability'] !== null ? max(4, min(100, (int)$wDay['rain_probability'])) : 0 ?>%"></span></span>
                <span class="mw-day--mm"><?= $wDay['rain_mm'] !== null ? (string)round($wDay['rain_mm'], 1) . ' mm' : '— mm' ?></span>
                <span class="mw-day--temps"><?= $wDay['t_max'] !== null ? (int)round($wDay['t_max']) . '°' : '—' ?> / <?= $wDay['t_min'] !== null ? (int)round($wDay['t_min']) . '°' : '—' ?></span>
              </div>
            <?php endforeach; ?>
          </div>
          <div class="mw-geo-row">
            <button type="button" class="va-btn va-btn--outline va-btn--sm mw-geo" data-csrf="<?= $geoCsrf ?>">Refresh location weather</button>
            <span class="mw-geo-status va-text-xs" role="status"></span>
            <a href="farmer_dashboard.php?weather_here=clear<?= $farmId > 0 ? '&farm_id=' . (int)$farmId : '' ?>">Use farm weather instead</a>
          </div>
          <p class="m-weather--note"><?= $hereWeather['status'] === 'stale' ? 'Cached forecast (latest refresh failed) · ' : '' ?>Retrieved <?= h(substr((string)$hereWeather['fetched_at'], 0, 16)) ?> · <?= h((string)$hereWeather['attribution']) ?></p>
        </div>
      <?php elseif ($dashWeather && in_array($dashWeather['status'] ?? '', ['ok', 'stale'], true)): ?>
        <?php $wd0 = $dashWeather['days'][0] ?? null;
        $wd0Prob = $wd0['rain_probability'] ?? null;
        $weatherIconPath = ($wd0Prob !== null && (int)$wd0Prob >= 60)
          ? '<path d="M20 16.6A5 5 0 0 0 18 7h-1.3A8 8 0 1 0 4 15.3"/><path d="M8 19v2M12 18v3M16 19v2"/>'
          : (($wd0Prob !== null && (int)$wd0Prob >= 30)
            ? '<path d="M17.5 19a4.5 4.5 0 1 0-.9-8.9 7 7 0 1 0-11 8.4"/><path d="M12 13v3"/>'
            : '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>'); ?>
        <div class="m-weather m-weather--v2">
          <div class="mw-now">
            <span class="mw-now--icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="34" height="34" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?= $weatherIconPath ?></svg></span>
            <span class="mw-now--temp"><?= $dashWeather['current']['temperature'] !== null ? (int)round($dashWeather['current']['temperature']) . '°' : '—' ?></span>
            <span class="mw-now--meta">
              <strong><?= h((string)$dashWeather['label']) ?></strong>
              <span class="va-text-sm" style="opacity:.9;"><?= $dashWeather['current']['humidity'] !== null ? 'Humidity ' . (int)round($dashWeather['current']['humidity']) . '%' : '' ?><?= $dashWeather['current']['wind'] !== null ? ($dashWeather['current']['humidity'] !== null ? ' · ' : '') . 'Wind ' . (int)round($dashWeather['current']['wind']) . ' km/h' : '' ?></span>
            </span>
          </div>
          <?php if (!empty($dashWeather['approximate_location'])): ?>
            <span class="m-weather--approx">Approximate — county centre, not exact farm weather</span>
          <?php endif; ?>
          <div class="mw-days" role="list" aria-label="Rain outlook, next three days">
            <?php foreach (array_slice($dashWeather['days'], 0, 3) as $wDay): ?>
              <div class="mw-day" role="listitem">
                <span class="mw-day--name"><?= $wDay['date'] ? h(date('D', strtotime((string)$wDay['date']))) : '—' ?></span>
                <span class="mw-day--rain"><?= $wDay['rain_probability'] !== null ? (int)$wDay['rain_probability'] . '%' : '—' ?></span>
                <span class="mw-day--bar" aria-hidden="true"><span style="width:<?= $wDay['rain_probability'] !== null ? max(4, min(100, (int)$wDay['rain_probability'])) : 0 ?>%"></span></span>
                <span class="mw-day--mm"><?= $wDay['rain_mm'] !== null ? (string)round($wDay['rain_mm'], 1) . ' mm' : '— mm' ?></span>
                <span class="mw-day--temps"><?= $wDay['t_max'] !== null ? (int)round($wDay['t_max']) . '°' : '—' ?> / <?= $wDay['t_min'] !== null ? (int)round($wDay['t_min']) . '°' : '—' ?></span>
              </div>
            <?php endforeach; ?>
          </div>
          <p class="m-weather--note"><?= $dashWeather['status'] === 'stale' ? 'Cached forecast (latest refresh failed) · ' : '' ?>Retrieved <?= h(substr((string)$dashWeather['fetched_at'], 0, 16)) ?> · <?= h((string)$dashWeather['attribution']) ?></p>
          <div class="mw-geo-row">
            <button type="button" class="va-btn va-btn--outline va-btn--sm mw-geo" data-csrf="<?= $geoCsrf ?>">Use my current location</button>
            <span class="mw-geo-status va-text-xs" role="status"></span>
            <span class="va-text-xs" style="opacity:.85;">Coordinates are used only for this weather lookup — never stored with your profile.</span>
          </div>
        </div>
      <?php else: ?>
        <div class="m-priorities"><p class="va-text-sm va-text-muted" style="margin:0;">Weather is not available for this farm right now — your calendar and records are unaffected. Save exact coordinates in Farm Profile for farm-level weather.</p></div>
        <div class="mw-geo-row">
          <button type="button" class="va-btn va-btn--outline va-btn--sm mw-geo" data-csrf="<?= $geoCsrf ?>">Use my current location</button>
          <span class="mw-geo-status va-text-xs" role="status"></span>
          <span class="va-text-xs va-text-muted">Coordinates are used only for this weather lookup — never stored with your profile.</span>
        </div>
      <?php endif; ?>
      <script>
      (function () {
        'use strict';
        function setStatus(btn, message) {
          var row = btn.closest('.mw-geo-row');
          if (row) row.querySelector('.mw-geo-status').textContent = message;
        }
        document.querySelectorAll('.mw-geo').forEach(function (btn) {
          btn.addEventListener('click', function () {
            if (!navigator.geolocation) { setStatus(btn, 'Location is not available in this browser.'); return; }
            setStatus(btn, 'Getting your location…');
            navigator.geolocation.getCurrentPosition(function (pos) {
              setStatus(btn, 'Fetching weather…');
              var fd = new FormData();
              fd.append('lat', String(pos.coords.latitude));
              fd.append('lon', String(pos.coords.longitude));
              fd.append('csrf_token', btn.dataset.csrf);
              fetch('weather_here.php', { method: 'POST', credentials: 'same-origin', body: fd })
                .then(function (r) { return r.json().then(function (j) { return { okc: r.ok, j: j }; }); })
                .then(function (res) {
                  if (res.okc && res.j && res.j.ok) { window.location.reload(); return; }
                  setStatus(btn, (res.j && res.j.error) ? res.j.error : 'Weather could not be fetched for your location.');
                })
                .catch(function () { setStatus(btn, 'Weather could not be fetched for your location.'); });
            }, function () {
              setStatus(btn, 'Location permission was not granted. Farm weather stays in use.');
            }, { timeout: 10000, maximumAge: 600000 });
          });
        });
      })();
      </script>
        </div>

        <div class="vy-dash-group" id="dash-activity">
        <h2 class="vy-dash-group__title"><?= h(t('dash_activity')) ?></h2>
        <section class="fw-section">
          <div class="fw-section--head">
            <div><h2>Recent farm activity</h2><p>Records of real changes you made to your farms.</p></div>
            <a class="fw-more" href="help_support.php#coming">What's coming <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
          </div>
          <?php if (!$activities): ?>
            <div class="fw-empty">
              <h3>No farm activity recorded yet</h3>
              <p>Activity tracking becomes available through the upcoming operational tools. Changes you make here — like updating farm details or enterprises — will appear here.</p>
            </div>
          <?php else: ?>
          <ul class="fw-activity">
            <?php foreach ($activities as $a): ?>
            <li>
              <strong><?= htmlspecialchars(vayuma_activity_label((string)$a['activity_type']), ENT_QUOTES, 'UTF-8') ?></strong>
              <?php if ($a['description']): ?><span><?= htmlspecialchars((string)$a['description'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
              <time><?= htmlspecialchars(date('j M Y', strtotime((string)$a['created_at'])), ENT_QUOTES, 'UTF-8') ?></time>
            </li>
            <?php endforeach; ?>
          </ul>
          <?php endif; ?>
        </section>

      <?php /* ---- Recent notifications (real account notifications) ---- */ ?>
      <div class="m-sec"><h2>Recent notifications</h2><a href="notifications.php">Notification centre <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a></div>
      <div class="m-priorities">
        <?php if ($recentNotifications): ?>
          <?php foreach ($recentNotifications as $rn): ?>
          <a class="m-priorities--row" href="notifications.php">
            <span class="m-priorities--num <?= empty($rn['read_at']) ? 'is-due' : 'is-upcoming' ?>"><svg class="va-icon" width="18" height="18" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-bell"/></svg></span>
            <span><strong><?= h(mb_substr((string)$rn['title'], 0, 70)) ?></strong><span><?= h(mb_substr((string)$rn['body'], 0, 110)) ?><?= mb_strlen((string)$rn['body']) > 110 ? '…' : '' ?></span></span>
          </a>
          <?php endforeach; ?>
        <?php else: ?>
          <p class="va-text-sm va-text-muted" style="margin:0;">No notifications yet — activity reminders, weather checks and advisories appear here as your farm record and calendar run.</p>
        <?php endif; ?>
      </div>
        </div>

      <?php /* ---- Season objectives (farmer-reported, motivating tracker) ---- */ ?>
      <?php require_once __DIR__ . '/lib/farm_objectives.php';
      $objectiveNotice = (string)($_SESSION['objective_notice'] ?? '');
      $objectiveNoticeError = (string)($_SESSION['objective_notice_error'] ?? '');
      unset($_SESSION['objective_notice'], $_SESSION['objective_notice_error']);
      if ($objectiveNotice !== '') echo '<div class="va-toast va-toast--success" role="status"><div class="va-toast--msg">' . h($objectiveNotice) . '</div></div>';
      if ($objectiveNoticeError !== '') echo '<div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg">' . h($objectiveNoticeError) . '</div></div>';
      echo vayuma_objectives_render($conn, $userId, $farms); ?>

      <?php /* ---- Contextual intelligence preview (real recommendations) ---- */ ?>
      <?php if ($dashRecs): ?>
      <div class="m-sec"><h2>For your attention</h2><a href="intelligence.php">All suggestions <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a></div>
      <div style="display:grid;gap:10px;">
        <?php foreach ($dashRecs as $dashRec): ?>
          <div class="m-intel-card">
            <span class="fc-chip <?= $dashRec['basis'] === 'ai_rag' ? 'fc-chip--ai' : 'fc-chip--weather' ?>"><?= $dashRec['basis'] === 'ai_rag' ? 'AI advisory (unverified)' : 'Weather check' ?></span>
            <strong class="va-text-sm"><?= h((string)$dashRec['title']) ?></strong>
            <p class="va-text-sm" style="margin:0;"><?= h(mb_substr((string)$dashRec['body'], 0, 160)) ?><?= mb_strlen((string)$dashRec['body']) > 160 ? '…' : '' ?></p>
            <?php if ($dashRec['suggested_action']): ?><p class="va-text-xs va-text-muted" style="margin:0;">Next: <?= h((string)$dashRec['suggested_action']) ?></p><?php endif; ?>
            <div class="m-intel-card--actions">
              <a class="va-btn va-btn--primary va-btn--sm" href="intelligence.php#insights">Open</a>
              <a class="va-btn va-btn--outline va-btn--sm" href="calendar.php?recs=1#va-recs-section">Suggestions drawer</a>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

        <section class="fw-section">
          <div class="fw-section--head"><div><h2>Quick actions</h2></div></div>
          <div class="fw-quick">
            <a href="farm_setup.php?step=identity&intent=new"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-crops"/></svg> Add a farm</a>
            <a href="my_farms.php"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-dashboard"/></svg> View my farms</a>
            <?php if ($farmId > 0): ?><a href="farm_edit.php?id=<?= $farmId ?>"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-soil"/></svg> Update farm details</a><?php endif; ?>
            <a href="crops_enterprises.php<?= $farmId > 0 ? '?farm_id=' . $farmId : '' ?>"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-maize"/></svg> Manage crops &amp; enterprises</a>
            <a href="services.php"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-agricultural-services"/></svg> Explore agricultural services</a>
            <?php if ($farmId > 0): ?><a href="crops_enterprises.php?farm_id=<?= $farmId ?>&add=1"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-maize"/></svg> Register a crop</a><?php endif; ?>
            <?php if ($farmId > 0): ?><a href="calendar.php#fc-add-h"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-calendar-days"/></svg> Record farm activity</a><?php endif; ?>
            <a href="notifications.php"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-bell"/></svg> Notifications</a>
            <a href="help_support.php"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-help"/></svg> Help &amp; support</a>
          </div>
        </section>

        <?php /* ---- Marketplace activity (real produce_listings + orders) ---- */
        if ($marketSummary['listings'] !== null || $marketSummary['requests'] !== null): ?>
        <section class="fw-section">
          <div class="fw-section--head">
            <div><h2>Marketplace activity</h2><p>Your real listings and buyer requests — nothing estimated.</p></div>
            <a class="fw-more" href="my_produce.php">Manage listings <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
          </div>
          <?= vayuma_workspace_summary_row([
              vayuma_workspace_summary_card('marketplace', 'Active listings', $marketSummary['listings'] !== null ? (string)$marketSummary['listings'] : '—', 'my_produce.php', $marketSummary['listings'] === null ? 'Listings count unavailable right now' : 'Produce currently marked available'),
              vayuma_workspace_summary_card('orders', 'Buyer requests', $marketSummary['requests'] !== null ? (string)$marketSummary['requests'] : '—', 'seller_orders.php', $marketSummary['requests'] !== null && $marketSummary['requests'] > 0 ? 'Awaiting your acceptance' : 'Produce requests from buyers'),
          ]) ?>
          <?= vayuma_workspace_quick_actions([['crops', 'Sell produce', 'add_produce.php'], ['marketplace', 'Browse marketplace', 'market_connect.php']]) ?>
        </section>
        <?php endif; ?>
      <?php endif; ?>

      <section class="farmer-services-note va-mb-6" aria-label="Service availability">
        <strong>More ways to get help</strong>
        <p>Voice support and SMS / USSD are not available yet. You can use VAYUMA TRIX AI Support when enabled.</p>
        <a href="feature_access.php?feature=ai">Open the text assistant <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
      </section>

      <!-- Produce Category Tabs (real listing counts) -->
      <?php if (!empty($categoryStats)): ?>
      <div class="va-section va-mb-6">
        <h2 class="va-section--title">Your Produce by Category</h2>
        <p class="va-text-muted va-text-sm">Click a category to view listings in that category.</p>
      </div>
      <div class="va-d-grid va-gap-3 va-mb-6" style="grid-template-columns:repeat(auto-fill,minmax(200px,1fr));">
        <?php foreach ($categoryStats as $catStat): ?>
        <a href="market_connect.php?category_id=<?= (int)$catStat['id'] ?>" class="va-btn va-btn--outline va-btn--sm va-w-full" style="text-align:left;position:relative;overflow:hidden;">
          <div class="va-d-flex va-justify-between va-items-center va-mb-2">
            <div class="va-font-semibold va-text-primary"><?= h($catStat['name']) ?></div>
            <span class="va-badge va-badge--paid va-text-xs" style="background:<?= h($catStat['color_hex'] ?? '#087d42') ?>;"><?= (int)($catStat['listing_count'] ?? 0) ?></span>
          </div>
          <div class="va-text-xs va-text-muted">Manage your <?= h(strtolower($catStat['name'])) ?> listings</div>
        </a>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

    </div>
  </div>
</main>

<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<script src="frontend/js/farm-workspace.js?v=1" defer></script>
<?php require __DIR__ . '/includes/recommendations_drawer.php'; ?>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
