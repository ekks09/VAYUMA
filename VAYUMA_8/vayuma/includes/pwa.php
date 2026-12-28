<?php // Shared PWA metadata. Paths are relative to the application document root.
// Consistent versioning (2026-12-22): this is the shared <head> for the app's
// screens, so it is where the build identity becomes visible to the browser.
// Asset URLs below are emitted through vayuma_asset(), which appends each file's
// own content hash — the literal `?v=` tokens stay in source (release intent and
// the audit pins) while the URL the browser requests is fingerprinted.
require_once __DIR__ . '/app_version.php';
vayuma_version_headers();
require_once __DIR__ . '/help_trailer.php';   // floating ? help launcher + welcome film
require_once __DIR__ . '/svg_glyphs.php';
// A fatal error later in the page shows a Reload card + searchable log ref instead of a silent dark page.
require_once __DIR__ . '/page_fatal_guard.php'; ?>
<link rel="manifest" href="manifest.json?v=brand-2">
<link rel="icon" href="<?= vayuma_asset("assets/images/brand/favicon.ico?v=brand-2") ?>" sizes="any">
<script src="<?= vayuma_asset("assets/js/vayuma-build.js?v=1") ?>" defer></script>
<link rel="preload" href="<?= vayuma_asset("assets/fonts/plus-jakarta-sans-latin-400-normal.woff2") ?>" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="<?= vayuma_asset("assets/fonts/plus-jakarta-sans-latin-700-normal.woff2") ?>" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= vayuma_asset("assets/css/brand.css?v=4") ?>">
<link rel="stylesheet" href="<?= vayuma_asset("frontend/css/pwa-splash.css?v=4") ?>">
<script>
// VAYUMA branded initial loading experience (Step 5A). The surface is added
// for every context (browser and installed app), paints as soon as the first
// bytes arrive, and is removed by real application state — document parsed,
// page loaded, bfcache restore — or a 4s safety cap. Without JavaScript it
// never appears, so no user can be stuck behind it. It carries no private
// data and replaces no content; it is pointer-transparent until removed.
(function () {
  'use strict';
  var root = document.documentElement;
  var controllerKey = '__vaPwaSplashController';
  var controller = window[controllerKey];

  if (!controller) {
    controller = { boot: null, timer: null, started: false, listenersRegistered: false };
    window[controllerKey] = controller;
  }

  function finish() {
    if (controller.timer !== null) {
      clearTimeout(controller.timer);
      controller.timer = null;
    }
    // This class is the PWA loading state's only overflow lock. Removing it
    // restores the stylesheet's normal HTML overflow without touching modal,
    // drawer, or application-owned body locks.
    root.classList.remove('va-pwa-loading');
    if (root.getAttribute('data-va-pwa-lock-owner') === 'initial-loading') {
      root.removeAttribute('data-va-pwa-lock-owner');
    }
    if (controller.boot && controller.boot.parentNode) {
      controller.boot.parentNode.removeChild(controller.boot);
    }
    controller.boot = null;
  }

  // Register lifecycle recovery before the idempotency guard. `pageshow` must
  // remain subscribed: browsers reuse this document on every bfcache restore.
  if (!controller.listenersRegistered) {
    document.addEventListener('DOMContentLoaded', finish, { once: true });
    document.addEventListener('readystatechange', function () {
      if (document.readyState !== 'loading') finish();
    });
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'visible') finish();
    });
    window.addEventListener('load', finish, { once: true });
    window.addEventListener('pageshow', finish);
    window.addEventListener('pagehide', finish);
    controller.listenersRegistered = true;
  }
  if (controller.started) return;
  controller.started = true;

  // Arm the staggered entrance (assets/js/vayuma-motion.js) before first
  // paint so content never flashes; it does not own or clear scroll locks.
  if (!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches)) {
    root.classList.add('vy-motion');
    setTimeout(function () { root.classList.add('vy-motion-done'); }, 3000);
  }

  var variant = root.getAttribute('data-va-boot') || 'generic';
  var swahili = (root.getAttribute('lang') || '').toLowerCase().indexOf('sw') === 0;
  var boot = document.createElement('div');
  boot.id = 'va-boot';
  boot.className = 'va-boot va-boot--' + variant;
  boot.setAttribute('aria-hidden', 'true');
  boot.innerHTML =
    '<div class="va-boot__brand">' +
      '<div class="va-boot__mark"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/><path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/></svg></div>' +
      '<div class="va-boot__word">VAYUMA TRIX</div>' +
      '<div class="va-boot__sub">AGRITECH INNOVATIONS KENYA</div>' +
      '<div class="va-boot__status">' + (swahili ? 'Inapakia…' : 'Loading…') + '</div>' +
    '</div>' +
    '<div class="va-boot__cards"><div class="va-skel"></div><div class="va-skel"></div><div class="va-skel"></div></div>' +
    '<div class="va-boot__grid2"><div class="va-skel"></div><div class="va-skel"></div><div class="va-skel"></div><div class="va-skel"></div></div>' +
    '<div class="va-boot__lines"><div class="va-skel"></div><div class="va-skel"></div><div class="va-skel"></div><div class="va-skel"></div></div>';
  controller.boot = boot;
  root.setAttribute('data-va-pwa-lock-owner', 'initial-loading');
  root.classList.add('va-pwa-loading');
  root.appendChild(boot);
  controller.timer = setTimeout(finish, 4000);

  // Also clear promptly if this shared head include is evaluated after parsing.
  if (document.readyState !== 'loading') finish();
})();
</script>
<?= vayuma_version_meta() ?>
<meta name="theme-color" content="#090D0B">
<meta name="color-scheme" content="dark">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="VAYUMA TRIX">
<?php if (($_SESSION['logged_in'] ?? false) === true): ?>
<meta name="vayuma-authenticated" content="1">
<?php if (isset($_SESSION['user_id']) && (int)$_SESSION['user_id'] > 0): ?><meta name="vayuma-account-id" content="<?= (int)$_SESSION['user_id'] ?>"><?php endif; ?>
<?php require_once __DIR__ . '/csrf.php'; ?>
<meta name="vayuma-csrf" content="<?= htmlspecialchars((string)($_SESSION['vayuma_csrf_token'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
<link rel="apple-touch-icon" href="<?= vayuma_asset("assets/images/brand/apple-touch-icon.png?v=brand-2") ?>">
<link rel="stylesheet" href="<?= vayuma_asset("assets/css/vayuma-ui.css?v=5") ?>">
<link rel="stylesheet" href="<?= vayuma_asset("frontend/css/pwa-install.css?v=install-8") ?>">
<script src="<?= vayuma_asset("frontend/js/pwa.js?v=install-10") ?>" defer></script>
<script src="<?= vayuma_asset("frontend/js/shell-feedback.js?v=2") ?>" defer></script>
<script src="<?= vayuma_asset("frontend/js/offline-queue.js?v=2") ?>" defer></script>
<link rel="stylesheet" href="<?= vayuma_asset("frontend/css/user-menu.css?v=5") ?>">
<script src="<?= vayuma_asset("frontend/js/user-menu.js?v=1") ?>" defer></script>
<script src="<?= vayuma_asset("frontend/js/feedback.js?v=1") ?>" defer></script>
<link rel="stylesheet" href="<?= vayuma_asset("frontend/css/dashboard-sidebar-icons.css?v=4") ?>">
<link rel="stylesheet" href="<?= vayuma_asset("assets/css/dashboard-sidebar.css?v=1") ?>">
<script src="<?= vayuma_asset("frontend/js/dashboard-sidebar-icons.js?v=5") ?>" defer></script>
<link rel="stylesheet" href="<?= vayuma_asset("assets/css/vayuma-tokens.css?v=6") ?>">
<link rel="stylesheet" href="<?= vayuma_asset("frontend/css/brand-system.css?v=17") ?>">
<link rel="stylesheet" href="<?= vayuma_asset("assets/css/premium-craft.css?v=2") ?>">
<link rel="stylesheet" href="<?= vayuma_asset("assets/css/components-steps.css?v=phase-1") ?>">
<link rel="stylesheet" href="<?= vayuma_asset("assets/css/components-crops.css?v=phase-1") ?>">
<link rel="stylesheet" href="<?= vayuma_asset("assets/css/components-empty.css?v=phase-1") ?>">
<link rel="stylesheet" href="<?= vayuma_asset("assets/css/components-map.css?v=phase-4") ?>">
<link rel="stylesheet" href="<?= vayuma_asset("assets/css/components-ratings.css?v=phase-4") ?>">
<link rel="stylesheet" href="<?= vayuma_asset("assets/css/components-offline.css?v=phase-5") ?>">
<link rel="stylesheet" href="<?= vayuma_asset("assets/css/components-phase8.css?v=phase-8") ?>">
<link rel="stylesheet" href="<?= vayuma_asset("assets/css/components-weather.css?v=weather-6") ?>">
<link rel="stylesheet" href="<?= vayuma_asset("assets/css/components-subscribe.css?v=subscribe-1") ?>">
<script src="<?= vayuma_asset("assets/js/vayuma-motion.js?v=1") ?>" defer></script>
<!-- Stale-bundle watchdog: compares this document's identity with the server and
     recovers (one guarded reload, or a one-tap banner while work is in flight). -->
