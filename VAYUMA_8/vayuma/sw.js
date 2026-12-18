/* Only the offline document and explicitly listed public files may be cached. */
const CACHE = 'vayuma-public-v53';
const ROOT = new URL('./', self.registration.scope);
const OFFLINE = new URL('offline.html', ROOT).href;
const PUBLIC_FILES = new Map([
  ['assets/css/dashboard-layout.css', 'text/css'],
  ['assets/css/vayuma-ui.css', 'text/css'],
  ['assets/css/brand.css', 'text/css'],
  ['assets/images/brand/shield-source.png', 'image/png'],
  ['frontend/css/agriculture-tools.css', 'text/css'],
  ['frontend/css/extension-workspace.css', 'text/css'],
  ['frontend/css/profile_forms.css', 'text/css'],
  ['frontend/css/pwa-install.css', 'text/css'],
  ['assets/css/flow.css', 'text/css'],
  ['frontend/css/pwa-splash.css', 'text/css'],
  ['frontend/css/dashboard-shell.css', 'text/css'],
  ['frontend/css/dashboard-sidebar-icons.css', 'text/css'],
  ['frontend/css/dashboard-shell-transitions.css', 'text/css'],
  ['frontend/css/user-menu.css', 'text/css'],
  ['frontend/css/ai-chat.css', 'text/css'],
  ['frontend/css/profile-hub.css', 'text/css'],
  ['frontend/css/tokens.css', 'text/css'],
  ['frontend/css/components.css', 'text/css'],
  ['frontend/css/components_addition.css', 'text/css'],
  ['frontend/css/layout.css', 'text/css'],
  ['frontend/css/pages.css', 'text/css'],
  ['assets/css/style.css', 'text/css'],
  ['assets/js/vayuma-language.js', 'javascript'],
  ['frontend/js/climate-guidance.js', 'javascript'],
  ['frontend/js/pwa.js', 'javascript'],
  ['frontend/js/mobile-ui.js', 'javascript'],
  ['frontend/js/user-menu.js', 'javascript'],
  ['frontend/js/dashboard-sidebar-icons.js', 'javascript'],
  ['frontend/js/feedback.js', 'javascript'],
  ['frontend/js/shell-feedback.js', 'javascript'],
  ['frontend/js/ai-chat.js', 'javascript'],
  ['frontend/css/elevate.css', 'text/css'],
  ['frontend/css/brand-system.css', 'text/css'],
  ['frontend/js/page-loader.js', 'javascript'],
  ['assets/js/onboarding-workspace.js', 'javascript'],
  ['frontend/css/onboarding.css', 'text/css'],
  ['frontend/js/profile-photo.js', 'javascript'],
  ['frontend/js/vayuma-ui.js', 'javascript'],
  ['frontend/images/icons.svg', 'image/svg+xml'],
  ['assets/images/brand/app-icon-192.png', 'image/png'],
  ['assets/images/brand/app-icon-512.png', 'image/png'],
  ['assets/images/brand/maskable-192.png', 'image/png'],
  ['assets/images/brand/maskable-512.png', 'image/png'],
  ['assets/images/brand/apple-touch-icon.png', 'image/png'],
  // Transitional aliases for previously cached pages; files contain the new brand.
  ['assets/images/vayuma-logo.jpg', 'image/jpeg'],
  ['frontend/images/vayuma-logo.jpg', 'image/jpeg'],
  ['frontend/images/pwa/icon-192.png', 'image/png'],
  ['frontend/images/pwa/icon-512.png', 'image/png'],
  ['frontend/images/pwa/maskable-192.png', 'image/png'],
  ['frontend/images/pwa/maskable-512.png', 'image/png'],
  ['frontend/images/pwa/apple-touch-icon.png', 'image/png'],
  // Build step 1: farm setup wizard, public landing and PWA welcome imagery.
  ['frontend/css/farm-setup.css', 'text/css'],
  ['frontend/js/farm-setup.js', 'javascript'],
  ['assets/css/landing.css', 'text/css'],
  ['assets/images/landing/hero-tea-plantation-kenya.webp', 'image/webp'],
  ['assets/images/landing/hero-tea-plantation-kenya.jpg', 'image/jpeg'],
  ['assets/images/pwa/slide-1-welcome-landscape.webp', 'image/webp'],
  ['assets/images/pwa/slide-1-welcome-landscape.jpg', 'image/jpeg'],
  ['assets/images/pwa/slide-2-aerial-crop-rows.webp', 'image/webp'],
  ['assets/images/pwa/slide-2-aerial-crop-rows.jpg', 'image/jpeg'],
  ['assets/images/pwa/slide-3-produce-storage.webp', 'image/webp'],
  ['assets/images/pwa/slide-3-produce-storage.jpg', 'image/jpeg'],
  ['assets/images/pwa/slide-4-irrigation-crops.webp', 'image/webp'],
  ['assets/images/pwa/slide-4-irrigation-crops.jpg', 'image/jpeg'],
  // Step 2: farmer workspace assets (public CSS/JS only).
  ['frontend/css/farm-workspace.css', 'text/css'],
  ['frontend/css/farm-calendar.css', 'text/css'],
  ['frontend/css/mobile-app.css', 'text/css'],
  ['frontend/js/farm-workspace.js', 'javascript'],
  // Global design system: tokens, motion, self-hosted fonts, botanical fallback.
  ['assets/css/vayuma-tokens.css', 'text/css'],
  // Marketplace store shell (2026-12-13 PWA finish): offline Soko assets.
  ['assets/css/storefront.css', 'text/css'],
  ['assets/js/store-cart.js', 'javascript'],
  ['assets/js/market-store.js', 'javascript'],
  ['assets/js/market-orders.js', 'javascript'],
  ['assets/js/vayuma-motion.js', 'javascript'],
  ['assets/fonts/plus-jakarta-sans-latin-400-normal.woff2', 'font/woff2'],
  ['assets/fonts/plus-jakarta-sans-latin-600-normal.woff2', 'font/woff2'],
  ['assets/fonts/plus-jakarta-sans-latin-700-normal.woff2', 'font/woff2'],
  ['assets/fonts/plus-jakarta-sans-latin-800-normal.woff2', 'font/woff2'],
  ['assets/fonts/jetbrains-mono-latin-500-normal.woff2', 'font/woff2'],
  ['assets/images/agro/botanical.svg', 'image/svg+xml'],
  ['assets/images/agro/hero-highland-weather.webp', 'image/webp'],
  ['assets/images/agro/hero-highland-weather.jpg', 'image/jpeg'],
  ['assets/images/agro/crop-banana.webp', 'image/webp'],
  ['assets/images/agro/crop-beans.webp', 'image/webp'],
  ['assets/images/agro/crop-coffee.webp', 'image/webp'],
  ['assets/images/agro/crop-kale.webp', 'image/webp'],
  ['assets/images/agro/crop-maize.webp', 'image/webp'],
  ['assets/images/agro/crop-potato.webp', 'image/webp'],
  ['assets/images/agro/crop-tea.webp', 'image/webp'],
  ['assets/images/agro/crop-tomato.webp', 'image/webp'],
  // Weather Intelligence, Smart Calendar & Subscription static public assets.
  ['assets/css/components-weather.css', 'text/css'],
  ['assets/css/components-smart-calendar.css', 'text/css'],
  ['assets/css/components-subscribe.css', 'text/css'],
  ['assets/js/vayuma-offline-store.js', 'javascript'],
  ['assets/js/vayuma-offline-queue.js', 'javascript'],
  ['assets/js/fd-setup-strip.js', 'javascript'],
  ['assets/js/field-actions.js', 'javascript'],
  ['assets/js/farmer-focus.js', 'javascript'],
  ['assets/js/daily-plan.js', 'javascript'],
  ['assets/js/quick-drawers.js', 'javascript'],
  ['assets/js/avatar-uploader.js', 'javascript'],
  ['assets/js/post-media.js', 'javascript'],
  ['assets/css/community-media.css', 'text/css'],
  ['assets/js/social-community.js', 'javascript'],
  ['assets/css/community-social.css', 'text/css'],
  ['assets/css/storefront.css', 'text/css'],
  ['assets/css/premium-craft.css', 'text/css'],
  ['assets/css/farmer-dashboard.css', 'text/css'],
  ['assets/css/four-zone-overview.css', 'text/css'],
  ['assets/css/farmer-dashboard-redesign.css', 'text/css'],
  ['assets/css/daily-plan.css', 'text/css'],
  ['assets/js/weather-intelligence.js', 'javascript'],
  ['assets/js/smart-calendar.js', 'javascript'],
  ['assets/vendor/fullcalendar.global.min.js', 'javascript'],
  ['assets/vendor/chart.umd.min.js', 'javascript'],
  ['assets/vendor/lucide.min.js', 'javascript']
].map(([path, type]) => [new URL(path, ROOT).pathname, type]));

