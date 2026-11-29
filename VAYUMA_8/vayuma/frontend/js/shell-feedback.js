/**
 * VAYUMA — Shared shell feedback (Step 5A).
 * Loaded on every page through includes/pwa.php. Progressive enhancement
 * only: every flow still works without JavaScript.
 *  - Duplicate-submission prevention: on submit, the clicked submit button of
 *    a conventional form is disabled and given an action-specific label while
 *    the request runs. Controls are restored on bfcache back-navigation and
 *    after server-rendered failures (a fresh render arrives with fresh
 *    controls). Fetch-driven forms opt out with data-async="true" because
 *    they manage their own processing states.
 *  - Connectivity banner: online/offline transitions are announced honestly.
 *    VAYUMA has no offline synchronisation queue, so no "pending sync" state
 *    is ever claimed, and no user-entered information is discarded.
 */
(function () {
  'use strict';

  /* --- connectivity banner ---------------------------------------------- */
  var banner = null;
  var hideTimer = null;

  function isSwahili() {
    return (document.documentElement.lang || '').toLowerCase().indexOf('sw') === 0;
  }

  function ensureBanner() {
    if (banner) return banner;
    banner = document.createElement('div');
    banner.className = 'va-net-banner';
    banner.setAttribute('role', 'status');
    banner.hidden = true;
    document.body.appendChild(banner);
    return banner;
  }

  function show(text, kind, autohideMs) {
    var el = ensureBanner();
    el.textContent = text;
    el.className = 'va-net-banner va-net-banner--' + kind;
    el.hidden = false;
    if (hideTimer) clearTimeout(hideTimer);
    if (autohideMs) hideTimer = setTimeout(function () { el.hidden = true; }, autohideMs);
  }

  function sync() {
    if (navigator.onLine === false) {
      show(isSwahili()
        ? 'Huna mtandao kwa sasa. Ukurasa na vitendo vinahitaji mtandao.'
        : "You're offline. Pages and actions need a connection.", 'offline');
    } else if (banner && !banner.hidden && banner.classList.contains('va-net-banner--offline')) {
      show(isSwahili() ? 'Mtandao umerudi.' : 'Back online.', 'online', 2500);
    }
  }

  window.addEventListener('offline', sync);
  window.addEventListener('online', sync);

  /* --- duplicate-submission prevention ----------------------------------- */
  // Bubble phase (submit events bubble), so form-level async handlers run
  // first; when they preventDefault — the standard contract for fetch-driven
  // forms — they own their processing states and this guard stays out.
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (e.defaultPrevented) return;
    if (!form || !form.tagName || form.tagName !== 'FORM') return;
    if (form.hasAttribute('data-async') || form.hasAttribute('data-no-busy')) return;
    var submitter = e.submitter ||
      form.querySelector('button[type="submit"]:not([disabled]), input[type="submit"]:not([disabled])');
    if (!submitter || submitter.tagName === 'BUTTON' && submitter.hasAttribute('formnovalidate')) return;
    var busyLabel = submitter.getAttribute('data-busy-label') || 'Working…';
    if (submitter.tagName === 'INPUT') {
      submitter.dataset.originalValue = submitter.value;
      submitter.value = busyLabel;
    } else if (submitter.tagName === 'BUTTON') {
      submitter.dataset.originalLabel = submitter.innerHTML;
      submitter.textContent = busyLabel;
    }
    submitter.setAttribute('aria-busy', 'true');
    submitter.disabled = true;
    form.classList.add('va-form--busy');
  });

  function restoreBusyControls() {
    document.querySelectorAll('[aria-busy="true"]').forEach(function (el) {
      el.disabled = false;
      el.removeAttribute('aria-busy');
      if (el.dataset.originalLabel !== undefined) {
        el.innerHTML = el.dataset.originalLabel;
        delete el.dataset.originalLabel;
      }
      if (el.dataset.originalValue !== undefined) {
        el.value = el.dataset.originalValue;
        delete el.dataset.originalValue;
      }
      if (el.form) el.form.classList.remove('va-form--busy');
    });
  }

  // bfcache back-navigation can revive a page whose submit button was frozen.
  window.addEventListener('pageshow', restoreBusyControls);
  document.addEventListener('DOMContentLoaded', sync);
})();
