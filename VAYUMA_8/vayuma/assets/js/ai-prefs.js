/* VAYUMA — AI preferences + Free Weather / AI Suggestions cards.
 * - Dashboard/prefs cards [data-aic]: after-paint refresh (live weather and
 *   backend trigger check), "Generate now", "Check alerts", acknowledge /
 *   dismiss alerts. Server HTML is swapped in place.
 * - Preferences form [data-aip-form]: client validation mirroring the server
 *   (rain 0–100, wind 1–120, −5…50 °C, cold < heat), AJAX save, and
 *   "Run preference check & generate AI suggestion now".
 * Never touches browser geolocation. No dependencies; transform/opacity-only
 * motion (see ai-prefs.css). Works without JS through plain form posts. */
(function () {
  'use strict';
  var doc = document;
  var busy = false;

  function root() { return doc.querySelector('[data-aic]'); }

  function csrfToken() {
    var r = root();
    var t = r && r.getAttribute('data-csrf');
    if (t) return t;
    var input = doc.querySelector('#vy-aip-form input[name="csrf_token"]');
    return input ? input.value : '';
  }

  function surface() { return doc.getElementById('vy-aip-form') ? 'prefs' : 'dashboard'; }

  function post(url, data, timeoutMs) {
    var body = data instanceof FormData ? data : new FormData();
    if (!(data instanceof FormData)) {
      Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
    }
    if (!body.has('csrf_token')) body.append('csrf_token', csrfToken());
    if (!body.has('surface')) body.append('surface', surface());
    var ctrl = 'AbortController' in window ? new AbortController() : null;
    var timer = ctrl ? setTimeout(function () { ctrl.abort(); }, timeoutMs || 15000) : null;
    return fetch(url, {
      method: 'POST', body: body, credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }, signal: ctrl ? ctrl.signal : undefined
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false }; }).then(function (j) {
        if (timer) clearTimeout(timer);
        j.httpStatus = r.status;
        return j;
      });
    }, function (err) { if (timer) clearTimeout(timer); throw err; });
  }

  function status(text, isError) {
    var r = root();
    var el = r && r.querySelector('[data-aic-status]');
    if (!el) return;
    el.textContent = text || '';
    el.classList.toggle('is-error', !!isError);
  }

  function failText(j) {
    var r = root();
    if (j && j.httpStatus === 403 && r) return r.getAttribute('data-expired') || j.error || '';
    if (j && j.error) return j.error;
    return r ? (r.getAttribute('data-offline') || '') : '';
  }

  function swap(html, focusSuggestion) {
    var r = root();
    if (!html || !r) return r;
    var tpl = doc.createElement('template');
    tpl.innerHTML = String(html).trim();
    var fresh = tpl.content.firstElementChild;
    if (!fresh) return r;
    r.replaceWith(fresh);
    if (focusSuggestion) {
      var target = fresh.querySelector('#ai-suggestion');
      if (target) {
        target.focus({ preventScroll: true });
        target.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
      }
    }
    return fresh;
  }

  function setBusy(btn, on) {
    var r = root();
    if (r) r.setAttribute('aria-busy', on ? 'true' : 'false');
    if (!btn) return;
    btn.disabled = !!on;
    btn.setAttribute('aria-busy', on ? 'true' : 'false');
  }

  function cardAction(btn, url, focus) {
    if (busy) return;
    busy = true;
    setBusy(btn, true);
    status(btn.getAttribute('data-busy') || '');
    post(url, {}, 30000).then(function (j) {
      busy = false;
      if (!j.ok) { setBusy(btn, false); status(failText(j), true); return; }
      swap(j.html, focus);
      status(j.message || '');
    }).catch(function () {
      busy = false;
      setBusy(btn, false);
      status(failText(null), true);
    });
  }

  function triggerAction(btn) {
    var id = btn.getAttribute('data-trigger-id');
    var action = btn.getAttribute('data-aic-trigger');
    var row = btn.closest('[data-trigger-row]');
    if (row) row.classList.add('is-leaving');
    post('api/ai_notifications_feed.php', { action: action, trigger_id: id }, 12000).then(function (j) {
      if (!j.ok) { if (row) row.classList.remove('is-leaving'); status(failText(j), true); return; }
      setTimeout(function () { swap(j.html, false); }, 180);
    }).catch(function () {
      if (row) row.classList.remove('is-leaving');
      status(failText(null), true);
    });
  }

  doc.addEventListener('click', function (e) {
    var btn = e.target.closest ? e.target.closest('[data-aic-action],[data-aic-trigger]') : null;
    if (!btn || !root() || !root().contains(btn)) return;
    e.preventDefault();
    if (btn.hasAttribute('data-aic-trigger')) { triggerAction(btn); return; }
    var act = btn.getAttribute('data-aic-action');
    if (act === 'generate') cardAction(btn, 'api/ai_suggestions_generate.php', true);
    else if (act === 'check') cardAction(btn, 'api/ai_triggers_evaluate.php', false);
  });

  /* After-paint refresh: the page rendered from cache; fetch live weather and
     run the backend trigger check without ever blocking first paint. */
  function refreshAfterPaint() {
    var r = root();
    if (!r || r.getAttribute('data-refresh') !== '1' || !navigator.onLine) return;
    var run = function () {
      post('api/ai_notifications_feed.php', { action: 'refresh' }, 9000).then(function (j) {
        if (j.ok && j.html) {
          swap(j.html, false);
          if (j.message) status(j.message);
        }
      }).catch(function () { /* keep the cached card; nothing to show */ });
    };
    if ('requestIdleCallback' in window) requestIdleCallback(run, { timeout: 2500 });
    else setTimeout(run, 800);
  }

  /* --------------------------------------------------------- prefs form */
  var form = doc.getElementById('vy-aip-form');

  function fieldError(name, message) {
    if (!form) return;
    var el = form.querySelector('[data-err-for="' + name + '"]');
    var input = form.querySelector('[name="' + name + '"]');
    if (el) { el.textContent = message || ''; el.hidden = !message; }
    if (input && input.type !== 'checkbox' && input.type !== 'radio') {
      if (message) input.setAttribute('aria-invalid', 'true'); else input.removeAttribute('aria-invalid');
    }
  }

  function clearErrors() {
    if (!form) return;
    Array.prototype.forEach.call(form.querySelectorAll('[data-err-for]'), function (el) {
      fieldError(el.getAttribute('data-err-for'), '');
    });
  }

  function num(name) {
    var input = form.querySelector('[name="' + name + '"]');
    var v = input ? String(input.value).trim() : '';
    return v === '' ? NaN : Number(v);
  }

  function validate() {
    var errors = {};
    var rain = num('rain_alert_threshold_pct');
    var wind = num('wind_spray_limit_kmh');
    var tMax = num('max_temp_alert_c');
    var tMin = num('min_temp_alert_c');
    if (!(rain >= 0 && rain <= 100) || Math.floor(rain) !== rain) errors.rain_alert_threshold_pct = form.getAttribute('data-err-rain');
    if (!(wind >= 1 && wind <= 120)) errors.wind_spray_limit_kmh = form.getAttribute('data-err-wind');
    var maxOk = tMax >= -5 && tMax <= 50;
    var minOk = tMin >= -5 && tMin <= 50;
    if (!maxOk) errors.max_temp_alert_c = form.getAttribute('data-err-range');
    if (!minOk) errors.min_temp_alert_c = form.getAttribute('data-err-range');
    if (maxOk && minOk && tMin >= tMax) errors.min_temp_alert_c = form.getAttribute('data-err-temp');
    return errors;
  }

  function formStatus(text, isError) {
    var el = form && form.querySelector('[data-aip-status]');
    if (!el) return;
    el.textContent = text || '';
    el.classList.toggle('is-error', !!isError);
  }

  if (form && 'fetch' in window && 'FormData' in window) {
    form.addEventListener('submit', function (e) {
      var submitter = e.submitter || form.querySelector('button[type="submit"][value="0"]');
      var runNow = submitter && submitter.value === '1';
      clearErrors();
      var errors = validate();
      var keys = Object.keys(errors);
      if (keys.length) {
        e.preventDefault();
        keys.forEach(function (k) { fieldError(k, errors[k]); });
        formStatus(form.getAttribute('data-err-fix'), true);
        var first = form.querySelector('[name="' + keys[0] + '"]');
        if (first) first.focus();
        return;
      }
      e.preventDefault();
      if (busy) return;
      busy = true;
      var data = new FormData(form);
      data.delete('return');
      data.set('run_now', runNow ? '1' : '0');
      var buttons = form.querySelectorAll('button[type="submit"]');
      Array.prototype.forEach.call(buttons, function (b) { b.disabled = true; });
      formStatus(form.getAttribute(runNow ? 'data-generating' : 'data-saving'));
      post('api/ai_preferences_save.php', data, runNow ? 45000 : 15000).then(function (j) {
        busy = false;
        Array.prototype.forEach.call(buttons, function (b) { b.disabled = false; });
        if (!j.ok) {
          if (j.errors) Object.keys(j.errors).forEach(function (k) { fieldError(k, j.errors[k]); });
          formStatus(j.httpStatus === 403 ? (root() && root().getAttribute('data-expired')) || j.error : (j.error || failText(j)), true);
          return;
        }
        formStatus(j.warning ? j.message + ' ' + j.warning : j.message, !!j.warning);
        if (j.html) swap(j.html, true);
      }).catch(function () {
        busy = false;
        Array.prototype.forEach.call(buttons, function (b) { b.disabled = false; });
        formStatus(failText(null), true);
      });
    });
  }

  if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', refreshAfterPaint);
  else refreshAfterPaint();
})();