self.addEventListener('install', event => {
  event.waitUntil((async () => {
    const response = await fetch(OFFLINE, {cache: 'reload', credentials: 'omit'});
    if (!response.ok || response.redirected || response.type !== 'basic' ||
        !(response.headers.get('content-type') || '').toLowerCase().includes('text/html')) {
      throw new Error('Offline document unavailable');
    }
    await (await caches.open(CACHE)).put(OFFLINE, response);
    // Research-backed PWA fix: activate new workers immediately so members
    // are never stuck on a stale shell after an update.
    await self.skipWaiting();
  })());
});
self.addEventListener('activate', event => {
  event.waitUntil((async () => {
    // Curated upgrade list: the public caches retired by this release. Unknown
    // cache names (other apps, the previous public cache kept for a quick
    // rollback) are never touched.
    const LEGACY_PUBLIC_CACHES = ['vayuma-public-v16', 'vayuma-public-v17', 'vayuma-public-v18'];
    for (const name of await caches.keys()) {
      if (LEGACY_PUBLIC_CACHES.includes(name)) await caches.delete(name);
    }
    await self.clients.claim();
  })());
});
self.addEventListener('fetch', event => {
  const request = event.request;
  if (request.method !== 'GET') return;
  const url = new URL(request.url);
  if (url.origin !== ROOT.origin) return;
  // Phase 7 Milestone 7.6: AI endpoints, the admin AI dashboard and the
  // notification centre are never intercepted — they are fetched live by the
  // browser and can never enter (or be served from) any cache. POST requests
  // are already excluded above, so no authenticated write is ever cached.
  if (/\/(?:ai_[a-z_]+\.php|admin_ai_[a-z_]+\.php|notifications\.php)$/.test(url.pathname)) return;
  // The manifest is never cached or intercepted: install/update flows always
  // read it live so a versioned manifest refresh lands immediately.
  if (/\/manifest\.json$/.test(url.pathname)) return;
  if (request.mode === 'navigate') {
    // Privacy pin (2026-12-12): offline navigations return the STATIC offline
    // document only — never a cached account page (shared-device safety).
    event.respondWith(fetch(request).catch(async () => (await caches.open(CACHE)).match(OFFLINE) || Response.error()));
    return;
  }
  const type = PUBLIC_FILES.get(url.pathname);
  // Do not store arbitrary query variants, credentials-bearing URLs or partial responses.
  if (!type || (url.search && !/^\?v=[a-zA-Z0-9._-]+$/.test(url.search)) || request.headers.has('range')) return;
  event.respondWith((async () => {
    const cache = await caches.open(CACHE);
    try {
      const response = await fetch(request);
      const contentType = (response.headers.get('content-type') || '').toLowerCase();
      const cacheControl = (response.headers.get('cache-control') || '').toLowerCase();
      if (response.ok && !response.redirected && response.type === 'basic' && contentType.includes(type) && !/\b(?:private|no-store|no-cache)\b/.test(cacheControl)) {
        await cache.put(request, response.clone());
      }
      return response;
    } catch (_) {
      return (await cache.match(request)) || Response.error();
    }
  })());
});
