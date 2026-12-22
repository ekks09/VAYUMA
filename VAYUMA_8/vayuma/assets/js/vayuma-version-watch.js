/* VAYUMA — stale-bundle watchdog (single source of truth: includes/app_version.php).
 *
 * WHY THIS EXISTS
 * A deploy changes files on the server; it cannot change what a browser already
 * holds. Before 2026-12-22 the HTML cache policy, the `?v=` asset tokens and the
 * service worker's cache name were three unrelated strings, so a member could be
 * running yesterday's shell, yesterday's CSS and yesterday's worker at the same
 * time — and nothing in the app could even tell.
 *
 * WHAT IT DOES
 *   1. Reads the identity of the bundle this document was rendered with
 *      (<meta name="app-version"> from includes/pwa.php).
 *   2. Compares it with the server on route navigation, on resume from
 *      background, and for free on every same-origin fetch/XHR response
 *      (X-Vayuma-Version header) — no polling, no timers.
 *   3. On mismatch: hands a waiting service worker the go-ahead when the page is
 *      idle; otherwise (or additionally) clears the app's own caches,
 *      unregisters the worker that served the stale bundle, and reloads ONCE.
 *
 * SAFETY CONTRACT
 *   • Reloads are guarded per target version in sessionStorage, and capped per
 *     session, so an origin/CDN flap cannot spin the app in a reload loop.
 *   • Nothing destructive happens while the page has work in flight (a checkout,
 *     an OTP, a form post). Instead a one-tap "Update available" banner appears,
 *     reusing the .va-update-toast styling owned by frontend/js/pwa.js.
 *   • Offline: the probe fails, so no reload is ever attempted without a network.
 */
