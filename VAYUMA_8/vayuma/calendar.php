<?php
/**
 * VAYUMA — Farm Calendar (Step 4).
 * Persistent activity calendar: month/week/day/agenda views, farmer actions
 * (complete, skip, reschedule, cancel, manual activities), deterministic
 * schedule generation, weather-aware alerts with provenance, notifications and
 * contextual AI recommendations. Deterministic rules own the maths; AI only
 * explains and never alters records.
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
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/lib/agronomy_scheduler.php';
require_once __DIR__ . '/lib/agronomy_knowledge.php';
require_once __DIR__ . '/lib/weather_service.php';
require_once __DIR__ . '/lib/farm_notifications.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: login.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'farmer') { header('Location: dashboard.php'); exit; }

if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}
/* Guarantee $h is a valid callable in every scope (the templates call
 * $h(...) as a variable function). Falls back to the same escaping as h(). */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');

$userId = (int)$_SESSION['user_id'];
$fullName = (string)($_SESSION['full_name'] ?? '');
$activePage = basename($_SERVER['PHP_SELF']);

$navLinks = [
    'Overview' => 'farmer_dashboard.php',
    'My Farms' => 'my_farms.php',
    'Farm Calendar' => 'calendar.php',
    'Crops & Enterprises' => 'crops_enterprises.php',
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
        if ($value !== null && $value !== '') $params[$key] = $value;
    }
    return 'calendar.php' . ($params ? '?' . http_build_query($params) : '');
}

function vayuma_cal_valid_date(string $value): ?string
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return null;
    $t = strtotime($value);
    return $t !== false ? date('Y-m-d', $t) : null;
}

$flash = (string)($_SESSION['calendar_flash'] ?? '');
$flashError = (string)($_SESSION['calendar_flash_error'] ?? '');
unset($_SESSION['calendar_flash'], $_SESSION['calendar_flash_error']);

