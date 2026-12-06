<?php
/**
 * VAYUMA — Farmer Dashboard ("Emerald Obsidian" AgriTech Bento Workspace).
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
require_once __DIR__ . '/lib/notification_center.php';
require_once __DIR__ . '/includes/dashboard_sync.php';

if (!isset($_SESSION["user_id"]) || $_SESSION["logged_in"] !== true) {
    header("Location: login.php");
    exit;
}
if (!isset($_SESSION["role"]) || $_SESSION["role"] !== "farmer") {
    header("Location: dashboard.php");
    exit;
}

/* Phase 1 gate: farmers who never completed setup resume the persisted
   wizard at their saved step; completed accounts bypass straight through.
   ?skip_onboarding=1 records an explicit session bypass. The gate is
   inactive until the setup/sync schema is migrated (pre-migration
   behaviour is unchanged). */
if (($_GET['skip_onboarding'] ?? '') === '1') {
    $_SESSION['setup_bypass'] = 1;
    header('Location: farmer_dashboard.php');
    exit;
}
if (empty($_SESSION['setup_bypass'])) {
    $setupGate = vayuma_setup_gate_state($conn, (int)$_SESSION['user_id']);
    if ($setupGate !== null && empty($setupGate['setup_completed_at'])) {
        header('Location: setup_wizard.php?step=' . $setupGate['setup_current_step']);
        exit;
    }
}

$userId = (int)$_SESSION["user_id"];
$full_name = $_SESSION["full_name"] ?? "Farmer";
$userRole = (string)$_SESSION["role"];
$activePage = basename($_SERVER['PHP_SELF']);

/* Grouped left sidebar: max 3 groups, zero duplicates with topbar/Quick Actions. */
$navGroups = [
    'FARM WORKSPACE' => [
        'Overview' => 'farmer_dashboard.php',
        'My Farms' => 'my_farms.php',
        'Crops & Enterprises' => 'crops_enterprises.php',
        'Farm Calendar' => 'calendar.php',
        'Crop Health' => 'crop_health.php',
    ],
    'MARKET & FINANCE' => [
        'Marketplace' => 'market_connect.php',
        'List Produce' => 'add_produce.php',
        'Expenses & Ledger' => 'expenses.php',
        'Government Schemes' => 'schemes.php',
    ],
    /* Profile & Settings is intentionally absent: the sidebar renders it once via the
       shared category link (same destination as the account menu), and skips any
       profile.php entry declared here. */
    'ACCOUNT & TOOLS' => [
        'VAYUMA TRIX AI' => 'feature_access.php?feature=ai',
        'Subscription' => 'subscription.php',
        'Help & Support' => 'help_support.php',
    ],
];
$navLinks = array_merge(...array_values($navGroups));
$hideSidebarSubscriptionBtn = true;

// ── Category stats for farmer listings ──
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
} catch (Throwable $e) {
    error_log('Farmer listing metrics unavailable: ' . $e->getMessage());
    $categoryStats = [];
    $totalListings = null;
}

/* ---------- Workspace data loaded prior to topbar shell ---------- */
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

/* Topbar stays minimal: brand left, EN|SW + bell + profile chip right.
   The farm context pill is intentionally gone — the workspace bar below owns
   the greeting and the farm switcher. */
$bootSkeleton = 'farmer';
$topbarLanguage = 'compact';
$hideNonStaffTopbarEntry = true;
$hideTopbarTrialPill = true;
$showTopbarProfilePill = true;
$fdShell = true;
$GLOBALS['vayumaNcSetupPush'] = false;
require_once __DIR__ . '/includes/ui_simple.php';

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
} catch (Throwable $e) {
    $verificationStatus = null;
}

$crops = $farmId > 0 ? vayuma_farm_crops($conn, $farmId) : [];
$progress = null;
try {
    $stmt = $conn->prepare('SELECT current_step, identity_done, location_done, baseline_done, review_done, active_farm_id, agronomic_consent_at FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $progress = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
    }
} catch (Throwable $e) {
    $progress = null;
}
$completeness = $selectedFarm ? vayuma_farm_completeness($selectedFarm, null, [], $progress) : null;
if ($selectedFarm) {
    try {
        $locStmt = $conn->prepare('SELECT farm_id, county_id, county_name, sub_county_name, ward_name, village, location_source FROM farm_locations WHERE farm_id=? LIMIT 1');
        if ($locStmt) {
            $locStmt->bind_param('i', $farmId);
            $locStmt->execute();
            $selLoc = $locStmt->get_result()->fetch_assoc() ?: null;
            $locStmt->close();
            $completeness = vayuma_farm_completeness($selectedFarm, $selLoc, $crops, $progress);
        }
    } catch (Throwable $e) {
        /* completeness stays partial rather than lying */
    }
}

