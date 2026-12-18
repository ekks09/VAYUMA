<?php
/**
 * VAYUMA — Smart Agricultural Calendar (`calendar.php`).
 *
 * Interactive FullCalendar Standard (MIT) agricultural planner in VAYUMA's
 * forest-emerald dark theme (`dayGridMonth`, `timeGridWeek`, `timeGridDay`,
 * `listWeek`, defaulting <=640px to List/Day view) + custom slide-up bottom
 * sheet modal (zero `window.prompt`), recurring series & single-occurrence
 * exception management, drag-and-drop rescheduling, one-tap completion,
 * IndexedDB offline mutation queue, and deterministic enterprise blueprint
 * generation.
 */
session_start();
header('Cache-Control: private, no-store');
require_once __DIR__ . '/includes/language.php';
$simpleShellOnly = true;
$showSidebarMenu = true;
$dashboardShell = true;
$showNav = false;
$mobileNav = true;
$bootSkeleton = 'farmer';
$pageTitle = 'Smart Farm Calendar';

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/subscription_guard.php';
require_once __DIR__ . '/includes/subscription_banner.php';
require_once __DIR__ . '/includes/farm_workspace.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/lib/agronomy_scheduler.php';
require_once __DIR__ . '/lib/agronomy_knowledge.php';
require_once __DIR__ . '/lib/weather_service.php';
require_once __DIR__ . '/includes/weather_anim.php';
require_once __DIR__ . '/lib/farm_notifications.php';
require_once __DIR__ . '/app/Repositories/CalendarEventRepository.php';

use Vayuma\Repositories\CalendarEventRepository;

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
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');

$userId = (int)$_SESSION['user_id'];
$fullName = (string)($_SESSION['full_name'] ?? '');
$activePage = basename($_SERVER['PHP_SELF']);

$navLinks = [
    'Overview' => 'farmer_dashboard.php',
    'My Farms' => 'my_farms.php',
    'Farm Calendar' => 'calendar.php',
    'Weather' => 'weather.php',
    'Crops & Livestock' => 'crops_enterprises.php',
    'Farm Profile' => 'farm.php',
    'Agricultural Services' => 'services.php',
    'Help & Support' => 'help_support.php',
    'Profile & Settings' => 'profile.php?return_to=calendar.php',
];

$farms = vayuma_farmer_farms($conn, $userId);
$dbFailed = $farms === null;
$farms = $farms ?? [];

/** Safe query-string builder preserving view state across POST redirects. */
function vayuma_cal_query(array $overrides = []): string
{
    // 'review'/'review_cancel' carry the Milestone 7.4 blueprint review flow.
    $keys = ['view', 'date', 'farm', 'crop', 'category', 'status', 'q', 'activity', 'recs', 'review', 'review_cancel'];
    $params = [];
    foreach ($keys as $key) {
        $value = $overrides[$key] ?? ($_GET[$key] ?? null);
        if ($value !== null && $value !== '') {
            $params[$key] = $value;
        }
    }
    return 'calendar.php' . ($params ? '?' . http_build_query($params) : '');
}

function vayuma_cal_valid_date(string $value): ?string
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return null;
    }
    $t = strtotime($value);
    return $t !== false ? date('Y-m-d', $t) : null;
}

$flash = (string)($_SESSION['calendar_flash'] ?? '');
$flashError = (string)($_SESSION['calendar_flash_error'] ?? '');
unset($_SESSION['calendar_flash'], $_SESSION['calendar_flash_error']);

