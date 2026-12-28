/* VAYUMA — Today's checklist (farmer dashboard).
 * Tick / untick, add own tasks, remove, and AI refresh through
 * api/daily_plan.php. Optimistic ticks, server HTML swapped in place.
 * No dependencies; transform/opacity-only animation (see daily-plan.css). */
(function () {
  'use strict';
  var doc = document;

  function root() { return doc.querySelector('[data-plan]'); }

  function status(mod, text) {
    var el = mod && mod.querySelector('[data-plan-status]');
    if (!el) return;
    el.textContent = text || '';
    // D24: updates fade after 3s instead of sitting on screen permanently.
    clearTimeout(el._vyFade);
    if (text) el._vyFade = setTimeout(function () { el.textContent = ''; }, 3000);
  }

  // D23: snackbar with Undo (5s). Bottom sits above the dock (spec §10).
  function undoSnack(text, actionLabel, onUndo, onCommit) {
    var old = document.querySelector('.snackbar');
    if (old && old.parentNode) old.parentNode.removeChild(old);
    var bar = document.createElement('div');
    bar.className = 'snackbar';
    bar.setAttribute('role', 'status');
    var span = document.createElement('span');
    span.textContent = text;
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'btn btn--tonal';
    btn.style.minHeight = '36px';
    btn.textContent = actionLabel;
    var done = false;
    btn.addEventListener('click', function () {
      if (done) return;
      done = true;
      clearTimeout(timer);
      if (bar.parentNode) bar.parentNode.removeChild(bar);
      onUndo();
    });
    var timer = setTimeout(function () {
      if (done) return;
      done = true;
      if (bar.parentNode) bar.parentNode.removeChild(bar);
      onCommit();
    }, 5000);
    bar.appendChild(span);
    bar.appendChild(btn);
    document.body.appendChild(bar);
  }

  function post(mod, data) {
    var body = new FormData();
    body.append('csrf_token', mod.getAttribute('data-csrf') || '');
    Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
    var ctrl = 'AbortController' in window ? new AbortController() : null;
    var timer = ctrl ? setTimeout(function () { ctrl.abort(); }, data.action === 'ai_refresh' ? 45000 : 12000) : null;
    return fetch('api/daily_plan.php', {
      method: 'POST', body: body, credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }, signal: ctrl ? ctrl.signal : undefined
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false }; }).then(function (j) {
        if (timer) clearTimeout(timer);
        j.httpOk = r.ok;
        return j;
      });
    }, function (err) { if (timer) clearTimeout(timer); throw err; });
  }

  // Collapsed checklist: badge + 1-line title + expand. The member's choice
  // persists per farm for the session, across server HTML swaps.
  function storeKey(mod) { return 'vy-plan-open-' + (mod.getAttribute('data-farm') || '0'); }
  function setExpanded(mod, open) {
    var btn = mod.querySelector('[data-plan-expand]');
    var body = mod.querySelector('[data-plan-body]');
    if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (body) { if (open) body.removeAttribute('hidden'); else body.setAttribute('hidden', ''); }
    try { sessionStorage.setItem(storeKey(mod), open ? '1' : '0'); } catch (e) { /* private mode */ }
  }
  function applyPersisted(mod) {
    var open = mod.getAttribute('data-plan-default-expanded') === '1';
    try {
      var saved = sessionStorage.getItem(storeKey(mod));
      if (saved !== null) open = saved === '1';
    } catch (e) { /* private mode */ }
    setExpanded(mod, open);
    return mod;
  }

  function swap(mod, html, message) {
    if (!html) return mod;
    var tpl = doc.createElement('template');
    tpl.innerHTML = html.trim();
    var fresh = tpl.content.firstElementChild;
    if (!fresh) return mod;
    mod.replaceWith(fresh);
    if (message) status(fresh, message);
    return applyPersisted(fresh);
  }

  function progress(mod) {
    var items = mod.querySelectorAll('.vy-plan__item');
    var done = mod.querySelectorAll('.vy-plan__item.is-done').length;
    var bar = mod.querySelector('.vy-plan__bar span');
    var count = mod.querySelector('[data-plan-count]');
    if (bar) bar.style.transform = 'scaleX(' + (items.length ? done / items.length : 0) + ')';
    if (count) {
      count.textContent = items.length && done === items.length
        ? (mod.getAttribute('data-msg-done-all') || '')
        : (mod.getAttribute('data-msg-progress') || '%d / %d').replace('%d', String(done)).replace('%d', String(items.length));
    }
  }

  function queueToggle(mod, li, done) {
    // Offline path: keep the optimistic tick, persist the mutation in the
    // IndexedDB sync queue, and tell the farmer it will sync.
    // Needs a signed-in account on the page; otherwise the caller shows its failure path.
    if (!window.VayumaQueue || !VayumaQueue.canQueue()) return false;
    li.classList.remove('is-saving');
    VayumaQueue.enqueue('api/daily_plan.php', {
      csrf_token: mod.getAttribute('data-csrf') || '',
      action: 'toggle',
      item_id: li.getAttribute('data-item'),
      done: done ? '1' : '0'
    }).then(function (key) {
      if (!key) status(mod, mod.getAttribute('data-msg-fail') || '');
    });
    status(mod, mod.getAttribute('data-msg-queued') || VayumaQueue.queuedText());
    return true;
  }

  function toggle(mod, li) {
    var btn = li.querySelector('[data-plan-toggle]');
    var done = !li.classList.contains('is-done');
    li.classList.toggle('is-done', done);
    li.classList.add('is-saving');
    if (btn) { btn.setAttribute('aria-pressed', done ? 'true' : 'false'); btn.disabled = true; }
    progress(mod);
    if (!navigator.onLine && queueToggle(mod, li, done)) return;
    post(mod, { action: 'toggle', item_id: li.getAttribute('data-item'), done: done ? '1' : '0' })
      .then(function (j) {
        if (j.ok) { swap(mod, j.html); return; }
        li.classList.toggle('is-done', !done);
        li.classList.remove('is-saving');
        if (btn) { btn.setAttribute('aria-pressed', !done ? 'true' : 'false'); btn.disabled = false; }
        progress(mod);
        status(mod, j.error || mod.getAttribute('data-msg-fail'));
      })
      .catch(function () {
        if (queueToggle(mod, li, done)) return;
        li.classList.toggle('is-done', !done);
        li.classList.remove('is-saving');
        if (btn) { btn.setAttribute('aria-pressed', !done ? 'true' : 'false'); btn.disabled = false; }
        progress(mod);
        status(mod, mod.getAttribute('data-msg-fail'));
      });
  }

  function remove(mod, li) {
    var itemId = li.getAttribute('data-item');
    var committed = false;
    li.classList.add('is-leaving');
    var commit = function () {
      if (committed) return;
      committed = true;
      post(mod, { action: 'remove', item_id: itemId })
        .then(function (j) {
          if (j.ok) { swap(mod, j.html); return; }
          li.classList.remove('is-leaving');
          status(mod, j.error || mod.getAttribute('data-msg-fail'));
        })
        .catch(function () { li.classList.remove('is-leaving'); status(mod, mod.getAttribute('data-msg-fail')); });
    };
    undoSnack(
      mod.getAttribute('data-msg-deleted') || 'Task deleted',
      mod.getAttribute('data-msg-undo') || 'Undo',
      function () { if (!committed) li.classList.remove('is-leaving'); },
      commit
    );
  }

  function refresh(mod, auto) {
    var btn = mod.querySelector('[data-plan-refresh]');
    if (btn) { btn.disabled = true; btn.classList.add('is-busy'); }
    mod.setAttribute('aria-busy', 'true');
    status(mod, mod.getAttribute('data-msg-refreshing'));
    post(mod, { action: 'ai_refresh', farm_id: mod.getAttribute('data-farm') })
      .then(function (j) {
        var fresh = swap(mod, j.html, (auto && !j.ok) ? '' : (j.message || j.error || ''));
        if (fresh === mod) {
          mod.removeAttribute('aria-busy');
          if (btn) { btn.disabled = false; btn.classList.remove('is-busy'); }
          status(mod, auto ? '' : (j.error || mod.getAttribute('data-msg-fail')));
        }
      })
      .catch(function () {
        mod.removeAttribute('aria-busy');
        if (btn) { btn.disabled = false; btn.classList.remove('is-busy'); }
        status(mod, auto ? '' : mod.getAttribute('data-msg-fail'));
      });
  }

  doc.addEventListener('click', function (e) {
    var mod = e.target.closest && e.target.closest('[data-plan]');
    if (!mod) return;
    if (e.target.closest('[data-plan-expand]')) {
      var exp = mod.querySelector('[data-plan-expand]');
      setExpanded(mod, exp ? exp.getAttribute('aria-expanded') !== 'true' : true);
      return;
    }
    var li = e.target.closest('.vy-plan__item');
    if (e.target.closest('[data-plan-toggle]') && li && !li.classList.contains('is-saving')) { toggle(mod, li); return; }
    if (e.target.closest('[data-plan-remove]') && li) { remove(mod, li); return; }
    if (e.target.closest('[data-plan-row]')) {
      var head = e.target.closest('[data-plan-row]');
      var box = doc.getElementById(head.getAttribute('aria-controls') || '');
      var willOpen = head.getAttribute('aria-expanded') !== 'true';
      head.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
      if (box) { if (willOpen) box.removeAttribute('hidden'); else box.setAttribute('hidden', ''); }
      return;
    }
    if (e.target.closest('[data-plan-refresh]')) refresh(mod, false);
  });

  doc.addEventListener('submit', function (e) {
    var form = e.target.closest && e.target.closest('[data-plan-add]');
    if (!form) return;
    e.preventDefault();
    var mod = form.closest('[data-plan]');
    var input = form.querySelector('input[name="title"]');
    var title = input ? input.value.trim() : '';
    if (!mod || title.length < 2) { if (input) input.focus(); return; }
    var submit = form.querySelector('button[type="submit"]');
    if (submit) submit.disabled = true;
    post(mod, { action: 'add', farm_id: mod.getAttribute('data-farm'), title: title })
      .then(function (j) {
        if (j.ok) {
          var fresh = swap(mod, j.html);
          var next = fresh.querySelector('[data-plan-add] input');
          if (next) next.focus();
          return;
        }
        if (submit) submit.disabled = false;
        status(mod, j.error || mod.getAttribute('data-msg-fail'));
      })
      .catch(function () { if (submit) submit.disabled = false; status(mod, mod.getAttribute('data-msg-fail')); });
  });

  // First visit of the day: let VAYUMA TRIX AI add grounded suggestions in the
  // background once the page is idle (never blocks the first paint).
  function boot() {
    var mod = root();
    if (!mod) return;
    applyPersisted(mod);
    if (mod.getAttribute('data-ai-auto') !== '1' || !navigator.onLine) return;
    var run = function () { var m = root(); if (m && m.getAttribute('data-ai-auto') === '1') refresh(m, true); };
    if ('requestIdleCallback' in window) window.requestIdleCallback(run, { timeout: 4000 });
    else setTimeout(run, 1500);
  }
  if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', boot); else boot();
})();