$activities = vayuma_recent_farm_activities($conn, $userId, 5);
$marketSummary = ['listings' => null, 'requests' => null];
$recentNotifications = [];
if (!$dbFailed) {
    $marketSummary = vayuma_farmer_marketplace_summary($conn, $userId);
    try {
        $recentNotifications = vayuma_notifications_list($conn, $userId, 3) ?: [];
    } catch (Throwable $e) {
        $recentNotifications = [];
    }
}

/* Calendar priorities, unread count & pending recommendations. Every dashboard
   date anchors to Africa/Nairobi (EAT) — never the server zone. */
require_once __DIR__ . '/lib/agronomy_scheduler.php';
$fdEatToday = new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi'));
$fdTodayIso = $fdEatToday->format('Y-m-d');
$fdWindowStart = $fdEatToday->modify('-30 days')->format('Y-m-d');
$fdWindowEnd = $fdEatToday->modify('+7 days')->format('Y-m-d');
$cal = [];
$priorities = ['due_today' => [], 'overdue' => [], 'upcoming' => []];
$dashRecs = [];
$unread = 0;
if (!$dbFailed && $farmId > 0) {
    try {
        $cal = vayuma_calendar_activities($conn, $userId, $farmId, null, null, null, null, $fdWindowStart, $fdWindowEnd, 300) ?? [];
        foreach ($cal as $a) {
            $st = $a['effective_status'];
            if ($st === 'overdue') $priorities['overdue'][] = $a;
            elseif ($st === 'due_today') $priorities['due_today'][] = $a;
            elseif ($st === 'due_soon' || ($st === 'scheduled' && $a['scheduled_date'] <= $fdWindowEnd)) $priorities['upcoming'][] = $a;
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
            $recsStmt->bind_param('i', $userId);
            $recsStmt->execute();
            $dashRecs = $recsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $recsStmt->close();
        }
    } catch (Throwable $e) {
        error_log('VAYUMA dashboard recommendations card skipped: ' . substr($e->getMessage(), 0, 160));
    }
}

if (empty($_SESSION['vayuma_csrf_token'])) $_SESSION['vayuma_csrf_token'] = bin2hex(random_bytes(32));
$fdLang = vayuma_fd_lang($current_language ?? null);
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$greetName = trim($full_name) !== '' ? $full_name : 'Farmer';
$firstName = trim((string)(explode(' ', $greetName)[0] ?? $greetName));

/* Setup progress state */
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

/* Sync trial reminders, deterministic evaluators & marketplace demand signals */
vayuma_trial_reminders_sync($conn, $userId);
vayuma_ai_evaluator_sync($conn, $userId, (string)($_SESSION['role'] ?? 'farmer'));
vayuma_ai_marketplace_signals($conn, $userId);

/* Daily checklist + AI Support availability */
$fdAiOn = false;
$dailyPlanHtml = '';
$dailyPlanExcludeIds = [];
$dailyPlanCount = 0;
$dpState = null;
try {
    require_once __DIR__ . '/lib/farm_daily_plan.php';
    $fdAiOn = vayuma_dp_ai_available();
    if (!$dbFailed && $selectedFarm && $farmId > 0) {
        $dpState = vayuma_daily_plan_ensure($conn, $userId, $farmId, [
            'farm' => $selectedFarm,
            'crops' => $crops,
            'network' => false,
        ]);
    }
} catch (Throwable $e) {
    error_log('VAYUMA daily plan card skipped: ' . get_class($e));
    $fdAiOn = false;
}

/* Proactive farm intelligence: Check-out strip + daily To-Dos + Explore.
   Ensured here (after the plan, so KB twins of plan items are deduped) and
   rendered above the grid (strip) and in ROW 1 (To-Dos inside the hub schedule card).
   The plan widget renders after this so its sibling note knows the To-Do
   count; failures degrade to no intelligence block, never a broken page. */
