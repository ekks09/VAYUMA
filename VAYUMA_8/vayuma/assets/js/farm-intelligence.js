/* VAYUMA — Proactive farm intelligence (farmer dashboard).
 * Farm To-Dos (tick / snooze / detail level) and Check-out strip
 * (dismiss / click-through) through api/farm_intelligence.php.
 * Server HTML is swapped in place, like the daily checklist.
 * No dependencies. */
(function () {
  'use strict';
  var doc = document;

  function statusFor(scope, text) {
    var el = scope && scope.querySelector('[data-intel-status]');
    if (el) el.textContent = text || '';
  }

  function post(scope, data) {
    var body = new FormData();
    body.append('csrf_token', (scope && scope.getAttribute('data-csrf')) || '');
    Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
    var ctrl = 'AbortController' in window ? new AbortController() : null;
    var timer = ctrl ? setTimeout(function () { ctrl.abort(); }, 12000) : null;
    return fetch('api/farm_intelligence.php', {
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

  function swapNode(node, html, message) {
    if (node == null) return null;
    if (!html) { node.remove(); return null; }
    var tpl = doc.createElement('template');
    tpl.innerHTML = html.trim();
    var fresh = tpl.content.firstElementChild;
    if (!fresh) return node;
    node.replaceWith(fresh);
    if (message) statusFor(fresh, message);
    return fresh;
  }

  function applyFragments(res, message) {
    if (!res || res.ok !== true) return false;
    if (!('todos_html' in res) && !('strip_html' in res)) return true;
    if ('todos_html' in res) swapNode(doc.querySelector('[data-intel]'), res.todos_html, message);
    if ('strip_html' in res) swapNode(doc.querySelector('[data-intel-strip]'), res.strip_html, null);
    return true;
  }

  function busy(btn, on) {
    if (!btn) return;
    if (on) { btn.setAttribute('disabled', 'disabled'); btn.setAttribute('aria-busy', 'true'); }
    else { btn.removeAttribute('disabled'); btn.removeAttribute('aria-busy'); }
  }

  function fail(scope, err) {
    var msg = (scope && scope.getAttribute('data-msg-saved')) || '';
    statusFor(scope, err && err.name === 'AbortError' ? '' : msg);
  }

  function queueTodo(scope, todoId, nextStatus) {
    // Offline path: persist the status change in the IndexedDB sync queue.
    if (!window.VayumaQueue || !scope || !VayumaQueue.canQueue()) return false;
    VayumaQueue.enqueue('api/farm_intelligence.php', {
      csrf_token: scope.getAttribute('data-csrf') || '',
      action: 'todo_status',
      todo_id: todoId,
      status: nextStatus
    }).then(function (key) {
      if (!key) statusFor(scope, scope.getAttribute('data-msg-fail') || '');
    });
    statusFor(scope, scope.getAttribute('data-msg-queued') || VayumaQueue.queuedText());
    return true;
  }

  doc.addEventListener('click', function (ev) {
    var nudgeLink = ev.target.closest('[data-nudge-click]');
    if (nudgeLink) {
      // Click-through is recorded; navigation proceeds normally.
      var scope = nudgeLink.closest('[data-intel],[data-intel-strip]') || doc.querySelector('[data-intel-strip],[data-intel]');
      var body = new FormData();
      body.append('csrf_token', (scope && scope.getAttribute('data-csrf')) || '');
      body.append('action', 'nudge_click');
      body.append('nudge_id', nudgeLink.getAttribute('data-nudge-click') || '0');
      try {
        fetch('api/farm_intelligence.php', {
          method: 'POST', body: body, credentials: 'same-origin',
          headers: { 'Accept': 'application/json' }, keepalive: true
        }).catch(function () {});
      } catch (e) { /* navigation still proceeds */ }
      return;
    }

    var disBtn = ev.target.closest('[data-nudge-dismiss]');
    if (disBtn) {
      var strip = disBtn.closest('[data-intel-strip]');
      if (!strip || disBtn.disabled) return;
      busy(disBtn, true);
      post(strip, { action: 'nudge_dismiss', nudge_id: disBtn.getAttribute('data-nudge-dismiss') || '0' }).then(function (j) {
        if (!applyFragments(j, null)) busy(disBtn, false);
      }, function () { busy(disBtn, false); });
      return;
    }

    var toggle = ev.target.closest('[data-intel-toggle]');
    if (toggle) {
      var card = toggle.closest('[data-intel]');
      var li = toggle.closest('[data-todo]');
      if (!card || !li || toggle.disabled) return;
      ev.preventDefault();
      busy(toggle, true);
      var next = li.classList.contains('is-done') ? 'pending' : 'completed';
      var todoId = li.getAttribute('data-todo') || '0';
      if (!navigator.onLine && queueTodo(card, todoId, next)) { busy(toggle, false); li.classList.toggle('is-done', next === 'completed'); return; }
      post(card, { action: 'todo_status', todo_id: todoId, status: next }).then(function (j) {
        if (applyFragments(j, j.message || card.getAttribute('data-msg-saved'))) return;
        busy(toggle, false);
        fail(card, null);
      }, function (err) {
        busy(toggle, false);
        if (!queueTodo(card, todoId, next)) fail(card, err);
        else li.classList.toggle('is-done', next === 'completed');
      });
      return;
    }

    var snooze = ev.target.closest('[data-intel-snooze]');
    if (snooze) {
      var card2 = snooze.closest('[data-intel]');
      var li2 = snooze.closest('[data-todo]');
      if (!card2 || !li2 || snooze.disabled) return;
      ev.preventDefault();
      busy(snooze, true);
      var snoozeId = li2.getAttribute('data-todo') || '0';
      if (!navigator.onLine && queueTodo(card2, snoozeId, 'snoozed')) { busy(snooze, false); return; }
      post(card2, { action: 'todo_status', todo_id: snoozeId, status: 'snoozed' }).then(function (j) {
        if (applyFragments(j, j.message || card2.getAttribute('data-msg-saved'))) return;
        busy(snooze, false);
        fail(card2, null);
      }, function (err) { busy(snooze, false); if (!queueTodo(card2, snoozeId, 'snoozed')) fail(card2, err); });
      return;
    }

    var exp = ev.target.closest('[data-intel-exp]');
    if (exp) {
      var card3 = exp.closest('[data-intel]');
      if (!card3 || exp.disabled || exp.classList.contains('is-active')) return;
      ev.preventDefault();
      busy(exp, true);
      var farm = card3.getAttribute('data-farm') || '0';
      post(card3, { action: 'set_experience', farm_id: farm, level: exp.getAttribute('data-intel-exp') || '' }).then(function (j) {
        if (applyFragments(j, j.message || card3.getAttribute('data-msg-saved'))) return;
        busy(exp, false);
        fail(card3, null);
      }, function (err) { busy(exp, false); fail(card3, err); });
      return;
    }
  });
})();
