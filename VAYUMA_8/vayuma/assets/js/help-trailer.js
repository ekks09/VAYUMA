/* VAYUMA — floating help launcher behaviour (markup: includes/help_trailer.php).
 *
 * Responsibilities, in order of importance:
 *   1. Open and close the panel accessibly: focus moves in, Esc and the backdrop
 *      close, focus returns to the button, nothing traps a keyboard user.
 *   2. Never leave the page scrolled-behind or a video running in the background.
 *   3. Ask a brand-new user ONCE per device to watch the film, then stop asking —
 *      the flag lives in localStorage (a returning member on a shared device is
 *      never re-prompted, and a device that cannot store still gets the button).
 *   4. Stay out of the way: if the app is hidden (background tab) or the page
 *      died half-way, the auto-open is skipped rather than piling a modal onto it.
 */
(function () {
  'use strict';

  var SEEN_KEY = 'vayuma_help_trailer_seen';
  var HIDE_KEY = 'vayuma_help_button_hidden';
  var AUTO_KEY = 'vayuma_help_autopened';

  function ready(fn) {
    if (document.readyState !== 'loading') fn();
    else document.addEventListener('DOMContentLoaded', fn, { once: true });
  }

  function store(key, value) {
    try {
      if (value === null) localStorage.removeItem(key);
      else localStorage.setItem(key, String(value));
    } catch (_) { /* private mode: the button simply always shows */ }
  }
  function read(key) {
    try { return localStorage.getItem(key); } catch (_) { return null; }
  }

  ready(function () {
    var root = document.querySelector('[data-vy-help]');
    if (!root) {
      // includes/pwa.php ships the launcher inside a <template> (a div is not
      // valid in <head>), so mount it here — the only place it can go.
      var tpl = document.getElementById('vy-help-tpl');
      if (tpl && tpl.content) document.body.appendChild(tpl.content.cloneNode(true));
      root = document.querySelector('[data-vy-help]');
    }
    if (!root) return;
    var openBtn = root.querySelector('[data-vy-help-open]');
    var panel = root.querySelector('.vy-help-panel');
    var backdrop = root.querySelector('.vy-help-backdrop');
    var video = root.querySelector('video');
    if (!openBtn || !panel || !backdrop) return;

    if (read(HIDE_KEY) === '1') { root.hidden = true; return; }
    if (read(SEEN_KEY) === '1') root.setAttribute('data-seen', '1');

    var lastFocus = null;
    var closeTimer = null;

    function focusables() {
      return Array.prototype.slice.call(panel.querySelectorAll(
        'a[href], button:not([disabled]), video[controls], iframe, [tabindex]:not([tabindex="-1"])'
      )).filter(function (el) { return el.offsetParent !== null || el === document.activeElement; });
    }

    function open(options) {
      var opts = options || {};
      if (!root.hidden && root.classList.contains('is-open')) return;
      lastFocus = document.activeElement;
      window.clearTimeout(closeTimer);
      backdrop.hidden = false;
      panel.hidden = false;
      // One frame with the element visible, then the transition class — without
      // this the sheet pops in and the animation never runs.
      requestAnimationFrame(function () { root.classList.add('is-open'); });
      document.body.classList.add('vy-help-scroll-lock');
      var first = opts.focusVideo && video ? video : focusables()[0];
      if (first) setTimeout(function () { try { first.focus({ preventScroll: true }); } catch (_) { first.focus(); } }, 60);
      if (read(SEEN_KEY) !== '1') { store(SEEN_KEY, '1'); root.setAttribute('data-seen', '1'); }
      store(AUTO_KEY, '1');
    }

    function close() {
      if (!root.classList.contains('is-open')) return;
      root.classList.remove('is-open');
      document.body.classList.remove('vy-help-scroll-lock');
      if (video) { try { video.pause(); } catch (_) { } }
      closeTimer = setTimeout(function () { panel.hidden = true; backdrop.hidden = true; }, 240);
      // Return focus to whoever opened the panel. When it opened itself (deep link,
      // first-run) or the opener is gone, fall back to the launcher so the keyboard
      // is never dumped on <body>.
      var target = (lastFocus && lastFocus !== document.body && document.contains(lastFocus) && typeof lastFocus.focus === 'function')
        ? lastFocus : openBtn;
      if (target) { try { target.focus({ preventScroll: true }); } catch (_) { target.focus(); } }
    }

    openBtn.addEventListener('click', function () { open({ focusVideo: root.getAttribute('data-video') === '1' }); });
    Array.prototype.forEach.call(root.querySelectorAll('[data-vy-help-close]'), function (el) {
      el.addEventListener('click', close);
    });

    document.addEventListener('keydown', function (event) {
      if (!root.classList.contains('is-open')) return;
      if (event.key === 'Escape') { event.preventDefault(); close(); return; }
      if (event.key !== 'Tab') return;
      var items = focusables();
      if (!items.length) return;
      var first = items[0], last = items[items.length - 1];
      if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
      else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    });

    // Deep link: any page can send a member straight to the film
    // (welcome.php, email help links, the "Hide help button" escape hatch).
    var params = new URLSearchParams(self.location.search || '');
    if (params.get('help') === 'trailer') { open({ focusVideo: true }); }

    var hideBtn = root.querySelector('[data-vy-help-video-off]');
    if (hideBtn) {
      hideBtn.addEventListener('click', function () {
        store(HIDE_KEY, '1');
        close();
        root.hidden = true;
      });
    }

    // First-run nudge: once per device, only when there is a film to show, the
    // tab is visible and the page did not die half-way. Never on a deep link
    // (already handled) and never twice in a session.
    var isFirstRun = root.getAttribute('data-first-run') === '1';
    var hasVideo = root.getAttribute('data-video') === '1';
    if (isFirstRun && hasVideo && !read(SEEN_KEY) && read(AUTO_KEY) !== '1' &&
        document.visibilityState === 'visible' && !document.getElementById('vy-page-fatal') &&
        params.get('help') !== 'trailer') {
      setTimeout(function () {
        if (document.visibilityState === 'visible' && !root.classList.contains('is-open')) {
          open({ focusVideo: true });
        }
      }, 1800);
    }
  });
})();