$intelStripHtml = '';
$intelTodos = [];
$intelExplore = [];
$intelPersisted = false;
$intelExperience = 'beginner';
$intelPlanOpen = 0;
$intelPlanKeys = [];
try {
    require_once __DIR__ . '/lib/farm_intelligence.php';
    if (!$dbFailed && $selectedFarm && $farmId > 0) {
        foreach ((array)($dpState['items'] ?? []) as $dpItem) {
            if (!empty($dpItem['item_key'])) $intelPlanKeys[] = (string)$dpItem['item_key'];
            if ((string)($dpItem['msg_key'] ?? '') === 'dp_crop_nodate') continue;
            if (empty($dpItem['done'])) $intelPlanOpen++;
        }
        $intelProfile = vayuma_intel_profile($conn, $userId);
        $intelExperience = (string)($intelProfile['experience_level'] ?? 'beginner');
        $intelDate = vayuma_intel_today();
        $intelWx = vayuma_intel_weather_day($conn, $selectedFarm, $intelDate);
        $intelTodoState = vayuma_intel_ensure_todos($conn, $userId, $farmId, [
            'farm' => $selectedFarm, 'crops' => $crops, 'weather' => $intelWx,
            'date' => $intelDate, 'profile' => $intelProfile,
            'plan_keys' => $intelPlanKeys, 'lang' => $current_language ?? null,
        ]);
        $intelNudgeState = vayuma_intel_ensure_nudges($conn, $userId, $farmId, [
            'farm' => $selectedFarm, 'crops' => $crops, 'weather' => $intelWx,
            'date' => $intelDate, 'profile' => $intelProfile, 'lang' => $current_language ?? null,
        ]);
        if (!empty($intelTodoState['ok'])) {
            $intelTodos = (array)($intelTodoState['todos'] ?? []);
            $intelPersisted = !empty($intelTodoState['persisted']);
        }
        if (!empty($intelNudgeState['ok'])) {
            $intelExplore = (array)($intelNudgeState['explore'] ?? []);
            $intelStripHtml = vayuma_intel_render_strip((array)($intelNudgeState['check_out'] ?? []), [
                'csrf' => (string)$_SESSION['vayuma_csrf_token'], 'farm_id' => $farmId,
                'lang' => $current_language ?? null, 'persisted' => !empty($intelNudgeState['persisted']),
            ]);
        }
    }
} catch (Throwable $e) {
    error_log('VAYUMA intelligence block skipped: ' . get_class($e));
    $intelStripHtml = '';
    $intelTodos = [];
    $intelExplore = [];
}
$intelOpenCount = 0;
foreach ($intelTodos as $intelTodoRow) {
    if (($intelTodoRow['status'] ?? 'pending') !== 'completed') $intelOpenCount++;
}
try {
    if (!empty($dpState['ok']) && !empty($dpState['plan'])) {
        $dpAiConsent = !empty($progress['agronomic_consent_at']);
        $dailyPlanHtml = vayuma_daily_plan_render($dpState, [
            'csrf' => (string)$_SESSION['vayuma_csrf_token'],
            'ai' => $fdAiOn && $dpAiConsent,
            'sibling_open' => $intelOpenCount,
        ]);
        foreach ((array)($dpState['items'] ?? []) as $dpItem) {
            if ((string)($dpItem['msg_key'] ?? '') === 'dp_crop_nodate') continue;
            $dailyPlanCount++;
            if (!empty($dpItem['activity_id'])) $dailyPlanExcludeIds[] = (int)$dpItem['activity_id'];
        }
    }
} catch (Throwable $e) {
    error_log('VAYUMA daily plan render skipped: ' . get_class($e));
}
$fdAiHtml = vayuma_fd_render_ai($fdAiOn, $fdLang);

/* Trust badge HTML for Farm Hero Card */
$trustBadgeHtml = '';
if ($verificationStatus !== null) {
    $trust_status = $verificationStatus ?? 'unverified';
    $trust_label = $verificationStatus === 'verified' ? 'Verified' : ($verificationStatus === 'pending' ? 'Verification pending' : 'Unverified');
    ob_start();
    require __DIR__ . '/includes/trust_badge.php';
    $trustBadgeHtml = (string)ob_get_clean();
}

