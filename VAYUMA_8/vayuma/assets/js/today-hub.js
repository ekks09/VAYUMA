/* VAYUMA — Dashboard "Today" hub behaviour (no build step, no dependencies).
 *
 *   • Date strip: a tap previews that day's weather, spray verdict and
 *     scheduled tasks in the glass panel below the strip (the link still
 *     works without JS: calendar.php?view=day&date=…). The calendar drawer
 *     opens from the Calendar button instead.
 *   • Calendar drawer: month grid, the day's events + farm-calendar tasks,
 *     add / complete / delete through api/calendar_events.php (CSRF), no reload.
 *   • Weather: place chips switch the panel (server-rendered HTML from
 *     api/weather_locations.php); a cached or seasonal panel refreshes once
 *     after paint; the forecast opens from the weather card (<details>).
 *   • Places drawer: "Use my current location" saves the device place by
 *     itself (no name) and shows its weather; or add a named place (county →
 *     sub-county → ward) with Save. Set the one that opens first, remove.
 *     Never asks for GPS unless the member taps that button.
 * Markup: lib/today_hub.php · Styles: assets/css/today-hub.css
 */
(function () {
  'use strict';

  var hub = document.querySelector('[data-td-hub]');
  if (!hub) return;
  var bootEl = hub.querySelector('[data-td-boot]');
  var boot;
  try { boot = JSON.parse(bootEl ? bootEl.textContent : '{}'); } catch (e) { return; }

  // Drawers and the toast live in a body-level layer so no transformed or
  // clipped dashboard ancestor can trap their position:fixed.
  var layer = document.createElement('div');
  layer.className = 'td-layer';
  hub.querySelectorAll('[data-td-sheet], [data-td-toast]').forEach(function (n) { layer.appendChild(n); });
  document.body.appendChild(layer);
  function q(sel) { return hub.querySelector(sel) || layer.querySelector(sel); }

  var csrf = hub.getAttribute('data-csrf') || '';
  var S = boot.i18n || {};
  var names = boot.names || {};
  var today = boot.today;
  var API_EVENTS = 'api/calendar_events.php';
  var API_PLACES = 'api/weather_locations.php';

  function t(key) {
    var s = Object.prototype.hasOwnProperty.call(S, key) ? S[key] : key;
    var args = Array.prototype.slice.call(arguments, 1);
    var i = 0;
    return s.replace(/%%|%(?:\d+\$)?[sd]/g, function (m) {
      if (m === '%%') return '%';
      var v = args[i++];
      return v === undefined ? '' : String(v);
    });
  }
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined && text !== null) n.textContent = text;
    return n;
  }
  var SVG = {
    check: '<path d="M5 12.5l4.2 4.2L19 7"/>',
    close: '<path d="M6 6l12 12M18 6L6 18"/>',
    star: '<path d="M12 3.5l2.6 5.3 5.9.9-4.3 4.1 1 5.8-5.2-2.8-5.2 2.8 1-5.8-4.3-4.1 5.9-.9z"/>',
    pin: '<path d="M12 21s-7-6.1-7-11.5a7 7 0 0 1 14 0C19 14.9 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/>',
    trash: '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/>',
    drop: '<path d="M12 3s6 6.5 6 11a6 6 0 0 1-12 0c0-4.5 6-11 6-11z"/>',
    wind: '<path d="M3 8h11a3 3 0 1 0-3-3"/><path d="M3 12h16a3 3 0 1 1-3 3"/><path d="M3 16h7"/>',
    humidity: '<path d="M12 3s6 6.5 6 11a6 6 0 0 1-12 0c0-4.5 6-11 6-11z"/><path d="M9.5 14.5h5"/>',
    spray: '<path d="M9 9h6v12H9z"/><path d="M12 9V6h3"/><path d="M18 4l2-1M18 7h2.5M18 10l2 1"/>',
    thermo: '<path d="M10 14.5V5a2 2 0 1 1 4 0v9.5a4 4 0 1 1-4 0z"/><path d="M12 11v5"/>'
  };
  function icon(name, size) {
    var s = size || 18;
    return '<svg class="td-ico" viewBox="0 0 24 24" width="' + s + '" height="' + s + '" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' + (SVG[name] || '') + '</svg>';
  }

  /* ------------------------------------------------------------ toast */
  var toastEl = q('[data-td-toast]');
  var toastTimer = null;
  function toast(message, isError) {
    if (!toastEl || !message) return;
    toastEl.textContent = message;
    toastEl.classList.toggle('is-error', !!isError);
    toastEl.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { toastEl.hidden = true; }, 3600);
  }

  /* ------------------------------------------------------------- POST */
  function post(url, data, timeoutMs) {
    var body = new FormData();
    body.append('csrf_token', csrf);
    Object.keys(data).forEach(function (k) { if (data[k] !== undefined && data[k] !== null) body.append(k, data[k]); });
    var ctrl = typeof AbortController === 'function' ? new AbortController() : null;
    var timer = ctrl ? setTimeout(function () { ctrl.abort(); }, timeoutMs || 15000) : null;
    return fetch(url, { method: 'POST', body: body, credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: ctrl ? ctrl.signal : undefined })
      .then(function (res) {
        return res.json().catch(function () { return { ok: false, code: 'generic' }; }).then(function (json) {
          json = json || {};
          json.status = res.status;
          if (!res.ok || !json.ok) {
            var err = new Error(json.error || t('td_err_generic'));
            err.payload = json;
            throw err;
          }
          return json;
        });
      }, function () {
        var err = new Error(navigator.onLine === false ? t('td_offline') : t('td_err_generic'));
        err.payload = { code: 'network' };
        throw err;
      })
      .finally(function () { if (timer) clearTimeout(timer); });
  }

  /* ------------------------------------------------------------ dates */
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function ymd(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
  function parse(s) { var p = String(s).split('-'); return new Date(+p[0], +p[1] - 1, +p[2], 12); }
  function addDays(s, n) { var d = parse(s); d.setDate(d.getDate() + n); return ymd(d); }
  function dowIndex(s) { return (parse(s).getDay() + 6) % 7; } // Monday = 0
  function longLabel(s) {
    var d = parse(s);
    return (names.dow_full || [])[dowIndex(s)] + ', ' + d.getDate() + ' ' + (names.mon_full || [])[d.getMonth()];
  }

  /* ------------------------------------------------------ event store */
  var store = {}; // date → { events: [], farm: [] }
  var loaded = []; // [{from, to}] ranges already fetched
  function bucket(date) { if (!store[date]) store[date] = { events: [], farm: [] }; return store[date]; }
  function ingest(from, to, events, farm) {
    for (var d = from; d <= to; d = addDays(d, 1)) store[d] = { events: [], farm: [] };
    (events || []).forEach(function (e) { bucket(e.date).events.push(e); });
    (farm || []).forEach(function (f) { bucket(f.date).farm.push(f); });
    loaded.push({ from: from, to: to });
  }
  function isLoaded(from, to) {
    return loaded.some(function (r) { return r.from <= from && r.to >= to; });
  }
  function countFor(date) { var b = store[date]; return b ? b.events.length + b.farm.length : 0; }
  function sortEvents(list) {
    list.sort(function (a, b) {
      var ta = a.time || '99:99', tb = b.time || '99:99';
      return ta < tb ? -1 : ta > tb ? 1 : a.id - b.id;
    });
  }
  ingest(boot.range.from, boot.range.to, boot.events, boot.farm);

  function dotsHtml(n) { var s = ''; for (var i = 0; i < Math.min(3, n); i++) s += '<i></i>'; return s; }
  function refreshStripDots() {
    hub.querySelectorAll('.td-strip [data-td-date]').forEach(function (a) {
      var date = a.getAttribute('data-td-date');
      if (!store[date]) return;
      var n = countFor(date);
      var dots = a.querySelector('[data-td-dots]');
      if (dots) dots.innerHTML = dotsHtml(n);
      var label = (date === today ? t('td_today') + ', ' : '') + longLabel(date) + (n ? ', ' + (n === 1 ? t('td_events_one') : t('td_events_n', n)) : '');
      a.setAttribute('aria-label', label);
    });
    syncPreview();
  }

  /* ------------------------------------------------------ day preview */
  // Glass panel under the strip: the tapped day's weather pills, one-line
  // spray verdict and scheduled items. Server-rendered for today; the strip
  // re-renders it per day from the boot forecast + event store.
  var previewEl = hub.querySelector('[data-td-preview]');
  var previewDate = today;
  var forecast = boot.forecast || {};
  var thr = boot.thresholds || { wind: 15, rain: 60 };
  var todayOpen = Math.max(0, +boot.todayOpen || 0);
  var nowHum = (typeof boot.humidity === 'number') ? boot.humidity : null;

  function fmtNum(v, digits) {
    var n = (typeof v === 'number') ? v : parseFloat(v);
    if (v === null || v === undefined || v === '' || isNaN(n)) return '—';
    if (digits) return (Math.round(n * 10) / 10).toFixed(1);
    return String(Math.round(n));
  }

  function sprayVerdict(day) {
    var wind = (day.wind_max === null || day.wind_max === undefined) ? null : +day.wind_max;
    var prob = (day.rain_prob === null || day.rain_prob === undefined) ? null : +day.rain_prob;
    var mm = (day.rain_mm === null || day.rain_mm === undefined) ? null : +day.rain_mm;
    if (wind === null || isNaN(wind)) wind = null;
    if (prob === null || isNaN(prob)) prob = null;
    if (mm === null || isNaN(mm)) mm = null;
    var windLimit = +(thr.wind || 15);
    var rainLimit = +(thr.rain || 60);
    if (wind !== null && wind > windLimit) return { tone: 'bad', line: t('td_pv_spray_hold_wind', Math.round(wind)) };
    if ((prob !== null && prob >= rainLimit) || (mm !== null && mm >= 10)) {
      if (prob === null) return { tone: 'caution', line: t('td_pv_spray_unknown') };
      return { tone: 'bad', line: t('td_pv_spray_hold_rain', Math.round(prob)) };
    }
    if (wind !== null && (prob === null || prob < 40) && (mm === null || mm < 2)) {
      return { tone: 'good', line: t('td_pv_spray_window') };
    }
    return { tone: 'info', line: t('td_pv_spray_unknown') };
  }

  function previewStat(iconName, label, value) {
    var pill = el('span', 'td-stat-pill td-glass--soft');
    pill.innerHTML = icon(iconName, 14);
    var body = el('span', 'td-stat-pill__body');
    body.appendChild(el('small', '', label));
    body.appendChild(el('b', '', value));
    pill.appendChild(body);
    return pill;
  }

  function renderPreview(date) {
    if (!previewEl) return;
    previewDate = date;
    previewEl.setAttribute('data-td-preview-date', date);
    previewEl.innerHTML = '';
    var head = el('div', 'td-preview__head');
    head.appendChild(el('h3', 'td-preview__title', (date === today ? t('td_today') + ' · ' : '') + longLabel(date)));
    var open = el('a', 'td-preview__open', t('td_pv_open'));
    open.href = 'calendar.php?view=day&date=' + date;
    head.appendChild(open);
    previewEl.appendChild(head);

    var day = forecast[date] || null;
    if (day) {
      var condBox = el('div', 'td-preview__cond');
      condBox.innerHTML = (boot.wxScenes || {})[String(day.condition || 'unknown')] || '';
      if (condBox.innerHTML) previewEl.appendChild(condBox);
      var stats = el('div', 'td-preview__stats tnum');
      stats.appendChild(previewStat('thermo', t('td_pv_range'), fmtNum(day.t_max) + '° / ' + fmtNum(day.t_min) + '°'));
      stats.appendChild(previewStat('drop', t('td_wx_rain'), fmtNum(day.rain_prob) + '% · ' + fmtNum(day.rain_mm, 1) + ' mm'));
      stats.appendChild(previewStat('wind', t('td_wx_wind'), fmtNum(day.wind_max) + ' km/h'));
      var hum = (date === today) ? nowHum : null;
      stats.appendChild(previewStat('humidity', t('td_wx_humidity'), hum === null ? '—' : fmtNum(hum) + '%'));
      previewEl.appendChild(stats);
      var verdict = sprayVerdict(day);
      var spray = el('p', 'td-preview__spray is-' + verdict.tone);
      spray.innerHTML = icon('spray', 15);
      spray.appendChild(el('span', '', verdict.line));
      previewEl.appendChild(spray);
    } else {
      previewEl.appendChild(el('p', 'td-preview__empty', t('td_pv_no_wx')));
    }

    var b = bucket(date);
    var items = (b.events || []).concat(b.farm || []);
    var addQuickAdd = function () {
      var wrap = el('p', 'td-preview__add');
      var link = el('a', 'td-preview__quickadd', t('td_pv_quickadd'));
      link.href = 'calendar.php?view=day&date=' + date;
      wrap.appendChild(link);
      previewEl.appendChild(wrap);
    };
    if (!items.length) {
      // "Rest day" only when genuinely free: no scheduled items AND (for
      // today) no open checklist items below.
      if (date !== today || todayOpen === 0) {
        previewEl.appendChild(el('p', 'td-preview__rest', t('td_pv_rest')));
      } else {
        previewEl.appendChild(el('p', 'td-preview__checklist', t('td_pv_checklist', todayOpen)));
      }
      addQuickAdd();
      return;
    }
    previewEl.appendChild(el('p', 'td-preview__tasks-h', t('td_pv_tasks')));
    var ul = el('ul', 'td-preview__tasks');
    items.slice(0, 4).forEach(function (item) {
      var isEvent = Object.prototype.hasOwnProperty.call(item, 'done');
      var done = isEvent ? !!item.done : item.status === 'completed';
      var li = el('li', 'td-preview__task' + (done ? ' is-done' : ''));
      li.appendChild(el('span', 'td-preview__dot'));
      li.setAttribute('aria-hidden', 'false');
      li.firstChild.setAttribute('aria-hidden', 'true');
      li.appendChild(el('span', 'td-preview__task-title', item.title || ''));
      var meta = isEvent ? (item.time || '') : (item.category || '');
      if (meta) li.appendChild(el('span', 'td-preview__task-meta tnum', meta));
      ul.appendChild(li);
    });
    previewEl.appendChild(ul);
    if (items.length > 4) {
      var more = el('p', 'td-preview__more');
      var moreLink = el('a', '', t('td_pv_more', items.length - 4));
      moreLink.href = 'calendar.php?view=day&date=' + date;
      more.appendChild(moreLink);
      previewEl.appendChild(more);
    }
    if (date === today && todayOpen > 0) {
      previewEl.appendChild(el('p', 'td-preview__checklist', t('td_pv_checklist', todayOpen)));
    }
    addQuickAdd();
  }

  function syncPreview() { if (previewEl) renderPreview(previewDate); }

  function selectPreview(date) {
    hub.querySelectorAll('.td-strip [data-td-date]').forEach(function (a) {
      a.classList.toggle('is-selected', a.getAttribute('data-td-date') === date);
    });
    renderPreview(date);
  }

  /* ----------------------------------------------------------- sheets */
  var openSheetEl = null;
  var returnFocus = null;
  function openSheet(name) {
    var sheet = q('[data-td-sheet="' + name + '"]');
    if (!sheet) return null;
    if (openSheetEl && openSheetEl !== sheet) closeSheet(true);
    returnFocus = document.activeElement;
    sheet.hidden = false;
    document.documentElement.classList.add('td-lock');
    // next frame → transition
    requestAnimationFrame(function () { sheet.classList.add('is-open'); });
    openSheetEl = sheet;
    var panel = sheet.querySelector('.td-sheet__panel');
    setTimeout(function () { if (panel) panel.focus(); }, 30);
    return sheet;
  }
  function closeSheet(silent) {
    if (!openSheetEl) return;
    var sheet = openSheetEl;
    sheet.classList.remove('is-open');
    openSheetEl = null;
    document.documentElement.classList.remove('td-lock');
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    setTimeout(function () { sheet.hidden = true; }, reduce ? 0 : 260);
    if (!silent && returnFocus && typeof returnFocus.focus === 'function') returnFocus.focus();
  }
  layer.addEventListener('click', function (e) {
    if (e.target.closest('[data-td-close]')) { e.preventDefault(); closeSheet(); }
  });
  document.addEventListener('keydown', function (e) {
    if (!openSheetEl) return;
    if (e.key === 'Escape') { e.preventDefault(); closeSheet(); return; }
    if (e.key !== 'Tab') return;
    var f = Array.prototype.filter.call(openSheetEl.querySelectorAll('button, a[href], input, select, textarea, [tabindex]:not([tabindex="-1"])'), function (n) {
      return !n.disabled && n.offsetParent !== null;
    });
    if (!f.length) return;
    var first = f[0], last = f[f.length - 1];
    if (e.shiftKey && (document.activeElement === first || document.activeElement === openSheetEl.querySelector('.td-sheet__panel'))) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
  });

  /* --------------------------------------------------------- calendar */
  var cal = {
    sheet: q('[data-td-sheet="cal"]'),
    selected: today,
    month: today.slice(0, 7) // YYYY-MM
  };
  var grid = cal.sheet.querySelector('[data-td-grid]');
  var monthLabel = cal.sheet.querySelector('[data-td-month-label]');
  var dayTitle = cal.sheet.querySelector('[data-td-day-title]');
  var dayList = cal.sheet.querySelector('[data-td-day-list]');
  var evForm = cal.sheet.querySelector('[data-td-ev-form]');
  var addToggle = cal.sheet.querySelector('[data-td-add-toggle]');

  function gridRange(month) {
    var first = month + '-01';
    var start = addDays(first, -dowIndex(first));
    return { start: start, end: addDays(start, 41) };
  }
  function ensureRange(from, to) {
    if (isLoaded(from, to)) return Promise.resolve();
    dayList.setAttribute('aria-busy', 'true');
    return post(API_EVENTS, { action: 'list', from: from, to: to }).then(function (res) {
      ingest(from, to, res.events, res.farm);
      if (res.code === 'migrate') toast(t('td_err_migrate'), true);
    }).catch(function (err) {
      toast(err.message, true);
    }).finally(function () { dayList.removeAttribute('aria-busy'); });
  }

  function renderGrid() {
    var r = gridRange(cal.month);
    var p = cal.month.split('-');
    monthLabel.textContent = (names.mon_full || [])[+p[1] - 1] + ' ' + p[0];
    grid.innerHTML = '';
    (names.dow || []).forEach(function (d) { var h = el('span', 'td-cal__dow', d); h.setAttribute('role', 'columnheader'); grid.appendChild(h); });
    for (var i = 0; i < 42; i++) {
      var date = addDays(r.start, i);
      var b = el('button', 'td-cal__cell');
      b.type = 'button';
      b.setAttribute('data-td-cell', date);
      b.setAttribute('role', 'gridcell');
      if (date.slice(0, 7) !== cal.month) b.classList.add('is-other');
      if (date === today) { b.classList.add('is-today'); b.setAttribute('aria-current', 'date'); }
      var n = countFor(date);
      b.setAttribute('aria-selected', date === cal.selected ? 'true' : 'false');
      b.setAttribute('aria-label', (date === today ? t('td_today') + ', ' : '') + longLabel(date) + (n ? ', ' + (n === 1 ? t('td_events_one') : t('td_events_n', n)) : ''));
      b.tabIndex = date === cal.selected ? 0 : -1;
      b.innerHTML = '<span>' + parse(date).getDate() + '</span><span class="td-date__dots">' + dotsHtml(n) + '</span>';
      grid.appendChild(b);
    }
  }

  function catLabel(c) { return t('td_cat_' + c); }

  function renderDay() {
    var date = cal.selected;
    dayTitle.textContent = (date === today ? t('td_today') + ' · ' : '') + longLabel(date);
    dayList.innerHTML = '';
    var b = store[date];
    if (!b) { dayList.appendChild(el('p', 'td-cal__empty', t('td_loading'))); return; }
    if (!b.events.length && !b.farm.length) { dayList.appendChild(el('p', 'td-cal__empty', t('td_day_empty'))); return; }
    if (b.events.length) {
      if (b.farm.length) dayList.appendChild(el('p', 'td-cal__group', t('td_my_events')));
      sortEvents(b.events);
      b.events.forEach(function (ev) { dayList.appendChild(eventRow(ev)); });
    }
    if (b.farm.length) {
      dayList.appendChild(el('p', 'td-cal__group', t('td_farm_tasks')));
      b.farm.forEach(function (f) {
        var a = el('a', 'td-ev td-ev--farm');
        a.href = f.href;
        var body = el('div', 'td-ev__body');
        body.appendChild(el('p', 'td-ev__title', f.title));
        var meta = el('p', 'td-ev__meta');
        meta.appendChild(el('span', 'td-ev__cat', f.category));
        if (f.farm) meta.appendChild(el('span', '', f.farm));
        body.appendChild(meta);
        a.appendChild(body);
        a.appendChild(el('span', 'td-ev__go', t('td_farm_open')));
        dayList.appendChild(a);
      });
    }
  }

  function eventRow(ev) {
    var row = el('div', 'td-ev' + (ev.done ? ' is-done' : ''));
    row.setAttribute('data-td-ev', ev.id);
    var chk = el('button', 'td-ev__check');
    chk.type = 'button';
    chk.setAttribute('data-td-ev-toggle', ev.id);
    chk.setAttribute('aria-pressed', ev.done ? 'true' : 'false');
    chk.setAttribute('aria-label', ev.done ? t('td_ev_mark_open', ev.title) : t('td_ev_mark_done', ev.title));
    chk.innerHTML = '<span>' + (ev.done ? icon('check', 16) : '') + '</span>';
    row.appendChild(chk);
    var body = el('div', 'td-ev__body');
    body.appendChild(el('p', 'td-ev__title', ev.title));
    var meta = el('p', 'td-ev__meta');
    meta.appendChild(el('span', 'tnum', ev.time || t('td_all_day')));
    meta.appendChild(el('span', 'td-ev__cat td-ev__cat--' + ev.category, catLabel(ev.category)));
    if (ev.location) meta.appendChild(el('span', '', ev.location));
    body.appendChild(meta);
    if (ev.notes) body.appendChild(el('p', 'td-ev__notes', ev.notes));
    row.appendChild(body);
    var del = el('button', 'td-ev__del');
    del.type = 'button';
    del.setAttribute('data-td-ev-delete', ev.id);
    del.setAttribute('aria-label', t('td_ev_delete_label', ev.title));
    del.innerHTML = icon('trash', 18);
    row.appendChild(del);
    return row;
  }

  function findEvent(id) {
    for (var d in store) {
      if (!Object.prototype.hasOwnProperty.call(store, d)) continue;
      for (var i = 0; i < store[d].events.length; i++) if (store[d].events[i].id === id) return { date: d, index: i, ev: store[d].events[i] };
    }
    return null;
  }

  function selectDate(date, focusCell) {
    cal.selected = date;
    var month = date.slice(0, 7);
    var r = gridRange(month);
    cal.month = month;
    renderGrid();
    renderDay();
    if (evForm && !evForm.hidden) evForm.elements.event_date.value = date;
    return ensureRange(r.start, r.end).then(function () {
      if (cal.month !== month) return;
      renderGrid();
      renderDay();
      if (focusCell) { var c = grid.querySelector('[data-td-cell="' + cal.selected + '"]'); if (c) c.focus(); }
    });
  }

  function openCalendar(date) {
    openSheet('cal');
    hideForm();
    selectDate(date || today);
  }

  hub.querySelectorAll('[data-td-date]').forEach(function (a) {
    a.addEventListener('click', function (e) {
      if (e.metaKey || e.ctrlKey || e.shiftKey || e.button === 1) return; // new tab keeps the link
      e.preventDefault();
      selectPreview(a.getAttribute('data-td-date'));
      // Pinned DOM behaviour (today_hub_dom): tapping a strip date opens the
      // calendar drawer anchored to that date — the preview update above still
      // paints beneath it.
      openCalendar(a.getAttribute('data-td-date'));
    });
  });
  hub.querySelectorAll('[data-td-open-cal]').forEach(function (b) {
    b.addEventListener('click', function () { openCalendar(b.getAttribute('data-td-open-cal')); });
  });
  cal.sheet.querySelectorAll('[data-td-month]').forEach(function (b) {
    b.addEventListener('click', function () {
      var p = cal.month.split('-');
      var d = new Date(+p[0], +p[1] - 1 + (+b.getAttribute('data-td-month')), 1, 12);
      var target = ymd(d);
      // keep the same day-of-month where possible, else the 1st
      selectDate(target.slice(0, 7) === today.slice(0, 7) ? today : target);
    });
  });
  cal.sheet.querySelector('[data-td-go-today]').addEventListener('click', function () { selectDate(today, true); });
  grid.addEventListener('click', function (e) {
    var c = e.target.closest('[data-td-cell]');
    if (c) selectDate(c.getAttribute('data-td-cell'));
  });
  grid.addEventListener('keydown', function (e) {
    var step = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[e.key];
    if (!step || !e.target.closest('[data-td-cell]')) return;
    e.preventDefault();
    selectDate(addDays(cal.selected, step), true);
  });

  /* add-event form */
  function formError(form, message, field) {
    var box = form.querySelector('[data-td-form-error]');
    form.querySelectorAll('[aria-invalid]').forEach(function (n) { n.removeAttribute('aria-invalid'); });
    if (!message) { box.hidden = true; box.textContent = ''; return; }
    box.textContent = message;
    box.hidden = false;
    var input = field && form.elements[field];
    if (input) { input.setAttribute('aria-invalid', 'true'); input.focus(); }
  }
  function showForm() {
    evForm.hidden = false;
    addToggle.setAttribute('aria-expanded', 'true');
    evForm.reset();
    evForm.elements.event_date.value = cal.selected;
    formError(evForm, '');
    evForm.elements.title.focus();
  }
  function hideForm() {
    if (!evForm) return;
    evForm.hidden = true;
    addToggle.setAttribute('aria-expanded', 'false');
  }
  addToggle.addEventListener('click', function () { if (evForm.hidden) showForm(); else hideForm(); });
  cal.sheet.querySelector('[data-td-add-cancel]').addEventListener('click', function () { hideForm(); addToggle.focus(); });
  evForm.addEventListener('submit', function (e) {
    e.preventDefault();
    var f = evForm.elements;
    if (!f.title.value.trim()) { formError(evForm, t('td_err_title'), 'title'); return; }
    if (!/^\d{4}-\d{2}-\d{2}$/.test(f.event_date.value)) { formError(evForm, t('td_err_date'), 'event_date'); return; }
    formError(evForm, '');
    var submit = evForm.querySelector('[type="submit"]');
    var label = submit.textContent;
    submit.disabled = true;
    submit.textContent = t('td_ev_saving');
    post(API_EVENTS, {
      action: 'create', title: f.title.value, event_date: f.event_date.value, event_time: f.event_time.value,
      category: f.category.value, location_label: f.location_label.value, notes: f.notes.value
    }).then(function (res) {
      var ev = res.event;
      bucket(ev.date).events.push(ev);
      hideForm();
      toast(res.message || t('td_ev_saved'));
      refreshStripDots();
      selectDate(ev.date);
    }).catch(function (err) {
      formError(evForm, err.message, err.payload && err.payload.field);
    }).finally(function () {
      submit.disabled = false;
      submit.textContent = label;
    });
  });

  /* toggle + delete */
  function dropMissing(id) {
    var hit = findEvent(id);
    if (hit) store[hit.date].events.splice(hit.index, 1);
    refreshStripDots();
    renderGrid();
    renderDay();
  }
  dayList.addEventListener('click', function (e) {
    var tog = e.target.closest('[data-td-ev-toggle]');
    var del = e.target.closest('[data-td-ev-delete]');
    if (!tog && !del) return;
    var id = +(tog || del).getAttribute(tog ? 'data-td-ev-toggle' : 'data-td-ev-delete');
    var hit = findEvent(id);
    if (!hit) return;
    var btn = tog || del;
    if (del) {
      if (!window.confirm(t('td_ev_delete_confirm'))) return;
      btn.disabled = true;
      post(API_EVENTS, { action: 'delete', id: id }).then(function (res) {
        dropMissing(id);
        toast(res.message || t('td_ev_deleted'));
        var next = dayList.querySelector('[data-td-ev-toggle]') || addToggle;
        next.focus();
      }).catch(function (err) {
        btn.disabled = false;
        if (err.payload && err.payload.code === 'notfound') dropMissing(id);
        toast(err.message, true);
      });
      return;
    }
    var done = !hit.ev.done;
    hit.ev.done = done; // optimistic
    renderDay();
    post(API_EVENTS, { action: 'toggle', id: id, done: done ? '1' : '0' }).then(function (res) {
      var h = findEvent(id);
      if (h) store[h.date].events[h.index] = res.event;
      renderDay();
      syncPreview();
      toast(res.message);
      var again = dayList.querySelector('[data-td-ev-toggle="' + id + '"]');
      if (again) again.focus();
    }).catch(function (err) {
      var h = findEvent(id);
      if (h) h.ev.done = !done;
      if (err.payload && err.payload.code === 'notfound') dropMissing(id); else renderDay();
      syncPreview();
      toast(err.message, true);
    });
  });

  /* ---------------------------------------------------------- weather */
  var wxBody = hub.querySelector('[data-td-wx-body]');
  var locsBar = hub.querySelector('[data-td-locs]');
  var places = boot.locations || [];
  var active = boot.active;
  var wxSeq = 0;

  function chipHtml(loc) {
    var b = el('button', 'td-loc' + (loc.id === active ? ' is-active' : ''));
    b.type = 'button';
    b.setAttribute('data-td-loc', loc.id);
    b.setAttribute('aria-pressed', loc.id === active ? 'true' : 'false');
    b.innerHTML = icon('pin', 16);
    b.appendChild(el('span', 'td-loc__label', loc.label));
    if (loc.primary) {
      var star = el('span', 'td-loc__star');
      star.title = t('td_loc_is_primary');
      star.innerHTML = icon('star', 12);
      star.appendChild(el('span', 'td-sr', t('td_loc_primary')));
      b.appendChild(star);
    }
    return b;
  }
  function renderChips() {
    if (!locsBar) return;
    var add = locsBar.querySelector('[data-td-loc-add]');
    locsBar.querySelectorAll('[data-td-loc]').forEach(function (n) { n.remove(); });
    places.forEach(function (loc) { locsBar.insertBefore(chipHtml(loc), add); });
  }
  function setPlaces(list, primary) {
    if (Array.isArray(list)) places = list;
    if (primary) boot.primary = primary;
    if (!places.some(function (p) { return p.id === active; })) active = boot.primary || 'farm';
    renderChips();
    renderPlaceList();
  }

  function loadWeather(id, force) {
    var seq = ++wxSeq;
    active = id;
    renderChips();
    wxBody.setAttribute('aria-busy', 'true');
    var wasOpen = !!wxBody.querySelector('[data-td-forecast][open]');
    return post(API_PLACES, { action: 'weather', id: id, force: force ? '1' : '0' }, 12000).then(function (res) {
      if (seq !== wxSeq) return;
      wxBody.innerHTML = res.html;
      if (wasOpen) { var d = wxBody.querySelector('[data-td-forecast]'); if (d) d.open = true; }
      if (res.locations) setPlaces(res.locations, res.primary);
    }).catch(function (err) {
      if (seq !== wxSeq) return;
      if (err.payload && err.payload.code === 'notfound' && err.payload.locations) {
        setPlaces(err.payload.locations, err.payload.primary);
        loadWeather(boot.primary || 'farm');
      }
      toast(err.payload && err.payload.code === 'network' ? err.message : t('td_wx_failed'), true);
    }).finally(function () {
      if (seq === wxSeq) wxBody.setAttribute('aria-busy', 'false');
    });
  }
  // Strict-live dashboard has no places toolbar: every listener below is optional.
  if (locsBar) {
    locsBar.addEventListener('click', function (e) {
      var chip = e.target.closest('[data-td-loc]');
      if (chip) { loadWeather(chip.getAttribute('data-td-loc')); return; }
      if (e.target.closest('[data-td-loc-add]')) openPlaces(true);
    });
  }
  hub.addEventListener('click', function (e) {
    if (e.target.closest('[data-td-refresh]')) { loadWeather(active, true); return; }
    // Strict-live card retry: the card is server-rendered, so a reload
    // re-resolves coords (persisted) and re-fetches the live feed.
    if (e.target.closest('[data-livewx-retry]')) { window.location.reload(); return; }
    var here = e.target.closest('[data-td-here]');
    if (here) useMyLocation(here);
  });
  var manageBtn = hub.querySelector('[data-td-loc-manage]');
  if (manageBtn) manageBtn.addEventListener('click', function () { openPlaces(false); });

  // Cached / seasonal panel → one live refresh after paint (never blocks render).
  var firstPanel = wxBody.querySelector('[data-td-panel]');
  if (firstPanel && firstPanel.getAttribute('data-needs-refresh') === '1' && navigator.onLine !== false) {
    var kick = function () { loadWeather(active); };
    if ('requestIdleCallback' in window) window.requestIdleCallback(kick, { timeout: 2500 }); else setTimeout(kick, 900);
  }

  /* ---------------------------------------------------- places drawer */
  var placeSheet = q('[data-td-sheet="locs"]');
  var placeList = placeSheet.querySelector('[data-td-loclist]');
  var locForm = placeSheet.querySelector('[data-td-loc-form]');
  var selCounty = locForm.querySelector('[data-td-county]');
  var selSub = locForm.querySelector('[data-td-subcounty]');
  var selWard = locForm.querySelector('[data-td-ward]');
  var gpsBtn = placeSheet.querySelector('[data-td-gps]');
  var gpsStatus = placeSheet.querySelector('[data-td-gps-status]');
  var gpsHint = gpsStatus.textContent;
  var unitsCache = {};

  function renderPlaceList() {
    placeList.innerHTML = '';
    places.forEach(function (p) {
      var li = el('li', 'td-place' + (p.primary ? ' is-primary' : ''));
      var top = el('div', '');
      var name = el('p', 'td-place__name');
      name.appendChild(document.createTextNode(p.label));
      if (p.kind === 'farm') name.appendChild(el('span', 'td-place__badge td-place__badge--farm', t('td_loc_farm')));
      if (p.primary) name.appendChild(el('span', 'td-place__badge', t('td_loc_is_primary')));
      top.appendChild(name);
      var meta = [p.place, p.precision].filter(Boolean).join(' · ');
      if (meta) top.appendChild(el('p', 'td-place__meta', meta));
      if (p.kind === 'farm') top.appendChild(el('p', 'td-place__meta', t('td_loc_farm_note')));
      li.appendChild(top);
      var actions = el('div', 'td-place__actions');
      if (!p.primary) {
        var prim = el('button', 'td-btn td-btn--ghost td-btn--sm');
        prim.type = 'button';
        prim.setAttribute('data-td-primary', p.id);
        prim.innerHTML = icon('star', 14);
        prim.appendChild(el('span', '', t('td_loc_set_primary')));
        actions.appendChild(prim);
      }
      if (p.kind !== 'farm') {
        var rm = el('button', 'td-btn td-btn--danger td-btn--sm');
        rm.type = 'button';
        rm.setAttribute('data-td-remove', p.id);
        rm.innerHTML = icon('trash', 14);
        rm.appendChild(el('span', '', t('td_loc_remove')));
        actions.appendChild(rm);
      }
      if (actions.childNodes.length) li.appendChild(actions);
      placeList.appendChild(li);
    });
    var saved = places.filter(function (p) { return p.kind !== 'farm' && p.kind !== 'here'; }).length;
    var full = saved >= (boot.maxLocations || 8);
    locForm.querySelector('[type="submit"]').disabled = full;
    var limitMsg = t('td_err_loc_limit', boot.maxLocations || 8);
    var box = locForm.querySelector('[data-td-form-error]');
    if (full) formError(locForm, limitMsg);
    else if (box.textContent === limitMsg) formError(locForm, '');
  }

  function openPlaces(focusForm) {
    openSheet('locs');
    renderPlaceList();
    if (boot.savedError === 'migrate') formError(locForm, t('td_err_migrate'));
    if (focusForm) setTimeout(function () { locForm.elements.label.focus(); }, 60);
  }

  placeList.addEventListener('click', function (e) {
    var prim = e.target.closest('[data-td-primary]');
    var rm = e.target.closest('[data-td-remove]');
    if (!prim && !rm) return;
    var btn = prim || rm;
    var id = btn.getAttribute(prim ? 'data-td-primary' : 'data-td-remove');
    if (rm && !window.confirm(t('td_loc_remove_confirm'))) return;
    btn.disabled = true;
    post(API_PLACES, { action: prim ? 'set_primary' : 'delete', id: id }).then(function (res) {
      setPlaces(res.locations, res.primary);
      toast(res.message);
      if (rm && active === id) loadWeather(res.primary || 'farm');
      var focusTarget = placeList.querySelector('button') || locForm.elements.label;
      focusTarget.focus();
    }).catch(function (err) {
      btn.disabled = false;
      toast(err.message, true);
    });
  });

  function fillSelect(sel, items) {
    sel.innerHTML = '';
    var o = el('option', '', t('td_loc_choose'));
    o.value = '';
    sel.appendChild(o);
    items.forEach(function (name) { var opt = el('option', '', name); opt.value = name; sel.appendChild(opt); });
    sel.disabled = !items.length;
  }
  selCounty.addEventListener('change', function () {
    fillSelect(selSub, []);
    fillSelect(selWard, []);
    var county = selCounty.value;
    if (!county) return;
    var apply = function (subs) {
      if (selCounty.value !== county) return;
      fillSelect(selSub, subs.map(function (s) { return s.name; }));
    };
    if (unitsCache[county]) { apply(unitsCache[county]); return; }
    post(API_PLACES, { action: 'units', county: county }).then(function (res) {
      unitsCache[county] = res.subcounties || [];
      apply(unitsCache[county]);
    }).catch(function (err) { toast(err.message, true); });
  });
  selSub.addEventListener('change', function () {
    var subs = unitsCache[selCounty.value] || [];
    var hit = subs.filter(function (s) { return s.name === selSub.value; })[0];
    fillSelect(selWard, hit ? hit.wards : []);
  });

  // "Use my current location": one tap — no name, no Save. The server keeps a
  // single "My location" place, makes it open first, and we show its weather.
  var locating = false;
  function gpsMessage(text, isError) {
    gpsStatus.textContent = text;
    gpsStatus.classList.toggle('is-error', !!isError);
  }
  function useMyLocation(trigger) {
    if (locating) return;
    var buttons = [gpsBtn, trigger].filter(Boolean);
    var fail = function (msg) {
      locating = false;
      buttons.forEach(function (b) { b.disabled = false; });
      gpsMessage(msg, true);
      if (openSheetEl !== placeSheet) openPlaces(false);
      toast(msg, true);
    };
    if (!navigator.geolocation) { fail(t('td_loc_gps_fail')); return; }
    locating = true;
    buttons.forEach(function (b) { b.disabled = true; });
    gpsMessage(t('td_loc_gps_wait'));
    navigator.geolocation.getCurrentPosition(function (pos) {
      post(API_PLACES, {
        action: 'here', latitude: pos.coords.latitude.toFixed(5), longitude: pos.coords.longitude.toFixed(5)
      }, 15000).then(function (res) {
        locating = false;
        buttons.forEach(function (b) { b.disabled = false; });
        gpsMessage(gpsHint);
        setPlaces(res.locations, res.primary);
        toast(res.message || t('td_loc_here_saved'));
        if (openSheetEl === placeSheet) closeSheet();
        loadWeather(res.id);
      }).catch(function (err) { fail(err.message); });
    }, function () {
      fail(t('td_loc_gps_fail'));
    }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 300000 });
  }
  gpsBtn.addEventListener('click', function () { useMyLocation(null); });

  locForm.addEventListener('submit', function (e) {
    e.preventDefault();
    var f = locForm.elements;
    if (!f.label.value.trim()) { formError(locForm, t('td_err_label'), 'label'); return; }
    if (!f.county.value) { formError(locForm, t('td_err_county'), 'county'); return; }
    formError(locForm, '');
    var submit = locForm.querySelector('[type="submit"]');
    submit.disabled = true;
    post(API_PLACES, {
      action: 'create', label: f.label.value, county: f.county.value, subcounty: f.subcounty.value, ward: f.ward.value,
      latitude: f.latitude.value, longitude: f.longitude.value
    }, 15000).then(function (res) {
      locForm.reset();
      fillSelect(selSub, []);
      fillSelect(selWard, []);
      f.latitude.value = '';
      f.longitude.value = '';
      setPlaces(res.locations, res.primary);
      toast(res.message || t('td_loc_saved'));
      closeSheet();
      loadWeather(res.id);
    }).catch(function (err) {
      formError(locForm, err.message, err.payload && err.payload.field);
    }).finally(function () {
      var saved = places.filter(function (p) { return p.kind !== 'farm' && p.kind !== 'here'; }).length;
      submit.disabled = saved >= (boot.maxLocations || 8);
    });
  });

  // Deep links: farmer_dashboard.php#td-cal=2026-12-03 opens the drawer on
  // that day; #td-locs opens the weather places sheet (next-steps guidance).
  var m = /^#td-cal=(\d{4}-\d{2}-\d{2})$/.exec(location.hash || '');
  if (m) openCalendar(m[1]);
  else if (location.hash === '#td-locs') openPlaces(false);
})();
