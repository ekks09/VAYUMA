<?php
/**
 * VAYUMA — PWA start URL router (manifest start_url).
 * Signed-in users go straight to their workspace. New/signed-out users get a
 * tiny decision page: installed standalone apps with no onboarding flag see the
 * first-launch introduction; normal browsers go to the public website.
 * No private data is cached or stored here.
 */
session_start();
require_once __DIR__ . '/includes/role_routes.php';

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
  var standalone = window.matchMedia && window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
  var onboarded = false;
  try { onboarded = localStorage.getItem('vayuma_pwa_onboarded') === '1'; } catch (e) { onboarded = true; }
  if (standalone && !onboarded) location.replace('pwa_welcome.php');
  else location.replace('welcome.php');
})();
</script>
</body>
</html>
