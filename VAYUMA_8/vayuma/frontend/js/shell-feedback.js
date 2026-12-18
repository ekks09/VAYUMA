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

  /* --- safe, shared user-facing failure language ------------------------- */
  function failureText(code, status) {
    var sw = isSwahili();
    var n = Number(status) || 0;
    var key = String(code || '').toLowerCase();
    if (n === 401 || n === 403 || /auth|session|csrf|forbidden/.test(key)) {
      return sw ? 'Tafadhali ingia tena ili kuendelea.' : 'Please sign in again to continue.';
    }
    if (n === 400 || n === 422 || /validation|invalid/.test(key)) {
      return sw ? 'Tafadhali kagua taarifa na ujaribu tena.' : 'Please check the information and try again.';
    }
    if (n === 404 || /not_found|missing/.test(key)) {
      return sw ? 'Taarifa hii haipatikani tena.' : 'This information is no longer available.';
    }
    if (n === 0 || /offline|network|timeout|fetch/.test(key)) {
      return sw ? 'Muunganisho umekatika. Taarifa zako bado zipo.' : 'Connection interrupted. Your information is still here.';
    }
    return sw ? 'Hatukuweza kukamilisha ombi hili. Jaribu tena.' : 'We couldn’t complete that just now. Please try again.';
  }

  window.VayumaFeedback = window.VayumaFeedback || {};
  window.VayumaFeedback.failureText = failureText;
  window.VayumaFeedback.responseText = function (response, code) {
    return failureText(code || (response && response.error && response.error.code), response && response.status);
  };
  window.VayumaFeedback.setStatus = function (element, message, state) {
    if (!element) return;
    element.textContent = String(message || '');
    element.setAttribute('role', state === 'error' ? 'alert' : 'status');
    element.setAttribute('aria-live', state === 'error' ? 'assertive' : 'polite');
    element.dataset.state = state || 'saved';
  };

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
    } else {
      document.querySelectorAll('[data-va-connectivity-note]').forEach(function (note) {
        note.textContent = isSwahili()
          ? 'Mtandao umerudi. Taarifa zako bado zipo hapa; hifadhi tena ili kuthibitisha.'
          : 'You’re connected again. Your details are still here; submit to save them.';
      });
      if (banner && !banner.hidden && banner.classList.contains('va-net-banner--offline')) {
        show(isSwahili() ? 'Mtandao umerudi.' : 'Back online.', 'online', 2500);
      }
    }
  }

  window.addEventListener('offline', sync);
  window.addEventListener('online', sync);

  /* --- keep ordinary POST forms intact when there is no connection ------- */
  // Do not snapshot private profile/farm details into browser storage. Keep
  // the entered values in the live form and ask the farmer to submit again.
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form || !form.tagName || form.tagName !== 'FORM' || form.hasAttribute('data-async') || form.hasAttribute('data-offline-queue')) return;
    if (String(form.method || 'GET').toUpperCase() !== 'POST' || navigator.onLine !== false) return;
    e.preventDefault();
    var note = form.querySelector('[data-va-connectivity-note]');
    if (!note) {
      note = document.createElement('p');
      note.setAttribute('data-va-connectivity-note', '');
      note.setAttribute('role', 'status');
      note.setAttribute('aria-live', 'polite');
      note.style.cssText = 'margin:8px 0;color:#B54708;font-size:13px;font-weight:600;';
      var submit = form.querySelector('button[type="submit"],input[type="submit"]');
      if (submit && submit.parentNode) submit.parentNode.appendChild(note); else form.appendChild(note);
    }
    note.textContent = isSwahili()
      ? 'Huna mtandao. Taarifa ulizoandika bado zipo kwenye ukurasa huu; hifadhi tena mtandao utakaporudi.'
      : 'You’re offline. Your details are still on this page; submit again when your connection returns.';
  }, true);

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