/* Greeting string */
$hourEastAfrica = (int)(new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('G');
$greetKey = $hourEastAfrica < 12 ? 'fd_greet_morning' : ($hourEastAfrica < 17 ? 'fd_greet_afternoon' : 'fd_greet_evening');
$heroGreeting = vayuma_fd_tr($greetKey, $fdLang, $firstName);
?>

<style>
  html { scroll-behavior: auto; }
  body { overflow-anchor: none; }
</style>

<main class="va-page-main fd-bento-page" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid" data-va-drawer-until="1023">
    <?php if ($userId > 0): ?>
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <?php endif; ?>

    <div class="va-main--content fd-dash" style="min-width:0;">
      <link rel="stylesheet" href="frontend/css/farm-workspace.css?v=3">
      <link rel="stylesheet" href="frontend/css/elevate.css?v=3">
      <link rel="stylesheet" href="assets/css/daily-plan.css?v=3">
      <link rel="stylesheet" href="assets/css/today-hub.css?v=5">
      <link rel="stylesheet" href="assets/css/farmer-dashboard.css?v=6">

      <?php if (!empty($_SESSION['registration_success'] ?? false)): ?>
      <div class="vy-toast-banner va-mb-4" role="status" aria-label="Welcome">
        <div>
          <strong>Welcome to VAYUMA TRIX, <?= $h($greetName) ?>!</strong>
          <p>Your workspace is ready. Register your farm to unlock weather advisories, crop schedules, and buyer matching.</p>
        </div>
        <a href="onboarding/step.php" class="va-btn va-btn--primary va-btn--sm">Register your farm</a>
      </div>
      <?php unset($_SESSION['registration_success']); ?>
      <?php endif; ?>

      <header class="vy-workspace-bar">
        <div class="vy-workspace-bar__left">
          <h1 class="vy-workspace-bar__title"><?= $h($heroGreeting) ?></h1>
          <?php if (!$selectedFarm && $trustBadgeHtml !== ''): ?><?= $trustBadgeHtml ?><?php endif; ?>
        </div>
        <div class="vy-workspace-bar__right">
          <?php if (count($farms) > 1): ?>
          <form method="GET" action="farmer_dashboard.php" class="fw-farmselect">
            <label for="fwFarmSelect" class="vy-sr">Selected farm</label>
            <select id="fwFarmSelect" name="farm_id" data-base="farmer_dashboard.php" class="vy-input vy-input--select">
              <?php foreach ($farms as $f): ?>
              <option value="<?= (int)$f['id'] ?>" <?= (int)$f['id'] === $farmId ? 'selected' : '' ?>><?= $h(vayuma_display_label((string)$f['farm_name'], 'Farm')) ?></option>
              <?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="va-btn va-btn--outline va-btn--sm">Switch</button></noscript>
          </form>
          <?php endif; ?>
          <a class="va-btn va-btn--outline va-btn--sm" href="farm_setup.php?step=identity&intent=new">+ Add farm</a>
        </div>
      </header>

      <?php $setupBanner = ($_GET['setup'] ?? '') === 'complete' ? 'complete' : (($_GET['setup'] ?? '') === 'done' ? 'done' : null); ?>
      <?php if ($setupBanner !== null && !$dbFailed && $farms): ?>
      <div class="vy-setup-done" role="status">
        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.8 2.8L16.5 9.5"/></svg>
        <div><strong><?= h(t($setupBanner === 'complete' ? 'su_done_title' : 'dash_setup_done_title')) ?></strong><p><?= h(t($setupBanner === 'complete' ? 'su_done_body' : 'dash_setup_done_body')) ?></p></div>
      </div>
      <?php endif; ?>

      <?php
      /* Subscription banner: the active-trial strip is suppressed here because the
         sticky topbar already carries the "Free Trial: X days left" pill linking to
         subscription.php; payment-due / expired / claimable states still render. */
      echo render_subscription_banner($conn, $userId, false, ['hide_active_trial' => true]);

      if (!$fdSetupShown && $vayumaActivation && !$vayumaActivation['all_done'] && !$farms) {
          echo vayuma_activation_checklist_render($vayumaActivation['steps']);
      }
      if (!$dbFailed && !$farms) {
          echo vayuma_ns_render(vayuma_ns_steps($conn, $userId, 'farmer', [
              'lang' => $current_language ?? null,
              'skip' => array_values(array_unique(array_merge(
                  array_merge(['farm'], $vayumaChecklistOpen ? VAYUMA_NS_CHECKLIST_KEYS : []),
                  $fdSetupShown ? array_merge(['crop', 'planting', 'listing'], vayuma_fd_setup_skip_keys($fdSetup)) : []
              ))),
          ]));
      }
      ?>

      <?php if ($dbFailed): ?>
        <div class="fw-errorbox va-mb-6" role="alert">
          We could not load your farm information right now. Check your connection and <a href="farmer_dashboard.php" style="color:inherit;">refresh</a> — your records are safe on the server.
        </div>
        <?= $fdAiHtml ?>
      <?php elseif (!$farms): ?>
        <div class="vy-bento-card vy-empty-hero va-mb-6">
          <h3>Welcome to your farm workspace</h3>
          <p>Register your farm to unlock VAYUMA's weather &amp; spray advisories, crop calendar, and verified buyer marketplace. Setup takes about three minutes and saves at every step.</p>
          <div class="vy-card-actions">
            <a class="va-btn va-btn--primary" href="farm_setup.php?step=identity&start=1">Register your farm</a>
          </div>
        </div>
        <?= $fdAiHtml ?>
        <?php if ($totalListings === null): ?>
        <?= vayuma_fd_render_market_empty('unavailable', $fdLang) ?>
        <?php endif; ?>
      <?php else: ?>

        <?php if ($intelStripHtml !== ''): ?>
        <?= $intelStripHtml ?>
        <?php endif; ?>

        <?php
        /* =====================================================================
           ROW 2 (7 Cols + 5 Cols): Farm Hero Card | Farm Setup Progress (or Season Objectives if setup 100%)
           ===================================================================== */
        require_once __DIR__ . '/lib/farm_objectives.php';
        $objectiveNotice = (string)($_SESSION['objective_notice'] ?? '');
        $objectiveNoticeError = (string)($_SESSION['objective_notice_error'] ?? '');
        unset($_SESSION['objective_notice'], $_SESSION['objective_notice_error']);
        if ($objectiveNotice !== '') echo '<div class="va-toast va-toast--success" role="status"><div class="va-toast--msg">' . h($objectiveNotice) . '</div></div>';
        if ($objectiveNoticeError !== '') echo '<div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg">' . h($objectiveNoticeError) . '</div></div>';
        $objectivesHtml = vayuma_objectives_render($conn, $userId, $farms);
        ?>
        <?php /* ---- Season objectives (farmer-reported, motivating tracker) ---- */ ?>
        <div class="vy-bento-grid fd-workspace" id="dash-farms">
          <?php
          /* =====================================================================
             ROW 1: Today First — Checklist, Weather & 7-Day Strip (moved above the farm pair)
             ===================================================================== */
          /* $fdTodayIso comes from the EAT-anchored base above (single source). */
          $fdPlantingCovered = $fdSetupShown && in_array('planting', vayuma_fd_setup_skip_keys($fdSetup), true);
          $mergedCalRows = array_merge($priorities['overdue'], $priorities['due_today'], $priorities['upcoming']);
          /* Merged Today & Next 7 Days timeline from real calendar rows; the bare
             body embeds in the hub schedule card (its heading lives in the hub). */
          $fdCategoryLabel = function_exists('vayuma_activity_category_label') ? 'vayuma_activity_category_label' : null;
          $fdTl = vayuma_fd_timeline([
              'activities' => $mergedCalRows ?: $cal,
              'today' => $fdTodayIso,
              'exclude_ids' => $dailyPlanExcludeIds,
              'missing_planting' => $fdSetup['missing_planting'] ?? vayuma_fd_crops_missing_planting($crops),
              'planting_prompt' => !$fdPlantingCovered,
              'farm_id' => $farmId,
          ], $fdLang);
          $scheduleTasksHtml = vayuma_fd_render_timeline($fdTl, $dailyPlanHtml, $fdLang, $fdCategoryLabel, ['bare' => true, 'farm_id' => $farmId]);

          /* Farm To-Dos ride inside the hub schedule card, below the checklist.
             The rest-day line only renders when plan + scheduled rows are free. */
          $intelTodosHtml = '';
          if ($intelTodos || $intelExplore) {
              try {
                  $intelTodosHtml = vayuma_intel_render_todos($intelTodos, [
                      'csrf' => (string)$_SESSION['vayuma_csrf_token'], 'farm_id' => $farmId,
                      'lang' => $current_language ?? null, 'experience' => $intelExperience,
                      'persisted' => $intelPersisted, 'explore' => $intelExplore,
                      'plan_open' => $intelPlanOpen + (int)($fdTl['count'] ?? 0),
                  ]);
              } catch (Throwable $e) {
                  error_log('VAYUMA intelligence todos skipped: ' . get_class($e));
                  $intelTodosHtml = '';
              }
          }
          $scheduleTasksHtml .= $intelTodosHtml;

          /* Strict live farm weather: registered-farm coords (stored GPS, else a
             one-time geocode of the saved town that persists to farm_locations,
             else the saved county centroid), then ONE exact-spec Open-Meteo
             fetch. Failures degrade to the explicit unavailable card — the
             dashboard never shows seasonal normals or dummy figures. */
          $syncOpenCount = 0;
          $liveWxPayload = null;
          try {
              require_once __DIR__ . '/lib/farm_weather_live.php';
              $fdSelLoc = null;
              try {
                  $fdLocStmt = $conn->prepare('SELECT farm_id, county_id, county_name, sub_county_name, ward_name, village, latitude, longitude, location_source FROM farm_locations WHERE farm_id=? LIMIT 1');
                  if ($fdLocStmt) {
                      $fdLocStmt->bind_param('i', $farmId);
                      $fdLocStmt->execute();
                      $fdSelLoc = $fdLocStmt->get_result()->fetch_assoc() ?: null;
                      $fdLocStmt->close();
                  }
              } catch (Throwable $fdLocError) {
                  $fdSelLoc = null;
              }
              $liveCoords = vayuma_livewx_ensure_farm_coords($conn, $farmId, is_array($selectedFarm) ? $selectedFarm : [], $fdSelLoc);
              $liveWx = null;
              if ($liveCoords['lat'] !== null && $liveCoords['lon'] !== null) {
                  $liveWx = vayuma_livewx_fetch((float)$liveCoords['lat'], (float)$liveCoords['lon']);
              }
              $liveWxPayload = ['wx' => $liveWx, 'coords' => $liveCoords];
          } catch (Throwable $liveWxError) {
              error_log('VAYUMA live weather unavailable: ' . get_class($liveWxError));
              $liveWxPayload = null;
          }

          $todayHubHtml = '';
          try {
              require_once __DIR__ . '/lib/today_hub.php';
              $todayHubHtml = vayuma_td_render_hub(
                  vayuma_td_hub_state($conn, $userId, $current_language ?? null, ['csrf' => (string)$_SESSION['vayuma_csrf_token']]),
                  [
                      'schedule_html' => $scheduleTasksHtml,
                      'schedule_title' => vayuma_fd_tr('fd_bento_schedule', $fdLang),
                      // Open checklist items below: the day preview only calls
                      // today a "Rest day" when this is zero too.
                      'today_open' => $intelPlanOpen + $intelOpenCount + $syncOpenCount,
                      // Strict live card replaces the multi-place widget body.
                      'live' => $liveWxPayload,
                  ]
              );
          } catch (Throwable $e) {
              error_log('VAYUMA today hub unavailable: ' . get_class($e));
              $todayHubHtml = '';
          }
          if ($todayHubHtml !== ''): ?>
          <div id="dash-calendar">
            <?= $todayHubHtml ?>
            <script src="assets/js/today-hub.js?v=5" defer></script>
            <?php if ($dailyPlanHtml !== ''): ?>
            <script src="assets/js/daily-plan.js?v=3" defer></script>
            <?php endif; ?>
            <?php if ($intelTodosHtml !== '' || $intelStripHtml !== ''): ?>
            <script src="assets/js/farm-intelligence.js?v=1" defer></script>
            <?php endif; ?>
          </div>
          <?php endif; ?>
          <div class="vy-bento-row vy-bento-row--7-5">
          <div class="fd-farmpair">
            <div class="vy-bento-col-7 fd-workspace__main">
              <?php if ($selectedFarm):
                $fdFarmTaken = [];
                foreach (['primary', 'secondary'] as $fdCta) if ($fdSetupShown && !empty($fdSetup[$fdCta]['href'])) $fdFarmTaken[] = $fdSetup[$fdCta]['href'];
                try {
                    echo vayuma_fd_render_farm($selectedFarm, [
                        'farms_count' => count($farms),
                        'taken' => $fdFarmTaken,
                        'badge_html' => $trustBadgeHtml,
                    ], $fdLang);
                } catch (Throwable $e) {
                    error_log('VAYUMA farm profile card skipped: ' . get_class($e));
                }
              endif; ?>
            </div>
            <div class="vy-bento-col-5 fd-workspace__side">
              <?php if ($fdSetupShown): ?>
                <?= vayuma_fd_render_setup($fdSetup, $fdLang) ?>
              <?php else: ?>
                <section class="vy-bento-card vy-objectives-card" id="dash-objectives" aria-label="Season objectives">
                  <?= $objectivesHtml ?>
                </section>
              <?php endif; ?>
            </div>
          </div>
          </div>


          <?php
          /* =====================================================================
             ROW 3 (7 Cols + 5 Cols): Active Crops & Enterprises | Season Objectives (or Recent Activity & Alerts)
             ===================================================================== */
          $cropStageMap = [];
          foreach ($crops as $fdCropIdx => $c) {
              $cid = (int)($c['id'] ?? 0);
              if ($cid > 0) $cropStageMap[$cid] = vayuma_crop_display_status($c);
              /* Zero-dates ('0000-00-00') and NULL never reach the enterprise cards. */
              if (vayuma_fd_valid_date($c['planting_date'] ?? null) === null) $crops[$fdCropIdx]['planting_date'] = null;
          }
          ?>
          <div class="vy-bento-row vy-bento-row--7-5">
            <?= vayuma_fd_render_enterprises_bento($farmId, $crops, $cropStageMap, $fdLang) ?>

            <?php if ($fdSetupShown): ?>
            <section class="vy-bento-card vy-bento-col-5 vy-objectives-card" id="dash-objectives" aria-label="Season objectives">
              <?= $objectivesHtml ?>
            </section>
            <?php else: ?>
            <section class="vy-bento-card vy-bento-col-5 vy-activity-card" id="dash-activity" aria-labelledby="fd-act-title">
              <header class="vy-card-header">
                <h2 class="vy-card-title" id="fd-act-title"><?= h(t('dash_activity')) ?></h2>
                <a class="vy-text-cta" href="notifications.php">All alerts →</a>
              </header>
              <?php if ($activities): ?>
              <ul class="vy-clean-feed">
                <?php foreach (array_slice($activities, 0, 4) as $a):
                  $actLabel = vayuma_activity_label((string)$a['activity_type']);
                  $actDetail = vayuma_activity_detail((string)$a['activity_type'], $a['description'] ?? null);
                ?>
                <li>
                  <span class="vy-dot vy-dot--emerald" aria-hidden="true"></span>
                  <div class="vy-clean-feed__body">
                    <strong><?= $h($actLabel) ?></strong>
                    <?php if ($actDetail !== ''): ?><span><?= $h($actDetail) ?></span><?php endif; ?>
                  </div>
                  <time class="tnum"><?= $h(vayuma_fd_date_display($a['created_at'] ?? null, $fdLang)) ?></time>
                </li>
                <?php endforeach; ?>
              </ul>
              <?php elseif ($recentNotifications): ?>
              <ul class="vy-clean-feed">
                <?php foreach ($recentNotifications as $rn):
                  /* Same deep-link destination as notifications.php (plan, order, farm,
                     activity, subscription) instead of routing every item to the centre. */
                  $rnPresented = function_exists('vayuma_nc_present') ? vayuma_nc_present($rn) : null;
                  $rnUrl = is_array($rnPresented) ? (string)($rnPresented['url'] ?? '') : '';
                  $rnAction = is_array($rnPresented) ? (string)($rnPresented['action_label'] ?? '') : '';
                ?>
                <li>
                  <span class="vy-dot <?= empty($rn['read_at']) ? 'vy-dot--amber' : 'vy-dot--slate' ?>" aria-hidden="true"></span>
                  <div class="vy-clean-feed__body">
                    <strong><?= $h(mb_substr((string)$rn['title'], 0, 70)) ?></strong>
                    <span><?= $h(mb_substr((string)$rn['body'], 0, 95)) ?></span>
                    <?php if ($rnUrl !== '' && $rnAction !== ''): ?><a class="vy-clean-feed__action" href="<?= $h($rnUrl) ?>"><?= $h($rnAction) ?> →</a><?php endif; ?>
                  </div>
                </li>
                <?php endforeach; ?>
              </ul>
              <?php else: ?>
              <p class="vy-card-copy">Farm updates, planting logs, and advisories appear here as your season progresses.</p>
              <?php endif; ?>
            </section>
            <?php endif; ?>
          </div>

          <?php
          /* =====================================================================
             ROW 4 (4 Cols + 4 Cols + 4 Cols): Marketplace | Quick Actions (2x3) | Farm Tools
             ===================================================================== */
          $bentoMarketSummary = $totalListings === null ? ['listings' => null, 'requests' => null] : $marketSummary;
          /* ---- Marketplace (real produce_listings + orders). No listings and no
             buyer requests: one compact empty card instead of zero-count tiles;
             category counts appear once listings exist. */
          $bentoMarketMode = vayuma_fd_market_mode($bentoMarketSummary);
          ?>
          <div class="vy-bento-row vy-bento-row--4-4-4">
            <?php if ($bentoMarketMode !== 'active'): ?>
            <div class="vy-bento-col-4"><?= vayuma_fd_render_market_empty($bentoMarketMode, $fdLang) ?></div>
            <?php else: ?>
            <section class="vy-bento-card vy-bento-col-4 fd-market" id="fd-market" data-fd-market="active" aria-labelledby="fd-market-title">
              <header class="vy-card-header">
                <h2 class="vy-card-title" id="fd-market-title"><?= $h(vayuma_fd_tr('fd_bento_mk_compact_title', $fdLang)) ?></h2>
                <span class="vy-pill vy-pill--emerald tnum"><?= $h(vayuma_fd_tr('fd_bento_mk_active_pill', $fdLang, (int)$bentoMarketSummary['listings'])) ?></span>
              </header>
              <?= vayuma_workspace_summary_row([
                  vayuma_workspace_summary_card('marketplace', 'Active listings', $bentoMarketSummary['listings'] !== null ? (string)$bentoMarketSummary['listings'] : '—', 'my_produce.php', 'Produce currently marked available'),
                  vayuma_workspace_summary_card('orders', 'Buyer requests', $bentoMarketSummary['requests'] !== null ? (string)$bentoMarketSummary['requests'] : '—', 'seller_orders.php', ((int)$bentoMarketSummary['requests'] > 0) ? 'Awaiting your acceptance' : 'Produce requests from buyers'),
              ]) ?>
              <?= vayuma_fd_render_categories($categoryStats, $fdLang) ?>
              <div class="vy-card-actions">
                <a class="va-btn va-btn--primary va-btn--sm" href="add_produce.php"><?= $h(vayuma_fd_tr('fd_bento_mk_list_cta', $fdLang)) ?></a>
                <a class="vy-text-cta" href="market_connect.php"><?= $h(vayuma_fd_tr('fd_bento_mk_browse_cta', $fdLang)) ?></a>
              </div>
            </section>
            <?php endif; ?>
            <?= vayuma_fd_render_quick_bento($farmId, $fdLang) ?>
            <?php /* ---- Farm tools: profile-based guidance pages, kept as one compact
               2x2 tile grid (no weather or setup content repeated here). ---- */
            $fdScoreNote = $fdLang === 'sw'
                ? 'Alama ya kilimo ni makadirio kutokana na wasifu wa shamba lako, si kipimo cha shambani.'
                : 'Farming score is an estimate based on your farm profile, not a field measurement.'; ?>
            <nav class="fd-tools" aria-labelledby="fd-tools-title">
              <header class="vy-card-header">
                <h2 class="vy-card-title" id="fd-tools-title"><?= vayuma_fd_h(vayuma_fd_tr('fd_tools_title', $fdLang)) ?></h2>
              </header>
              <div class="vy-qa-grid vy-qa-grid--2x2">
                <a class="vy-qa-tile" href="farming_score.php"><span class="vy-qa-tile__icon" aria-hidden="true"><?= vayuma_fd_sprite('target') ?></span><span class="vy-qa-tile__label"><?= vayuma_fd_h(vayuma_fd_tr('fd_tools_score', $fdLang)) ?></span></a>
                <a class="vy-qa-tile" href="soil_analysis.php"><span class="vy-qa-tile__icon" aria-hidden="true"><?= vayuma_fd_sprite('soil') ?></span><span class="vy-qa-tile__label"><?= vayuma_fd_h(vayuma_fd_tr('fd_tools_soil', $fdLang)) ?></span></a>
                <a class="vy-qa-tile" href="climate.php"><span class="vy-qa-tile__icon" aria-hidden="true"><?= vayuma_fd_sprite('weather') ?></span><span class="vy-qa-tile__label"><?= vayuma_fd_h(vayuma_fd_tr('fd_tools_climate', $fdLang)) ?></span></a>
                <a class="vy-qa-tile" href="crop_opportunities.php"><span class="vy-qa-tile__icon" aria-hidden="true"><?= vayuma_fd_sprite('maize') ?></span><span class="vy-qa-tile__label"><?= vayuma_fd_h(vayuma_fd_tr('fd_tools_opps', $fdLang)) ?></span></a>
              </div>
              <p class="vy-tools-note"><?= vayuma_fd_h($fdScoreNote) ?></p>
              <p class="vy-tools-note"><?= vayuma_fd_h(vayuma_fd_tr('fd_tools_soil_note', $fdLang)) ?></p>
            </nav>
          </div>

          <?php if ($fdSetupShown && ($activities || $recentNotifications)): ?>
          <section class="vy-bento-card vy-activity-strip" id="dash-activity" aria-labelledby="fd-act-strip-title">
            <header class="vy-card-header">
              <h2 class="vy-card-title" id="fd-act-strip-title">Recent Farm Log</h2>
              <a class="vy-text-cta" href="notifications.php">Notification centre →</a>
            </header>
            <ul class="vy-clean-feed vy-clean-feed--horizontal">
              <?php foreach (array_slice($activities, 0, 3) as $a):
                $actLabel = vayuma_activity_label((string)$a['activity_type']);
                $actDetail = vayuma_activity_detail((string)$a['activity_type'], $a['description'] ?? null);
              ?>
              <li>
                <span class="vy-dot vy-dot--emerald" aria-hidden="true"></span>
                <div class="vy-clean-feed__body">
                  <strong><?= $h($actLabel) ?></strong>
                  <?php if ($actDetail !== ''): ?><span><?= $h($actDetail) ?></span><?php endif; ?>
                </div>
                <time class="tnum"><?= $h(vayuma_fd_date_display($a['created_at'] ?? null, $fdLang)) ?></time>
              </li>
              <?php endforeach; ?>
            </ul>
          </section>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <footer class="vy-dash-footer" role="contentinfo">
        <p class="vy-dash-footer__copy">&copy; 2026 VAYUMA TRIX &middot; Agritech Innovations Kenya</p>
        <nav class="vy-dash-footer__links" aria-label="Workspace footer">
          <a href="help_support.php">Help &amp; Support</a>
          <a href="ai_preferences.php">Privacy &amp; Data</a>
          <a href="subscription.php">Subscription</a>
        </nav>
      </footer>
    </div>
  </div>
</main>

<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<script src="frontend/js/farm-workspace.js?v=1" defer></script>
<?php $hideRecsFab = true; require __DIR__ . '/includes/recommendations_drawer.php'; ?>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
