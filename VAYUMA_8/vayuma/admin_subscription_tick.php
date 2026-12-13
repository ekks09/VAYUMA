<?php
/**
 * VAYUMA — Admin subscription lifecycle endpoint.
 * Authenticated, administrator-allow-listed POST endpoint for hosts without
 * cron: an authorised admin can trigger the same audited lifecycle processor
 * from the admin subscriptions page. Never exposes results beyond the admin UI.
 */
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/admin.php';
require_once __DIR__ . '/includes/account_admin.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/lib/subscription_commercial.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php'); exit;
}
if (!(is_vayuma_admin((int)$_SESSION['user_id']) || vayuma_staff_admin_active((int)$_SESSION['user_id']))) {
    http_response_code(403); exit('Access denied.');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !vayuma_csrf_valid()) {
    http_response_code(403); exit('Request could not be verified.');
}
try {
    $result = vayuma_subscription_tick($conn, 1000);
    $_SESSION['subscription_plan_message'] = 'Lifecycle check complete: ' . $result['expired'] . ' membership(s) expired, ' . $result['checked'] . ' due.';
} catch (Throwable $e) {
    error_log('VAYUMA admin lifecycle tick failed.');
    $_SESSION['subscription_plan_message'] = 'The lifecycle check could not run. Try again shortly.';
}
header('Location: admin_subscriptions.php');
exit;