/* ------------------------------------------------------------------ POST actions */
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
        $farmId = (int)($_POST['farm_id'] ?? 0);
        $farm = vayuma_owned_farm($conn, $farmId, $userId);
        $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 180);
        $category = (string)($_POST['category'] ?? 'general');
        $date = vayuma_cal_valid_date((string)($_POST['date'] ?? ''));
        $priority = (string)($_POST['priority'] ?? 'normal');
        $cropId = (int)($_POST['crop_id'] ?? 0) ?: null;
        $validCategories = ['land_preparation', 'planting', 'establishment', 'weed_management', 'fertilisation', 'irrigation', 'pest_disease', 'pruning_maintenance', 'harvest', 'post_harvest', 'general'];
        if (!$farm) {
            $_SESSION['calendar_flash_error'] = 'Select one of your farms.';
        } elseif ($title === '' || $date === null || !in_array($category, $validCategories, true) || !in_array($priority, ['low', 'normal', 'high'], true)) {
            $_SESSION['calendar_flash_error'] = 'Check the activity title, date and category.';
        } else {
            $cropOk = null;
            if ($cropId !== null) {
                $chk = $conn->prepare('SELECT id FROM farm_crops WHERE id=? AND farm_id=? LIMIT 1');
                $chk->bind_param('ii', $cropId, $farmId);
                $chk->execute();
                $cropOk = $chk->get_result()->fetch_assoc();
                $chk->close();
                if (!$cropOk) $cropId = null;
            }
            $ins = $conn->prepare('INSERT INTO farm_calendar_activities (farm_id, user_id, crop_id, activity_category, title, description, scheduled_date, priority, is_manual) VALUES (?,?,?,?,?,?,?,?,1)');
            $description = mb_substr(trim((string)($_POST['description'] ?? '')), 0, 500) ?: null;
            $ins->bind_param('iiisssss', $farmId, $userId, $cropId, $category, $title, $description, $date, $priority);
            if ($ins->execute()) {
                $evt = $conn->prepare('INSERT INTO farm_activity_events (activity_id, action, detail, actor_user_id) VALUES (?,"created",?,?)');
                $detail = 'Added manually.';
                $newId = $ins->insert_id;
                $evt->bind_param('isi', $newId, $detail, $userId);
                $evt->execute();
                $evt->close();
                $_SESSION['calendar_flash'] = 'Activity added to your farm calendar.';
            } else {
                $_SESSION['calendar_flash_error'] = 'The activity could not be saved.';
            }
            $ins->close();
        }
        header('Location: ' . vayuma_cal_query(['date' => $date, 'farm' => $farmId ?: null]));
        exit;
    }

    if ($action === 'schedule_generate') {
        $farmId = (int)($_POST['farm_id'] ?? 0);
        $cropId = (int)($_POST['crop_id'] ?? 0);
        if (!vayuma_owned_farm($conn, $farmId, $userId)) {
            $_SESSION['calendar_flash_error'] = 'That farm was not found for your account.';
        } else {
            /* Phase 7 Milestone 7.4: the deterministic blueprint is shown for
               review first — nothing is written to the calendar until the
               farmer confirms it. */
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
            /* Only rows the farmer kept, with their adjusted dates. Server-side
               validation stays authoritative: dates are normalised, unknown
               indexes ignored, and the duplicate guard re-runs at commit. */
            $committedRows = [];
            foreach ($draft['rows'] as $idx => $row) {
                if (!isset($_POST['include'][$idx])) continue;
                if (!is_array($row) || !isset($row['rule_id'], $row['date'])) continue;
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

/* ------------------------------------------------------------------ view state */
/* Blueprint review: explicit cancel, and stale drafts expire quietly. */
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
$view = in_array($_GET['view'] ?? '', ['month', 'week', 'day', 'agenda'], true) ? (string)$_GET['view'] : 'month';
$today = date('Y-m-d');
$anchorDate = vayuma_cal_valid_date((string)($_GET['date'] ?? '')) ?: $today;
$farmFilter = isset($_GET['farm']) ? (int)$_GET['farm'] : null;
if ($farmFilter !== null && $farmFilter < 1) $farmFilter = null;
$cropFilter = isset($_GET['crop']) ? (int)$_GET['crop'] : null;
if ($cropFilter !== null && $cropFilter < 1) $cropFilter = null;
$categoryFilter = trim((string)($_GET['category'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$search = trim((string)($_GET['q'] ?? ''));
/* Deep links from next steps (lib/next_steps.php): an allowlisted section to
   highlight. Only these fixed values are used; the raw parameter is never echoed. */
$focusSection = in_array($_GET['focus'] ?? '', ['today', 'weather', 'plan'], true) ? (string)$_GET['focus']
    : (($_GET['filter'] ?? '') === 'overdue' ? 'overdue' : '');
$focusClass = static fn(string $section): string => $focusSection === $section ? ' is-focus' : '';

if (!$dbFailed) vayuma_calendar_sync_statuses($conn, $userId);

/* Range depends on the view. */
if ($view === 'month') {
    $monthStart = date('Y-m-01', strtotime($anchorDate));
    $monthEnd = date('Y-m-t', strtotime($anchorDate));
    $gridStart = date('Y-m-d', strtotime($monthStart . ' -' . ((int)date('N', strtotime($monthStart)) - 1) . ' days'));
    $gridEnd = date('Y-m-d', strtotime($monthEnd . ' +' . (8 - (int)date('N', strtotime($monthEnd))) . ' days'));
    $rangeStart = $gridStart; $rangeEnd = $gridEnd;
    $heading = date('F Y', strtotime($anchorDate));
} elseif ($view === 'week') {
    $weekStart = date('Y-m-d', strtotime($anchorDate . ' -' . ((int)date('N', strtotime($anchorDate)) - 1) . ' days'));
    $rangeStart = $weekStart; $rangeEnd = date('Y-m-d', strtotime($weekStart . ' +6 days'));
    $heading = date('j M', strtotime($rangeStart)) . ' – ' . date('j M Y', strtotime($rangeEnd));
} elseif ($view === 'day') {
    $rangeStart = $anchorDate; $rangeEnd = $anchorDate;
    $heading = date('l j F Y', strtotime($anchorDate));
} else {
    $rangeStart = $today; $rangeEnd = date('Y-m-d', strtotime($today . ' +21 days'));
    $heading = 'Next three weeks';
}

$activities = $dbFailed ? [] : (vayuma_calendar_activities($conn, $userId, $farmFilter, $cropFilter, $categoryFilter, $statusFilter, $search, $rangeStart, $rangeEnd) ?? []);

/* Overdue backlog (last 60 days) shown separately from the chosen view. */
$overdue = $dbFailed ? [] : (vayuma_calendar_activities($conn, $userId, $farmFilter, $cropFilter, $categoryFilter, 'overdue', $search, date('Y-m-d', strtotime($today . ' -60 days')), $today) ?? []);

/* Farms/crops for filters + generation + weather. */
$cropsByFarm = [];
if (!$dbFailed) {
    foreach ($farms as $farmItem) {
        $cropsByFarm[(int)$farmItem['id']] = vayuma_farm_crops($conn, (int)$farmItem['id']) ?? [];
    }
}
$selectedFarmId = $farmFilter;
if ($selectedFarmId === null && $farms) {
    $selectedFarmId = (int)$farms[0]['id']; // primary listing order from vayuma_farmer_farms
}
$selectedFarm = null;
if ($selectedFarmId !== null) {
    foreach ($farms as $farmItem) if ((int)$farmItem['id'] === $selectedFarmId) $selectedFarm = $farmItem;
}

/* Weather for the selected farm (never blocks the page). */
$weather = null;
$weatherRules = [];
if ($selectedFarm && !$dbFailed) {
    $weather = vayuma_weather_for_farm($conn, $selectedFarm);
    $r = $conn->query('SELECT * FROM agro_weather_rules WHERE is_active=1');
    $weatherRules = $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
}
$weatherAlerts = ($weather && $weatherRules) ? vayuma_weather_evaluate_rules($weatherRules, $weather, $today) : [];

/* Recommendations + notifications. */
$recommendations = [];
$notifications = [];
if (!$dbFailed) {
    // Milestone 7.5: expired/snoozed excluded, priority-ordered (mirrors the drawer).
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
    $notifications = vayuma_notifications_list($conn, $userId, 10, false);
    $unread = vayuma_notifications_unread_count($conn, $userId);
}
$unread = $unread ?? 0;

/* Month grid (weeks starting Monday). */
function vayuma_month_grid(string $gridStart, string $gridEnd, array $activities): array
{
    $byDate = [];
    foreach ($activities as $activity) $byDate[$activity['scheduled_date']][] = $activity;
    $weeks = [];
    $cursor = $gridStart;
    while (strtotime($cursor) <= strtotime($gridEnd)) {
        $week = [];
        for ($i = 0; $i < 7; $i++) {
            $week[] = ['date' => $cursor, 'in_month' => date('n', strtotime($cursor)) === (int)date('n', strtotime($gridStart . ' +3 days')), 'activities' => $byDate[$cursor] ?? []];
            $cursor = date('Y-m-d', strtotime($cursor . ' +1 day'));
        }
        $weeks[] = $week;
    }
    return $weeks;
}

function vayuma_open_activity_id(): ?int
{
    $id = (int)($_GET['activity'] ?? 0);
    return $id > 0 ? $id : null;
}

require_once __DIR__ . '/includes/ui_simple.php';
?>
<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>

    <div class="va-main--content" style="min-width:0;">
      <link rel="stylesheet" href="frontend/css/farm-calendar.css?v=1">
      <link rel="stylesheet" href="frontend/css/elevate.css?v=3">

      <nav class="fw-subnav" aria-label="Workspace sections">
        <?php foreach ($navLinks as $label => $href): ?>
          <a href="<?= h($href) ?>" class="<?= $activePage === strtok((string)$href, '?') ? 'is-active' : '' ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
      </nav>

      <header class="fc-head">
        <div>
          <h1 class="va-text-xl va-font-semibold">Farm Calendar</h1>
          <p class="va-text-muted va-text-sm">Your farm plan in one place. Activities are calculated from verified agronomic rules and your own records — and you stay in control of every action.</p>
        <!-- Season phase timeline (Phase 8) -->
        <div class="vy-season-timeline" role="list" aria-label="Season phases">
          <div class="vy-season-timeline__phase vy-season-timeline__phase--done" aria-label="Land preparation">
            <span class="vy-season-timeline__dot"></span>
            <span><?= $h(t('season_land_prep', 'Land prep')) ?></span>
          </div>
          <div class="vy-season-timeline__phase vy-season-timeline__phase--active" aria-label="Planting">
            <span class="vy-season-timeline__dot"></span>
            <span><?= $h(t('season_planting', 'Planting')) ?></span>
          </div>
          <div class="vy-season-timeline__phase" aria-label="Tending">
            <span class="vy-season-timeline__dot"></span>
            <span><?= $h(t('season_tending', 'Tending')) ?></span>
          </div>
          <div class="vy-season-timeline__phase" aria-label="Harvest">
            <span class="vy-season-timeline__dot"></span>
            <span><?= $h(t('season_harvest', 'Harvest')) ?></span>
          </div>
        </div>

        <?php if ($selectedFarm && count($cropsByFarm[$selectedFarmId] ?? []) === 0): ?>
        <div class="vy-empty vy-empty--compact" role="status" style="margin-top:12px;">
          <span class="vy-empty--icon" aria-hidden="true">🌱</span>
          <h2 class="vy-empty--title"><?= $h(t('season_no_crops', 'No crops with planting dates yet')) ?></h2>
          <p class="vy-empty--body"><?= $h(t('season_no_crops_body', 'Add crops to see stage-based tasks.')) ?></p>
        </div>
        <?php endif; ?>

        <?php if (!$selectedFarm): ?>
        <div class="vy-empty vy-empty--compact" role="status" style="margin-top:12px;">
          <span class="vy-empty--icon" aria-hidden="true">🌾</span>
          <h2 class="vy-empty--title"><?= $h(t('season_select_farm', 'Select a farm')) ?></h2>
          <p class="vy-empty--body"><?= $h(t('season_select_farm_body', 'Choose a farm from the sidebar to view its seasonal calendar.')) ?></p>
        </div>
        <?php endif; ?>

        </div>
        <details class="fc-bell">
          <summary class="va-btn va-btn--outline va-btn--sm" aria-label="Notifications<?= $unread ? ', ' . $unread . ' unread' : '' ?>">
            <svg class="va-icon" width="16" height="16" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-bell"/></svg>
            Notifications<?= $unread ? ' (' . (int)$unread . ')' : '' ?>
          </summary>
          <div class="fc-bell--panel" role="region" aria-label="Notifications list">
            <?php if (!$notifications): ?>
              <p class="va-text-muted va-text-sm">No notifications yet.</p>
            <?php else: ?>
              <ul class="fc-bell--list">
                <?php foreach ($notifications as $notification): ?>
                  <li class="<?= $notification['read_at'] ? '' : 'is-unread' ?>">
                    <span class="fc-bell--title"><?= h($notification['title']) ?></span>
                    <span class="va-text-muted va-text-sm"><?= h($notification['body']) ?></span>
                    <time class="va-text-muted va-text-xs"><?= h(substr((string)$notification['created_at'], 0, 16)) ?></time>
                  </li>
                <?php endforeach; ?>
              </ul>
              <form method="post" class="fc-bell--actions"><?= vayuma_csrf_field() ?>
                <input type="hidden" name="action" value="notifications_read_all">
                <button type="submit" class="va-btn va-btn--outline va-btn--sm">Mark all as read</button>
              </form>
            <?php endif; ?>
          </div>
        </details>
      </header>

      <?php if ($flash !== ''): ?>
        <div class="va-toast va-toast--success" role="status"><div class="va-toast--msg"><?= h($flash) ?></div></div>
      <?php endif; ?>
      <?php if ($flashError !== ''): ?>
        <div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg"><?= h($flashError) ?></div></div>
      <?php endif; ?>
      <?php if ($dbFailed): ?>
        <div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg">The calendar could not be loaded. Please try again shortly.</div></div>
      <?php endif; ?>
      <?php if (!$dbFailed) {
          // One-line next step that is not about this page (nothing when nothing is waiting).
          require_once __DIR__ . '/lib/next_steps.php';
          echo vayuma_ns_render(vayuma_ns_steps($conn, $userId, 'farmer', ['current_page' => 'calendar.php', 'active_farm_id' => (int)($farmFilter ?? 0)]), ['compact' => true]);
      } ?>
      <style>.fc-panel { scroll-margin-top: 84px; } .fc-panel.is-focus { outline: 2px solid var(--va-accent, #E2B93B); outline-offset: 3px; }</style>

      <?php if ($reviewDraft && !$dbFailed): ?>
        <section class="fc-panel" aria-labelledby="fc-review-h" style="border:2px solid #E2B93B;">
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
                  <span class="va-text-xs va-text-muted"><?= h(vayuma_activity_category_label((string)$row['category'])) ?> · window <?= $row['earliest'] ? h((string)$row['earliest']) : '—' ?> to <?= $row['latest'] ? h((string)$row['latest']) : '—' ?><?= (int)$row['priority'] === 1 ? ' · high priority' : '' ?></span>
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

      <?php if ($overdue): ?>
        <section class="fc-panel fc-panel--alert<?= $focusClass('overdue') ?>" aria-labelledby="fc-overdue-h">
          <h2 id="fc-overdue-h" class="va-text-base va-font-semibold">Overdue activities (<?= count($overdue) ?>)</h2>
          <p class="va-text-muted va-text-sm">These passed their planned date in the last 60 days. Complete, reschedule or skip them to keep your record true.</p>
          <ul class="fc-list">
            <?php foreach (array_slice($overdue, 0, 8) as $activity): $open = vayuma_open_activity_id() === (int)$activity['id']; ?>
              <li>
                <details<?= $open ? ' open' : '' ?>>
                  <summary><span class="fc-chip fc-chip--overdue">Overdue</span> <strong><?= h($activity['title']) ?></strong> <span class="va-text-muted va-text-sm"><?= h($activity['farm_name']) ?> · was <?= h(date('j M', strtotime((string)$activity['scheduled_date']))) ?></span></summary>
                  <?php $explain = vayuma_activity_explain($conn, $activity); ?>
                  <?php require __DIR__ . '/includes/calendar_activity_card.php'; ?>
                </details>
              </li>
            <?php endforeach; ?>
          </ul>
        </section>
      <?php endif; ?>

      <?php if ($recommendations): ?>
        <section class="fc-panel" id="va-recs-section" aria-labelledby="fc-rec-h">
          <h2 id="fc-rec-h" class="va-text-base va-font-semibold">Recommendations for your farm</h2>
          <ul class="fc-list">
            <?php foreach ($recommendations as $recommendation): ?>
              <li class="fc-recommendation">
                <div>
                  <span class="fc-chip <?= $recommendation['basis'] === 'ai_rag' ? 'fc-chip--ai' : 'fc-chip--weather' ?>"><?= $recommendation['basis'] === 'ai_rag' ? 'AI advisory (unverified)' : 'Weather check' ?></span>
                  <strong><?= h($recommendation['title']) ?></strong>
                  <p class="va-text-sm"><?= nl2br(h(mb_substr((string)$recommendation['body'], 0, 600))) ?></p>
                  <?php if ($recommendation['suggested_action']): ?><p class="va-text-sm"><strong>Suggested next step:</strong> <?= h($recommendation['suggested_action']) ?></p><?php endif; ?>
                  <?php if ($recommendation['trigger_condition']): ?><p class="va-text-xs va-text-muted">Triggered by: <?= h($recommendation['trigger_condition']) ?><?= $recommendation['forecast_period'] ? ' · Forecast period: ' . h($recommendation['forecast_period']) : '' ?></p><?php endif; ?>
                  <?php if ($recommendation['data_freshness']): ?><p class="va-text-xs va-text-muted">Data freshness: <?= h($recommendation['data_freshness']) ?></p><?php endif; ?>
                  <?php if ($recommendation['confidence']): ?><p class="va-text-xs va-text-muted">Confidence: <?= h($recommendation['confidence']) ?></p><?php endif; ?>
                  <?php if ($recommendation['source_labels']): ?><p class="va-text-xs va-text-muted">Sources: <?= h($recommendation['source_labels']) ?></p><?php endif; ?>
                </div>
                <div class="fc-recommendation--actions">
                  <form method="post"><?= vayuma_csrf_field() ?>
                    <input type="hidden" name="action" value="recommendation_accept">
                    <input type="hidden" name="recommendation_id" value="<?= (int)$recommendation['id'] ?>">
                    <button type="submit" class="va-btn va-btn--primary va-btn--sm" data-busy-label="Applying…">Keep</button>
                  </form>
                  <form method="post"><?= vayuma_csrf_field() ?>
                    <input type="hidden" name="action" value="recommendation_dismiss">
                    <input type="hidden" name="recommendation_id" value="<?= (int)$recommendation['id'] ?>">
                    <button type="submit" class="va-btn va-btn--outline va-btn--sm" data-busy-label="Dismissing…">Dismiss</button>
                  </form>
                </div>
              </li>
            <?php endforeach; ?>
          </ul>
          <p class="va-text-xs va-text-muted">Weather checks are model estimates, not guarantees. AI advisories are generated from your records and cited sources and are never treated as verified institutional guidance.</p>
        </section>
      <?php endif; ?>

      <?php if ($selectedFarm): ?>
        <section class="fc-panel fc-weather<?= $focusClass('weather') ?>" aria-labelledby="fc-weather-h">
          <h2 id="fc-weather-h" class="va-text-base va-font-semibold">
            <svg class="va-icon" width="18" height="18" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-weather"/></svg>
            Weather for planning — <?= h((string)($weather['label'] ?? $selectedFarm['farm_name'])) ?>
          </h2>
          <?php if ($weather === null || $weather['status'] === 'unavailable'): ?>
            <p class="va-text-sm">Weather is not available for this farm right now. Your calendar works fully without it. To improve accuracy, save your farm's coordinates in <a href="farm_edit.php?id=<?= (int)$selectedFarm['id'] ?>">Farm Profile</a>.</p>
          <?php else: ?>
            <?php if ($weather['approximate_location']): ?>
              <p class="fc-weather--approx">Approximate location: this is county-centre weather, not exact farm weather. Save exact coordinates in <a href="farm_edit.php?id=<?= (int)$selectedFarm['id'] ?>">Farm Profile</a> for farm-level accuracy.</p>
            <?php endif; ?>
            <p class="va-text-xs va-text-muted"><?= h($weather['attribution']) ?> Retrieved <?= h(substr((string)$weather['fetched_at'], 0, 16)) ?><?= $weather['status'] === 'stale' ? ' (cached — latest refresh failed)' : '' ?>.</p>
            <div class="fc-weather--days" role="list">
              <?php foreach (array_slice($weather['days'], 0, 7) as $day): ?>
                <div class="fc-weather--day" role="listitem">
                  <span class="va-text-sm va-font-semibold"><?= h(date('D j', strtotime($day['date']))) ?></span>
                  <span class="va-text-xs"><?= $day['rain_probability'] !== null ? (int)$day['rain_probability'] . '%' : '—' ?> rain</span>
                  <span class="va-text-xs"><?= $day['rain_mm'] !== null ? (string)round($day['rain_mm'], 1) . ' mm' : '—' ?></span>
                  <span class="va-text-xs"><?= $day['t_max'] !== null ? (int)$day['t_max'] . '°' : '—' ?> / <?= $day['t_min'] !== null ? (int)$day['t_min'] . '°' : '—' ?></span>
                </div>
              <?php endforeach; ?>
            </div>
            <?php if ($weatherAlerts): ?>
              <ul class="fc-list fc-weather--alerts">
                <?php foreach ($weatherAlerts as $alert): ?>
                  <li>
                    <span class="fc-chip fc-chip--weather">Forecast check</span>
                    <strong><?= h($alert['title']) ?></strong>
                    <p class="va-text-sm"><?= h($alert['message']) ?></p>
                    <p class="va-text-xs va-text-muted">Trigger: <?= h($alert['rule_key']) ?> · Affected: <?= h(vayuma_activity_category_label($alert['applies_category'])) ?> · Period: <?= h($alert['period']) ?> · <?= h($alert['confidence']) ?></p>
                  </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          <?php endif; ?>
        </section>
      <?php endif; ?>

      <?php if (!$farms): ?>
        <section class="fc-panel">
          <h2 class="va-text-base va-font-semibold">Create a farm to start planning</h2>
          <p class="va-text-sm va-text-muted">Your farm calendar fills with activities once you have a farm with crops on it.</p>
          <a class="va-btn va-btn--primary" href="my_farms.php">Go to My Farms</a>
        </section>
      <?php else: ?>
        <section class="fc-panel<?= $focusClass('plan') ?>" aria-labelledby="fc-enterprises-h">
          <h2 id="fc-enterprises-h" class="va-text-base va-font-semibold">Enterprise schedules</h2>
          <p class="va-text-muted va-text-sm">Generate the activity plan for an enterprise from verified rules. Generating twice never duplicates activities. Changing a planting or establishment date on the crop page re-plans future activities and keeps completed history.</p>
          <?php foreach ($farms as $farmItem): ?>
            <div class="fc-enterprise-farm">
              <h3 class="va-text-sm va-font-semibold"><?= h((string)$farmItem['farm_name']) ?></h3>
              <?php $farmCrops = $cropsByFarm[(int)$farmItem['id']] ?? []; ?>
              <?php if (!$farmCrops): ?>
                <p class="va-text-sm va-text-muted">No enterprises yet. <a href="crops_enterprises.php?farm_id=<?= (int)$farmItem['id'] ?>">Add a crop or enterprise</a>.</p>
              <?php else: ?>
                <ul class="fc-enterprise-list">
                  <?php foreach ($farmCrops as $farmCrop): ?>
                    <li>
                      <span><?= h((string)$farmCrop['crop_name']) ?> <span class="va-text-xs va-text-muted">(<?= h((string)$farmCrop['production_type']) ?><?= $farmCrop['production_type'] === 'perennial' ? ($farmCrop['establishment_date'] ? ', established ' . h((string)$farmCrop['establishment_date']) : ', establishment date missing') : ($farmCrop['planting_date'] ? ', planted ' . h((string)$farmCrop['planting_date']) : ', planting date missing') ?>)</span></span>
                      <form method="post" class="fc-inline-form"><?= vayuma_csrf_field() ?>
                        <input type="hidden" name="action" value="schedule_generate">
                        <input type="hidden" name="farm_id" value="<?= (int)$farmItem['id'] ?>">
                        <input type="hidden" name="crop_id" value="<?= (int)$farmCrop['id'] ?>">
                        <button type="submit" class="va-btn va-btn--outline va-btn--sm" data-busy-label="Planning…">Plan activities</button>
                      </form>
                    </li>
                  <?php endforeach; ?>
                </ul>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </section>

        <section class="fc-panel<?= $focusClass('today') ?>" id="fc-day" aria-label="Calendar">
          <?php if ($view === 'day'): ?>
          <?php /* Mobile-first date strip: tap a day to move the agenda. Dots show real activity presence. */ ?>
          <div class="m-datestrip" role="navigation" aria-label="Pick a day">
            <?php
            $stripCounts = [];
            foreach ($activities as $stripActivity) { $stripCounts[$stripActivity['scheduled_date']] = ($stripCounts[$stripActivity['scheduled_date']] ?? 0) + 1; }
            $overdueCountForStrip = count($overdue);
            for ($i = -3; $i <= 3; $i++):
              $stripDate = date('Y-m-d', strtotime($anchorDate . ' ' . ($i >= 0 ? '+' . $i : $i) . ' days'));
              $stripHasActivities = ($stripDate === $today && $overdueCountForStrip > 0);
              $stripIsSelected = $stripDate === $anchorDate;
            ?>
              <a href="<?= h(vayuma_cal_query(['date' => $stripDate, 'view' => 'day', 'activity' => null])) ?>" class="<?= $stripIsSelected ? 'is-selected' : '' ?><?= $stripDate === $today ? ' is-today' : '' ?>">
                <span class="m-dow"><?= h(date('D', strtotime($stripDate))) ?></span>
                <span class="m-dom"><?= (int)date('j', strtotime($stripDate)) ?></span>
                <span class="m-dot <?= $stripIsSelected && $stripHasActivities ? 'has-overdue' : '' ?>" aria-hidden="true"></span>
                <span class="sr-only"><?= h(date('j F Y', strtotime($stripDate))) ?></span>
              </a>
            <?php endfor; ?>
          </div>
          <?php endif; ?>
          <div class="fc-toolbar">
            <div class="fc-toolbar--nav" role="navigation" aria-label="Calendar navigation">
              <?php
              if ($view === 'month') { $prevStep = '-1 month'; $nextStep = '+1 month'; }
              elseif ($view === 'week') { $prevStep = '-7 days'; $nextStep = '+7 days'; }
              elseif ($view === 'day') { $prevStep = '-1 day'; $nextStep = '+1 day'; }
              else { $prevStep = null; $nextStep = null; }
              ?>
              <?php if ($prevStep !== null): ?>
                <a class="va-btn va-btn--outline va-btn--sm" href="<?= h(vayuma_cal_query(['date' => date('Y-m-d', strtotime($anchorDate . ' ' . $prevStep))])) ?>" aria-label="Previous period"><svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg></a>
                <a class="va-btn va-btn--outline va-btn--sm" href="<?= h(vayuma_cal_query(['date' => $today])) ?>">Today</a>
                <a class="va-btn va-btn--outline va-btn--sm" href="<?= h(vayuma_cal_query(['date' => date('Y-m-d', strtotime($anchorDate . ' ' . $nextStep))])) ?>" aria-label="Next period"><svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
              <?php endif; ?>
            </div>
            <h2 class="va-text-base va-font-semibold"><?= h($heading) ?></h2>
            <div class="fc-toolbar--views" role="tablist" aria-label="Calendar view">
              <?php foreach (['month' => 'Month', 'week' => 'Week', 'day' => 'Day', 'agenda' => 'Agenda'] as $viewKey => $viewLabel): ?>
                <a class="fc-view<?= $view === $viewKey ? ' is-active' : '' ?>" role="tab" aria-selected="<?= $view === $viewKey ? 'true' : 'false' ?>" href="<?= h(vayuma_cal_query(['view' => $viewKey, 'date' => $anchorDate])) ?>"><?= $viewLabel ?></a>
              <?php endforeach; ?>
            </div>
          </div>

          <?php $fcActiveFilters = ($farmFilter !== null ? 1 : 0) + ($categoryFilter !== '' ? 1 : 0) + ($statusFilter !== '' ? 1 : 0) + ($search !== '' ? 1 : 0); ?>
          <details class="m-sheet">
            <summary aria-label="Open calendar filters">Filters<?= $fcActiveFilters ? ' (' . $fcActiveFilters . ')' : '' ?></summary>
            <div class="m-sheet--panel">
              <div class="m-sheet--grab" aria-hidden="true"></div>
              <div class="m-sheet--head"><h3>Filter activities</h3><button type="button" class="va-btn va-btn--outline va-btn--sm" data-sheet-close>Done</button></div>
          <form method="get" action="calendar.php" class="fc-filters">
            <input type="hidden" name="view" value="<?= h($view) ?>">
            <input type="hidden" name="date" value="<?= h($anchorDate) ?>">
            <label class="sr-only" for="fc-f-farm">Farm</label>
            <select id="fc-f-farm" name="farm">
              <option value="">All farms</option>
              <?php foreach ($farms as $farmItem): ?>
                <option value="<?= (int)$farmItem['id'] ?>" <?= $farmFilter === (int)$farmItem['id'] ? 'selected' : '' ?>><?= h((string)$farmItem['farm_name']) ?></option>
              <?php endforeach; ?>
            </select>
            <label class="sr-only" for="fc-f-category">Category</label>
            <select id="fc-f-category" name="category">
              <option value="">All categories</option>
              <?php foreach (['land_preparation', 'planting', 'establishment', 'weed_management', 'fertilisation', 'irrigation', 'pest_disease', 'pruning_maintenance', 'harvest', 'post_harvest', 'general'] as $catKey): ?>
                <option value="<?= $catKey ?>" <?= $categoryFilter === $catKey ? 'selected' : '' ?>><?= h(vayuma_activity_category_label($catKey)) ?></option>
              <?php endforeach; ?>
            </select>
            <label class="sr-only" for="fc-f-status">Status</label>
            <select id="fc-f-status" name="status">
              <option value="">All statuses</option>
              <?php foreach (['scheduled', 'due_soon', 'due_today', 'overdue', 'completed', 'skipped'] as $statusKey): ?>
                <option value="<?= $statusKey ?>" <?= $statusFilter === $statusKey ? 'selected' : '' ?>><?= h(vayuma_calendar_status_label($statusKey)) ?></option>
              <?php endforeach; ?>
            </select>
            <label class="sr-only" for="fc-f-q">Search activities</label>
            <input id="fc-f-q" type="search" name="q" value="<?= h($search) ?>" placeholder="Search activities…" maxlength="80">
            <button type="submit" class="va-btn va-btn--primary va-btn--sm" data-busy-label="Applying filters…">Apply filters</button>
            <a class="va-btn va-btn--outline va-btn--sm" href="<?= h(vayuma_cal_query(['q' => null, 'category' => null, 'status' => null, 'crop' => null, 'farm' => null])) ?>">Clear all</a>
          </form>
            </div>
          </details>

          <?php if ($view === 'month'): ?>
            <div class="fc-month" role="grid" aria-label="<?= h($heading) ?> calendar">
              <div class="fc-month--weekdays" role="row">
                <?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $weekday): ?>
                  <span role="columnheader"><?= $weekday ?></span>
                <?php endforeach; ?>
              </div>
              <?php foreach (vayuma_month_grid($gridStart, $gridEnd, $activities) as $week): ?>
                <div class="fc-month--week" role="row">
                  <?php foreach ($week as $cell): ?>
                    <div class="fc-month--day<?= $cell['in_month'] ? '' : ' is-out' ?><?= $cell['date'] === $today ? ' is-today' : '' ?>" role="gridcell">
                      <span class="fc-month--date" aria-hidden="true"><?= (int)date('j', strtotime($cell['date'])) ?></span>
                      <span class="sr-only"><?= h(date('j F', strtotime($cell['date']))) ?></span>
                      <?php foreach (array_slice($cell['activities'], 0, 3) as $cellActivity): ?>
                        <a class="fc-month--event fc-status--<?= h($cellActivity['effective_status']) ?>" href="<?= h(vayuma_cal_query(['date' => $cell['date'], 'activity' => $cellActivity['id'], 'view' => 'day'])) ?>" title="<?= h($cellActivity['title']) ?>"><?= h($cellActivity['title']) ?></a>
                      <?php endforeach; ?>
                      <?php if (count($cell['activities']) > 3): ?>
                        <a class="fc-month--more" href="<?= h(vayuma_cal_query(['date' => $cell['date'], 'view' => 'day'])) ?>">+<?= count($cell['activities']) - 3 ?> more</a>
                      <?php endif; ?>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <?php if ($view === 'week'): ?>
              <?php
              $weekActivities = [];
              foreach ($activities as $activity) $weekActivities[$activity['scheduled_date']][] = $activity;
              ?>
              <div class="fc-week">
                <?php for ($i = 0; $i < 7; $i++): $dayDate = date('Y-m-d', strtotime($rangeStart . ' +' . $i . ' days')); ?>
                  <div class="fc-week--day<?= $dayDate === $today ? ' is-today' : '' ?>">
                    <h3 class="va-text-sm va-font-semibold"><?= h(date('l j M', strtotime($dayDate))) ?></h3>
                    <?php if (empty($weekActivities[$dayDate])): ?>
                      <p class="va-text-xs va-text-muted">Nothing planned.</p>
                    <?php else: ?>
                      <ul class="fc-list">
                        <?php foreach ($weekActivities[$dayDate] as $activity): $open = vayuma_open_activity_id() === (int)$activity['id']; ?>
                          <li>
                            <details<?= $open ? ' open' : '' ?>>
                              <summary><span class="fc-chip fc-status--<?= h($activity['effective_status']) ?>"><?= h(vayuma_calendar_status_label($activity['effective_status'])) ?></span> <strong><?= h($activity['title']) ?></strong></summary>
                              <?php $explain = vayuma_activity_explain($conn, $activity); ?><?php require __DIR__ . '/includes/calendar_activity_card.php'; ?>
                            </details>
                          </li>
                        <?php endforeach; ?>
                      </ul>
                    <?php endif; ?>
                  </div>
                <?php endfor; ?>
              </div>
            <?php else: ?>
              <?php if (!$activities): ?>
                <p class="va-text-sm va-text-muted"><?= $view === 'day' ? 'Nothing planned for this day.' : 'Nothing planned in this period. Add an activity below or plan an enterprise schedule above.' ?></p>
              <?php else: ?>
                <ul class="fc-list fc-agenda">
                  <?php foreach ($activities as $activity): $open = vayuma_open_activity_id() === (int)$activity['id']; ?>
                    <li>
                      <details<?= $open ? ' open' : '' ?>>
                        <summary>
                          <span class="fc-chip fc-status--<?= h($activity['effective_status']) ?>"><?= h(vayuma_calendar_status_label($activity['effective_status'])) ?></span>
                          <strong><?= h($activity['title']) ?></strong>
                          <span class="va-text-muted va-text-sm"><?= h(date('D j M Y', strtotime((string)$activity['scheduled_date']))) ?> · <?= h((string)$activity['farm_name']) ?><?= $activity['crop_name'] ? ' · ' . h((string)$activity['crop_name']) : '' ?> · <?= h(vayuma_activity_category_label((string)$activity['activity_category'])) ?></span>
                        </summary>
                        <?php $explain = vayuma_activity_explain($conn, $activity); ?><?php require __DIR__ . '/includes/calendar_activity_card.php'; ?>
                      </details>
                    </li>
                  <?php endforeach; ?>
                </ul>
              <?php endif; ?>
            <?php endif; ?>
          <?php endif; ?>
        </section>

        <section class="fc-panel" aria-labelledby="fc-add-h">
          <h2 id="fc-add-h" class="va-text-base va-font-semibold">Add your own activity</h2>
          <form method="post" class="fc-add-form"><?= vayuma_csrf_field() ?>
            <input type="hidden" name="action" value="activity_add">
            <div class="fc-form-grid">
              <label>Farm
                <select name="farm_id" required>
                  <?php foreach ($farms as $farmItem): ?>
                    <option value="<?= (int)$farmItem['id'] ?>" <?= $selectedFarmId === (int)$farmItem['id'] ? 'selected' : '' ?>><?= h((string)$farmItem['farm_name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <label>Enterprise (optional)
                <select name="crop_id">
                  <option value="">—</option>
                  <?php foreach (($cropsByFarm[$selectedFarmId ?? 0] ?? []) as $farmCrop): ?>
                    <option value="<?= (int)$farmCrop['id'] ?>"><?= h((string)$farmCrop['crop_name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <label>Title
                <input type="text" name="title" maxlength="180" required placeholder="e.g. Repair drainage channel">
              </label>
              <label>Category
                <select name="category">
                  <?php foreach (['general', 'land_preparation', 'planting', 'establishment', 'weed_management', 'fertilisation', 'irrigation', 'pest_disease', 'pruning_maintenance', 'harvest', 'post_harvest'] as $catKey): ?>
                    <option value="<?= $catKey ?>"><?= h(vayuma_activity_category_label($catKey)) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <label>Date
                <input type="date" name="date" value="<?= h($today) ?>" required>
              </label>
              <label>Priority
                <select name="priority">
                  <option value="normal">Normal</option>
                  <option value="high">High</option>
                  <option value="low">Low</option>
                </select>
              </label>
              <label class="fc-form-full">Notes (optional)
                <input type="text" name="description" maxlength="500" placeholder="Anything you want to remember about it">
              </label>
            </div>
            <button type="submit" class="va-btn va-btn--primary">Add activity</button>
          </form>
        </section>
      <?php endif; ?>

      <p class="va-text-xs va-text-muted fc-footnote">Schedules come from VAYUMA's agronomic rule base (see each activity's "why this was planned"). Lifecycle checks also run server-side every 15 minutes. Nothing here is automatic field work: you confirm every completed, skipped or moved activity.</p>
    </div>
  </div>
</main>
<?php require __DIR__ . '/includes/recommendations_drawer.php'; ?>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
