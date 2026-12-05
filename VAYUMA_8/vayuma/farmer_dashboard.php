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
require_once __DIR__ . '/lib/farmer_dashboard.php';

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
    'Expenses' => 'expenses.php',
    'Government Schemes' => 'schemes.php',
    'VAYUMA TRIX AI' => 'feature_access.php?feature=ai',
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
// Utility controls live in the top bar: compact EN / SW switch (the rail keeps
// primary navigation and its full selector).
$topbarLanguage = 'compact';
// The page shows its own Farm Setup Progress card / "Getting started" list,
// so the header bell resolves finished setup reminders but never writes a new
// setup_reminder row on load (lib/notification_center.php).
$GLOBALS['vayumaNcSetupPush'] = false;
require_once __DIR__ . '/includes/ui_simple.php';

/* ---------- Workspace data (real records only) ---------- */
$farms = vayuma_farmer_farms($conn, $userId);
$dbFailed = $farms === null;
$farms = $farms ?? [];

/* Verification status for the farmer's stakeholder profile. */
$verificationStatus = null;
try {
    $stmt = $conn->prepare('SELECT verification_status FROM stakeholder_profiles WHERE user_id=? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $vrow = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $verificationStatus = $vrow['verification_status'] ?? null;
    }
} catch (Throwable $e) { $verificationStatus = null; }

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

/* Today's priorities and the recommendations preview. Weather has ONE block:
   the Weather & Spray Advisory in the Today hub (lib/today_hub.php). */
