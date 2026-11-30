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
    <meta name="theme-color" content="#087D42">
    <noscript><meta http-equiv="refresh" content="0; url=welcome.php"></noscript>
</head>
<body>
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
