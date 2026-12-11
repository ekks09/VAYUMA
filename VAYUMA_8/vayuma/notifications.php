<?php
/**
 * VAYUMA — Notification centre (Step 5 mobile screen, notification centre v2).
 * Real in-app notifications only (dedupe-keyed writes from the calendar
 * lifecycle tick, AI triggers, marketplace orders/bulletins and smart setup
 * reminders). Read/unread + dismissed states, category filters with severity
 * colours (red = AI alerts, amber = marketplace), a destination link on
 * every notification, mark-as-read and dismiss. Works without JavaScript
 * (plain POST forms with CSRF). SMS/email channels are not claimed anywhere.
 * Open to every signed-in member: buyers receive order updates too.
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
require_once __DIR__ . '/includes/role_routes.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/lib/farm_notifications.php';
require_once __DIR__ . '/lib/notification_center.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: login.php'); exit; }

if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

$userId = (int)$_SESSION['user_id'];
// Deliver any due Smart Calendar event reminders before rendering the screen.
vayuma_calendar_reminders_sweep($conn, $userId);
$role = strtolower(trim((string)($_SESSION['role'] ?? '')));
$isFarmer = $role === 'farmer';
$activePage = basename($_SERVER['PHP_SELF']);
$navLinks = $isFarmer
    ? [
        vayuma_nc_tr('nc_nav_overview') => 'farmer_dashboard.php',
        vayuma_nc_tr('nc_nav_calendar') => 'calendar.php',
        vayuma_nc_tr('nc_nav_intelligence') => 'intelligence.php',
        vayuma_nc_tr('nc_nav_profile') => 'profile.php?return_to=notifications.php',
    ]
    : [
        vayuma_nc_tr('nc_nav_dashboard') => vayuma_dashboard_return_route(),
        vayuma_nc_tr('nc_nav_profile') => 'profile.php?return_to=notifications.php',
    ];

/* Filter: category slug (ai, marketplace, farm, setup, subscription) or a
   legacy notification type (?type=activity_overdue, ?type=trial_ending …). */
$category = vayuma_nc_filter_category(trim((string)($_GET['type'] ?? '')));
$showDismissed = ($_GET['dismissed'] ?? '') === '1';
$selfUrl = static function (string $cat, bool $dismissed): string {
    $query = array_filter(['type' => $cat, 'dismissed' => $dismissed ? '1' : '']);
    return 'notifications.php' . ($query ? '?' . http_build_query($query) : '');
};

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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = (string)($_POST['action'] ?? '');
    if (vayuma_csrf_valid()) {
        $notificationId = (int)($_POST['notification_id'] ?? 0);
        if ($postAction === 'mark_read') {
            vayuma_notifications_mark_read($conn, $userId, $notificationId > 0 ? $notificationId : null);
        } elseif ($postAction === 'dismiss' && $notificationId > 0) {
            if (vayuma_nc_dismiss($conn, $userId, $notificationId)) {
                $_SESSION['nc_notice'] = vayuma_nc_tr('nc_dismissed_ok');
            }
        }
    } else {
        $_SESSION['nc_notice'] = vayuma_nc_tr('nc_session');
    }
    $back = (string)($_POST['return'] ?? '');
    $returnCategory = vayuma_nc_filter_category($back);
    header('Location: ' . $selfUrl($returnCategory, ($_POST['dismissed'] ?? '') === '1'), true, 303);
    exit;
}

// Smart setup reminders are always fresh on the centre itself (forced check).
$GLOBALS['vayumaNcState'] = vayuma_nc_state($conn, $userId, $role, true);

$notifications = vayuma_nc_list($conn, $userId, 80, $showDismissed);
$unread = (int)$GLOBALS['vayumaNcState']['counts']['total'];
$counts = ['ai' => 0, 'marketplace' => 0, 'farm' => 0, 'setup' => 0, 'subscription' => 0, 'general' => 0];
foreach ($notifications as $notification) {
    $counts[$notification['category']] = ($counts[$notification['category']] ?? 0) + 1;
}
$visible = array_values(array_filter($notifications, static fn($n) => $category === '' || $n['category'] === $category));

