/* Only the offline document and explicitly listed public files may be cached.
 *
 * Consistent versioning (2026-12-22): this worker no longer owns a hand-bumped
 * number. `CACHE` below stays as the pinned fallback bucket (audit suites assert
 * the literal, and it is what an unreachable version endpoint degrades to), but
 * the live bucket is `vayuma-static-<build identity>` — the same token the server
 * puts in X-Vayuma-Version, <meta name="app-version"> and every asset URL, from
 * includes/app_version.php. Stale `vayuma-*` buckets are deleted on activate, so
 * an updated member cannot be held on yesterday's shell or CSS.
 */
const CACHE = 'vayuma-public-v54';
const ROOT = new URL('./', self.registration.scope);
/* The deployed build identity, resolved from api/version.php during install. */
const VERSION_URL = new URL(`api/version.php`, ROOT).href;
let ACTIVE_CACHES = new Set([CACHE]);

function safeBucketName(value) {
  return String(value || '').replace(/[^a-zA-Z0-9._-]/g, '-').slice(0, 80);
}

function versionInfo() {
  // Never throws: an offline install, a 403 or a proxy that strips headers must
  // not stop the worker from installing, so the caller falls back to CACHE.
  return fetch(VERSION_URL, {cache: 'no-store', credentials: 'omit'})
    .then(response => {
      const header = response.headers ? response.headers.get('X-Vayuma-Version') : '';
      if (header) return {version: header};
      return response.json().then(body => ({version: (body && body.data && body.data.version) || ''}));
    })
    .catch(() => ({version: ''}));
}

function isVayumaCache(name) {
  // Only this app's own buckets are ever deleted; a third-party cache on the
  // same origin (an extension, a sibling app) is none of our business.
  return /^vayuma-[a-z0-9._-]+$/i.test(name);
}

function notifyClients(payload) {
  if (!self.clients || typeof self.clients.matchAll !== 'function') return Promise.resolve();
  return self.clients.matchAll({type: 'window', includeUncontrolled: true})
    .then(list => Promise.all((list || []).map(client => { try { client.postMessage(payload); } catch (_) { } })))
    .catch(() => []);
}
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
  ['frontend/images/nav-icons.svg', 'image/svg+xml'],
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

/* Public files are deliberately NOT precached at install: this is a mid-range
 * Android app on 3G/4G data, and 110 eager downloads per deploy is a bill, not a
 * feature. They are cached as the member actually uses them (fetch handler). */
async function pagesAreIdle() {
  if (!self.clients || typeof self.clients.matchAll !== 'function') return true;
  const windows = await self.clients.matchAll({type: 'window', includeUncontrolled: true}).catch(() => []);
  if (!windows || !windows.length) return true;
  const answers = await Promise.all(windows.map(client => new Promise(resolve => {
    // A checkout, an OTP submit or an unsent farm-log entry must never be thrown
    // away by a silent takeover + reload. Ask the page, then wait briefly.
    if (!('MessageChannel' in self)) return resolve(false);
    const channel = new MessageChannel();
    let settled = false;
    const finish = value => { if (!settled) { settled = true; clearTimeout(timer); resolve(value); } };
    const timer = setTimeout(() => finish(true), 400);
    channel.port1.onmessage = event => {
      const data = event && event.data ? event.data : {};
      finish(data.type !== 'VAYUMA_BUSY' || !data.busy);
    };
    try { client.postMessage({type: 'VAYUMA_BUSY?'}, [channel.port2]); } catch (_) { finish(true); }
  })));
  return answers.every(Boolean);
}

let pendingTakeover = false;
async function takeover() {
  if (!pendingTakeover) return;
  if (!(await pagesAreIdle())) return false;
  pendingTakeover = false;
  if (typeof self.skipWaiting === 'function') await self.skipWaiting();
  return true;
}

self.addEventListener('install', event => {
  event.waitUntil((async () => {
    const info = await versionInfo();
    const bucket = info.version ? 'vayuma-static-' + safeBucketName(info.version) : CACHE;
    // Keep the fallback bucket alive too: it is what an earlier worker of this
    // same build may already be serving, and killing it mid-flight would drop
    // the offline shell for members who never leave the page.
    ACTIVE_CACHES = new Set([bucket, CACHE]);
    const response = await fetch(OFFLINE, {cache: 'reload', credentials: 'omit'});
    if (!response.ok || response.redirected || response.type !== 'basic' ||
        !(response.headers.get('content-type') || '').toLowerCase().includes('text/html')) {
      throw new Error('Offline document unavailable');
    }
    await (await caches.open(bucket)).put(OFFLINE, response);
    // Research-backed PWA fix: activate new workers immediately so members
    // are never stuck on a stale shell after an update. 2026-12-22 refinement:
    // "immediately" must not mean "in the middle of a payment" — when any open
    // page reports work in flight, the worker waits, tells the pages an update
    // is ready, and takes over the moment they go idle (or on one tap).
    pendingTakeover = true;
    if (!(await takeover())) {
      notifyClients({type: 'VAYUMA_UPDATE_WAITING', version: info.version || ''});
      let attempts = 0;
      const timer = setInterval(async () => {
        attempts += 1;
        if (await takeover() || attempts >= 12) clearInterval(timer);
      }, 5000);
    }
  })());
});

/* One-tap "Update available" from the page, and the page's own answer to the
 * busy probe (assets/js/vayuma-version-watch.js). */
self.addEventListener('message', event => {
  const data = event && event.data ? event.data : {};
  if (data.type === 'VAYUMA_APPLY_UPDATE') {
    pendingTakeover = false;
    if (typeof self.skipWaiting === 'function') {
      const result = self.skipWaiting();
      if (result && typeof result.then === 'function') result.catch(() => { });
    }
  }
  if (data.type === 'VAYUMA_IDLE') takeover().catch(() => { });
});
self.addEventListener('activate', event => {
  event.waitUntil((async () => {
    // Purge by rule, not by hand-kept list. The old curated list is exactly why
    // members accumulated cache buckets they could never leave: v54 shipped while
    // v19…v53 stayed on the device, and a rollback copy is not a feature when the
    // worker serving it is gone. Only this app's buckets are removed, and never
    // the one this build is actively using.
    for (const name of await caches.keys()) {
      if (isVayumaCache(name) && !ACTIVE_CACHES.has(name)) await caches.delete(name);
    }
    await self.clients.claim();
    notifyClients({type: 'VAYUMA_CONTROLLER_READY', version: (await versionInfo()).version || ''});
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
