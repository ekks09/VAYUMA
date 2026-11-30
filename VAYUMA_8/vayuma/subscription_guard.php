<?php
/*
 * VAYUMA subscription access guard.
 *
 * Enforcement is enabled by default. Set SUBSCRIPTION_ENFORCEMENT=0 only for
 * local development before the subscription migrations have been applied.
 *
 * Failure policy: optional columns from migrations that have not been
 * applied are handled inside subscription_lib (schema-tolerant queries), so
 * a missing migration no longer blocks anyone. A genuine database fault still
 * fails CLOSED — access is never granted when it cannot be verified — but
 * the member sees a branded page with retry instead of a bare 503 message.
 */

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/lib/subscription_lib.php';

if (!defined('SUBSCRIPTION_ENFORCEMENT')) {
    define('SUBSCRIPTION_ENFORCEMENT', getenv('SUBSCRIPTION_ENFORCEMENT') !== '0');
}

if (
    SUBSCRIPTION_ENFORCEMENT === true &&
    isset($_SESSION['user_id']) &&
    ($_SESSION['logged_in'] ?? false) === true
) {
    try {
        $subscription = ensure_user_subscription(
            $conn,
            (int) $_SESSION['user_id'],
            (string) ($_SESSION['role'] ?? '')
        );
    } catch (Throwable $exception) {
        error_log('Subscription access check unavailable: ' . $exception->getMessage());
        require_once __DIR__ . '/includes/access_unavailable.php';
        vayuma_render_access_unavailable();
        exit;
    }

    require_once __DIR__ . '/includes/role_routes.php';
    $ownDashboard = vayuma_role_route((string)($_SESSION['role'] ?? ''), 'dashboard');
    $requestedPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $isDashboard = $ownDashboard !== null && ($requestedPage === $ownDashboard || $requestedPage === 'dashboard.php');
    if (!$subscription || (!subscription_is_accessible($subscription) && !($isDashboard && subscription_dashboard_day_accessible($subscription)))) {
        header('Location: subscription.php');
        exit;
    }
}
