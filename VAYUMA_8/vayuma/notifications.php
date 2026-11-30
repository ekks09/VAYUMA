<?php
/**
 * VAYUMA — Notification centre (Step 5 mobile screen).
 * Real in-app notifications only (dedupe-keyed writes from the calendar
 * lifecycle tick and recommendations). Read/unread states, category filters,
 * mark-as-read. SMS/email channels are not claimed anywhere.
 */
session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/empty_state.php';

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
require_once __DIR__ . '/lib/farm_notifications.php';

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
    'Farm Calendar' => 'calendar.php',
    'Intelligence' => 'intelligence.php',
    'Profile & Settings' => 'profile.php?return_to=notifications.php',
];

$category = trim((string)($_GET['type'] ?? ''));
$vayumaPrefs = [];
try {
    $prefsRead = $conn->prepare('SELECT quiet_hours_start, quiet_hours_end, max_per_day FROM ai_notification_prefs WHERE user_id = ? LIMIT 1');
    if ($prefsRead) {
        $prefsRead->bind_param('i', $userId);
        $prefsRead->execute();
        $vayumaPrefs = $prefsRead->get_result()->fetch_assoc() ?: [];
        $prefsRead->close();
    }
} catch (Throwable $prefsReadError) {
    $vayumaPrefs = []; // migration not applied: form still renders, saving explains why
}
$validTypes = ['activity_due_soon', 'activity_due_today', 'activity_overdue', 'weather_warning', 'recommendation_new', 'schedule_change', 'ai_alert'];
if (!in_array($category, $validTypes, true)) $category = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'mark_read') {
    if (vayuma_csrf_valid()) {
        $notificationId = (int)($_POST['notification_id'] ?? 0);
        vayuma_notifications_mark_read($conn, $userId, $notificationId > 0 ? $notificationId : null);
    }
    header('Location: notifications.php' . ($category !== '' ? '?type=' . $category : ''));
    exit;
}

$notifications = vayuma_notifications_list($conn, $userId, 60, false);
$unread = vayuma_notifications_unread_count($conn, $userId);
$counts = ['activities' => 0, 'weather' => 0, 'recommendations' => 0, 'subscription' => 0, 'ai' => 0];
foreach ($notifications as $notification) {
    if (str_starts_with((string)$notification['type'], 'activity_')) $counts['activities']++;
    elseif ($notification['type'] === 'weather_warning') $counts['weather']++;
    elseif (in_array($notification['type'], ['recommendation_new', 'schedule_change'], true)) $counts['recommendations']++;
    elseif (in_array($notification['type'], ['trial_ending', 'trial_ended'], true)) $counts['subscription']++;
    elseif ($notification['type'] === 'ai_alert') $counts['ai']++;
}
$visible = array_values(array_filter($notifications, static function ($notification) use ($category) {
    if ($category === '') return true;
    if ($category === 'recommendation_new') return in_array($notification['type'], ['recommendation_new', 'schedule_change'], true);
    return $notification['type'] === $category;
}));