/* ------------------------------------------------------------------ Server POST actions (Blueprint, No-JS fallback & Legacy activities) */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$dbFailed) {
    if (!vayuma_csrf_valid()) {
        $_SESSION['calendar_flash_error'] = 'Your session expired. Please try again.';
        header('Location: ' . vayuma_cal_query());
        exit;
    }
    $action = (string)($_POST['action'] ?? '');

    if (in_array($action, ['activity_complete', 'activity_skip', 'activity_reschedule', 'activity_cancel'], true)) {
        $activityId = (int)($_POST['activity_id'] ?? 0);
        $stmt = $conn->prepare('SELECT a.*, f.farm_name FROM farm_calendar_activities a INNER JOIN farms f ON f.id=a.farm_id WHERE a.id=? AND a.user_id=? LIMIT 1');
        $stmt->bind_param('ii', $activityId, $userId);
        $stmt->execute();
        $activity = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$activity || in_array($activity['status'], ['completed', 'skipped', 'cancelled'], true)) {
            $_SESSION['calendar_flash_error'] = 'That activity is not open for changes.';
        } elseif ($action === 'activity_complete') {
            $notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 500);
            $upd = $conn->prepare('UPDATE farm_calendar_activities SET status="completed", completed_at=NOW(), completion_notes=? WHERE id=?');
            $upd->bind_param('si', $notes, $activityId);
            $upd->execute();
            $upd->close();
            $evt = $conn->prepare('INSERT INTO farm_activity_events (activity_id, action, detail, actor_user_id) VALUES (?,"completed",?,?)');
            $detail = $notes !== '' ? 'Completed with notes.' : 'Completed.';
            $evt->bind_param('isi', $activityId, $detail, $userId);
            $evt->execute();
            $evt->close();
            require_once __DIR__ . '/lib/ai/events.php';
            vayuma_ai_event_publish($conn, 'activity_completed', $userId, 'calendar_activity', $activityId, ['farm_id' => (int)$activity['farm_id']]);
            $_SESSION['calendar_flash'] = 'Activity marked as completed. It stays in your farm history.';
        } elseif ($action === 'activity_skip') {
            $reason = mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 300);
            if ($reason === '') {
                $_SESSION['calendar_flash_error'] = 'A short reason is required to skip an activity.';
            } else {
                $upd = $conn->prepare('UPDATE farm_calendar_activities SET status="skipped", skipped_reason=? WHERE id=?');
                $upd->bind_param('si', $reason, $activityId);
                $upd->execute();
                $upd->close();
                $evt = $conn->prepare('INSERT INTO farm_activity_events (activity_id, action, detail, actor_user_id) VALUES (?,"skipped",?,?)');
                $evt->bind_param('isi', $activityId, $reason, $userId);
                $evt->execute();
                $evt->close();
                require_once __DIR__ . '/lib/ai/events.php';
                vayuma_ai_event_publish($conn, 'activity_skipped', $userId, 'calendar_activity', $activityId, ['farm_id' => (int)$activity['farm_id']]);
                $_SESSION['calendar_flash'] = 'Activity skipped with reason. The reason stays in your farm record.';
            }
        } elseif ($action === 'activity_reschedule') {
            $newDate = vayuma_cal_valid_date((string)($_POST['new_date'] ?? ''));
            if ($newDate === null) {
                $_SESSION['calendar_flash_error'] = 'Enter a valid date to reschedule.';
            } else {
                $upd = $conn->prepare('UPDATE farm_calendar_activities SET status="rescheduled", rescheduled_from=scheduled_date, scheduled_date=?, earliest_date=?, latest_date=? WHERE id=?');
                $earliest = date('Y-m-d', strtotime($newDate) - 2 * 86400);
                $latest = date('Y-m-d', strtotime($newDate) + 3 * 86400);
                $upd->bind_param('sssi', $newDate, $earliest, $latest, $activityId);
                $upd->execute();
                $upd->close();
                $evt = $conn->prepare('INSERT INTO farm_activity_events (activity_id, action, detail, actor_user_id) VALUES (?,"rescheduled",?,?)');
                $detail = 'Moved from ' . $activity['scheduled_date'] . ' to ' . $newDate . '.';
                $evt->bind_param('isi', $activityId, $detail, $userId);
                $evt->execute();
                $evt->close();
                $_SESSION['calendar_flash'] = 'Activity moved to ' . $newDate . '.';
            }
        } elseif ($action === 'activity_cancel') {
            if (($_POST['confirm'] ?? '') !== '1') {
                $_SESSION['calendar_flash_error'] = 'Tick the confirmation box to cancel an activity.';
            } else {
                $upd = $conn->prepare('UPDATE farm_calendar_activities SET status="cancelled" WHERE id=?');
                $upd->bind_param('i', $activityId);
                $upd->execute();
                $upd->close();
                $evt = $conn->prepare('INSERT INTO farm_activity_events (activity_id, action, detail, actor_user_id) VALUES (?,"cancelled",?,?)');
                $detail = 'Cancelled by farmer.';
                $evt->bind_param('isi', $activityId, $detail, $userId);
                $evt->execute();
                $evt->close();
                $_SESSION['calendar_flash'] = 'Activity cancelled.';
            }
        }
        header('Location: ' . vayuma_cal_query(['activity' => null]));
        exit;
    }

    if ($action === 'activity_add') {
        $calRepo = new CalendarEventRepository($conn);
        $res = $calRepo->createEvent($userId, [
            'farm_id' => (int)($_POST['farm_id'] ?? 0),
            'crop_id' => (int)($_POST['crop_id'] ?? 0) ?: null,
            'title' => (string)($_POST['title'] ?? ''),
            'description' => (string)($_POST['description'] ?? ''),
            'category' => (string)($_POST['category'] ?? 'personal_reminder'),
            'start_at' => (string)($_POST['date'] ?? (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d')) . ' 08:00:00',
            'all_day' => 1,
            'priority' => (string)($_POST['priority'] ?? 'medium'),
            'status' => 'planned',
        ]);
        $calReturn = (string)($_POST['return_to'] ?? '');
        $calBack = preg_match('/^[a-zA-Z0-9._-]+\.php$/', $calReturn) ? $calReturn : null;
        if ($res['ok']) {
            $_SESSION[$calBack ? 'drawer_flash' : 'calendar_flash'] = $calBack ? 'Task saved.' : 'Task added to your Smart Farm Calendar.';
        } else {
            $calLang = strtolower((string)($GLOBALS['current_language'] ?? 'en'));
            $_SESSION[$calBack ? 'drawer_error' : 'calendar_flash_error'] = $calLang === 'sw'
                ? 'Hatukuweza kuhifadhi kazi hii. Tafadhali kagua taarifa na ujaribu tena.'
                : 'We could not save this task. Please check the details and try again.';
        }
        if ($calBack) {
            header('Location: ' . $calBack);
            exit;
        }
        header('Location: ' . vayuma_cal_query(['date' => vayuma_cal_valid_date((string)($_POST['date'] ?? ''))]));
        exit;
    }

    if ($action === 'schedule_generate') {
        $farmId = (int)($_POST['farm_id'] ?? 0);
        $cropId = (int)($_POST['crop_id'] ?? 0);
        if (!vayuma_owned_farm($conn, $farmId, $userId)) {
            $_SESSION['calendar_flash_error'] = 'That farm was not found for your account.';
        } else {
            $blueprint = vayuma_schedule_blueprint($conn, $farmId, $userId, $cropId);
            if (count($blueprint['rows']) === 0) {
                $_SESSION['calendar_flash'] = 'The calendar is already up to date for this enterprise.'
                    . ($blueprint['gaps'] ? ' ' . implode(' ', $blueprint['gaps']) : '');
            } else {
                $_SESSION['schedule_blueprint_draft'] = [
                    'key' => bin2hex(random_bytes(8)),
                    'user_id' => $userId,
                    'farm_id' => $farmId,
                    'crop_id' => $cropId,
                    'crop_name' => $blueprint['crop_name'],
                    'anchor' => $blueprint['anchor'],
                    'rules_count' => $blueprint['rules_count'],
                    'rows' => $blueprint['rows'],
                    'gaps' => $blueprint['gaps'],
                    'created_at' => time(),
                ];
                header('Location: ' . vayuma_cal_query(['review' => $_SESSION['schedule_blueprint_draft']['key']]));
                exit;
            }
        }
        header('Location: ' . vayuma_cal_query());
        exit;
    }

    if ($action === 'schedule_commit') {
        $draft = $_SESSION['schedule_blueprint_draft'] ?? null;
        $draftKey = (string)($_POST['draft_key'] ?? '');
        $farmId = (int)($_POST['farm_id'] ?? 0);
        $cropId = (int)($_POST['crop_id'] ?? 0);
        $valid = is_array($draft)
            && ($draft['user_id'] ?? 0) === $userId
            && hash_equals((string)($draft['key'] ?? ''), $draftKey)
            && (int)($draft['farm_id'] ?? 0) === $farmId && (int)($draft['crop_id'] ?? 0) === $cropId
            && (time() - (int)($draft['created_at'] ?? 0)) <= 3600;
        if (!$valid) {
            $_SESSION['calendar_flash_error'] = 'That planning draft has expired. Generate it again to review and confirm.';
        } else {
            $committedRows = [];
            foreach ($draft['rows'] as $idx => $row) {
                if (!isset($_POST['include'][$idx])) {
                    continue;
                }
                if (!is_array($row) || !isset($row['rule_id'], $row['date'])) {
                    continue;
                }
                $newDate = vayuma_cal_valid_date((string)($_POST['date'][$idx] ?? ''));
                if ($newDate === null) {
                    $_SESSION['calendar_flash_error'] = 'One of the adjusted dates is not valid. Fix the highlighted row and confirm again.';
                    $committedRows = [];
                    break;
                }
                $row['date'] = $newDate;
                $committedRows[] = $row;
            }
            if ($committedRows) {
                $result = vayuma_schedule_commit_blueprint($conn, $farmId, $userId, $cropId, $committedRows, 'Farmer requested schedule (reviewed blueprint)', $userId, (string)$draft['crop_name'], (array)$draft['gaps'], $draft['anchor'] !== null ? (string)$draft['anchor'] : null, (int)$draft['rules_count']);
                $_SESSION['calendar_flash'] = $result['message'] . ($result['gaps'] ? ' ' . implode(' ', $result['gaps']) : '');
                unset($_SESSION['schedule_blueprint_draft']);
            } elseif (!isset($_SESSION['calendar_flash_error'])) {
                $_SESSION['calendar_flash_error'] = 'Select at least one activity to add, or cancel the review.';
            }
        }
        header('Location: ' . vayuma_cal_query());
        exit;
    }

    if ($action === 'recommendation_dismiss' || $action === 'recommendation_accept') {
        $recId = (int)($_POST['recommendation_id'] ?? 0);
        $newStatus = $action === 'recommendation_accept' ? 'accepted' : 'dismissed';
        $upd = $conn->prepare('UPDATE farm_recommendations SET status=? WHERE id=? AND user_id=? AND status="pending"');
        $upd->bind_param('sii', $newStatus, $recId, $userId);
        $upd->execute();
        $upd->close();
        $_SESSION['calendar_flash'] = $newStatus === 'accepted' ? 'Saved to your recommendations.' : 'Recommendation dismissed.';
        header('Location: ' . vayuma_cal_query());
        exit;
    }

    if ($action === 'notifications_read_all') {
        vayuma_notifications_mark_read($conn, $userId);
        header('Location: ' . vayuma_cal_query());
        exit;
    }
    header('Location: ' . vayuma_cal_query());
    exit;
}

/* ------------------------------------------------------------------ View & Deep-Link State */
if (isset($_GET['review_cancel'])) {
    unset($_SESSION['schedule_blueprint_draft']);
    header('Location: ' . vayuma_cal_query());
    exit;
}
$reviewDraft = null;
if (isset($_SESSION['schedule_blueprint_draft']) && is_array($_SESSION['schedule_blueprint_draft'])) {
    $draft = $_SESSION['schedule_blueprint_draft'];
    if ((int)($draft['user_id'] ?? 0) !== $userId || (time() - (int)($draft['created_at'] ?? 0)) > 3600) {
        unset($_SESSION['schedule_blueprint_draft']);
    } elseif (isset($_GET['review']) && hash_equals((string)($draft['key'] ?? ''), (string)$_GET['review'])) {
        $reviewDraft = $draft;
    }
}

$view = in_array($_GET['view'] ?? '', ['month', 'week', 'day', 'agenda'], true) ? (string)$_GET['view'] : '';
/* Africa/Nairobi "today": the server default (often UTC) is a day off during EAT evenings / early mornings. */
$today = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d');
$anchorDate = vayuma_cal_valid_date((string)($_GET['date'] ?? '')) ?: $today;
$farmFilter = isset($_GET['farm']) ? (int)$_GET['farm'] : null;
if ($farmFilter !== null && $farmFilter < 1) {
    $farmFilter = null;
}
$cropFilter = isset($_GET['crop']) ? (int)$_GET['crop'] : null;
if ($cropFilter !== null && $cropFilter < 1) {
    $cropFilter = null;
}
$categoryFilter = trim((string)($_GET['category'] ?? ''));
$isOverdueFilter = (($_GET['filter'] ?? '') === 'overdue');
$statusTabInit = $isOverdueFilter ? 'overdue' : (in_array($_GET['status'] ?? '', ['upcoming', 'overdue', 'completed'], true) ? (string)$_GET['status'] : 'all');

$focusSection = in_array($_GET['focus'] ?? '', ['today', 'weather', 'plan'], true) ? (string)$_GET['focus']
    : ($isOverdueFilter ? 'overdue' : '');
$focusClass = static fn(string $section): string => $focusSection === $section ? ' is-focus' : '';

if (!$dbFailed) {
    vayuma_calendar_sync_statuses($conn, $userId);
}

$cropsByFarm = [];
if (!$dbFailed) {
    foreach ($farms as $farmItem) {
        $cropsByFarm[(int)$farmItem['id']] = vayuma_farm_crops($conn, (int)$farmItem['id']) ?? [];
    }
}
$selectedFarmId = $farmFilter ?? ($farms ? (int)$farms[0]['id'] : null);
$selectedFarm = null;
if ($selectedFarmId !== null) {
    foreach ($farms as $farmItem) {
        if ((int)$farmItem['id'] === $selectedFarmId) {
            $selectedFarm = $farmItem;
        }
    }
}

$overdue = $dbFailed ? [] : (vayuma_calendar_activities($conn, $userId, $farmFilter, $cropFilter, '', 'overdue', '', date('Y-m-d', strtotime($today . ' -60 days')), $today) ?? []);

/* Weather & Recommendations (mirroring drawer priority & expiry filters) */
// Weather → Calendar prefill (links from weather.php quick-add rows).
$wxPrefill = [
    'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['wx_date'] ?? '')) ? (string)$_GET['wx_date'] : (string)$today,
    'title' => trim((string)($_GET['wx_title'] ?? '')),
    'cat' => trim((string)($_GET['wx_cat'] ?? '')),
    'reminder' => in_array((string)($_GET['wx_reminder'] ?? ''), ['none', '15', '60', '120', '1440'], true) ? (string)$_GET['wx_reminder'] : '60',
];
$wxPrefillActive = trim((string)($_GET['wx_date'] ?? '')) !== '' || trim((string)($_GET['wx_title'] ?? '')) !== '';
$wxPrefillJson = json_encode($wxPrefill, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);

$weather = null;
$weatherRules = [];
if ($selectedFarm && !$dbFailed) {
    $weather = vayuma_weather_for_farm($conn, $selectedFarm);
    $r = $conn->query('SELECT * FROM agro_weather_rules WHERE is_active=1');
    $weatherRules = $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
}
$weatherAlerts = ($weather && $weatherRules) ? vayuma_weather_evaluate_rules($weatherRules, $weather, $today) : [];

// Intelligence bridge: deliver due event reminders and forecast-vs-event
// conflict alerts (spray wind/rain, fertiliser leaching, harvest rain) into
// the in-platform notification centre while the farmer plans.
try {
    vayuma_calendar_reminders_sweep($conn, (int)$userId);
    if ($weather && !empty($weather['days']) && is_array($weather['days'])) {
        vayuma_weather_event_conflicts_push($conn, (int)$userId, $weather['days'], (int)($selectedFarm['id'] ?? 0), (string)$today);
    }
} catch (Throwable $notifySweepError) {
    // never block the calendar page on notification delivery
}

$recommendations = [];
if (!$dbFailed) {
    try {
        $stmt = $conn->prepare('SELECT * FROM farm_recommendations WHERE user_id=? AND status="pending" AND (expires_at IS NULL OR expires_at > NOW()) AND (snoozed_until IS NULL OR snoozed_until <= NOW()) ORDER BY FIELD(priority,"urgent","high","normal","low"), created_at DESC LIMIT 12');
    } catch (Throwable $recsPrepareError) {
        $stmt = false;
    }
    if (!$stmt) {
        try {
            $stmt = $conn->prepare('SELECT * FROM farm_recommendations WHERE user_id=? AND status="pending" ORDER BY created_at DESC LIMIT 12');
        } catch (Throwable $recsPrepareError) {
            $stmt = false;
        }
    }
    if ($stmt) {
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $recommendations = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
}

$csrfToken = (string)($_SESSION['vayuma_csrf_token'] ?? '');
$categoriesMeta = CalendarEventRepository::CATEGORIES;

require_once __DIR__ . '/includes/ui_simple.php';
?>
<link rel="stylesheet" href="frontend/css/farm-calendar.css?v=1">
<link rel="stylesheet" href="frontend/css/elevate.css?v=3">
<link rel="stylesheet" href="assets/css/components-smart-calendar.css?v=3">
<style>.fc-panel.is-focus,.sc-panel.is-focus,.sc-calendar-card.is-focus{outline:2px solid var(--cal-lime);outline-offset:2px}</style>
<script src="assets/vendor/lucide.min.js?v=0.469" defer></script>
<script src="assets/vendor/fullcalendar.global.min.js?v=6.1.15" defer></script>
<script src="assets/js/vayuma-offline-store.js?v=1" defer></script>
<script src="assets/js/smart-calendar.js?v=1" defer></script>

<main class="va-page-main" id="va-main-content" style="background: var(--cal-canvas);">
  <div class="va-container va-simple-dashboard-grid">
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>

    <div class="va-main--content" style="min-width:0;">
      <?= render_subscription_banner($conn, $userId) ?>

      <?php /* No in-content subnav: the sidebar + mobile dock already link every workspace section. */ ?>

      <?php if (!$dbFailed) {
          require_once __DIR__ . '/lib/next_steps.php';
          echo vayuma_ns_render(vayuma_ns_steps($conn, $userId, 'farmer', ['current_page' => 'calendar.php', 'active_farm_id' => (int)($farmFilter ?? 0)]), ['compact' => true]);
      } ?>

      <div
        class="sc-suite"
        id="scAppRoot"
        data-user-id="<?= $userId ?>"
        data-csrf="<?= h($csrfToken) ?>"
        data-initial-date="<?= h($anchorDate) ?>"
        data-initial-view="<?= h($view) ?>"
        data-initial-status="<?= h($statusTabInit) ?>"
        data-initial-category="<?= h($categoryFilter) ?>"
      >
        <script type="application/json" id="scCropsByFarmJson"><?= json_encode($cropsByFarm, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>

        <!-- Hero Header -->
        <header class="sc-hero">
          <div>
            <h1 class="sc-hero__title">Smart Agricultural Calendar</h1>
            <p class="sc-hero__sub">Drag-and-drop field operations, recurring spray/irrigation schedules, weather conflict checks, and offline queue sync.</p>
          </div>
          <?php if ($farms !== []): ?>
            <button type="button" class="sc-btn-new" id="scNewTaskBtn">
              <i data-lucide="plus" width="17" height="17" aria-hidden="true"></i>
              <span>New Farm Task</span>
            </button>
          <?php endif; ?>
        </header>

        <?php if ($flash !== ''): ?>
          <div class="va-toast va-toast--success" role="status"><div class="va-toast--msg"><?= h($flash) ?></div></div>
        <?php endif; ?>
        <?php if ($flashError !== ''): ?>
          <div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg"><?= h($flashError) ?></div></div>
        <?php endif; ?>

        <!-- Offline IndexedDB Queue & Sync Banner -->
        <div class="sc-sync-bar" id="scSyncBanner" role="status" hidden>
          <span id="scSyncBannerText">Offline mode · Changes are saved locally and sync automatically when online.</span>
          <button type="button" class="sc-tab" id="scSyncFlushBtn">Sync Now</button>
        </div>

        <?php if ($reviewDraft && !$dbFailed): ?>
          <!-- Deterministic Blueprint Review Panel (Phase 7.4 Contract) -->
          <section class="sc-panel" aria-labelledby="fc-review-h" style="border:2px solid #FBBF24;">
            <h2 id="fc-review-h" class="va-text-base va-font-semibold">Review planned activities — nothing added yet</h2>
            <p class="va-text-muted va-text-sm">These <?= count($reviewDraft['rows']) ?> activit<?= count($reviewDraft['rows']) === 1 ? 'y is' : 'ies are' ?> proposed for <?= h((string)$reviewDraft['crop_name']) ?> from verified scheduling rules (deterministic, no AI). Untick anything you do not want and adjust dates if needed — the calendar is written only when you confirm.</p>
            <?php if (!empty($reviewDraft['gaps'])): ?>
              <div class="va-toast va-toast--error" role="status" style="margin:8px 0;"><div class="va-toast--msg"><?= h(implode(' ', array_map('strval', $reviewDraft['gaps']))) ?></div></div>
            <?php endif; ?>
            <form method="post">
              <?= vayuma_csrf_field() ?>
              <input type="hidden" name="action" value="schedule_commit">
              <input type="hidden" name="draft_key" value="<?= h((string)$reviewDraft['key']) ?>">
              <input type="hidden" name="farm_id" value="<?= (int)$reviewDraft['farm_id'] ?>">
              <input type="hidden" name="crop_id" value="<?= (int)$reviewDraft['crop_id'] ?>">
              <ul class="fc-list">
                <?php foreach ($reviewDraft['rows'] as $idx => $row): ?>
                  <li style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                    <label class="fc-confirm"><input type="checkbox" name="include[<?= (int)$idx ?>]" value="1" checked> <?= h((string)$row['title']) ?></label>
                    <span class="va-text-xs va-text-muted"><?= h(vayuma_activity_category_label((string)$row['category'])) ?> · window <?= $row['earliest'] ? h((string)$row['earliest']) : '—' ?> to <?= $row['latest'] ? h((string)$row['latest']) : '—' ?></span>
                    <label class="va-text-xs">Date <input type="date" name="date[<?= (int)$idx ?>]" value="<?= h((string)$row['date']) ?>" required></label>
                  </li>
                <?php endforeach; ?>
              </ul>
              <div style="display:flex;gap:10px;margin-top:10px;">
                <button type="submit" class="va-btn va-btn--primary va-btn--sm" data-busy-label="Adding…">Confirm and add to calendar</button>
                <a class="va-btn va-btn--outline va-btn--sm" href="<?= h(vayuma_cal_query(['review_cancel' => '1'])) ?>">Discard plan</a>
              </div>
            </form>
          </section>
        <?php endif; ?>

        <?php if (!$farms): ?>
          <section class="sc-panel" style="text-align:center;padding:36px 24px;">
            <h2 style="margin:0 0 8px;">Create a farm to begin scheduling</h2>
            <p class="va-text-sm va-text-muted" style="margin:0 0 16px;">Add your first farm and crops to schedule planting, irrigation, spraying, and harvest milestones.</p>
            <a class="sc-btn-new" href="my_farms.php" style="text-decoration:none;">Go to My Farms</a>
          </section>
        <?php else: ?>
          <!-- Filter Bar: Status Tabs + Farm / Crop / Category Chips -->
          <section class="sc-controls" aria-label="Calendar filters">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
              <div class="sc-status-tabs" role="tablist" aria-label="Task status filter">
                <?php
                $tabs = [
                    'all' => 'All Tasks',
                    'upcoming' => 'Upcoming',
                    'overdue' => 'Overdue',
                    'completed' => 'Completed',
                ];
                foreach ($tabs as $tabKey => $tabLabel):
                    $isOn = ($statusTabInit === $tabKey);
                ?>
                  <button
                    type="button"
                    role="tab"
                    class="sc-tab<?= $isOn ? ' is-active' : '' ?>"
                    aria-selected="<?= $isOn ? 'true' : 'false' ?>"
                    data-sc-status-tab="<?= h($tabKey) ?>"
                  >
                    <?= h($tabLabel) ?>
                  </button>
                <?php endforeach; ?>
              </div>

              <div class="sc-filter-row">
                <label class="sr-only" for="scFilterFarm">Filter by farm</label>
                <select id="scFilterFarm" class="sc-select">
                  <option value="">All Farms</option>
                  <?php foreach ($farms as $fItem): ?>
                    <option value="<?= (int)$fItem['id'] ?>" <?= $farmFilter === (int)$fItem['id'] ? 'selected' : '' ?>>
                      <?= h((string)$fItem['farm_name']) ?>
                    </option>
                  <?php endforeach; ?>
                </select>

                <label class="sr-only" for="scFilterCrop">Filter by crop</label>
                <select id="scFilterCrop" class="sc-select">
                  <option value="">All Crops / Enterprises</option>
                </select>
              </div>
            </div>

            <div class="sc-cat-pills" role="group" aria-label="Filter by agronomic category">
              <?php foreach ($categoriesMeta as $catSlug => $catInfo): ?>
                <button
                  type="button"
                  class="sc-cat-chip<?= $categoryFilter === $catSlug ? ' is-active' : '' ?>"
                  data-sc-cat-chip="<?= h($catSlug) ?>"
                >
                  <span class="sc-cat-dot" style="background: <?= h($catInfo['color']) ?>;"></span>
                  <span><?= h($catInfo['label']) ?></span>
                </button>
              <?php endforeach; ?>
            </div>
          </section>

          <!-- FullCalendar Interactive Grid (Month / Week / Day / List) -->
          <section class="sc-calendar-card<?= $focusClass('today') ?>" id="fc-day" aria-label="Interactive agricultural calendar">
            <div id="scFullCalendar"></div>
          </section>

          <!-- Overdue Legacy Backlog (if any) -->
          <?php if ($overdue): ?>
            <section class="sc-panel<?= $focusClass('overdue') ?>" aria-labelledby="fc-overdue-h">
              <h2 id="fc-overdue-h" class="va-text-base va-font-semibold">Overdue activities (<?= count($overdue) ?>)</h2>
              <p class="va-text-muted va-text-sm">Past-due enterprise tasks from the last 60 days. Complete, reschedule, or skip them to keep your farm record accurate.</p>
              <ul class="fc-list">
                <?php foreach (array_slice($overdue, 0, 6) as $activity): ?>
                  <li>
                    <details>
                      <summary><span class="fc-chip fc-chip--overdue">Overdue</span> <strong><?= h($activity['title']) ?></strong> <span class="va-text-muted va-text-sm"><?= h($activity['farm_name']) ?> · was <?= h(date('j M', strtotime((string)$activity['scheduled_date']))) ?></span></summary>
                      <?php $explain = vayuma_activity_explain($conn, $activity); ?>
                      <?php require __DIR__ . '/includes/calendar_activity_card.php'; ?>
                    </details>
                  </li>
                <?php endforeach; ?>
              </ul>
            </section>
          <?php endif; ?>

          <!-- Weather Planning Summary Anchor -->
          <?php if ($selectedFarm): ?>
            <section class="sc-panel<?= $focusClass('weather') ?>" aria-labelledby="fc-weather-h">
              <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
                <h2 id="fc-weather-h" class="va-text-base va-font-semibold" style="margin:0;">
                  Weather for planning — <?= h((string)($weather['label'] ?? $selectedFarm['farm_name'])) ?>
                </h2>
                <a href="weather.php?farm=<?= (int)$selectedFarm['id'] ?>" class="sc-tab" style="text-decoration:none;">Open Full Weather Dashboard</a>
              </div>
              <?php if ($weather && ($weather['status'] ?? '') !== 'unavailable'): ?>
                <?php
                  $wxCur = is_array($weather['current'] ?? null) ? $weather['current'] : [];
                  $wxNight = false;
                  if (!empty($wxCur['sunrise']) && !empty($wxCur['sunset'])) {
                      $wxNight = date('H:i') < substr((string)$wxCur['sunrise'], 0, 5) || date('H:i') > substr((string)$wxCur['sunset'], 0, 5);
                  }
                  $wxTempC = isset($wxCur['temperature_2m']) && is_numeric($wxCur['temperature_2m']) ? (float)$wxCur['temperature_2m'] : null;
                  $wxWind = isset($wxCur['wind_speed_10m']) && is_numeric($wxCur['wind_speed_10m']) ? (float)$wxCur['wind_speed_10m'] : null;
                  $wxWmo = (int)($wxCur['weather_code'] ?? 3);
                  $wxCond = (string)($wxCur['condition'] ?? 'Current conditions');
                ?>
                <div class="wx-anim-widget" style="margin:6px 0 12px;">
                  <div class="wx-anim-widget__scene">
                    <?= vayuma_wx_dimensional_glyph($wxWmo, false, $wxNight, $wxWind) ?>
                  </div>
                  <div>
                    <div class="wx-anim-widget__temp"><?= $wxTempC !== null ? (int)round($wxTempC) : '—' ?><span class="wx-anim-widget__unit">°C</span></div>
                    <div class="wx-anim-widget__meta"><strong><?= h($wxCond) ?></strong>
                      <span><?= $wxWind !== null ? h((string)(int)round($wxWind)) . ' km/h wind' : '' ?></span>
                    </div>
                  </div>
                  <a class="wx-day-add" href="weather.php?farm=<?= (int)$selectedFarm['id'] ?>" style="margin-left:auto;">
                    <i data-lucide="cloud-sun" width="13" height="13" aria-hidden="true"></i>
                    <span>Full forecast</span>
                  </a>
                </div>
                <?php if (!empty($weather['days']) && is_array($weather['days'])): ?>
                  <div class="wx-quick-chips" aria-label="Forecast days — add a task">
                    <?php foreach (array_slice($weather['days'], 0, 7) as $wxD): ?>
                      <?php
                        $wxDate = (string)($wxD['date'] ?? $wxD['time'] ?? '');
                        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $wxDate)) continue;
                        $wxHi = $wxD['temp_max_c'] ?? ($wxD['high'] ?? null);
                        $wxPop = $wxD['rain_prob_pct'] ?? ($wxD['precipitation_probability_max'] ?? null);
                        $wxDWmo = (int)($wxD['weather_code'] ?? 3);
                        $wxSugCat = (is_numeric($wxPop) && (float)$wxPop >= 60) ? 'irrigation' : ((is_numeric($wxHi) && (float)$wxHi >= 28) ? 'irrigation' : 'scouting');
                      ?>
                      <a class="wx-quick-chip" href="calendar.php?wx_date=<?= h($wxDate) ?>&wx_title=<?= h('Farm task — ' . date('D j', strtotime($wxDate))) ?>&wx_cat=<?= h($wxSugCat) ?>&wx_reminder=60" title="Add task on <?= h($wxDate) ?>">
                        <?= vayuma_wx_dimensional_glyph($wxDWmo, true) ?>
                        <span><?= h(date('D j', strtotime($wxDate))) ?> · <?= $wxHi !== null ? (int)round((float)$wxHi) . '°C' : '' ?></span>
                        <i data-lucide="plus" width="12" height="12" aria-hidden="true"></i>
                      </a>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              <?php endif; ?>
              <?php if ($weatherAlerts): ?>
                <ul class="fc-list" style="margin-top:10px;">
                  <?php foreach ($weatherAlerts as $alert): ?>
                    <li>
                      <span class="fc-chip fc-chip--weather">Forecast check</span>
                      <strong><?= h($alert['title']) ?></strong> — <span class="va-text-sm"><?= h($alert['message']) ?></span>
                    </li>
                  <?php endforeach; ?>
                </ul>
              <?php else: ?>
                <p class="va-text-sm va-text-muted" style="margin:8px 0 0;">No threshold conflicts flagged for <?= h((string)$selectedFarm['farm_name']) ?> today.</p>
              <?php endif; ?>
            </section>
          <?php endif; ?>

          <!-- Recommendations Anchor -->
          <?php if ($recommendations): ?>
            <section class="sc-panel" id="va-recs-section" aria-labelledby="fc-rec-h">
              <h2 id="fc-rec-h" class="va-text-base va-font-semibold">Recommendations for your farm</h2>
              <ul class="fc-list">
                <?php foreach ($recommendations as $recommendation): ?>
                  <li class="fc-recommendation">
                    <div>
                      <span class="fc-chip <?= $recommendation['basis'] === 'ai_rag' ? 'fc-chip--ai' : 'fc-chip--weather' ?>"><?= $recommendation['basis'] === 'ai_rag' ? 'AI advisory' : 'Weather check' ?></span>
                      <strong><?= h($recommendation['title']) ?></strong>
                      <p class="va-text-sm"><?= nl2br(h(mb_substr((string)$recommendation['body'], 0, 500))) ?></p>
                    </div>
                    <div class="fc-recommendation--actions">
                      <form method="post"><?= vayuma_csrf_field() ?>
                        <input type="hidden" name="action" value="recommendation_accept">
                        <input type="hidden" name="recommendation_id" value="<?= (int)$recommendation['id'] ?>">
                        <button type="submit" class="va-btn va-btn--primary va-btn--sm">Keep</button>
                      </form>
                      <form method="post"><?= vayuma_csrf_field() ?>
                        <input type="hidden" name="action" value="recommendation_dismiss">
                        <input type="hidden" name="recommendation_id" value="<?= (int)$recommendation['id'] ?>">
                        <button type="submit" class="va-btn va-btn--outline va-btn--sm">Dismiss</button>
                      </form>
                    </div>
                  </li>
                <?php endforeach; ?>
              </ul>
            </section>
          <?php endif; ?>

          <!-- Deterministic Enterprise Schedule Generator -->
          <section class="sc-panel<?= $focusClass('plan') ?>" aria-labelledby="fc-enterprises-h">
            <h2 id="fc-enterprises-h" class="va-text-base va-font-semibold" style="margin-top:0;">Enterprise Agronomic Blueprints</h2>
            <p class="va-text-muted va-text-sm">Auto-propose stage-based tasks for your registered crops from KALRO/FAO deterministic scheduling rules.</p>
            <?php foreach ($farms as $farmItem): ?>
              <div style="margin-top:10px;">
                <strong class="va-text-sm"><?= h((string)$farmItem['farm_name']) ?></strong>
                <?php $fCrops = $cropsByFarm[(int)$farmItem['id']] ?? []; ?>
                <?php if (!$fCrops): ?>
                  <span class="va-text-xs va-text-muted"> — <a href="crops_enterprises.php?farm_id=<?= (int)$farmItem['id'] ?>">Add crops</a></span>
                <?php else: ?>
                  <ul class="fc-enterprise-list" style="margin-top:6px;">
                    <?php foreach ($fCrops as $fcRow): ?>
                      <li>
                        <span><?= h((string)$fcRow['crop_name']) ?></span>
                        <form method="post" class="fc-inline-form"><?= vayuma_csrf_field() ?>
                          <input type="hidden" name="action" value="schedule_generate">
                          <input type="hidden" name="farm_id" value="<?= (int)$farmItem['id'] ?>">
                          <input type="hidden" name="crop_id" value="<?= (int)$fcRow['id'] ?>">
                          <button type="submit" class="va-btn va-btn--outline va-btn--sm" data-busy-label="Planning…">Plan activities</button>
                        </form>
                      </li>
                    <?php endforeach; ?>
                  </ul>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </section>

          <!-- Progressive Enhancement No-JS Quick Add Anchor (#fc-add-h preserved for dashboard quick-action tests) -->
          <details class="sc-panel">
            <summary id="fc-add-h" style="cursor:pointer;font-weight:600;font-size:0.9rem;color:var(--cal-sub);">
              Quick Add Form (No-JS / Keyboard Shortcut)
            </summary>
            <div class="wx-quick-chips" aria-label="One-click task templates">
              <a class="wx-quick-chip" href="calendar.php?wx_date=<?= h((string)$today) ?>&wx_title=<?= h('Spray window') ?>&wx_cat=spraying&wx_reminder=120"><i data-lucide="shield-check" width="12" height="12"></i> Spray</a>
              <a class="wx-quick-chip" href="calendar.php?wx_date=<?= h((string)$today) ?>&wx_title=<?= h('Irrigate') ?>&wx_cat=irrigation&wx_reminder=60"><i data-lucide="droplets" width="12" height="12"></i> Irrigate</a>
              <a class="wx-quick-chip" href="calendar.php?wx_date=<?= h((string)$today) ?>&wx_title=<?= h('Apply fertilizer') ?>&wx_cat=fertilizing&wx_reminder=60"><i data-lucide="flask-conical" width="12" height="12"></i> Fertilize</a>
              <a class="wx-quick-chip" href="calendar.php?wx_date=<?= h((string)$today) ?>&wx_title=<?= h('Scout fields') ?>&wx_cat=scouting&wx_reminder=60"><i data-lucide="search" width="12" height="12"></i> Scout</a>
              <a class="wx-quick-chip" href="calendar.php?wx_date=<?= h((string)$today) ?>&wx_title=<?= h('Harvest') ?>&wx_cat=harvesting&wx_reminder=120"><i data-lucide="wheat" width="12" height="12"></i> Harvest</a>
            </div>
            <form method="post" style="margin-top:14px;display:grid;gap:12px;">
              <?= vayuma_csrf_field() ?>
              <input type="hidden" name="action" value="activity_add">
              <?php if ($wxPrefillActive): ?>
                <script type="application/json" id="wxCalPrefill"><?= $wxPrefillJson ?></script>
              <?php endif; ?>
              <div class="sc-form-grid sc-form-grid--two">
                <div class="sc-field">
                  <label>Farm</label>
                  <select name="farm_id" required>
                    <?php foreach ($farms as $fItem): ?>
                      <option value="<?= (int)$fItem['id'] ?>"><?= h((string)$fItem['farm_name']) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="sc-field">
                  <label>Title</label>
                  <input type="text" name="title" maxlength="180" required placeholder="e.g. Top-dress Maize Block A" value="<?= h($wxPrefill['title']) ?>">
                </div>
                <div class="sc-field">
                  <label>Category</label>
                  <select name="category">
                    <?php foreach ($categoriesMeta as $cSlug => $cMeta): ?>
                      <option value="<?= h($cSlug) ?>" <?= $wxPrefill['cat'] === $cSlug ? 'selected' : '' ?>><?= h($cMeta['label']) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="sc-field">
                  <label>Date</label>
                  <input type="date" name="date" value="<?= h($wxPrefill['date'] ?: $today) ?>" required>
                </div>
              </div>
              <div>
                <button type="submit" class="sc-btn-save">Save Task</button>
              </div>
            </form>
          </details>
        <?php endif; ?>
      </div>
    </div>
  </div>
</main>

<!-- ==================== CUSTOM SLIDE-UP TASK MODAL / BOTTOM SHEET ====================
     Quick-entry rebuild (2026-12-13): 3 visible steps above the fold
     (Category pills -> optional Title -> When? chips -> crop pills), everything
     secondary behind the More-options drawer, sticky Save footer. No raw RRULE,
     no status picker, no completion log at creation. -->
<div class="sc-modal-backdrop" id="scTaskModalBackdrop" role="dialog" aria-modal="true" aria-labelledby="scModalHeading" hidden>
  <div class="sc-modal-sheet">
    <div class="sc-modal-grab" aria-hidden="true"></div>
    <div class="sc-modal-head">
      <h2 id="scModalHeading">Schedule Farm Task</h2>
      <button type="button" class="sc-modal-close" id="scModalCloseBtn" aria-label="Close modal">&times;</button>
    </div>

    <div id="scModalError" class="va-toast va-toast--error" role="alert" style="margin-bottom:12px;" hidden></div>

    <form id="scTaskForm">
      <input type="hidden" id="scFieldId" value="">
      <input type="hidden" id="scFieldOccurrenceDate" value="">

      <!-- Recurring Edit/Delete Scope Prompt (Single Occurrence vs Entire Series) -->
      <div class="sc-scope-box" id="scRecurringScopeBox" hidden>
        <strong style="color:#FDE68A;">Recurring Series Task</strong>
        <span>Apply edits or deletion to this occurrence only, or the entire recurring series?</span>
        <div class="sc-scope-radios">
          <label><input type="radio" name="edit_scope" value="single" checked> This occurrence only</label>
          <label><input type="radio" name="edit_scope" value="series"> Entire series</label>
        </div>
      </div>

      <!-- 1) Category pills (required, single tap) -->
      <div class="sc-field">
        <label>Category</label>
        <div class="sc-cat-picker">
          <?php foreach ($categoriesMeta as $catSlug => $catInfo): ?>
            <label class="sc-cat-option">
              <input type="radio" name="category" value="<?= h($catSlug) ?>" <?= $catSlug === 'planting' ? 'checked' : '' ?>>
              <span>
                <i class="sc-cat-dot" style="background: <?= h($catInfo['color']) ?>;"></i>
                <?= h($catInfo['label']) ?>
              </span>
            </label>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- 2) Smart-optional title -->
      <div class="sc-field">
        <label for="scFieldTitle">Task Title</label>
        <input type="text" id="scFieldTitle" maxlength="180" placeholder="What needs doing? (or leave blank to use category)">
      </div>

      <!-- 3) When? quick date chips (all-day 08:00 unless advanced time) -->
      <div class="sc-field">
        <label>When?</label>
        <div class="sc-when-chips" id="scWhenChips" role="group" aria-label="When">
          <button type="button" class="sc-when-chip is-active" data-when="today">Today</button>
          <button type="button" class="sc-when-chip" data-when="tomorrow">Tomorrow</button>
          <button type="button" class="sc-when-chip" data-when="pick">Pick Date</button>
        </div>
        <input type="date" id="scFieldWhenDate" class="sc-when-date" hidden>
        <input type="hidden" id="scFieldStart" value="">
        <input type="hidden" id="scFieldEnd" value="">
        <input type="checkbox" id="scFieldAllDay" checked hidden>
      </div>

      <!-- 4) Crop pills (rendered only when the farm has crops) -->
      <div class="sc-field" id="scCropPillsWrap" hidden>
        <label>Crop</label>
        <div class="sc-crop-pills" id="scCropPills"></div>
      </div>
      <select id="scFieldCrop" hidden>
        <option value="">— Whole farm (no specific crop) —</option>
      </select>

      <!-- Collapsed secondary options -->
      <button type="button" class="sc-more-toggle" id="scMoreToggle" aria-expanded="false">&#9881;&#65039; More options (Repeat, Priority, Dosage notes)</button>
      <div class="sc-more" id="scMoreOptions" hidden>
        <div class="sc-field">
          <label>Priority</label>
          <div class="sc-prio-pills" id="scPrioPills" role="group" aria-label="Priority">
            <button type="button" class="sc-prio-pill" data-prio="low">Low</button>
            <button type="button" class="sc-prio-pill is-active" data-prio="medium">Medium</button>
            <button type="button" class="sc-prio-pill" data-prio="high">High</button>
          </div>
          <select id="scFieldPriority" hidden>
            <option value="low">Low</option>
            <option value="medium" selected>Medium</option>
            <option value="high">High</option>
            <option value="critical">Critical</option>
          </select>
        </div>

        <div class="sc-form-grid sc-form-grid--two">
          <div class="sc-field">
            <label for="scFieldRecurrence">Recurrence</label>
            <select id="scFieldRecurrence">
              <option value="none">One-off</option>
              <option value="daily">Daily</option>
              <option value="weekly">Weekly</option>
              <option value="biweekly">Every 2 weeks</option>
              <option value="monthly">Monthly</option>
            </select>
          </div>
          <div class="sc-field">
            <label for="scFieldReminder">Reminder</label>
            <select id="scFieldReminder">
              <option value="due_7am" selected>7:00 AM on due date</option>
              <option value="1h">1 hour before</option>
              <option value="1d">1 day before</option>
              <option value="none">None</option>
            </select>
          </div>
        </div>

        <div class="sc-field">
          <label for="scFieldDescription">Dosage / Notes</label>
          <textarea id="scFieldDescription" maxlength="1000" placeholder="Inputs, application rate, or block..."></textarea>
        </div>

        <?php if (count($farms) > 1): ?>
        <div class="sc-field">
          <label for="scFieldFarm">Farm</label>
          <select id="scFieldFarm">
            <?php foreach ($farms as $fItem): ?>
              <option value="<?= (int)$fItem['id'] ?>"><?= h((string)$fItem['farm_name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php else: ?>
        <select id="scFieldFarm" aria-hidden="true" hidden>
          <?php foreach ($farms as $fItem): ?>
            <option value="<?= (int)$fItem['id'] ?>"><?= h((string)$fItem['farm_name']) ?></option>
          <?php endforeach; ?>
        </select>
        <?php endif; ?>
      </div>

      <!-- Repeat-until stays hidden from the quick flow; existing rules persist on edit. -->
      <input type="date" id="scFieldRecUntil" hidden>
      <!-- Legacy custom-RRULE carriers: kept so editing an old custom series
           never loses its rule — the raw syntax is no longer shown anywhere. -->
      <div id="scCustomRruleWrap" hidden>
        <label for="scFieldRrule">Custom RFC 5545 RRULE</label>
        <input type="text" id="scFieldRrule">
      </div>
      <select id="scFieldStatus" hidden>
        <option value="planned">Planned</option>
        <option value="in_progress">In Progress</option>
        <option value="completed">Completed</option>
        <option value="skipped">Skipped</option>
        <option value="overdue">Overdue</option>
      </select>

      <!-- Completion Log: only surfaces from the Mark Completed action (not creation). -->
      <div class="sc-field" id="scCompleteNotesWrap" hidden>
        <label for="scFieldNotes">Field Notes / Completion Log</label>
        <textarea id="scFieldNotes" maxlength="1500" placeholder="Observations recorded during or after completion..."></textarea>
      </div>

      <div class="sc-modal-actions">
        <div class="sc-actions-row">
          <button type="button" class="sc-btn-danger" id="scModalDeleteBtn" hidden>Delete</button>
          <button type="button" class="sc-btn-complete" id="scModalCompleteBtn" hidden>Mark Completed</button>
        </div>
        <button type="submit" class="sc-btn-save sc-btn-save--sticky">Save Task</button>
      </div>
    </form>
  </div>
</div>

<?php require __DIR__ . '/includes/recommendations_drawer.php'; ?>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