/* Chips: legacy type links keep working (type=activity_overdue, type=ai_alert,
   type=trial_ending); marketplace and setup use their category slugs. */
$chips = [
    ['', 'nc_chip_all', null, 'neutral'],
    ['ai', 'nc_chip_ai', 'ai_alert', 'red'],
    ['marketplace', 'nc_chip_marketplace', 'marketplace', 'amber'],
    ['farm', 'nc_chip_farm', 'activity_overdue', 'neutral'],
    ['setup', 'nc_chip_setup', 'setup', 'neutral'],
    ['subscription', 'nc_chip_subscription', 'trial_ending', 'neutral'],
];
$noticeFlash = (string)($_SESSION['nc_notice'] ?? '');
unset($_SESSION['nc_notice']);

require_once __DIR__ . '/includes/ui_simple.php';
?>
<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php $dashboardIconPartial = $isFarmer ? 'dashboard_farmer_icon.php' : null; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>

    <div class="va-main--content" style="min-width:0;">
      <link rel="stylesheet" href="frontend/css/farm-calendar.css?v=1">
      <link rel="stylesheet" href="frontend/css/elevate.css?v=3">
      <link rel="stylesheet" href="assets/css/notification-center.css?v=4">

      <nav class="fw-subnav" aria-label="<?= h(vayuma_nc_tr('nc_sections_aria')) ?>">
        <?php foreach ($navLinks as $label => $href): ?>
          <a href="<?= h($href) ?>" class="<?= $activePage === strtok((string)$href, '?') ? 'is-active' : '' ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
      </nav>

      <header class="fc-head">
        <div>
          <h1 class="va-text-xl va-font-semibold"><?= h(vayuma_nc_tr('nc_title')) ?></h1>
          <p class="va-text-muted va-text-sm"><?= $unread ? h(vayuma_nc_tr('nc_unread_n', $unread)) : h(vayuma_nc_tr('nc_caught_up')) ?> <?= h(vayuma_nc_tr('nc_inapp_note')) ?></p>
          <p class="nc-legend va-text-xs"><span class="nc-dot nc-dot--red" aria-hidden="true"></span><span class="nc-dot nc-dot--amber" aria-hidden="true"></span><?= h(vayuma_nc_tr('nc_legend')) ?></p>
        </div>
      </header>

      <?php if ($noticeFlash !== ''): ?>
        <p class="success" role="status" style="margin:8px 0;"><?= h($noticeFlash) ?></p>
      <?php endif; ?>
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

      <div class="m-context-chips nc-chips" role="navigation" aria-label="<?= h(vayuma_nc_tr('nc_categories_aria')) ?>">
        <?php foreach ($chips as [$chipCat, $chipKey, $chipType, $chipTone]): ?>
          <?php $chipHref = 'notifications.php' . ($chipType !== null ? '?type=' . $chipType : '') . ($showDismissed ? ($chipType !== null ? '&' : '?') . 'dismissed=1' : ''); ?>
          <a class="m-chip <?= $category === $chipCat ? 'is-active' : '' ?>" href="<?= h($chipHref) ?>"<?= $category === $chipCat ? ' aria-current="page"' : '' ?>>
            <?php if ($chipTone !== 'neutral'): ?><span class="nc-dot nc-dot--<?= h($chipTone) ?>" aria-hidden="true"></span><?php endif; ?>
            <?= h(vayuma_nc_tr($chipKey)) ?><?= $chipCat !== '' ? ' (' . (int)($counts[$chipCat] ?? 0) . ')' : '' ?>
          </a>
        <?php endforeach; ?>
      </div>

      <div class="nc-toolbar">
        <?php if ($unread && $category === ''): ?>
          <form method="post"><?= vayuma_csrf_field() ?>
            <input type="hidden" name="action" value="mark_read">
            <input type="hidden" name="dismissed" value="<?= $showDismissed ? '1' : '' ?>">
            <button type="submit" class="va-btn va-btn--outline va-btn--sm"><?= h(vayuma_nc_tr('nc_mark_all')) ?></button>
          </form>
        <?php endif; ?>
        <a class="nc-toggle va-text-sm" href="<?= h($selfUrl($category, !$showDismissed)) ?>"><?= h(vayuma_nc_tr($showDismissed ? 'nc_hide_dismissed' : 'nc_show_dismissed')) ?></a>
      </div>

      <?php if (!$visible): ?>
        <?= vayuma_empty_state('bell', vayuma_nc_tr('nc_empty_title'), vayuma_nc_tr('nc_empty_body')) ?>
      <?php else: ?>
        <div class="nc-list">
          <?php foreach ($visible as $notification): ?>
            <article class="m-notif nc-item nc-item--<?= h($notification['tone']) ?> <?= $notification['unread'] ? 'is-unread' : '' ?> <?= $notification['dismissed'] ? 'is-dismissed' : '' ?>" id="n<?= (int)$notification['id'] ?>">
              <span class="nc-item__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M12 2.8v2.2"/><path d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.8 2.2H4.2z"/><path d="M9.8 21a2.3 2.3 0 0 0 4.4 0"/></svg><?php if ($notification['unread']): ?><span class="nc-item__pip"></span><?php endif; ?></span>
              <div class="m-notif--body">
                <p class="nc-item__meta va-text-xs">
                  <span class="nc-item__cat"><?= h($notification['category_label']) ?></span>
                  <?php if ($notification['unread']): ?><span class="nc-tag nc-tag--new"><?= h(vayuma_nc_tr('nc_new_tag')) ?></span><?php endif; ?>
                  <?php if ($notification['dismissed']): ?><span class="nc-tag"><?= h(vayuma_nc_tr('nc_dismissed_tag')) ?></span><?php endif; ?>
                  · <time datetime="<?= h($notification['created_at']) ?>" title="<?= h(substr($notification['created_at'], 0, 16)) ?>"><?= h($notification['ago']) ?></time>
                </p>
                <strong><?= h($notification['title']) ?></strong>
                <p><?= h($notification['body']) ?></p>
                <div class="nc-item__actions">
                  <a class="nc-item__open" href="<?= h($notification['url']) ?>"><?= h($notification['action_label']) ?> <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
                  <?php if ($notification['unread']): ?>
                    <form method="post"><?= vayuma_csrf_field() ?>
                      <input type="hidden" name="action" value="mark_read">
                      <input type="hidden" name="notification_id" value="<?= (int)$notification['id'] ?>">
                      <input type="hidden" name="return" value="<?= h($category) ?>">
                      <input type="hidden" name="dismissed" value="<?= $showDismissed ? '1' : '' ?>">
                      <button type="submit" class="vy-nc-btn"><?= h(vayuma_nc_tr('nc_mark_read')) ?></button>
                    </form>
                  <?php endif; ?>
                  <?php if (!$notification['dismissed']): ?>
                    <form method="post"><?= vayuma_csrf_field() ?>
                      <input type="hidden" name="action" value="dismiss">
                      <input type="hidden" name="notification_id" value="<?= (int)$notification['id'] ?>">
                      <input type="hidden" name="return" value="<?= h($category) ?>">
                      <input type="hidden" name="dismissed" value="<?= $showDismissed ? '1' : '' ?>">
                      <button type="submit" class="vy-nc-btn vy-nc-btn--quiet"><?= h(vayuma_nc_tr('nc_dismiss')) ?></button>
                    </form>
                  <?php endif; ?>
                </div>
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
