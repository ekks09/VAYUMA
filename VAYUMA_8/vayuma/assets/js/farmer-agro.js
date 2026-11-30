/* =====================================================================
   VAYUMA — Farmer Agro-Weather & Crop Calendar behaviour (vanilla, ~4 KB)
   ---------------------------------------------------------------------
   • Crop pills and 7-day strip switch instantly (no reload) — all panels
     are server-rendered; this only toggles `hidden` + ARIA state.
   • Checklist completion persists via fetch POST (CSRF) to
     api/calendar_task.php, then updates every copy of the task, the day's
     progress bar, the status dots and shows a toast.
   • When the server rendered from cache only, the module refreshes itself
     once from api/farm_agro.php (server budget 3 s; client abort 4.5 s) and
     keeps the current crop/day selection. On failure the cached / seasonal
     view simply stays.
   Event delegation on document → survives the in-place fragment swap.
   ===================================================================== */
(function () {
  'use strict';
  var doc = document;

  function root() { return doc.querySelector('[data-agro]'); }
  function toast(msg, tone) {
    if (window.VayumaUI && typeof window.VayumaUI.toast === 'function') window.VayumaUI.toast(msg, tone);
  }
  function rememberSelection(mod) {
    try {
      var url = new URL(window.location.href);
      url.searchParams.set('crop', mod.getAttribute('data-crop') || '');
      url.searchParams.set('day', mod.getAttribute('data-day') || '');
      window.history.replaceState(window.history.state, '', url.toString());
    } catch (e) { /* history unavailable — selection still works */ }
  }

  function selectTab(tab, tabs) {
    tabs.forEach(function (t) {
      var on = t === tab;
      t.setAttribute('aria-selected', on ? 'true' : 'false');
      t.tabIndex = on ? 0 : -1;
    });
  }

  function showCrop(mod, cropId) {
    var tabs = Array.prototype.slice.call(mod.querySelectorAll('.vy-crop-pill'));
    var tab = mod.querySelector('.vy-crop-pill[data-crop-id="' + cropId + '"]');
    if (!tab) return;
    selectTab(tab, tabs);
    mod.querySelectorAll('[data-crop-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-crop-panel') !== String(cropId); });
    mod.setAttribute('data-crop', String(cropId));
    showDay(mod, mod.getAttribute('data-day'));
  }

  function showDay(mod, day) {
    var panel = mod.querySelector('[data-crop-panel="' + mod.getAttribute('data-crop') + '"]');
    if (!panel) return;
    var tabs = Array.prototype.slice.call(panel.querySelectorAll('.vy-day'));
    var tab = panel.querySelector('.vy-day[data-day="' + day + '"]') || tabs[0];
    if (!tab) return;
    day = tab.getAttribute('data-day');
    selectTab(tab, tabs);
    panel.querySelectorAll('[data-day-panel]').forEach(function (p) {
      var on = p.getAttribute('data-day-panel') === day;
      if (on && p.hidden) { p.classList.remove('vy-swap-in'); void p.offsetWidth; p.classList.add('vy-swap-in'); }
      p.hidden = !on;
    });
    mod.setAttribute('data-day', day);
    if (tab.scrollIntoView && tab.parentElement && tab.parentElement.scrollWidth > tab.parentElement.clientWidth) {
      tab.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'smooth' });
    }
  }

  /* Recompute progress + dots for every panel containing the task. */
  function refreshCounts(mod) {
    mod.querySelectorAll('[data-day-panel]').forEach(function (dp) {
      var items = dp.querySelectorAll('.vy-task');
      if (!items.length) return;
      var done = dp.querySelectorAll('.vy-task.is-done').length;
      var bar = dp.querySelector('.vy-agro-progress__bar');
      var txt = dp.querySelector('[data-progress-text]');
      if (bar) {
        bar.setAttribute('aria-valuenow', String(done));
        var fill = bar.firstElementChild;
        if (fill) fill.style.width = Math.round(done / items.length * 100) + '%';
      }
      if (txt) txt.textContent = (txt.getAttribute('data-tpl') || '111 / 222').replace('111', String(done)).replace('222', String(items.length));
      var cropPanel = dp.closest('[data-crop-panel]');
      var pill = cropPanel && cropPanel.querySelector('.vy-day[data-day="' + dp.getAttribute('data-day-panel') + '"] .vy-day__dots');
      if (!pill) return;
      var pending = 0, urgent = 0;
      items.forEach(function (li) {
        if (li.classList.contains('is-done')) return;
        if (li.getAttribute('data-urgent') === '1') urgent++; else pending++;
      });
      pill.innerHTML = (done ? '<i class="is-done"></i>' : '') + (pending ? '<i class="is-pending"></i>' : '') + (urgent ? '<i class="is-urgent"></i>' : '');
    });
  }

  function setTaskState(mod, id, done) {
    mod.querySelectorAll('.vy-task[data-task-id="' + id + '"]').forEach(function (li) {
      li.classList.toggle('is-done', done);
      var box = li.querySelector('[data-task-check]');
      if (box) box.checked = done;
    });
  }

  function persist(mod, input) {
    var id = input.value;
    var done = input.checked;
    var items = mod.querySelectorAll('.vy-task[data-task-id="' + id + '"]');
    items.forEach(function (li) { li.classList.add('is-saving'); var b = li.querySelector('[data-task-check]'); if (b) b.disabled = true; });
    setTaskState(mod, id, done);
    refreshCounts(mod);
    if (done && navigator.vibrate) { try { navigator.vibrate(12); } catch (e) {} }

    var body = new FormData();
    body.append('csrf_token', mod.getAttribute('data-csrf') || '');
    body.append('activity_id', id);
    body.append('action', done ? 'complete' : 'reopen');
    var ctrl = window.AbortController ? new AbortController() : null;
    var timer = ctrl ? setTimeout(function () { ctrl.abort(); }, 10000) : null;

    fetch('api/calendar_task.php', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' }, signal: ctrl ? ctrl.signal : undefined })
      .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }, function () { return { ok: false, j: null }; }); })
      .then(function (res) {
        if (!res.ok || !res.j || !res.j.ok) throw new Error(res.j && res.j.error ? res.j.error : 'save failed');
        items.forEach(function (li) {
          li.classList.remove('is-saving');
          var b = li.querySelector('[data-task-check]');
          if (b) b.disabled = !!(res.j.done && res.j.reopenable === false);
          var sr = li.querySelector('.vy-check .vy-sr');
          if (sr && res.j.label) sr.textContent = res.j.label;
        });
        toast(done ? mod.getAttribute('data-msg-done') : mod.getAttribute('data-msg-undo'), done ? 'ok' : 'warn');
      })
      .catch(function (err) {
        setTaskState(mod, id, !done);
        items.forEach(function (li) { li.classList.remove('is-saving'); var b = li.querySelector('[data-task-check]'); if (b) b.disabled = false; });
        refreshCounts(mod);
        var msg = err && err.message && err.message !== 'save failed' && err.name !== 'AbortError' && err.name !== 'TypeError' ? err.message : mod.getAttribute('data-msg-fail');
        toast(msg, 'error');
      })
      .then(function () { if (timer) clearTimeout(timer); });
  }

  /* -------- delegated events -------- */
  doc.addEventListener('click', function (e) {
    var mod = e.target.closest && e.target.closest('[data-agro]');
    if (!mod) return;
    var crop = e.target.closest('.vy-crop-pill');
    if (crop) { showCrop(mod, crop.getAttribute('data-crop-id')); rememberSelection(mod); return; }
    var day = e.target.closest('.vy-day');
    if (day) { showDay(mod, day.getAttribute('data-day')); rememberSelection(mod); }
  });

  doc.addEventListener('change', function (e) {
    var input = e.target;
    if (!input || !input.matches || !input.matches('[data-task-check]')) return;
    var mod = input.closest('[data-agro]');
    if (mod) persist(mod, input);
  });

  /* Arrow keys inside the two tablists (WAI-ARIA tabs pattern). */
  doc.addEventListener('keydown', function (e) {
    if (['ArrowLeft', 'ArrowRight', 'Home', 'End'].indexOf(e.key) === -1) return;
    var tab = e.target.closest && e.target.closest('[data-agro] [role="tab"]');
    if (!tab) return;
    var list = Array.prototype.slice.call(tab.parentElement.querySelectorAll('[role="tab"]'));
    var i = list.indexOf(tab);
    var next = e.key === 'Home' ? 0 : e.key === 'End' ? list.length - 1 : (i + (e.key === 'ArrowRight' ? 1 : -1) + list.length) % list.length;
    e.preventDefault();
    list[next].focus();
    list[next].click();
  });

  /* -------- one async refresh when the page rendered from cache -------- */
  function refresh() {
    var mod = root();
    if (!mod || mod.getAttribute('data-refresh') !== '1' || !window.fetch) return;
    mod.setAttribute('data-loading', '1');
    var ctrl = window.AbortController ? new AbortController() : null;
    var timer = ctrl ? setTimeout(function () { ctrl.abort(); }, 4500) : null;
    var url = 'api/farm_agro.php?farm_id=' + encodeURIComponent(mod.getAttribute('data-farm')) +
      '&crop=' + encodeURIComponent(mod.getAttribute('data-crop') || '') + '&day=' + encodeURIComponent(mod.getAttribute('data-day') || '');
    fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'text/html' }, signal: ctrl ? ctrl.signal : undefined })
      .then(function (r) { return r.ok ? r.text() : ''; })
      .then(function (html) {
        var current = root();
        if (!current) return;
        current.removeAttribute('data-loading');
        if (!html || html.indexOf('data-agro') === -1) return;
        // Never yank content from under an interaction in progress.
        if (current.contains(doc.activeElement) || current.querySelector('.vy-task.is-saving')) return;
        var tpl = doc.createElement('template');
        tpl.innerHTML = html.trim();
        var fresh = tpl.content.firstElementChild;
        if (!fresh) return;
        fresh.querySelectorAll('[data-reveal]').forEach(function (n) { n.classList.add('is-revealed', 'is-shown'); });
        current.replaceWith(fresh);
        showCrop(fresh, current.getAttribute('data-crop'));
        showDay(fresh, current.getAttribute('data-day'));
      })
      .catch(function () { var c = root(); if (c) c.removeAttribute('data-loading'); })
      .then(function () { if (timer) clearTimeout(timer); });
  }

  if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', refresh); else refresh();
})();
