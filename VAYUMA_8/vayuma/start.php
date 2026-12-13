<?php
/**
 * VAYUMA — PWA start URL router (manifest start_url), per build.
 *
 * The two builds are classified before routing (includes/build_context.php):
 *   - PWA build (installed app, standalone display mode): first launch opens
 *     the sliding-tiles welcome workflow (pwa_welcome.php); returning
 *     launches open the app choice screen (join.php) — never the web landing.
 *   - Web build (browser): the public website welcome (welcome.php).
 * Signed-in users always go straight to their workspace.
 * No private data is cached or stored here.
 */
session_start();
require_once __DIR__ . '/includes/role_routes.php';
require_once __DIR__ . '/includes/build_context.php';

if (isset($_SESSION['user_id']) && ($_SESSION['logged_in'] ?? false) === true) {
    $target = vayuma_role_route((string)($_SESSION['role'] ?? ''), 'dashboard') ?? 'role.php';
    header('Location: ' . $target);
    exit;
}
header('Cache-Control: private, no-store, max-age=0');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <title>VAYUMA TRIX</title>
    <meta name="theme-color" content="#090D0B">
    <link rel="stylesheet" href="assets/css/premium-craft.css?v=2">
    <noscript><meta http-equiv="refresh" content="0; url=welcome.php"></noscript>
    <style>
        /* Branded launch splash: replaces the white flash while routing. */
        html, body { height: 100%; }
        body { margin: 0; background: #090D0B; color: #F3F6F4; display: grid; place-items: center; font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; }
        .st-splash { display: grid; justify-items: center; gap: 14px; text-align: center; padding: 24px; }
        .st-splash img { width: 72px; height: 72px; border-radius: 18px; object-fit: cover; box-shadow: 0 12px 32px rgba(16, 185, 129, .25); }
        .st-splash strong { font-size: 17px; letter-spacing: .14em; }
        .st-splash span { font-size: 12px; letter-spacing: .22em; color: #9CAFA4; }
        .st-bar { width: 120px; height: 3px; border-radius: 999px; background: rgba(255, 255, 255, .12); overflow: hidden; }
        .st-bar i { display: block; width: 40%; height: 100%; border-radius: inherit; background: #10B981; animation: st-slide 1.1s ease-in-out infinite alternate; }
        @keyframes st-slide { from { transform: translateX(-60%); } to { transform: translateX(220%); } }
        @media (prefers-reduced-motion: reduce) { .st-bar i { animation: none; width: 100%; } }
    </style>
</head>
<body>
<div class="st-splash" aria-hidden="true">
    <img src="assets/images/brand/shield-source.png" alt="" width="466" height="492">
    <strong>VAYUMA TRIX</strong>
    <span>AGRITECH INNOVATIONS KENYA</span>
    <div class="st-bar"><i></i></div>
</div>
<script>
(function () {
  // Build classification: the same detection as assets/js/vayuma-build.js.
  var mm = function (q) { return window.matchMedia && window.matchMedia(q).matches; };
  var standalone = mm('(display-mode: standalone)') || window.navigator.standalone === true
    || mm('(display-mode: window-controls-overlay)') || mm('(display-mode: minimal-ui)');
  // 2026-12-13 (user: "Maintain the Constant PWA function"): display-mode can
  // flap on installed-app warm starts and land the user on the web build.
  // Once this origin has been seen running as the PWA, stay on the PWA flow.
  try { if (!standalone && localStorage.getItem('vayuma_build') === 'pwa') standalone = true; } catch (e) {}
  var onboarded = false;
  try { onboarded = localStorage.getItem('vayuma_pwa_onboarded') === '1'; } catch (e) { onboarded = true; }
  if (standalone) {
    // PWA build: sliding-tiles welcome workflow on first launch, then the
    // app choice screen (claim your account or sign in) on later launches.
    location.replace(onboarded ? 'join.php' : 'pwa_welcome.php');
  } else {
    // Web build: the public website is the welcome screen.
    location.replace('welcome.php');
  }
})();
</script>
</body>
</html>
