<?php
/**
 * VAYUMA — Subscription status banner (shared by every role dashboard).
 * Reads the authenticated member's real subscription row and renders it
 * through the UI kit's plan/trial strip (includes/components/ui_kit.php),
 * so all 19 dashboards show identical status, countdown and renewal CTA.
 *
 *   require_once 'includes/subscription_banner.php';
 *   echo render_subscription_banner($conn, $userId);
 *
 * Layout: `.vy-trial` (frontend/css/brand-system.css §10) — the copy takes
 * the full width and the actions wrap onto their own row on mobile.
 */
require_once __DIR__ . '/../lib/subscription_lib.php';
require_once __DIR__ . '/components/ui_kit.php';

function render_subscription_banner(mysqli $conn, int $userId, bool $dismissFree = false, array $options = []): string
{
    try {
        // The guard manages plan assignment; this banner only reads current status.
        $sub = subscription_for_user($conn, $userId);
    } catch (Throwable $exception) {
        error_log('Subscription banner unavailable: ' . get_class($exception));
        return vayuma_trial_banner(null, ['unavailable' => true]);
    }
    // 'hide_active_trial' lets a dashboard whose topbar already shows the trial
    // pill suppress the duplicate in-page strip (trial state only; every other
    // state renders unchanged). Defaults keep all other callers identical.
    return vayuma_trial_banner($sub ?: null, ['user_id' => $userId, 'dismiss_free' => $dismissFree] + $options);
}