function vayuma_notif_group(string $type): string
{
    if (str_starts_with($type, 'activity_')) return 'Farm activities';
    if ($type === 'weather_warning') return 'Weather warnings';
    if ($type === 'schedule_change') return 'Schedule changes';
    if ($type === 'trial_ending' || $type === 'trial_ended') return 'Subscription';
    if ($type === 'setup_complete') return t('notif_group_setup');
    if ($type === 'daily_checklist' || $type === 'agenda_reminder') return t('notif_group_plan');
    if ($type === 'ai_alert') return t('aip_notif_group');
    return 'Recommendations';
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
          <h1 class="va-text-xl va-font-semibold">Notifications</h1>
          <p class="va-text-muted va-text-sm"><?= $unread ? (int)$unread . ' unread.' : 'You are all caught up.' ?> In-app only — VAYUMA does not claim SMS or email delivery.</p>
        </div>
      </header>

      <?php $prefsNotice = (string)($_SESSION['notif_prefs_notice'] ?? ''); $prefsOk = !empty($_SESSION['notif_prefs_ok']); unset($_SESSION['notif_prefs_notice'], $_SESSION['notif_prefs_ok']); ?>
      <?php if ($prefsNotice !== ''): ?>
        <p class="<?= $prefsOk ? 'success' : 'va-profile-error' ?>" role="status" style="margin:8px 0;"><?= h($prefsNotice) ?></p>
      <?php endif; ?>
      <details class="va-card va-card--p" style="margin:10px 0;">
        <summary style="cursor:pointer;font-weight:700;color:#173D2A;"><?= h(t('prefs_title')) ?></summary>
        <form method="post" action="auth/save_notification_prefs.php" style="margin-top:10px;display:grid;gap:10px;max-width:420px;">
          <?= vayuma_csrf_field() ?>
          <p class="va-text-sm va-text-muted" style="margin:0;"><?= h(t('prefs_intro')) ?></p>
          <label class="va-text-sm"><?= h(t('prefs_quiet_start')) ?>
            <input class="va-profile-input" type="time" name="quiet_hours_start" value="<?= h((string)($vayumaPrefs['quiet_hours_start'] ?? '')) ?>">
          </label>
          <label class="va-text-sm"><?= h(t('prefs_quiet_end')) ?>
            <input class="va-profile-input" type="time" name="quiet_hours_end" value="<?= h((string)($vayumaPrefs['quiet_hours_end'] ?? '')) ?>">
          </label>
          <label class="va-text-sm"><?= h(t('prefs_cap')) ?>
            <input class="va-profile-input" type="number" name="max_per_day" min="1" max="50" value="<?= (int)($vayumaPrefs['max_per_day'] ?? 20) ?>">
          </label>
          <button type="submit" class="va-btn va-btn--primary va-btn--sm" data-busy-label="<?= h(t('prefs_save')) ?>…"><?= h(t('prefs_save')) ?></button>
        </form>
      </details>

      <div class="m-context-chips" role="navigation" aria-label="Notification categories">
        <a class="m-chip <?= $category === '' ? 'is-active' : '' ?>" href="notifications.php">All</a>
        <a class="m-chip <?= $category === 'activity_overdue' || $category === 'activity_due_today' ? 'is-active' : '' ?>" href="notifications.php?type=activity_overdue">Activities (<?= (int)$counts['activities'] ?>)</a>
        <a class="m-chip <?= $category === 'weather_warning' ? 'is-active' : '' ?>" href="notifications.php?type=weather_warning">Weather (<?= (int)$counts['weather'] ?>)</a>
        <a class="m-chip <?= $category === 'recommendation_new' ? 'is-active' : '' ?>" href="notifications.php?type=recommendation_new">Recommendations (<?= (int)$counts['recommendations'] ?>)</a>
        <a class="m-chip <?= $category === 'trial_ending' ? 'is-active' : '' ?>" href="notifications.php?type=trial_ending">Subscription (<?= (int)($counts['subscription'] ?? 0) ?>)</a>
        <a class="m-chip <?= $category === 'ai_alert' ? 'is-active' : '' ?>" href="notifications.php?type=ai_alert"><?= h(t('aip_notif_group')) ?> (<?= (int)$counts['ai'] ?>)</a>
      </div>

      <?php if ($unread && $category === ''): ?>
        <form method="post" style="margin-top:10px;"><?= vayuma_csrf_field() ?>
          <input type="hidden" name="action" value="mark_read">
          <button type="submit" class="va-btn va-btn--outline va-btn--sm">Mark all as read</button>
        </form>
      <?php endif; ?>

      <?php if (!$visible): ?>
        <?= vayuma_empty_state('bell', 'No notifications in this category yet', 'Activity reminders, weather checks and new advisories appear here as the calendar lifecycle runs.') ?>
      <?php else: ?>
        <div style="display:grid;gap:10px;margin-top:12px;">
          <?php foreach ($visible as $notification): ?>
            <article class="m-notif <?= $notification['read_at'] ? '' : 'is-unread' ?>">
              <span class="m-notif--dot" aria-hidden="true"></span>
              <div class="m-notif--body">
                <strong><?= h((string)$notification['title']) ?></strong>
                <p><?= h((string)$notification['body']) ?></p>
                <p class="va-text-xs" style="margin-top:4px;">
                  <?= h(vayuma_notif_group((string)$notification['type'])) ?>
                  <?php $notifAction = (string)($notification['action_url'] ?? ''); ?>
                  <?php if ($notifAction !== '' && preg_match('#^[a-z0-9_]+\.php(\?[A-Za-z0-9_=&%.-]*)?(\#[A-Za-z0-9_-]+)?$#', $notifAction)): ?>
                    · <a href="<?= h($notifAction) ?>"><?= h(t('aip_open_suggestion')) ?></a>
                  <?php elseif ($notification['farm_id'] && $notification['activity_id']): ?>
                    · <a href="<?= h('calendar.php?view=day&date=' . date('Y-m-d') . '&activity=' . (int)$notification['activity_id']) ?>">View activity</a>
                  <?php elseif ($notification['recommendation_id']): ?>
                    · <a href="intelligence.php#insights">View recommendation</a>
                  <?php elseif ($notification['farm_id']): ?>
                    · <a href="<?= h('farm.php?id=' . (int)$notification['farm_id']) ?>">View farm</a>
                  <?php endif; ?>
                  · <time datetime="<?= h((string)$notification['created_at']) ?>"><?= h(substr((string)$notification['created_at'], 0, 16)) ?></time>
                </p>
                <?php if (!$notification['read_at']): ?>
                  <form method="post" style="margin-top:6px;"><?= vayuma_csrf_field() ?>
                    <input type="hidden" name="action" value="mark_read">
                    <input type="hidden" name="notification_id" value="<?= (int)$notification['id'] ?>">
                    <button type="submit" class="va-btn va-btn--outline va-btn--sm">Mark as read</button>
                  </form>
                <?php endif; ?>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>
</main>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