(function () {
  'use strict';

  var meta = document.querySelector('meta[name="app-version"]');
  var LOCAL = meta && meta.content ? String(meta.content) : '';
  if (!LOCAL) return; // page rendered without the version include: nothing to compare

  var script = document.currentScript || (function () {
    var all = document.getElementsByTagName('script');
    for (var i = all.length - 1; i >= 0; i--) if (/vayuma-version-watch\.js/.test(all[i].src)) return all[i];
    return null;
  })();
  // The script lives in assets/js/, so its own URL identifies the app root even
  // when a page is rendered from a nested path or a rewritten route.
  var BASE = script && script.src ? new URL('../', script.src).href : (self.location.origin + '/');
  var ENDPOINT = new URL('api/version.php', BASE).href;

  var RELOAD_PREFIX = 'vayuma-version-reload:';
  var RELOAD_COUNT = 'vayuma-version-reloads';
  var MAX_RELOADS_PER_SESSION = 2;

  self.VAYUMA_BUILD = { version: LOCAL, checked: false, mismatch: '' };

  /* ── busy contract ───────────────────────────────────────────────────────
   * A forced reload during a payment or an OTP submit loses the user's work, so
   * the watchdog refuses to act while anything is in flight. Call
   * window.vayumaSetBusy(true/false) around critical transactions; the listener
   * below marks busy automatically for any form post so pages get protection
   * without edits.
   */
  var busy = 0;
  var busyTimer = null;
  var updateWaiting = false;
  self.vayumaSetBusy = function (on) {
    busy = Math.max(0, busy + (on ? 1 : -1));
    if (busy > 0 && busyTimer !== null) { clearTimeout(busyTimer); busyTimer = null; }
    // Finished with the transaction: tell a deferred worker it may take over now,
    // instead of waiting for its retry timer.
    if (busy === 0 && updateWaiting && 'serviceWorker' in navigator) {
      navigator.serviceWorker.getRegistrations().then(function (regs) {
        (regs || []).forEach(function (reg) { if (reg && reg.waiting) { try { reg.waiting.postMessage({ type: 'VAYUMA_IDLE' }); } catch (_) { } } });
      }).catch(function () { });
    }
  };
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || !form.tagName || form.tagName.toLowerCase() !== 'form') return;
    self.vayumaSetBusy(true);
    // A submit that navigates away ends this document anyway; the cap keeps a
    // prevented/default-handled submit from wedging the page into busy forever.
    if (busyTimer !== null) clearTimeout(busyTimer);
    busyTimer = setTimeout(function () { busy = 0; busyTimer = null; }, 20000);
  }, true);
  var isBusy = function () { return busy > 0; };

  /* ── banner (one tap, never an interrupt) ─────────────────────────────── */
  var banner = null;
  function showBanner() {
    if (banner || !document.body) return;
    banner = document.createElement('section');
    banner.className = 'va-update-toast';
    banner.setAttribute('role', 'status');
    var action = document.createElement('button');
    action.type = 'button';
    action.className = 'va-update-toast__btn';
    action.textContent = 'Update available — tap to refresh';
    action.addEventListener('click', function () { hardRefresh(); });
    var close = document.createElement('button');
    close.type = 'button';
    close.className = 'va-update-toast__close';
    close.setAttribute('aria-label', 'Dismiss update notice');
    close.textContent = '×';
    close.addEventListener('click', function () { banner.remove(); banner = null; });
    banner.append(action, close);
    document.body.append(banner);
  }

  /* ── recovery ─────────────────────────────────────────────────────────── */
  function reloadGuarded(remote) {
    var attempts = 0;
    try {
      if (sessionStorage.getItem(RELOAD_PREFIX + remote) === '1') return false; // already tried this exact version
      attempts = parseInt(sessionStorage.getItem(RELOAD_COUNT) || '0', 10) || 0;
      if (attempts >= MAX_RELOADS_PER_SESSION) return false;
      sessionStorage.setItem(RELOAD_PREFIX + remote, '1');
      sessionStorage.setItem(RELOAD_COUNT, String(attempts + 1));
    } catch (_) {
      // Private mode / storage disabled: reload at most once per document.
      if (self.VAYUMA_BUILD.reloaded) return false;
      self.VAYUMA_BUILD.reloaded = true;
    }
    return true;
  }

  function clearAppCaches() {
    if (!('caches' in self)) return Promise.resolve();
    return caches.keys().then(function (names) {
      // Only VAYUMA's own buckets: an extension or another app on this origin is
      // never touched.
      return Promise.all(names.filter(function (name) {
        return name === 'vayuma-public-v54' || /^vayuma-(?:public|static|shell|assets|media|offline)/.test(name);
      }).map(function (name) { return caches.delete(name); }));
    }).catch(function () { return []; });
  }

  function releaseWaitingWorker() {
    if (!('serviceWorker' in navigator)) return Promise.resolve(false);
    return navigator.serviceWorker.getRegistrations().then(function (regs) {
      var released = false;
      (regs || []).forEach(function (reg) {
        if (reg && reg.waiting) { try { reg.waiting.postMessage({ type: 'VAYUMA_APPLY_UPDATE' }); released = true; } catch (_) { } }
      });
      return released;
    }).catch(function () { return false; });
  }

  function unregisterAppWorkers() {
    if (!('serviceWorker' in navigator)) return Promise.resolve();
    return navigator.serviceWorker.getRegistrations().then(function (regs) {
      var scoped = (regs || []).filter(function (reg) {
        try { return new URL(reg.active && reg.active.scriptURL ? reg.active.scriptURL : reg.scope).origin === new URL(BASE).origin; } catch (_) { return false; }
      });
      return Promise.all(scoped.map(function (reg) { return reg.unregister().catch(function () { return false; }); }));
    }).catch(function () { return []; });
  }

  function hardRefresh() {
    var remote = self.VAYUMA_BUILD.mismatch || LOCAL;
    if (!reloadGuarded(remote)) { showBanner(); return; }
    releaseWaitingWorker().then(function (released) {
      if (released) return new Promise(function (resolve) { setTimeout(resolve, 400); });
      return clearAppCaches().then(unregisterAppWorkers);
    }).then(function () { self.location.reload(); }).catch(function () { self.location.reload(); });
  }

  function onMismatch(remote) {
    if (!remote || remote === LOCAL) return;
    self.VAYUMA_BUILD.mismatch = String(remote);
    if (isBusy()) { showBanner(); return; } // never destroy in-flight work
    showBanner();
    setTimeout(hardRefresh, 1200); // brief grace so the reason is visible before reload
  }

  /* ── detection ────────────────────────────────────────────────────────── */
  var probing = false;
  function probe() {
    if (probing || !navigator.onLine) return Promise.resolve(null);
    probing = true;
    return fetch(ENDPOINT, { cache: 'no-store', credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (response) {
        var remote = response.headers.get('X-Vayuma-Version') || '';
        if (!remote) return response.json().then(function (body) { return (body && body.data && body.data.version) || ''; });
        return remote;
      })
      .then(function (remote) {
        probing = false;
        self.VAYUMA_BUILD.checked = true;
        if (remote && remote !== LOCAL) onMismatch(remote);
        return remote;
      })
      .catch(function () { probing = false; return null; }); // offline/blocked: never reload on a failure
  }

  // Free signal: any same-origin API response already carries the identity.
  // Wrapped, never replaced: page code that inspects fetch.length or passes a
  // Request object must keep working exactly as before.
  if (typeof self.fetch === 'function' && !self.__vayumaFetchPatched) {
    var nativeFetch = self.fetch;
    self.__vayumaFetchPatched = true;
    self.fetch = function (input, init) {
      var promise = nativeFetch.apply(self, arguments);
      try {
        var url = typeof input === 'string' ? input : (input && input.url) || '';
        if (url && new URL(url, BASE).origin === new URL(BASE).origin) {
          promise.then(function (response) {
            var remote = response && response.headers ? response.headers.get('X-Vayuma-Version') : '';
            if (remote && remote !== LOCAL && url !== ENDPOINT) onMismatch(remote);
          }).catch(function () { /* the caller reports its own failures */ });
        }
      } catch (_) { /* malformed URL: ignore, the response still reaches the caller */ }
      return promise;
    };
  }

  /* Answers from the service worker:
   *   VAYUMA_BUSY?         → the worker asks before taking over; our reply is what
   *                          keeps a silent reload away from an open checkout.
   *   VAYUMA_UPDATE_WAITING→ takeover was deferred, so offer the one-tap banner.
   * VAYUMA_CONTROLLER_READY is deliberately ignored: frontend/js/pwa.js already
   * raises its toast on controllerchange, and two notices are worse than none. */
  self.addEventListener('message', function (event) {
    var data = event && event.data ? event.data : {};
    if (data.type === 'VAYUMA_BUSY?' && event.ports && event.ports[0]) {
      try { event.ports[0].postMessage({ type: 'VAYUMA_BUSY', busy: isBusy() }); } catch (_) { }
      return;
    }
    if (data.type === 'VAYUMA_UPDATE_WAITING') {
      updateWaiting = true;
      if (data.version && data.version !== LOCAL) self.VAYUMA_BUILD.mismatch = String(data.version);
      showBanner();
    }
  });

  document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') probe(); });
  self.addEventListener('pageshow', probe);
  self.addEventListener('popstate', probe);
  self.addEventListener('hashchange', probe);
  // Route navigation inside the app shell: page-loader.js and the dashboards
  // announce route changes; an explicit event keeps this decoupled from them.
  document.addEventListener('vayuma:route', probe);

  // One probe per document, shortly after first paint, catches the common case
  // of a member opening an app that was updated while it slept in memory.
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { setTimeout(probe, 1500); }, { once: true });
  } else {
    setTimeout(probe, 1500);
  }
})();
