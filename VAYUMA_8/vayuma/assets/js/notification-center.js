/* =============================================================================
   VAYUMA — Friendly notification pop-ups + live header bell.
   Config comes from <script id="vyNcConfig"> (includes/notification_bell.php).

   - New unread notifications slide in (max 3, then a "+N more" card), each
     linking to its destination. AI alerts (red) stay until acted on; other
     pop-ups hide after 10 s, paused while hovered or focused.
   - × hides a pop-up for now (it stays in the bell and the centre);
     "Dismiss" removes it for good. Esc hides the newest pop-up.
   - Each notification pops up once per browser (ids remembered locally).
   - The bell badge/tone refreshes every 2 minutes while the tab is visible.
   No HTML is ever built from server text — textContent only.
   ========================================================================== */
(function () {
  'use strict';

  var cfgEl = document.getElementById('vyNcConfig');
  if (!cfgEl || !window.fetch) return;
  var cfg;
  try { cfg = JSON.parse(cfgEl.textContent || '{}'); } catch (e) { return; }
  var S = cfg.strings || {};
  var MAX_VISIBLE = 3;
  var LIFE_MS = 10000;
  var SAFE_URL = /^[a-z0-9_]+\.php(\?[A-Za-z0-9_=&%.-]*)?(#[A-Za-z0-9_-]+)?$/;
  var reduceMotion = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  var seenKey = 'vy-nc-seen-' + (cfg.key || 'x');
  var memorySeen = [];
  var stack = null;
  var lastTotal = cfg.counts ? (cfg.counts.total | 0) : 0;
  var pollMs = Math.max(30, cfg.poll | 0 || 120) * 1000;
  var pollTimer = null;
  var lastPoll = Date.now();
  var stopped = false;

  /* ------------------------------------------------------ seen store */
  function readSeen() {
    try {
      var v = JSON.parse(window.localStorage.getItem(seenKey) || '[]');
      return Array.isArray(v) ? v : memorySeen;
    } catch (e) { return memorySeen; }
  }
  function markSeen(id) {
    if (!id) return;
    var list = readSeen();
    if (list.indexOf(id) !== -1) return;
    list.push(id);
    if (list.length > 200) list = list.slice(-200);
    memorySeen = list;
    try { window.localStorage.setItem(seenKey, JSON.stringify(list)); } catch (e) { /* private mode: memory only */ }
  }

  /* ------------------------------------------------------------ net */
  function post(action, extra) {
    var body = new FormData();
    body.append('csrf_token', cfg.csrf || '');
    body.append('action', action);
    if (extra) Object.keys(extra).forEach(function (k) { body.append(k, extra[k]); });
    return fetch(cfg.endpoint, { method: 'POST', body: body, credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (res) {
        return res.json().catch(function () { return {}; }).then(function (json) { return { status: res.status, json: json || {} }; });
      });
  }
  function beaconRead(id) {
    var body = new FormData();
    body.append('csrf_token', cfg.csrf || '');
    body.append('action', 'read');
    body.append('id', String(id));
    try {
      if (navigator.sendBeacon && navigator.sendBeacon(cfg.endpoint, body)) return;
    } catch (e) { /* fall through */ }
    try { fetch(cfg.endpoint, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true }); } catch (e) { /* best effort */ }
  }

  /* ----------------------------------------------------------- bell */
  function updateBell(counts, label) {
    if (!counts) return;
    var total = counts.total | 0;
    var tone = /^(red|amber|neutral|none)$/.test(counts.tone) ? counts.tone : 'none';
    var bells = document.querySelectorAll('[data-vy-bell]');
    for (var i = 0; i < bells.length; i++) {
      var bell = bells[i];
      bell.className = bell.className.replace(/\bvy-bell--(red|amber|neutral|none)\b/g, '').replace(/\s+/g, ' ').trim() + ' vy-bell--' + tone;
      if (label) bell.setAttribute('aria-label', label);
      var badge = bell.querySelector('[data-vy-bell-badge]');
      if (badge) {
        badge.textContent = total > 9 ? '9+' : String(total);
        badge.hidden = total < 1;
      }
      if (total > lastTotal && !reduceMotion) ring(bell);
    }
    lastTotal = total;
  }
  function ring(bell) {
    bell.classList.remove('is-ringing');
    void bell.offsetWidth; // restart the animation
    bell.classList.add('is-ringing');
    setTimeout(function () { bell.classList.remove('is-ringing'); }, 1000);
  }

  /* --------------------------------------------------------- pop-ups */
  var ICONS = {
    ai: '<path d="M12 3l1.8 4.6L18 9.4l-4.2 1.8L12 16l-1.8-4.8L6 9.4l4.2-1.8z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z"/>',
    marketplace: '<path d="M3 9l1.5-5h15L21 9"/><path d="M3 9h18v2a3 3 0 0 1-6 0 3 3 0 0 1-6 0 3 3 0 0 1-6 0z"/><path d="M5 13v7h14v-7"/>',
    setup: '<path d="M9 11l3 3 8-8"/><path d="M20 12v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h9"/>',
    farm: '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
    subscription: '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/>',
    general: '<path d="M12 2.8v2.2"/><path d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.8 2.2H4.2z"/><path d="M9.8 21a2.3 2.3 0 0 0 4.4 0"/>'
  };
  function svg(paths, size) {
    var n = size || 18;
    return '<svg viewBox="0 0 24 24" width="' + n + '" height="' + n + '" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' + paths + '</svg>';
  }
  function el(tag, cls, text) {
    var node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text != null) node.textContent = text;
    return node;
  }
  function ensureStack() {
    if (stack && document.body.contains(stack)) return stack;
    stack = el('div', 'vy-nc-stack');
    stack.setAttribute('role', 'region');
    stack.setAttribute('aria-label', S.region || 'New notifications');
    stack.setAttribute('aria-live', 'polite');
    stack.setAttribute('aria-relevant', 'additions');
    document.body.appendChild(stack); // body-level: no header transform can trap it
    return stack;
  }
  function toasts() { return stack ? stack.querySelectorAll('.vy-nc-toast:not(.is-out)') : []; }

  function closeToast(node) {
    if (!node || node.classList.contains('is-out')) return;
    if (node._vyTimer) clearTimeout(node._vyTimer);
    node.classList.remove('is-in');
    node.classList.add('is-out');
    var done = function () { if (node.parentNode) node.parentNode.removeChild(node); };
    node.addEventListener('transitionend', done, { once: true });
    setTimeout(done, reduceMotion ? 200 : 450);
  }

  function armAutoHide(node) {
    var remaining = LIFE_MS;
    var started = 0;
    node.style.setProperty('--vy-nc-life', (LIFE_MS / 1000) + 's');
    var timer = el('span', 'vy-nc-toast__timer');
    timer.setAttribute('aria-hidden', 'true');
    node.appendChild(timer);
    function start() { started = Date.now(); node._vyTimer = setTimeout(function () { closeToast(node); }, remaining); node.classList.remove('is-paused'); }
    function pause() { if (!node._vyTimer) return; clearTimeout(node._vyTimer); node._vyTimer = null; remaining = Math.max(1500, remaining - (Date.now() - started)); node.classList.add('is-paused'); }
    node.addEventListener('mouseenter', pause);
    node.addEventListener('mouseleave', function () { if (!node.contains(document.activeElement)) start(); });
    node.addEventListener('focusin', pause);
    node.addEventListener('focusout', function (e) { if (!node.contains(e.relatedTarget)) start(); });
    start();
  }

  function show(node, delay) {
    ensureStack().appendChild(node);
    setTimeout(function () {
      requestAnimationFrame(function () { node.classList.add('is-in'); });
    }, delay || 0);
  }

  function toast(item, delay) {
    var tone = /^(red|amber|neutral)$/.test(item.tone) ? item.tone : 'neutral';
    var node = el('div', 'vy-nc-toast vy-nc-toast--' + tone);
    node.setAttribute('data-id', String(item.id));
    node.setAttribute('role', 'group');
    node.setAttribute('aria-label', (item.categoryLabel ? item.categoryLabel + ': ' : '') + (item.title || ''));

    var icon = el('span', 'vy-nc-toast__icon');
    icon.innerHTML = svg(ICONS[item.category] || ICONS.general); // static markup only
    node.appendChild(icon);

    var main = el('div', 'vy-nc-toast__main');
    var meta = el('p', 'vy-nc-toast__meta');
    meta.appendChild(el('span', 'vy-nc-toast__cat', item.categoryLabel || ''));
    if (item.ago) {
      meta.appendChild(document.createTextNode(' · '));
      meta.appendChild(el('time', null, item.ago));
    }
    main.appendChild(meta);
    main.appendChild(el('p', 'vy-nc-toast__title', item.title || ''));
    if (item.body) main.appendChild(el('p', 'vy-nc-toast__body', item.body));

    var actions = el('div', 'vy-nc-toast__actions');
    var url = SAFE_URL.test(item.url || '') ? item.url : cfg.centre;
    var open = el('a', 'vy-nc-toast__open', item.action || 'Open');
    open.href = url;
    open.insertAdjacentHTML('beforeend', svg('<path d="M5 12h14M13 6l6 6-6 6"/>', 14));
    open.addEventListener('click', function () { beaconRead(item.id); });
    actions.appendChild(open);

    var dismiss = el('button', 'vy-nc-toast__dismiss', S.dismiss || 'Dismiss');
    dismiss.type = 'button';
    dismiss.addEventListener('click', function () {
      dismiss.disabled = true;
      post('dismiss', { id: String(item.id) }).then(function (r) {
        if (r.status === 200 && r.json.ok) {
          updateBell(r.json.counts, r.json.label);
          closeToast(node);
          return;
        }
        if (r.status === 401 || r.status === 403) stopped = true;
        fail(r.status === 401 || r.status === 403 ? S.session : S.error);
      }).catch(function () { fail(S.error); });
    });
    actions.appendChild(dismiss);
    main.appendChild(actions);
    node.appendChild(main);

    function fail(message) {
      dismiss.disabled = false;
      var err = main.querySelector('.vy-nc-toast__error') || main.appendChild(el('p', 'vy-nc-toast__error'));
      err.setAttribute('role', 'alert');
      err.textContent = message || 'Please try again.';
    }

    var close = el('button', 'vy-nc-toast__close');
    close.type = 'button';
    close.setAttribute('aria-label', S.hide || 'Hide for now');
    close.title = S.hide || 'Hide for now';
    close.innerHTML = svg('<path d="M18 6 6 18M6 6l12 12"/>', 18);
    close.addEventListener('click', function () { closeToast(node); });
    node.appendChild(close);

    markSeen(item.id);
    if (tone !== 'red') armAutoHide(node); // AI alerts wait for the farmer
    show(node, delay);
  }

  function summary(extra, delay) {
    var node = el('div', 'vy-nc-toast vy-nc-toast--summary');
    node.setAttribute('role', 'group');
    var icon = el('span', 'vy-nc-toast__icon');
    icon.innerHTML = svg(ICONS.general);
    node.appendChild(icon);
    var main = el('div', 'vy-nc-toast__main');
    main.appendChild(el('p', 'vy-nc-toast__title', extra === 1 ? (S.moreOne || '1 more') : String(S.more || '%d more').replace('%d', String(extra))));
    var actions = el('div', 'vy-nc-toast__actions');
    var link = el('a', 'vy-nc-toast__open', S.viewAll || 'View all');
    link.href = cfg.centre;
    actions.appendChild(link);
    main.appendChild(actions);
    node.appendChild(main);
    var close = el('button', 'vy-nc-toast__close');
    close.type = 'button';
    close.setAttribute('aria-label', S.hide || 'Hide for now');
    close.innerHTML = svg('<path d="M18 6 6 18M6 6l12 12"/>', 18);
    close.addEventListener('click', function () { closeToast(node); });
    node.appendChild(close);
    armAutoHide(node);
    show(node, delay);
  }

  function pageOf(url) { return String(url || '').split(/[?#]/)[0]; }

  function showNew(items) {
    if (cfg.onCentre || !Array.isArray(items) || !items.length) return;
    var seen = readSeen();
    var here = cfg.page || pageOf(location.pathname.split('/').pop());
    var visibleIds = [];
    var current = toasts();
    for (var i = 0; i < current.length; i++) visibleIds.push(current[i].getAttribute('data-id'));
    // Skip what was already shown, what is on screen, and nudges for the page the member is on.
    var gone = readDismissed();
    var fresh = items.filter(function (it) {
      return it && it.id && seen.indexOf(it.id) === -1 && gone.indexOf(it.id) === -1 && visibleIds.indexOf(String(it.id)) === -1 && pageOf(it.url) !== here;
    });
    if (!fresh.length) return;
    var room = Math.max(0, MAX_VISIBLE - current.length);
    var showNow = fresh.slice(0, fresh.length > room ? Math.max(0, room - 1) : room);
    showNow.forEach(function (it, idx) { toast(it, idx * (reduceMotion ? 0 : 380)); });
    var rest = fresh.length - showNow.length;
    if (rest > 0 && room > 0) {
      fresh.slice(showNow.length).forEach(function (it) { markSeen(it.id); });
      summary(rest, showNow.length * (reduceMotion ? 0 : 380));
    }
  }

  /* ---------------------------------------------------------- panel */
  var DRAWERS = ['activity', 'money', 'produce', 'scout'];
  var dismissedKey = 'vy-nc-dismissed-' + (cfg.key || 'x');
  var memoryDismissed = [];
  var panel = null;
  var panelReturnFocus = null;

  function readDismissed() {
    try {
      var v = JSON.parse(window.localStorage.getItem(dismissedKey) || '[]');
      return Array.isArray(v) ? v : memoryDismissed;
    } catch (e) { return memoryDismissed; }
  }
  function rememberDismissed(id) {
    if (!id) return;
    var list = readDismissed();
    if (list.indexOf(id) === -1) list.push(id);
    if (list.length > 200) list = list.slice(-200);
    memoryDismissed = list;
    try { window.localStorage.setItem(dismissedKey, JSON.stringify(list)); } catch (e) { /* private mode */ }
  }
  function visibleItems(items) {
    var gone = readDismissed();
    return (Array.isArray(items) ? items : []).filter(function (it) {
      return it && it.id && gone.indexOf(it.id) === -1;
    });
  }

  function closePanel() {
    if (!panel) return;
    panel.remove();
    panel = null;
    document.removeEventListener('click', outsidePanel, true);
    if (panelReturnFocus && panelReturnFocus.isConnected && panelReturnFocus.focus) {
      try { panelReturnFocus.focus({ preventScroll: true }); } catch (e) { panelReturnFocus.focus(); }
    }
    panelReturnFocus = null;
  }
  function outsidePanel(e) {
    if (panel && !panel.contains(e.target) && !(e.target.closest && e.target.closest('[data-vy-bell]'))) closePanel();
  }

  function panelItem(item) {
    var tone = /^(red|amber|neutral)$/.test(item.tone) ? item.tone : 'neutral';
    var node = el('li', 'vy-nc-panel__item vy-nc-panel__item--' + tone);
    node.setAttribute('data-id', String(item.id));
    var icon = el('span', 'vy-nc-panel__icon');
    icon.innerHTML = svg(ICONS[item.category] || ICONS.general); // static markup only
    node.appendChild(icon);
    var main = el('div', 'vy-nc-panel__main');
    var meta = el('p', 'vy-nc-panel__meta');
    meta.appendChild(el('span', null, item.categoryLabel || ''));
    if (item.ago) {
      meta.appendChild(document.createTextNode(' · '));
      meta.appendChild(el('time', null, item.ago));
    }
    main.appendChild(meta);
    main.appendChild(el('p', 'vy-nc-panel__title', item.title || ''));
    if (item.body) main.appendChild(el('p', 'vy-nc-panel__body', item.body));
    var actions = el('div', 'vy-nc-panel__actions');
    var drawer = DRAWERS.indexOf(item.drawer) !== -1 ? item.drawer : '';
    if (drawer && window.vayumaQuickDrawer && typeof window.vayumaQuickDrawer.open === 'function') {
      var act = el('button', 'vy-nc-panel__open', item.action || S.open || 'Open');
      act.type = 'button';
      act.addEventListener('click', function () {
        beaconRead(item.id);
        closePanel();
        window.vayumaQuickDrawer.open(drawer);
      });
      actions.appendChild(act);
    } else {
      var link = el('a', 'vy-nc-panel__open', item.action || S.open || 'Open');
      link.href = SAFE_URL.test(item.url || '') ? item.url : cfg.centre;
      link.addEventListener('click', function () { beaconRead(item.id); });
      actions.appendChild(link);
    }
    main.appendChild(actions);
    node.appendChild(main);
    var dismiss = el('button', 'vy-nc-panel__dismiss');
    dismiss.type = 'button';
    dismiss.setAttribute('aria-label', (S.dismiss || 'Dismiss') + ': ' + (item.title || ''));
    dismiss.innerHTML = svg('<path d="M18 6 6 18M6 6l12 12"/>', 18); // static markup only
    dismiss.addEventListener('click', function () {
      dismiss.disabled = true;
      node.classList.add('is-leaving');
      var done = false;
      var finish = function () {
        if (done) return;
        done = true;
        rememberDismissed(item.id);
        if (node.parentNode) node.parentNode.removeChild(node);
        if (panel && !panel.querySelector('.vy-nc-panel__item')) renderPanelList([]);
      };
      post('dismiss', { id: String(item.id) }).then(function (r) {
        if (r.status === 200 && r.json.ok) {
          updateBell(r.json.counts, r.json.label);
          finish();
          return;
        }
        if (r.status === 401 || r.status === 403) stopped = true;
        // Offline or expired session: keep the optimistic removal locally so
        // the farmer never re-reads a dismissed alert; the server row stays.
        rememberDismissed(item.id);
        finish();
      }).catch(function () {
        rememberDismissed(item.id);
        finish();
      });
    });
    node.appendChild(dismiss);
    return node;
  }

  function renderPanelList(items) {
    if (!panel) return;
    var list = panel.querySelector('.vy-nc-panel__list');
    var empty = panel.querySelector('.vy-nc-panel__empty');
    var error = panel.querySelector('.vy-nc-panel__error');
    if (error) error.hidden = true;
    list.textContent = '';
    var shown = visibleItems(items).slice(0, 8);
    if (!shown.length) {
      empty.hidden = false;
      return;
    }
    empty.hidden = true;
    shown.forEach(function (it) { list.appendChild(panelItem(it)); });
  }

  function openPanel(anchor) {
    if (panel) { closePanel(); return; }
    panelReturnFocus = anchor || document.activeElement;
    panel = el('section', 'vy-nc-panel');
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-modal', 'false');
    panel.setAttribute('aria-label', S.panelTitle || 'Notifications');
    var head = el('div', 'vy-nc-panel__head');
    head.appendChild(el('h2', 'vy-nc-panel__title', S.panelTitle || 'Notifications'));
    var count = el('span', 'vy-nc-panel__count tnum', lastTotal > 0 ? String(lastTotal) : '');
    count.setAttribute('aria-hidden', 'true');
    head.appendChild(count);
    var close = el('button', 'vy-nc-panel__close');
    close.type = 'button';
    close.setAttribute('aria-label', S.panelClose || 'Close notifications');
    close.innerHTML = svg('<path d="M18 6 6 18M6 6l12 12"/>', 18); // static markup only
    close.addEventListener('click', closePanel);
    head.appendChild(close);
    panel.appendChild(head);
    var error = el('p', 'vy-nc-panel__error');
    error.setAttribute('role', 'alert');
    error.hidden = true;
    panel.appendChild(error);
    var list = el('ul', 'vy-nc-panel__list');
    panel.appendChild(list);
    var empty = el('p', 'vy-nc-panel__empty', S.panelEmpty || 'You are all caught up.');
    empty.hidden = true;
    panel.appendChild(empty);
    var foot = el('div', 'vy-nc-panel__foot');
    var all = el('a', 'vy-nc-panel__all', S.viewAll || 'View all');
    all.href = cfg.centre;
    foot.appendChild(all);
    panel.appendChild(foot);
    document.body.appendChild(panel);
    document.addEventListener('click', outsidePanel, true);
    renderPanelList(cfg.items || []);
    post('feed', cfg.setupPush === false ? { setup_push: '0' } : null).then(function (r) {
      if (!panel) return;
      if (r.status === 200 && r.json.ok) {
        cfg.items = r.json.items || [];
        updateBell(r.json.counts, r.json.label);
        var c = panel.querySelector('.vy-nc-panel__count');
        if (c) c.textContent = lastTotal > 0 ? String(lastTotal) : '';
        renderPanelList(cfg.items);
        return;
      }
      if (r.status === 401 || r.status === 403) stopped = true;
      var err = panel.querySelector('.vy-nc-panel__error');
      if (err) { err.textContent = S.panelRetry || 'Could not load notifications.'; err.hidden = false; }
    }).catch(function () {
      if (!panel) return;
      var err = panel.querySelector('.vy-nc-panel__error');
      if (err && !panel.querySelector('.vy-nc-panel__item') && !(cfg.items || []).length) {
        err.textContent = S.panelRetry || 'Could not load notifications.';
        err.hidden = false;
      }
    });
    close.focus();
  }

  function armPanel() {
    if (cfg.onCentre) return; // on notifications.php the bell stays a plain link
    var bells = document.querySelectorAll('[data-vy-bell]');
    for (var i = 0; i < bells.length; i++) {
      (function (bell) {
        bell.addEventListener('click', function (e) {
          e.preventDefault();
          openPanel(bell);
        });
      })(bells[i]);
    }
  }

  /* ----------------------------------------------------------- poll */
  function poll() {
    if (stopped || document.visibilityState === 'hidden') return schedule();
    lastPoll = Date.now();
    // A page with its own setup card asks the poll not to write setup reminders.
    post('feed', cfg.setupPush === false ? { setup_push: '0' } : null).then(function (r) {
      if (r.status === 401 || r.status === 403) { stopped = true; return; }
      if (r.status === 200 && r.json.ok) {
        pollMs = Math.max(30000, (cfg.poll | 0 || 120) * 1000);
        updateBell(r.json.counts, r.json.label);
        showNew(r.json.items);
      } else {
        pollMs = Math.min(pollMs * 2, 15 * 60 * 1000); // back off on errors
      }
    }).catch(function () {
      pollMs = Math.min(pollMs * 2, 15 * 60 * 1000);
    }).then(schedule);
  }
  function schedule() {
    if (stopped) return;
    clearTimeout(pollTimer);
    pollTimer = setTimeout(poll, pollMs);
  }

  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible' && !stopped && Date.now() - lastPoll > 30000) {
      clearTimeout(pollTimer);
      poll();
    }
  });

  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    if (panel) { closePanel(); return; }
    if (!stack) return;
    var list = toasts();
    if (!list.length) return;
    var active = document.activeElement;
    var inStack = active && stack.contains(active);
    // Leave Esc to open menus/dialogs unless focus is on a pop-up or the page body.
    if (!inStack && active && active !== document.body && active.closest && active.closest('details[open], dialog[open], [role="dialog"]')) return;
    closeToast(inStack ? active.closest('.vy-nc-toast') : list[list.length - 1]);
  });

  function boot() {
    armPanel();
    setTimeout(function () { showNew(cfg.items || []); }, reduceMotion ? 300 : 900);
    schedule();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
