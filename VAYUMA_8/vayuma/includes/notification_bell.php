<?php
/**
 * VAYUMA — Header notification bell + pop-up alert bootstrap.
 * Included by includes/header_user_menu.php for signed-in members, so every
 * dashboard header carries it.
 *
 * No-JS: the bell is a plain link to notifications.php with the unread count
 * and an accessible label. With JS, assets/js/notification-center.js slides
 * in friendly pop-ups for new unread items (dismissible, links to their
 * destination) and keeps the badge fresh.
 *
 * Bell tone: red = unread AI alerts (or anything urgent), amber = unread
 * marketplace updates, neutral otherwise (see lib/notification_center.php).
 */
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) return;
if (!empty($GLOBALS['vyBellRendered'])) return;
$GLOBALS['vyBellRendered'] = true;
$vyNcConn = $GLOBALS['conn'] ?? ($conn ?? null);
if (!($vyNcConn instanceof mysqli)) return;

require_once __DIR__ . '/../lib/notification_center.php';
require_once __DIR__ . '/csrf.php';

$vyNcUserId = (int)$_SESSION['user_id'];
$vyNcPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
try {
    $vyNcState = $GLOBALS['vayumaNcState'] ?? vayuma_nc_state($vyNcConn, $vyNcUserId, (string)($_SESSION['role'] ?? ''));
} catch (Throwable $vyNcError) {
    error_log('VAYUMA notification bell unavailable: ' . get_class($vyNcError));
    $vyNcState = ['counts' => vayuma_nc_counts($vyNcConn, 0), 'items' => []];
}
$GLOBALS['vayumaNcState'] = $vyNcState;
$vyNcCounts = $vyNcState['counts'];
$vyNcTotal = (int)$vyNcCounts['total'];
$vyNcTone = (string)$vyNcCounts['tone'];
$vyNcH = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<a class="vy-bell vy-bell--<?= $vyNcH($vyNcTone) ?><?= $vyNcPage === 'notifications.php' ? ' is-current' : '' ?>" href="notifications.php" data-vy-bell aria-label="<?= $vyNcH(vayuma_nc_bell_label($vyNcCounts)) ?>"<?= $vyNcPage === 'notifications.php' ? ' aria-current="page"' : '' ?>>
  <svg class="vy-bell__icon" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 2.8v2.2"/><path d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.8 2.2H4.2z"/><path d="M9.8 21a2.3 2.3 0 0 0 4.4 0"/></svg>
  <span class="vy-bell__badge" data-vy-bell-badge<?= $vyNcTotal > 0 ? '' : ' hidden' ?>><?= $vyNcTotal > 9 ? '9+' : (int)$vyNcTotal ?></span>
</a>
<?php if (!defined('VAYUMA_NC_ASSETS')): define('VAYUMA_NC_ASSETS', true); ?>
<link rel="stylesheet" href="assets/css/notification-center.css?v=5">
<script type="application/json" id="vyNcConfig"><?= json_encode([
    'endpoint' => 'api/notification_center.php',
    'centre' => 'notifications.php',
    'csrf' => (string)($_SESSION['vayuma_csrf_token'] ?? ''),
    'key' => vayuma_nc_client_key($vyNcUserId),
    'page' => $vyNcPage,
    'onCentre' => $vyNcPage === 'notifications.php',
    'poll' => 120,
    'setupPush' => ($GLOBALS['vayumaNcSetupPush'] ?? true) !== false,
    'counts' => $vyNcCounts,
    'items' => array_map('vayuma_nc_client_item', $vyNcState['items']),
    'strings' => [
        'region' => vayuma_nc_tr('nc_region'),
        'hide' => vayuma_nc_tr('nc_hide'),
        'dismiss' => vayuma_nc_tr('nc_dismiss'),
        'moreOne' => vayuma_nc_tr('nc_more_one'),
        'more' => vayuma_nc_tr('nc_more'),
        'viewAll' => vayuma_nc_tr('nc_view_all'),
        'error' => vayuma_nc_tr('nc_err'),
        'session' => vayuma_nc_tr('nc_session'),
        'dismissed' => vayuma_nc_tr('nc_dismissed_ok'),
        'panelTitle' => vayuma_nc_tr('nc_panel_title'),
        'panelEmpty' => vayuma_nc_tr('nc_panel_empty'),
        'panelClose' => vayuma_nc_tr('nc_panel_close'),
        'panelRetry' => vayuma_nc_tr('nc_panel_retry'),
        'open' => vayuma_nc_tr('nc_open'),
    ],
], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="assets/js/notification-center.js?v=5" defer></script>
<?php endif; ?>
