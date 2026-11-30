/* =====================================================================
   VAYUMA TRIX — Global micro-interaction controller (no dependencies)
   ---------------------------------------------------------------------
   Loaded on every page from includes/pwa.php (deferred). Responsibilities:
     1. Staggered bento entrance (IntersectionObserver, transform/opacity)
     2. Grid-row accordions   ([data-accordion-toggle] → aria-controls)
     3. Toasts                (window.VayumaUI.toast(message, tone))
     4. Image resilience      (shimmer → fade-in; botanical SVG fallback)
     5. Contrast guard        (legacy inline light surfaces → dark system)
   Every motion path respects prefers-reduced-motion. Nothing here hides
   content without a guaranteed reveal: a safety timer marks the document
   `vy-motion-done`, which forces every element visible.
   ===================================================================== */
(function () {
  'use strict';
  if (window.VayumaUI && window.VayumaUI.__motion) return;

  var doc = document;
  var root = doc.documentElement;
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var UI = window.VayumaUI = window.VayumaUI || {};
  UI.__motion = true;

  /* ---------------------------------------------------------------
     1. Staggered entrance
     --------------------------------------------------------------- */
  var REVEAL_SELECTOR = [
    '[data-reveal]',
    '.va-main--content > :not(script, style, link, .va-toast, .va-netstatus, .m-nav, .m-sheet, aside, .va-sidebar, .va-dash-sidebar, .va-sidebar-overlay, dialog)',
    '.va-generic-main > :not(script, style, link, .m-nav, .m-sheet, aside, .va-sidebar, .va-dash-sidebar, .va-sidebar-overlay, dialog)',
    '.vayuma-bento-grid > *',
    '.vy-stat-grid > *'
  ].join(',');

  function settle(el, delayMs) {
    setTimeout(function () { el.classList.add('is-shown'); el.classList.remove('is-revealed'); }, 520 + (delayMs || 0));
  }

  function revealAll() {
    root.classList.add('vy-motion-done');
    doc.querySelectorAll('.is-revealed').forEach(function (el) { el.classList.add('is-shown'); el.classList.remove('is-revealed'); });
  }

  function setupReveal() {
    if (reduce || !root.classList.contains('vy-motion') || !('IntersectionObserver' in window)) { revealAll(); return; }
    var targets = Array.prototype.slice.call(doc.querySelectorAll(REVEAL_SELECTOR));
    if (!targets.length) { revealAll(); return; }
    var batch = 0;
    var batchTimer = null;
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) return;
        var el = entry.target;
        io.unobserve(el);
        var idx = el.style.getPropertyValue('--stagger-index');
        if (!idx) { idx = String(Math.min(batch, 8)); el.style.setProperty('--stagger-index', idx); }
        batch++;
        el.classList.add('is-revealed');
        settle(el, parseInt(idx, 10) * 45);
      });
      clearTimeout(batchTimer);
      batchTimer = setTimeout(function () { batch = 0; }, 120);
    }, { rootMargin: '0px 0px -6% 0px', threshold: 0.01 });
    targets.forEach(function (el) { io.observe(el); });
    // Anything not yet intersected stays observable; the safety timer only
    // guarantees content above the fold is never stuck hidden.
    setTimeout(function () {
      targets.forEach(function (el) {
        var r = el.getBoundingClientRect();
        if (r.top < window.innerHeight && !el.classList.contains('is-revealed') && !el.classList.contains('is-shown')) { el.classList.add('is-revealed'); settle(el, 0); }
      });
    }, 900);
  }

  /* ---------------------------------------------------------------
     2. Accordions
     --------------------------------------------------------------- */
  UI.setAccordion = function (toggle, open) {
    var id = toggle.getAttribute('aria-controls');
    var panel = id ? doc.getElementById(id) : null;
    if (!panel) return;
    var next = typeof open === 'boolean' ? open : toggle.getAttribute('aria-expanded') !== 'true';
    toggle.setAttribute('aria-expanded', next ? 'true' : 'false');
    panel.classList.toggle('is-open', next);
    panel.setAttribute('aria-hidden', next ? 'false' : 'true');
    if ('inert' in panel) panel.inert = !next;
  };
  doc.addEventListener('click', function (event) {
    var toggle = event.target.closest && event.target.closest('[data-accordion-toggle]');
    if (!toggle) return;
    event.preventDefault();
    UI.setAccordion(toggle);
  });

  /* ---------------------------------------------------------------
     3. Toasts
     --------------------------------------------------------------- */
  var ICONS = {
    ok: '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 5 5 9-10"/></svg>',
    warn: '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" aria-hidden="true"><path d="M12 7v6M12 17h.01"/></svg>',
    error: '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" aria-hidden="true"><path d="M7 7l10 10M17 7 7 17"/></svg>'
  };
  UI.toast = function (message, tone) {
    tone = tone === 'warn' || tone === 'error' ? tone : 'ok';
    var stack = doc.querySelector('.vy-toast-stack');
    if (!stack) {
      stack = doc.createElement('div');
      stack.className = 'vy-toast-stack';
      stack.setAttribute('role', 'status');
      stack.setAttribute('aria-live', 'polite');
      doc.body.appendChild(stack);
    }
    var toast = doc.createElement('div');
    toast.className = 'vy-toast vy-toast--' + tone;
    toast.innerHTML = '<span class="vy-toast__dot">' + ICONS[tone] + '</span><span class="vy-toast__msg"></span>';
    toast.querySelector('.vy-toast__msg').textContent = String(message || '');
    stack.appendChild(toast);
    requestAnimationFrame(function () { requestAnimationFrame(function () { toast.classList.add('is-shown'); }); });
    setTimeout(function () {
      toast.classList.remove('is-shown');
      setTimeout(function () { if (toast.parentNode) toast.parentNode.removeChild(toast); }, 260);
    }, 2800);
    return toast;
  };

  /* ---------------------------------------------------------------
     4. Image resilience
     --------------------------------------------------------------- */
  var BOTANICAL = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" fill="#18221D"/>' +
    '<g fill="none" stroke="#3F5A4C" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">' +
    '<path d="M32 54V26"/><path d="M32 36c-8 0-13-6-13-14 8 0 13 6 13 14Z"/><path d="M32 30c0-8 5-14 13-14 0 8-5 14-13 14Z"/>' +
    '<path d="M20 54h24"/></g></svg>');
  UI.botanical = BOTANICAL;
  doc.addEventListener('error', function (event) {
    var img = event.target;
    if (!img || img.tagName !== 'IMG' || img.dataset.vyFallback === '1') return;
    img.dataset.vyFallback = '1';
    img.removeAttribute('srcset');
    img.src = img.getAttribute('data-fallback') || BOTANICAL;
    img.classList.add('vy-img-fallback');
  }, true);
  doc.addEventListener('load', function (event) {
    var img = event.target;
    if (img && img.tagName === 'IMG') img.setAttribute('data-loaded', '');
  }, true);
  function markLoadedImages() {
    doc.querySelectorAll('.vayuma-img-frame > img, .vayuma-media-dissolve img').forEach(function (img) {
      if (img.complete && img.naturalWidth > 0) img.setAttribute('data-loaded', '');
      else if (img.complete) img.dispatchEvent(new Event('error'));
    });
  }

  /* ---------------------------------------------------------------
     5. Contrast guard — legacy pages carry inline light surfaces and
        hard-coded dark text that no stylesheet can reach. Convert large
        near-white surfaces to the dark card surface, then lift dark text
        that ends up on a dark background. Time-sliced in idle periods.
     --------------------------------------------------------------- */
  var SKIP_TAGS = { IMG: 1, SVG: 1, PATH: 1, VIDEO: 1, CANVAS: 1, PICTURE: 1, SOURCE: 1, SCRIPT: 1, STYLE: 1, LINK: 1, META: 1, BR: 1, HR: 1, IFRAME: 1, OPTION: 1, USE: 1, INPUT: 1, SELECT: 1, TEXTAREA: 1 };
  var SKIP_CLASS = /(^|\s)(va-btn|btn|fs-btn|vy-|vayuma-|va-badge|badge|chip|pill|tag|dot|toggle|switch|va-icon|ai-|vayuma-ai|va-boot|va-skel|m-nav|qr|map|leaflet)/;

  function parseColor(str) {
    var m = /rgba?\(([^)]+)\)/.exec(str || '');
    if (!m) return null;
    var p = m[1].split(/[\s,\/]+/).filter(Boolean).map(parseFloat);
    return { r: p[0], g: p[1], b: p[2], a: p.length > 3 ? p[3] : 1 };
  }
  function luminance(c) {
    var f = function (v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
    return 0.2126 * f(c.r) + 0.7152 * f(c.g) + 0.0722 * f(c.b);
  }
  function saturation(c) {
    var max = Math.max(c.r, c.g, c.b), min = Math.min(c.r, c.g, c.b);
    return max === 0 ? 0 : (max - min) / max;
  }
  function skip(el) {
    if (SKIP_TAGS[el.tagName.toUpperCase()]) return true;
    var cls = typeof el.className === 'string' ? el.className : '';
    return SKIP_CLASS.test(cls) || el.closest('[data-contrast-skip]') !== null;
  }

  function effectiveBg(el) {
    var node = el;
    while (node && node.nodeType === 1) {
      var c = parseColor(getComputedStyle(node).backgroundColor);
      if (c && c.a > 0.5) return c;
      node = node.parentElement;
    }
    return { r: 9, g: 13, b: 11, a: 1 };
  }

  function sliced(list, work, done) {
    var i = 0;
    var schedule = window.requestIdleCallback || function (cb) { return setTimeout(function () { cb({ timeRemaining: function () { return 8; } }); }, 16); };
    function step(deadline) {
      var start = Date.now();
      while (i < list.length && (deadline.timeRemaining() > 2 || Date.now() - start < 6)) { work(list[i++]); }
      if (i < list.length) schedule(step); else if (done) done();
    }
    schedule(step);
  }

  UI.contrastGuard = function (scope) {
    scope = scope || doc.body;
    if (!scope || root.hasAttribute('data-contrast-off')) return;
    var all = Array.prototype.slice.call(scope.querySelectorAll('*'), 0, 6000);
    // Pass 1: large near-white surfaces → dark card surfaces.
    sliced(all, function (el) {
      if (skip(el)) return;
      var cs = getComputedStyle(el);
      var bg = parseColor(cs.backgroundColor);
      if (!bg || bg.a < 0.5) return;
      if (luminance(bg) < 0.62 || saturation(bg) > 0.22) return;
      if (el.offsetWidth * el.offsetHeight < 2400) return;
      el.classList.add(luminance(bg) > 0.86 ? 'vy-darkened' : 'vy-darkened-soft');
    }, function () {
      // Pass 2: dark text sitting on a dark background → light text.
      sliced(all, function (el) {
        if (skip(el)) return;
        var hasText = false;
        for (var n = el.firstChild; n; n = n.nextSibling) { if (n.nodeType === 3 && n.nodeValue.trim()) { hasText = true; break; } }
        if (!hasText) return;
        var fg = parseColor(getComputedStyle(el).color);
        if (!fg) return;
        var bg = effectiveBg(el);
        var lf = luminance(fg), lb = luminance(bg);
        var ratio = (Math.max(lf, lb) + 0.05) / (Math.min(lf, lb) + 0.05);
        if (ratio >= 4 || lb > 0.3) return;
        el.classList.add(lf < 0.04 ? 'vy-lightened' : 'vy-lightened-muted');
      });
    });
  };

  /* ---------------------------------------------------------------
     Boot
     --------------------------------------------------------------- */
  function init() {
    setupReveal();
    markLoadedImages();
    var run = function () { UI.contrastGuard(); };
    if (doc.readyState === 'complete') setTimeout(run, 30);
    else window.addEventListener('load', function () { setTimeout(run, 30); }, { once: true });
  }
  if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', init, { once: true });
  else init();
  window.addEventListener('pageshow', function (e) { if (e.persisted) revealAll(); });
})();