require_once __DIR__ . '/lib/agronomy_scheduler.php';
$priorities = ['due_today' => [], 'overdue' => [], 'upcoming' => []];
$dashRecs = [];
$unread = 0;
if (!$dbFailed && $farmId > 0) {
    /* Each widget loads on its own: a missing or older table behind one card
       (calendar, notifications, recommendations) is logged and that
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
    try {
        $unread = vayuma_notifications_unread_count($conn, $userId);
    } catch (Throwable $e) {
        error_log('VAYUMA dashboard unread count skipped: ' . substr($e->getMessage(), 0, 160));
    }
    try {
        $recsStmt = $conn->prepare('SELECT id, title, body, suggested_action, basis, confidence, dedupe_key FROM farm_recommendations WHERE user_id=? AND status="pending" ORDER BY created_at DESC LIMIT 2');
        if ($recsStmt) {
            $recsStmt->bind_param('i', $userId); $recsStmt->execute();
            $dashRecs = $recsStmt->get_result()->fetch_all(MYSQLI_ASSOC); $recsStmt->close();
        }
    } catch (Throwable $e) {
        error_log('VAYUMA dashboard recommendations card skipped: ' . substr($e->getMessage(), 0, 160));
    }
}

if (empty($_SESSION['vayuma_csrf_token'])) $_SESSION['vayuma_csrf_token'] = bin2hex(random_bytes(32));
$fdLang = vayuma_fd_lang($current_language ?? null);

$greetName = trim($full_name) !== '' ? $full_name : 'there';
?>

<style>
  html { scroll-behavior: auto; }
  body { overflow-anchor: none; }
</style>

<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php if (!empty($_SESSION['registration_success'] ?? false)): ?>
    <div class="fw-welcome-banner va-mb-6" role="status" aria-label="Welcome">
      <div class="fw-welcome-content">
        <span class="fw-welcome-icon" aria-hidden="true">👋</span>
        <div>
          <h2 style="margin:0;font-size:16px;font-weight:800;color:#173D2A;">Welcome to VAYUMA TRIX, <?= $h($greetName) ?>!</h2>
          <p style="margin:4px 0 0;color:#4A5A50;font-size:14px;">Your account is ready. Start by registering your farm to unlock guidance, weather alerts, and the marketplace.</p>
        </div>
        <a href="onboarding/step.php" class="va-btn va-btn--primary va-btn--sm">Register your farm</a>
      </div>
    </div>
    <?php unset($_SESSION['registration_success']); ?>
    <?php endif; ?>
    <?php if ($userId > 0): ?>
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <?php endif; ?>

    <div class="va-main--content fd-dash" style="min-width:0;">
      <link rel="stylesheet" href="frontend/css/farm-workspace.css?v=2">
      <link rel="stylesheet" href="frontend/css/elevate.css?v=3">
      <link rel="stylesheet" href="assets/css/daily-plan.css?v=1">
      <link rel="stylesheet" href="assets/css/farmer-dashboard.css?v=2">

      <nav class="fw-subnav" aria-label="Workspace sections">
        <a href="farmer_dashboard.php" aria-current="page">Overview</a>
        <a href="my_farms.php">My Farms</a>
        <a href="crops_enterprises.php">Crops &amp; Enterprises</a>
        <a href="farm.php">Farm Profile</a>
        <a href="services.php">Services</a>
        <a href="weather.php">Weather</a>
        <a href="subscribe.php">Subscription</a>
        <a href="help_support.php">Help</a>
        <a href="profile.php?return_to=farmer_dashboard.php">Settings</a>
      </nav>

      <header class="fw-header va-mb-4">
              <h1 class="fw-greet"><?= htmlspecialchars(vayuma_greeting(), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars($greetName, ENT_QUOTES, 'UTF-8') ?></h1>
              <?php if ($verificationStatus !== null): ?>
              <span class="fw-verification-badge <?= $verificationStatus === 'verified' ? 'fw-verified' : ($verificationStatus === 'pending' ? 'fw-pending' : 'fw-unverified') ?>">
                  <?= $verificationStatus === 'verified' ? 'Verified' : ($verificationStatus === 'pending' ? 'Verification pending' : 'Verification not started') ?>
              </span>
              <?php
              $trust_status = $verificationStatus ?? 'unverified';
              $trust_label = $verificationStatus === 'verified' ? 'Verified' : ($verificationStatus === 'pending' ? 'Verification pending' : 'Verification not started');
              require_once __DIR__ . '/includes/trust_badge.php';
              ?>
              <?php endif; ?>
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
          <a class="vy-quick__item" href="weather.php">
        <a class="vy-quick__item" href="crop_health.php"><span class="vy-quick__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2l-0.94 2.86a2 2 0 0 1-2.57 1.58l-2.49-.68a2 2 0 0 0-2.57 1.58l-0.94 2.86a2 2 0 0 0 1.58 2.58l2.86 0.94a2 2 0 0 1 1.58 2.58l2.49-0.68a2 2 0 0 0 2.57-1.58l0.94-2.86a2 2 0 0 1 2.58-1.58l2.86 0.94a2 2 0 0 1 1.58 2.58l0.94 2.86a2 2 0 0 0 2.58 1.58l2.86-0.94a2 2 0 0 0 1.58-2.58l-0.94-2.86a2 2 0 0 1-1.58-2.58l-2.86-0.94a2 2 0 0 0-2.58-1.58z"/></svg></span><span>Crop Health</span></a><span class="vy-quick__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.5 19a4.5 4.5 0 1 0-.9-8.9 7 7 0 1 0-11 8.4"/></svg></span><span>Weather</span></a>
        </nav>
        <?php
        require_once __DIR__ . '/includes/next_steps_widget.php';
        if (isset($conn) && isset($userId) && isset($role)) {
            echo vayuma_ns_widget($conn, (int)$userId, (string)$role, [
                'current_page' => 'farmer_dashboard.php',
                'return' => 'farmer_dashboard.php',
                'lang' => (string)($GLOBALS['current_language'] ?? 'en'),
            ]);
        }
        ?>
      </header>
      <?php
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
      <section class="fw-section va-mb-6">
        <div class="fw-section--head">
          <div><h2>Today's Weather &amp; Advisory</h2><p>Conditions for your farm location — plan your day.</p></div>
        </div>
        <?= $todayHubHtml ?>
        <script src="assets/js/today-hub.js?v=2" defer></script>
      </section>
      <?php endif; ?>

      <?php if (!$dbFailed && $farmId > 0 && ($priorities['overdue'] || $priorities['due_today'] || $priorities['upcoming'])): ?>
      <section class="fw-section va-mb-6">
        <div class="fw-section--head">
          <div><h2>This Week on Your Farm</h2><p><?= count($priorities['overdue']) + count($priorities['due_today']) . ' task' . (count($priorities['overdue']) + count($priorities['due_today']) !== 1 ? 's' : '') . ' due today.' ?></p></div>
          <a class="fw-more" href="calendar.php">Full calendar <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
        </div>
        <div class="fw-entlist">
          <?php foreach (array_merge($priorities['overdue'], $priorities['due_today']) as $task): ?>
          <div class="fw-ent" style="border-left:3px solid var(--va-danger);">
            <div class="fw-ent--body">
              <strong class="fd-wrap"><?= htmlspecialchars((string)($task['title'] ?? 'Farm task'), ENT_QUOTES, 'UTF-8') ?></strong>
              <span><?= htmlspecialchars((string)($task['farm_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars((string)($task['scheduled_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <span class="fw-ent--side"><span class="fw-tag" style="background:#fdecea;color:#a32121;"><?= ucfirst((string)($task['effective_status'] ?? 'due')) ?></span></span>
          </div>
          <?php endforeach; ?>
          <?php foreach (array_slice($priorities['upcoming'], 0, 3) as $task): ?>
          <div class="fw-ent">
            <div class="fw-ent--body">
              <strong class="fd-wrap"><?= htmlspecialchars((string)($task['title'] ?? 'Farm task'), ENT_QUOTES, 'UTF-8') ?></strong>
              <span><?= htmlspecialchars((string)($task['farm_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars((string)($task['scheduled_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <span class="fw-ent--side"><span class="fw-tag" style="background:#f0fdf4;color:#166534;">Upcoming</span></span>
          </div>
          <?php endforeach; ?>
        </div>
      </section>
      <?php endif; ?>


      <?php /* ---- Farm setup just finished (auth/save_farm_step.php review) ---- */
      if (($_GET['setup'] ?? '') === 'done' && !$dbFailed && $farms): ?>
      <div class="vy-setup-done" role="status"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.8 2.8L16.5 9.5"/></svg><div><strong><?= h(t('dash_setup_done_title')) ?></strong><p><?= h(t('dash_setup_done_body')) ?></p></div></div>
      <?php endif; ?>

      <?php echo render_subscription_banner($conn, $userId);
      /* Farm Setup Progress (lib/farmer_dashboard.php): ONE card for every
         setup nudge — profile, free month, farm location, first crop, planting
         dates and the first listing — built from real records only and shown
         beside the farm profile. Its state is worked out here so the guidance
         strip below never repeats a step. Members without a farm keep the
         short "Getting started" checklist next to the register-your-farm
         empty state. */
      $vayumaActivation = vayuma_activation_steps($conn, $userId, (string)($_SESSION['role'] ?? 'farmer'));
      $fdSetup = ['open' => false, 'steps' => [], 'missing_planting' => [], 'active' => null, 'primary' => null, 'secondary' => null];
      try {
          $fdActSteps = $vayumaActivation['steps'] ?? [];
          $fdLocationDone = null;
          foreach ($completeness['items'] ?? [] as $fdItem) if ($fdItem['key'] === 'location') $fdLocationDone = (bool)$fdItem['done'];
          $fdSetup = vayuma_fd_setup_state([
              'profile' => isset($fdActSteps[0]) ? (bool)$fdActSteps[0]['done'] : null,
              'access' => isset($fdActSteps[1]) ? (bool)$fdActSteps[1]['done'] : null,
              'location' => $fdLocationDone,
              'crops' => $crops,
              'listings' => isset($fdActSteps[3]) ? ((bool)$fdActSteps[3]['done'] ? 1 : 0) : $marketSummary['listings'],
              'farm_id' => $farmId,
          ], $fdLang);
      } catch (Throwable $e) {
          error_log('VAYUMA farm setup card skipped: ' . get_class($e));
      }
      $fdSetupShown = !$dbFailed && $farms && !empty($fdSetup['open']);
      $vayumaChecklistOpen = ($vayumaActivation && !$vayumaActivation['all_done']) || $fdSetupShown;
      // The setup card itself renders next to the farm profile below.
      if (!$fdSetupShown && $vayumaActivation && !$vayumaActivation['all_done'] && !$farms) {
          echo vayuma_activation_checklist_render($vayumaActivation['steps']);
      }
      /* Guidance strip — next step (lib/next_steps.php): one primary action +
         at most two follow-ups from real records, right under the plan banner;
         setup steps the card/checklist already shows and the farm-registration
         step (empty state below) are skipped. */
      if (!$dbFailed) {
          echo vayuma_ns_render(vayuma_ns_steps($conn, $userId, 'farmer', [
              'lang' => $current_language ?? null,
              'skip' => array_values(array_unique(array_merge(
                  array_merge(['farm'], $vayumaChecklistOpen ? VAYUMA_NS_CHECKLIST_KEYS : []),
                  $fdSetupShown ? vayuma_fd_setup_skip_keys($fdSetup) : []
              ))),
          ]));
      }
      vayuma_trial_reminders_sync($conn, $userId);
      vayuma_ai_evaluator_sync($conn, $userId, (string)($_SESSION['role'] ?? 'farmer'));
      vayuma_ai_marketplace_signals($conn, $userId); ?>


      

      <?php /* ---- VAYUMA TRIX AI Support: availability checked at render time ---- */
      $fdAiOn = false;
      try {
          require_once __DIR__ . '/lib/farm_daily_plan.php';
          $fdAiOn = vayuma_dp_ai_available();
      } catch (Throwable $e) {
          $fdAiOn = false;
      }
      $fdAiHtml = vayuma_fd_render_ai($fdAiOn, $fdLang); ?>

      <?php if ($dbFailed): ?>
        <div class="fw-errorbox va-mb-6" role="alert">
          We could not load your farm information right now. Check your connection and <a href="farmer_dashboard.php" style="color:inherit;">refresh</a> — your records are safe on the server.
        </div>
        <?= $fdAiHtml ?>
      <?php elseif (!$farms): ?>
        <div class="fw-empty va-mb-6">
          <div class="fw-empty--icon" aria-hidden="true">🌱</div>
          <h3>Welcome to your farm workspace</h3>
          <p>Register your farm to unlock VAYUMA's guidance, weather alerts, calendar, and marketplace. Setup takes about three minutes and saves at every step.</p>
          <?php if ($verificationStatus !== null): ?>
          <p style="margin:10px 0 0;font-size:13px;color:#4A5A50;"><strong>Account verification:</strong> <?= $verificationStatus === 'verified' ? 'Verified ✓' : ($verificationStatus === 'pending' ? 'Pending review' : 'Not started') ?></p>
          <?php endif; ?>
          <a class="va-btn va-btn--primary" href="farm_setup.php?step=identity&start=1">Register your farm <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
        </div>
        <?= $fdAiHtml ?>
      <?php else: ?>
        <?php /* ---- Finish-setup nudge (real onboarding state) ---- */
        if ($progress && !(int)$progress['review_done'] && !$fdSetupShown): ?>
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

        <?php /* ---- Workspace: farm profile + setup progress (primary column) and
           the week, the marketplace and AI support (secondary column). Two
           columns only when the content pane is wide enough (container query in
           assets/css/farmer-dashboard.css); one column on phones. ---- */ ?>
        <div class="fd-workspace">
        <div class="fd-workspace__main">
        <div class="vy-dash-group" id="dash-farms">
        <h2 class="vy-dash-group__title"><?= h(t('dash_my_farms')) ?></h2>
        <?php if ($selectedFarm): ?>
        <div class="fd-farmpair">
        <?php
        /* Farm profile + Farm Setup Progress, paired: the farm's facts and what
           is left to set up. A button the setup card already offers is not
           repeated on the farm card. Profile completeness details live on
           farm.php; their open items feed the setup card. */
        $fdFarmTaken = [];
        foreach (['primary', 'secondary'] as $fdCta) if ($fdSetupShown && !empty($fdSetup[$fdCta]['href'])) $fdFarmTaken[] = $fdSetup[$fdCta]['href'];
        try {
            echo vayuma_fd_render_farm($selectedFarm, ['farms_count' => count($farms), 'taken' => $fdFarmTaken], $fdLang);
        } catch (Throwable $e) {
            error_log('VAYUMA farm profile card skipped: ' . get_class($e));
        }
        if ($fdSetupShown) echo vayuma_fd_render_setup($fdSetup, $fdLang); ?>
        </div>

        <?php if (count($farms) > 1): ?>
        <section class="fw-section">
          <div class="fw-section--head"><div><h2>All my farms</h2></div><a class="fw-more" href="my_farms.php">Manage farms <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a></div>
          <div class="fw-farmgrid">
            <?php foreach ($farms as $f): ?>
            <a class="fw-farmcard" href="farmer_dashboard.php?farm_id=<?= (int)$f['id'] ?>">
              <div class="fw-farmcard--head">
                <strong class="fd-wrap"><?= htmlspecialchars(vayuma_display_label((string)$f['farm_name'], 'Farm'), ENT_QUOTES, 'UTF-8') ?></strong>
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
            <div><h2 class="fd-wrap">Enterprises on <?= htmlspecialchars(vayuma_display_label((string)$selectedFarm['farm_name'], 'your farm'), ENT_QUOTES, 'UTF-8') ?></h2><p>From your farm records — nothing is estimated here.</p></div>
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
                <strong class="fd-wrap"><?= htmlspecialchars((string)$c['crop_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                <span>
                  <?= $c['crop_category'] === 'livestock' ? 'Livestock' : ($c['production_type'] === 'perennial' ? 'Perennial crop' : 'Seasonal crop') ?>
                  <?= vayuma_fd_valid_date($c['planting_date'] ?? null) !== null ? ' · planted ' . htmlspecialchars(vayuma_fd_date_display($c['planting_date'], $fdLang), ENT_QUOTES, 'UTF-8') : '' ?>
                  <?= vayuma_fd_valid_date($c['establishment_date'] ?? null) !== null ? ' · established ' . htmlspecialchars(vayuma_fd_date_display($c['establishment_date'], $fdLang), ENT_QUOTES, 'UTF-8') : '' ?>
                </span>
              </div>
              <span class="fw-ent--side"><?= (int)$c['is_primary'] === 1 ? '<span class="fw-tag">Main</span>' : '' ?><?= vayuma_workspace_status_chip($cropStatus['label'], $cropStatus['tone']) ?></span>
            </div>
            <?php endforeach; ?>
            <?php if (count($crops) > 6): ?><a class="fw-more" style="font-size:13px;font-weight:700;color:var(--va-primary);text-decoration:none;" href="crops_enterprises.php?farm_id=<?= $farmId ?>">View all <?= count($crops) ?> enterprises <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a><?php endif; ?>
          </div>
          <?php endif; ?>
        </section>
        <?php $personalized = $personalized ?? []; if ($personalized): ?>
        <section class="fw-section va-mb-6">
          <div class="fw-section--head">
            <div><h2>For Your Crops</h2><p>Tailored guidance based on what you grow on this farm.</p></div>
          </div>
          <div style="display:grid;gap:10px;">
            <?php foreach ($personalized as $p): ?>
            <div class="m-intel-card">
              <span class="fc-chip <?= $p['chip'] ?>"><?= htmlspecialchars($p['chipLabel'], ENT_QUOTES, 'UTF-8') ?></span>
              <strong class="va-text-sm"><?= htmlspecialchars($p['title'], ENT_QUOTES, 'UTF-8') ?></strong>
              <p class="va-text-sm" style="margin:0;"><?= htmlspecialchars($p['body'], ENT_QUOTES, 'UTF-8') ?></p>
              <div class="m-intel-card--actions">
                <a class="va-btn va-btn--primary va-btn--sm" href="<?= htmlspecialchars($p['url'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($p['action'], ENT_QUOTES, 'UTF-8') ?></a>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
        </section>
        <?php endif; ?>

        <?php endif; ?>

      <?php /* ---- Crop calendar (real records only). Day chips carry scheduled farm
         items only; weather stays in the single Weather & Spray Advisory. ---- */
      require_once __DIR__ . '/lib/farm_agro.php';
      $agroHtml = '';
      if (!$dbFailed) {
          try {
              if ($selectedFarm && $crops) {
                  $agroWeather = vayuma_agro_weather($conn, $selectedFarm, ['network' => false]);
                  $agroModel = vayuma_agro_model($conn, $userId, $selectedFarm, $crops, $agroWeather,
                      isset($_GET['crop']) ? (int)$_GET['crop'] : null,
                      isset($_GET['day']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET['day']) ? (string)$_GET['day'] : null);
                  if ($agroModel) $agroHtml = vayuma_agro_render($agroModel, ['csrf' => (string)$_SESSION['vayuma_csrf_token']]);
              }
              // No crops yet: the Farm Setup Progress card owns that state.
          } catch (Throwable $e) {
              error_log('VAYUMA farmer agro module unavailable: ' . get_class($e));
              $agroHtml = '';
          }
      }
      if ($agroHtml !== ''): ?>
      <link rel="stylesheet" href="assets/css/farmer-agro.css?v=4">
      <?= $agroHtml ?>
      <script src="assets/js/farmer-agro.js?v=1" defer></script>
      <?php endif; ?>
        </div>
        </div>

        <div class="fd-workspace__side">
        <?php /* ---- Marketplace (real produce_listings + orders). No listings and no
           buyer requests: one compact "No produce listed yet" card instead of a
           grid of zero-count categories; category counts once listings exist. */
        $fdMarketMode = $totalListings === null ? 'unavailable' : vayuma_fd_market_mode($marketSummary);
        if ($fdMarketMode !== 'active'): ?>
        <?= vayuma_fd_render_market_empty($fdMarketMode, $fdLang) ?>
        <?php else: ?>
        <section class="fw-section fd-market" id="fd-market" data-fd-market="active">
          <div class="fw-section--head">
            <div><h2>Marketplace activity</h2><p>Your real listings and buyer requests — nothing estimated.</p></div>
            <a class="fw-more" href="my_produce.php">Manage listings <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
          </div>
          <?= vayuma_workspace_summary_row([
              vayuma_workspace_summary_card('marketplace', 'Active listings', $marketSummary['listings'] !== null ? (string)$marketSummary['listings'] : '—', 'my_produce.php', $marketSummary['listings'] === null ? 'Listings count unavailable right now' : 'Produce currently marked available'),
              vayuma_workspace_summary_card('orders', 'Buyer requests', $marketSummary['requests'] !== null ? (string)$marketSummary['requests'] : '—', 'seller_orders.php', $marketSummary['requests'] !== null && $marketSummary['requests'] > 0 ? 'Awaiting your acceptance' : 'Produce requests from buyers'),
          ]) ?>
          <?= vayuma_workspace_quick_actions([['crops', vayuma_fd_tr('fd_mk_sell', $fdLang), 'add_produce.php'], ['marketplace', vayuma_fd_tr('fd_mk_browse', $fdLang), 'market_connect.php']]) ?>
          <?= vayuma_fd_render_categories($categoryStats, $fdLang) ?>
        </section>
        <?php endif; ?>
        <?= $fdAiHtml ?>
        </div>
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
              <time><?= htmlspecialchars(vayuma_fd_date_display($a['created_at'] ?? null, $fdLang), ENT_QUOTES, 'UTF-8') ?></time>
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

      <?php /* ---- Contextual intelligence preview (real recommendations). A
         "list your produce" suggestion is left out while the Farm Setup Progress
         card is already asking for the first listing. ---- */
      $fdListingOpen = false;
      if ($fdSetupShown) foreach ($fdSetup['steps'] as $fdStep) if ($fdStep['key'] === 'listing' && !$fdStep['done']) $fdListingOpen = true;
      if ($fdListingOpen) $dashRecs = array_values(array_filter($dashRecs, static fn($r) => strpos((string)($r['dedupe_key'] ?? ''), 'listing_opportunity') !== 0)); ?>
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

      <?php endif; ?>

      <?php /* ---- Quick actions: at most six, none repeating the header, the hero
         links or a card above ---- */
      $fdTaken = ['my_farms.php', 'calendar.php', 'add_produce.php', 'market_connect.php', 'weather.php', 'farm_setup.php?step=identity&intent=new', 'notifications.php', 'feature_access.php?feature=ai'];
      foreach (['primary', 'secondary'] as $fdCta) if ($fdSetupShown && !empty($fdSetup[$fdCta]['href'])) $fdTaken[] = $fdSetup[$fdCta]['href'];
      if (!$fdSetupShown && $vayumaActivation && !$vayumaActivation['all_done'] && !$farms) {
          foreach ($vayumaActivation['steps'] as $fdStep) if (empty($fdStep['done']) && !empty($fdStep['url'])) $fdTaken[] = (string)$fdStep['url'];
      }
      if ($farms && $selectedFarm) {
          $fdTaken[] = 'farm_edit.php?id=' . $farmId;
          $fdTaken[] = 'crops_enterprises.php?farm_id=' . $farmId;
      }
      if (!$dbFailed && $farms && ($fdMarketMode ?? '') === 'active') { $fdTaken[] = 'my_produce.php'; $fdTaken[] = 'seller_orders.php'; }
      if (!$fdAiOn) $fdTaken[] = 'help_support.php';
      if ($dashRecs) $fdTaken[] = 'intelligence.php';
      echo vayuma_fd_render_quick(vayuma_fd_quick_actions(vayuma_fd_quick_candidates($farmId, $fdLang), $fdTaken), $fdLang);

      /* ---- Farm tools: profile-based guidance pages, kept as one small row
         under Quick actions (no weather or setup content repeated here). ---- */
      $fdScoreNote = $fdLang === 'sw'
          ? 'Alama ya kilimo ni makadirio kutokana na wasifu wa shamba lako, si kipimo cha shambani.'
          : 'Farming score is an estimate based on your farm profile, not a field measurement.'; ?>
      <nav class="fd-tools" aria-labelledby="fd-tools-title">
        <h2 class="fd-tools__title" id="fd-tools-title"><?= vayuma_fd_h(vayuma_fd_tr('fd_tools_title', $fdLang)) ?></h2>
        <ul class="fd-tools__list">
          <li><a href="climate.php"><?= vayuma_fd_sprite('weather') ?><span><?= vayuma_fd_h(vayuma_fd_tr('fd_tools_climate', $fdLang)) ?></span></a></li>
          <li><a href="farming_score.php"><?= vayuma_fd_sprite('target') ?><span><?= vayuma_fd_h(vayuma_fd_tr('fd_tools_score', $fdLang)) ?></span></a></li>
          <li><a href="crop_opportunities.php"><?= vayuma_fd_sprite('maize') ?><span><?= vayuma_fd_h(vayuma_fd_tr('fd_tools_opps', $fdLang)) ?></span></a></li>
        </ul>
        <p class="fd-tools__note"><?= vayuma_fd_h($fdScoreNote) ?></p>
      </nav>

    </div>
  </div>
</main>

<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<script src="frontend/js/farm-workspace.js?v=1" defer></script>
<?php require __DIR__ . '/includes/recommendations_drawer.php'; ?>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