<script src="<?= vayuma_asset('assets/js/vayuma-version-watch.js') ?>" defer></script>
<script src="<?= vayuma_asset("frontend/js/page-loader.js?v=1") ?>" defer></script>
<link rel="stylesheet" href="<?= vayuma_asset("assets/css/components-next-steps.css?v=next-steps-1") ?>">
<script src="<?= vayuma_asset("assets/js/next-steps.js?v=1") ?>" defer></script>
<?php vayuma_help_head(); // CSS + JS + <template> carrying the help launcher ?>
<?php
// The launcher is available to signed-in accounts. The full AI page mounts its own instance.
if (($_SESSION['logged_in'] ?? false) === true && isset($_SESSION['user_id']) && basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'ai_advisor.php'):
    require_once __DIR__ . '/csrf.php';
?>
<meta name="vayuma-ai-csrf" content="<?= htmlspecialchars($_SESSION['vayuma_csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
<meta name="vayuma-ui-lang" content="<?= htmlspecialchars((string)($GLOBALS['current_language'] ?? 'en'), ENT_QUOTES, 'UTF-8') ?>">
<link rel="stylesheet" href="<?= vayuma_asset("frontend/css/ai-chat.css?v=23") ?>">
<script src="<?= vayuma_asset("frontend/js/ai-chat.js?v=22") ?>" defer></script>
<?php endif; ?>
