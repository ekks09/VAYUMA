/*
 * VAYUMA — marketplace premium UX layer (2026-12-26).
 * Dependency-free polish on top of the storefront pages:
 *   • toast notifications (aria-live, honest one-line feedback)
 *   • full-screen photo lightbox on the product gallery
 *   • quantity steppers (− / +) around any number input
 *   • share button (Web Share API → clipboard fallback)
 *   • scroll-reveal on cards + sticky header shadow
 *   • cart badge "pop" whenever the count changes
 * Everything degrades silently: no element, no feature.
 */
(function () {
  'use strict';
  var SW = String(document.documentElement.lang || '').toLowerCase().indexOf('sw') === 0;
  function copy(en, sw) { return SW ? sw : en; }
  var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  // Opt-in hook for the CSS reveal layer: the hidden pre-entrance state only
  // applies when this script is actually running (no-JS stays fully visible).
  document.documentElement.classList.add('mkt-reveal');

  /* ---------- toast ---------- */
  var toastHost = null;
  function ensureToasts() {
    if (toastHost) return toastHost;
    toastHost = document.createElement('div');
    toastHost.className = 'mkt-toasts';
    toastHost.setAttribute('role', 'status');
    toastHost.setAttribute('aria-live', 'polite');
    document.body.appendChild(toastHost);
    return toastHost;
  }
  function toast(message, opts) {
    var host = ensureToasts();
    var el = document.createElement('div');
    el.className = 'mkt-toast' + (opts && opts.tone === 'error' ? ' mkt-toast--error' : '');
    if (opts && opts.heart) {
      el.innerHTML = '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor" aria-hidden="true"><path d="M12 21s-7.5-4.6-10-9.3C.6 8.6 2.2 5 5.6 5c2 0 3.3 1.1 4.4 2.5h.1C11.2 6.1 12.5 5 14.4 5c3.4 0 5 3.6 3.6 6.7C19.5 16.4 12 21 12 21z"/></svg>';
    }
    el.appendChild(document.createTextNode(String(message || '')));
    host.appendChild(el);
    // force a frame so the entrance transition always plays
    requestAnimationFrame(function () { el.classList.add('is-in'); });
    setTimeout(function () {
      el.classList.remove('is-in');
      el.classList.add('is-out');
      setTimeout(function () { if (el.parentNode) el.parentNode.removeChild(el); }, 300);
    }, opts && opts.tone === 'error' ? 4200 : 2400);
    while (host.children.length > 3) { host.removeChild(host.firstChild); }
  }
  window.vayumaToast = toast;

  /* Marketplace notification count uses the existing authenticated endpoint. */
  var noticeBadge = document.querySelector('[data-market-notify-badge]');
  if (noticeBadge) {
    function refreshMarketNoticeCount() {
      fetch('api/market/notifications.php', { credentials: 'same-origin', cache: 'no-store' })
        .then(function (response) { return response.ok ? response.json() : null; })
        .then(function (payload) {
          var count = payload && payload.ok && payload.data ? Number(payload.data.unread) || 0 : 0;
          noticeBadge.textContent = count > 99 ? '99+' : String(count);
          noticeBadge.hidden = count < 1;
          var link = noticeBadge.closest('a');
          if (link) link.setAttribute('aria-label', count ? copy('Notifications, ', 'Arifa, ') + count + copy(' unread', ' hazijasomwa') : copy('Notifications', 'Arifa'));
        }).catch(function () { /* Keep the notification link usable offline. */ });
    }
    refreshMarketNoticeCount();
    window.setInterval(refreshMarketNoticeCount, 60000);
  }

  /* ---------- full-screen lightbox ---------- */
  var lightbox = null;
  function openLightbox(srcs, index) {
    if (lightbox) closeLightbox();
    lightbox = document.createElement('div');
    lightbox.className = 'mkt-lightbox';
    lightbox.setAttribute('role', 'dialog');
    lightbox.setAttribute('aria-modal', 'true');
    lightbox.setAttribute('aria-label', copy('Listing photos', 'Picha za tangazo'));
    var img = document.createElement('img');
    img.src = srcs[index] || '';
    img.alt = '';
    var btnClose = document.createElement('button');
    btnClose.type = 'button';
    btnClose.className = 'mkt-lightbox__close';
    btnClose.setAttribute('aria-label', copy('Close', 'Funga'));
    btnClose.textContent = '×';
    var pos = document.createElement('span');
    pos.className = 'mkt-lightbox__pos tnum';
    pos.textContent = (index + 1) + ' / ' + srcs.length;
    var prev = document.createElement('button');
    prev.type = 'button';
    prev.className = 'mkt-lightbox__nav mkt-lightbox__nav--prev';
    prev.setAttribute('aria-label', copy('Previous photo', 'Picha iliyopita'));
    prev.textContent = '‹';
    var next = document.createElement('button');
    next.type = 'button';
    next.className = 'mkt-lightbox__nav mkt-lightbox__nav--next';
    next.setAttribute('aria-label', copy('Next photo', 'Picha inayofuata'));
    next.textContent = '›';
    var current = index;
    function show(i) { current = (i + srcs.length) % srcs.length; img.src = srcs[current]; pos.textContent = (current + 1) + ' / ' + srcs.length; }
    prev.addEventListener('click', function (e) { e.stopPropagation(); show(current - 1); });
    next.addEventListener('click', function (e) { e.stopPropagation(); show(current + 1); });
    btnClose.addEventListener('click', function (e) { e.stopPropagation(); closeLightbox(); });
    lightbox.addEventListener('click', closeLightbox);
    document.addEventListener('keydown', onLightboxKey);
    function onLightboxKey(e) {
      if (!lightbox) return;
      if (e.key === 'Escape') closeLightbox();
      else if (e.key === 'ArrowLeft') show(current - 1);
      else if (e.key === 'ArrowRight') show(current + 1);
    }
    lightbox.appendChild(img);
    lightbox.appendChild(pos);
    lightbox.appendChild(prev);
    lightbox.appendChild(next);
    lightbox.appendChild(btnClose);
    document.body.appendChild(lightbox);
    document.body.style.overflow = 'hidden';
  }
  function closeLightbox() {
    if (!lightbox) return;
    document.removeEventListener('keydown', onLightboxKey);
    if (lightbox.parentNode) lightbox.parentNode.removeChild(lightbox);
    lightbox = null;
    document.body.style.overflow = '';
  }

  /* ---------- wiring ---------- */
  document.addEventListener('click', function (e) {
    // lightbox: product gallery stage (never while tapping the nav buttons)
    var stage = e.target.closest('.mkt-gallery__stage');
    if (stage && !e.target.closest('.mkt-gallery__nav')) {
      var thumbs = Array.prototype.slice.call(document.querySelectorAll('[data-gallery-src]'))
        .map(function (t) { return t.getAttribute('data-gallery-src'); })
        .filter(Boolean);
      if (thumbs.length) {
        var active = document.querySelector('.mkt-gallery__thumb.is-active[data-gallery-src]');
        var idx = active ? thumbs.indexOf(active.getAttribute('data-gallery-src')) : 0;
        openLightbox(thumbs, idx < 0 ? 0 : idx);
      }
      return;
    }
    // quantity steppers: [data-qty-step] nudges a neighbouring number input
    var step = e.target.closest('[data-qty-step]');
    if (step) {
      var field = step.parentElement && step.parentElement.querySelector('input[type="number"]');
      if (!field) return;
      var big = parseFloat(step.getAttribute('data-qty-bigstep')) || 1;
      var delta = (parseFloat(step.getAttribute('data-qty-step')) || 1) * big;
      var value = (parseFloat(field.value) || 0) + delta;
      var min = parseFloat(field.min); var max = parseFloat(field.max);
      if (!isNaN(min)) value = Math.max(min, value);
      if (!isNaN(max) && max > 0) value = Math.min(max, value);
      var decimals = (String(field.step).split('.')[1] || '').length;
      field.value = String(Math.round(value * Math.pow(10, decimals)) / Math.pow(10, decimals));
      field.dispatchEvent(new Event('change', { bubbles: true }));
      field.focus();
      return;
    }
    // share: Web Share API with an honest clipboard fallback
    var share = e.target.closest('[data-share]');
    if (share) {
      var title = share.getAttribute('data-share-title') || 'VAYUMA';
      var url = window.location.href;
      if (navigator.share) {
        navigator.share({ title: title, url: url }).catch(function () { /* user cancelled */ });
      } else if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(url).then(function () {
          toast(copy('Link copied — share it with buyers.', 'Kiungo kimenakiliwa — shiriki na wanunuzi.'));
        }).catch(function () { toast(copy('Could not copy the link.', 'Hakuweza kunakili kiungo.'), { tone: 'error' }); });
      } else {
        toast(url, {});
      }
    }
  });

  /* ---------- scroll polish ---------- */
  function onScrollState() {
    var head = document.querySelector('.mkt-store-head');
    if (head) head.classList.toggle('is-scrolled', window.scrollY > 8);
  }
  window.addEventListener('scroll', onScrollState, { passive: true });
  onScrollState();

  // reveal-on-scroll: cards drift up once, then stay (skipped for reduced motion)
  if (!reduceMotion && 'IntersectionObserver' in window) {
    var revealWatcher = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (entry.isIntersecting) {
          entry.target.classList.add('is-in');
          revealWatcher.unobserve(entry.target);
        }
      });
    }, { rootMargin: '0px 0px -6% 0px', threshold: 0.06 });
    function watch(scope) {
      Array.prototype.slice.call((scope || document).querySelectorAll(
        '.mkt-product-card:not(.is-in), .mkt-cat-tile:not(.is-in), .mkt-guide:not(.is-in), .mkt-promo:not(.is-in), .mkt-wanted-card:not(.is-in)'
      )).forEach(function (el) { revealWatcher.observe(el); });
    }
    watch(document);
    // AJAX-loaded feed cards get the same entrance
    var feedEl = document.getElementById('mktFeed');
    if (feedEl && 'MutationObserver' in window) {
      new MutationObserver(function () { watch(feedEl); }).observe(feedEl, { childList: true });
    }
  } else {
    Array.prototype.slice.call(document.querySelectorAll(
      '.mkt-product-card, .mkt-cat-tile, .mkt-guide, .mkt-promo, .mkt-wanted-card'
    )).forEach(function (el) { el.classList.add('is-in'); });
  }

  /* ---------- cart badge pop ---------- */
  var badgeEl = document.querySelector('.mkt-cart-badge');
  if (badgeEl && 'MutationObserver' in window) {
    new MutationObserver(function () {
      badgeEl.classList.remove('is-pop');
      // restart the animation even when the same class is re-added
      void badgeEl.offsetWidth;
      badgeEl.classList.add('is-pop');
    }).observe(badgeEl, { childList: true, characterData: true, subtree: true });
  }
})();
