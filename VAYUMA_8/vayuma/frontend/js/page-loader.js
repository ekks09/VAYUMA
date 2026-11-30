/*
 * VAYUMA — page-to-page loading feedback.
 *
 * Every same-origin navigation (link or form submit) immediately shows a
 * slim brand progress bar; if the next page has not started arriving after
 * 450 ms, a branded loading card names the destination ("Opening My Farms…").
 * Everything clears on pageshow (including back/forward cache restores) and
 * after a 12 s safety cap, so no one can ever be stuck behind it.
 */
(function () {
  'use strict';
  if (window.__vyPageLoader) return;
  window.__vyPageLoader = true;

  var root = document.documentElement;
  var swahili = (root.getAttribute('lang') || '').toLowerCase().indexOf('sw') === 0;
  var slowTimer = null;
  var capTimer = null;
  var bar = null;
  var overlay = null;
  var label = null;

  function build() {
    if (bar) return;
    bar = document.createElement('div');
    bar.className = 'vy-progress';
    bar.setAttribute('aria-hidden', 'true');
    bar.appendChild(document.createElement('span'));

    overlay = document.createElement('div');
    overlay.className = 'vy-loader';
    overlay.setAttribute('role', 'status');
    overlay.setAttribute('aria-live', 'polite');
    overlay.innerHTML =
      '<div class="vy-loader__card">' +
        '<div class="vy-loader__mark" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/><path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/></svg></div>' +
        '<div class="vy-loader__label"></div>' +
        '<div class="vy-loader__hint">' + (swahili ? 'Tafadhali subiri kidogo' : 'Just a moment') + '</div>' +
      '</div>';
    label = overlay.querySelector('.vy-loader__label');
    document.body.appendChild(bar);
    document.body.appendChild(overlay);
  }

  function clean(text) {
    text = String(text || '').replace(/\s+/g, ' ').replace(/[→›»]+/g, '').trim();
    return text.length > 42 ? text.slice(0, 40) + '…' : text;
  }

  function start(name) {
    if (!document.body) return;
    build();
    var target = clean(name);
    label.textContent = target
      ? (swahili ? 'Inafungua ' : 'Opening ') + target + '…'
      : (swahili ? 'Inapakia…' : 'Loading…');
    root.classList.add('vy-navigating');
    clearTimeout(slowTimer);
    clearTimeout(capTimer);
    slowTimer = setTimeout(function () { root.classList.add('vy-navigating-slow'); }, 450);
    capTimer = setTimeout(stop, 12000);
  }

  function stop() {
    clearTimeout(slowTimer);
    clearTimeout(capTimer);
    root.classList.remove('vy-navigating', 'vy-navigating-slow');
  }

  function eligibleLink(a, event) {
    if (!a || event.defaultPrevented || event.button !== 0) return false;
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return false;
    if (a.hasAttribute('download') || a.hasAttribute('data-no-loader')) return false;
    var target = a.getAttribute('target');
    if (target && target !== '_self') return false;
    var href = a.getAttribute('href') || '';
    if (!href || href.charAt(0) === '#' || /^(mailto:|tel:|sms:|javascript:|whatsapp:)/i.test(href)) return false;
    var url;
    try { url = new URL(a.href, location.href); } catch (e) { return false; }
    if (url.origin !== location.origin) return false;
    if (url.pathname === location.pathname && url.search === location.search && url.hash) return false;
    if (/\.(pdf|csv|zip|png|jpe?g|webp|svg)$/i.test(url.pathname)) return false;
    if (/export|download/i.test(url.pathname)) return false;
    return true;
  }

  document.addEventListener('click', function (event) {
    var a = event.target && event.target.closest ? event.target.closest('a[href]') : null;
    if (!eligibleLink(a, event)) return;
    // Let other handlers run first; only show feedback if navigation proceeds.
    setTimeout(function () {
      if (event.defaultPrevented) return;
      start(a.getAttribute('aria-label') || a.textContent);
    }, 0);
  });

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || form.hasAttribute('data-no-loader')) return;
    var t = form.getAttribute('target');
    if (t && t !== '_self') return;
    setTimeout(function () {
      if (event.defaultPrevented) return;
      var submitter = event.submitter;
      start(submitter ? submitter.textContent || submitter.value : '');
    }, 0);
  });

  window.addEventListener('pageshow', stop);
  window.addEventListener('pagehide', function () { clearTimeout(capTimer); });
  document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') stop(); });
})();
