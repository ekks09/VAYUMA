/* VAYUMA — live money module (2026-12-12 money UI spec §3.4). One owner of
   the numbers: dashboard gauge, breakdown sheet and ledger page all listen
   to `ledger:changed` and re-render from the same summary object. */
(function () {
  'use strict';
  var lastEtag = null;
  var lastSum = null;
  var pending = 0;
  var MINUS = '\u2212';

  function $(sel, root) { return (root || document).querySelector(sel); }
  function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
  function reduced() { return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches; }

  function kesShort(cents) {
    var sign = cents < 0 ? MINUS : (cents > 0 ? '+' : '');
    var abs = Math.floor(Math.abs(cents) / 100);
    if (abs >= 1000000) {
      var m = abs / 1000000;
      return sign + (m === Math.floor(m) ? m : m.toFixed(1)) + 'M';
    }
    return sign + abs.toLocaleString('en-KE');
  }
  function groupLen(cents) {
    return (cents < 0 ? MINUS : '+') + Math.floor(Math.abs(cents) / 100).toLocaleString('en-KE').length;
  }
  function centreClass(cents) {
    var len = ((cents < 0 ? MINUS : '+') + Math.floor(Math.abs(cents) / 100).toLocaleString('en-KE')).length;
    return len <= 7 ? 'is-full' : (len <= 9 ? 'is-mid' : 'is-compact');
  }
  function stateOf(sales, exp) {
    if (sales + exp <= 0) return { word: 'No records yet', key: 'none' };
    var net = sales - exp;
    if (net > 0) return { word: 'Profit', key: 'profit' };
    if (net < 0) return { word: 'Loss', key: 'loss' };
    return { word: 'Even', key: 'even' };
  }

  function arcs(sales, exp) {
    var C = 2 * Math.PI * 52, total = sales + exp;
    if (total <= 0) return [];
    var s = sales / total, e = exp / total;
    if (s > 0 && s < 0.03) { s = 0.03; e = 0.97; }
    if (e > 0 && e < 0.03) { e = 0.03; s = 0.97; }
    var both = sales > 0 && exp > 0, out = [], off = 0;
    [['sale', s], ['expense', e]].forEach(function (pair) {
      if (pair[1] <= 0) return;
      var len = C * pair[1];
      var dash = Math.max(0, len - (both ? 4 : 0));
      out.push({ type: pair[0], dash: dash, rest: C - dash, offset: off === 0 ? 0 : -off });
      off += len;
    });
    return out;
  }

  function countUp(el, fromCents, toCents) {
    if (!el) return;
    el.className = el.className.replace(/is-(full|mid|compact)/g, '').trim() + ' ' + centreClass(toCents);
    if (reduced() || fromCents === toCents) { el.textContent = kesShort(toCents); return; }
    var t0 = performance.now();
    function step(t) {
      var k = Math.min(1, (t - t0) / 450);
      var eased = 1 - Math.pow(1 - k, 3);
      el.textContent = kesShort(Math.round(fromCents + (toCents - fromCents) * eased));
      if (k < 1) requestAnimationFrame(step);
      else el.textContent = kesShort(toCents);
    }
    requestAnimationFrame(step);
  }

  function renderGauges(sum) {
    var sales = sum.sales.cents, exp = sum.expenses.cents, net = sum.net_cents;
    var st = stateOf(sales, exp);
    $all('.gauge').forEach(function (g) {
      var netEl = $('[data-net]', g), stateEl = $('[data-state]', g);
      var prev = parseInt(netEl && netEl.getAttribute('data-cents') || '0', 10);
      if (netEl) netEl.setAttribute('data-cents', String(net));
      countUp(netEl, prev, net);
      if (stateEl) stateEl.textContent = st.word;
      var segs = arcs(sales, exp);
      var circles = $all('.seg', g);
      // Reuse existing circles; sales first.
      segs.forEach(function (a, i) {
        var c = circles[i];
        if (!c) {
          c = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
          c.setAttribute('cx', '70'); c.setAttribute('cy', '70'); c.setAttribute('r', '52');
          c.setAttribute('fill', 'none'); c.setAttribute('stroke-width', '14');
          c.setAttribute('stroke-linecap', 'butt');
          var grp = g.querySelector('svg > g');
          if (grp) grp.appendChild(c);
        }
        c.setAttribute('class', 'seg seg--' + a.type);
        c.setAttribute('stroke', a.type === 'sale' ? '#10B981' : '#F59E0B');
        c.setAttribute('stroke-dasharray', a.dash.toFixed(2) + ' ' + a.rest.toFixed(2));
        c.setAttribute('stroke-dashoffset', a.offset.toFixed(2));
      });
      for (var j = segs.length; j < circles.length; j++) circles[j].remove();
    });
  }

  function renderLegends(sum) {
    $all('[data-money-sales-val]').forEach(function (e) { e.textContent = 'KES\u00a0' + Math.floor(sum.sales.cents / 100).toLocaleString('en-KE'); });
    $all('[data-money-expenses-val]').forEach(function (e) { e.textContent = 'KES\u00a0' + Math.floor(sum.expenses.cents / 100).toLocaleString('en-KE'); });
    var dashboardBalance = document.querySelector('[data-money-card][data-ledger-period] [data-money-balance]');
    if (dashboardBalance) dashboardBalance.textContent = 'KES\u00a0' + Math.floor(sum.net_cents / 100).toLocaleString('en-KE');
    $all('[data-money-recovery]').forEach(function (e) {
      e.textContent = (e.getAttribute('data-pattern') || 'You have earned back %d% of your costs').replace('%d', String(sum.recovery_pct));
    });
    $all('[data-money-waiting]').forEach(function (e) { e.hidden = pending <= 0; $('[data-money-waiting-count]', e) && ($('[data-money-waiting-count]', e).textContent = String(pending)); });
    $all('[data-net-live]').forEach(function (e) {
      e.textContent = 'Net is now ' + (sum.net_cents < 0 ? 'minus ' : 'plus ') + 'KES ' + Math.floor(Math.abs(sum.net_cents) / 100).toLocaleString('en-KE');
    });
  }

  document.addEventListener('vayuma:queuesynced', function (event) {
    if (!event.detail || event.detail.url !== 'api/ledger/entry.php') return;
    pending = Math.max(0, pending - 1);
    if (lastSum) renderLegends(lastSum);
    else if (pending === 0) $all('[data-money-waiting]').forEach(function (el) { el.hidden = true; });
  });

  function renderAll(sum) {
    var cashCard = document.querySelector('[data-money-card][data-ledger-period]');
    var desiredPeriod = cashCard ? (cashCard.getAttribute('data-ledger-period') || 'all') : 'all';
    if (cashCard && sum && sum.period && sum.period !== desiredPeriod) { refreshSummary(); return; }
    lastSum = sum;
    if (sum && sum.etag) lastEtag = sum.etag;
    renderGauges(sum);
    renderLegends(sum);
    document.dispatchEvent(new CustomEvent('ledger:changed', { detail: sum }));
  }

  /* ---------- quiet summary refresh; retain visible figures on failure ----- */
  var summaryRefreshBusy = false;
  var pageLoadedAt = new Date();
  function summaryStatus(message, failed) {
    var nodes = $all('[data-ledger-refresh-status]');
    nodes.forEach(function (node) {
      node.textContent = '';
      node.hidden = !message;
      if (!message) return;
      var text = document.createElement('span');
      text.textContent = message;
      node.appendChild(text);
      if (failed) {
        var retry = document.createElement('button');
        retry.type = 'button';
        retry.textContent = document.documentElement.lang.toLowerCase().indexOf('sw') === 0 ? 'Jaribu tena' : 'Try again';
        retry.addEventListener('click', refreshSummary);
        node.appendChild(retry);
      }
      node.setAttribute('role', failed ? 'status' : 'status');
      node.setAttribute('aria-live', 'polite');
    });
  }
  function hasSavedFigures() {
    var value = document.querySelector('[data-money-balance]');
    return !!(value && value.textContent.trim() && value.textContent.trim() !== '—');
  }
  function summaryFailure(code, status) {
    var base = window.VayumaFeedback
      ? window.VayumaFeedback.failureText(code, status)
      : 'We couldn’t refresh your figures just now.';
    var locale = document.documentElement.lang.toLowerCase().indexOf('sw') === 0 ? 'sw-KE' : 'en-KE';
    var loaded = pageLoadedAt.toLocaleString(locale, { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });
    return (document.documentElement.lang.toLowerCase().indexOf('sw') === 0
      ? base + ' Tunaonyesha takwimu zilizothibitishwa mwisho ' + loaded + '.'
      : base + ' Showing figures last confirmed at ' + loaded + '.');
  }
  function refreshSummary() {
    if (!window.fetch || summaryRefreshBusy) return Promise.resolve();
    summaryRefreshBusy = true;
    var cashCard = document.querySelector('[data-money-card][data-ledger-period]');
    var period = cashCard ? (cashCard.getAttribute('data-ledger-period') || 'all') : 'all';
    var url = 'api/ledger/summary.php?period=' + encodeURIComponent(period) + (window.VAYUMA_FARM_ID ? '&farm_id=' + window.VAYUMA_FARM_ID : '');
    return fetch(url, { headers: lastEtag ? { 'If-None-Match': lastEtag } : {}, credentials: 'same-origin' })
      .then(function (r) {
        if (r.status === 304) { pageLoadedAt = new Date(); summaryStatus('', false); return { unchanged: true }; }
        return r.json().catch(function () { return {}; }).then(function (j) { return { response: r, json: j }; });
      })
      .then(function (result) {
        if (result && result.unchanged) return;
        var j = result && result.json;
        if (result && result.response.ok && j && j.ok) { pageLoadedAt = new Date(); renderAll(j); summaryStatus('', false); return; }
        if (hasSavedFigures()) summaryStatus(summaryFailure(j && j.code, result && result.response.status), true);
      })
      .catch(function () {
        if (hasSavedFigures()) summaryStatus(summaryFailure('offline', 0), true);
      })
      .then(function () { summaryRefreshBusy = false; }, function () { summaryRefreshBusy = false; });
  }
  document.addEventListener('visibilitychange', function () { if (!document.hidden) refreshSummary(); });
  window.addEventListener('online', function () { refreshSummary(); });

  /* ---------- sheets (§5, §7): open/close/backdrop/popstate ---------- */
  function openSheet(id) {
    var dlg = document.getElementById(id);
    if (!dlg || typeof dlg.showModal !== 'function') return;
    dlg.showModal();
    try { history.pushState({ sheet: id }, ''); } catch (e) {}
  }
  function closeSheet(dlg) {
    if (dlg && dlg.open) dlg.close();
    try { if (history.state && history.state.sheet) history.back(); } catch (e) {}
  }
  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!(t instanceof Element)) return;
    var opener = t.closest('[data-money-gauge]');
    if (opener) { ev.preventDefault(); openSheet('money-breakdown'); return; }
    var entryOpen = t.closest('[data-entry-open]');
    if (entryOpen) {
      ev.preventDefault();
      presetType(entryOpen.getAttribute('data-entry-open') || 'expense');
      openSheet('ledger-entry');
      return;
    }
    var closer = t.closest('[data-sheet-close]');
    if (closer) { ev.preventDefault(); closeSheet(closer.closest('dialog')); return; }
    if (t.classList && t.classList.contains('sheet')) { closeSheet(t); }
  });
  window.addEventListener('popstate', function () {
    $all('dialog.sheet[open]').forEach(function (d) { d.close(); });
  });

  /* ---------- entry sheet (§7) ---------- */
  var entryType = 'expense';
  function presetType(type) {
    entryType = type === 'sale' ? 'sale' : 'expense';
    $all('[data-entry-type]').forEach(function (b) {
      var on = b.getAttribute('data-entry-type') === entryType;
      b.classList.toggle('is-on', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    var input = $('[data-entry-type-input]');
    if (input) input.value = entryType;
    var idInput = $('[data-entry-id]');
    if (idInput && entryType !== idInput.getAttribute('data-keep')) idInput.value = '';
    var saleOnly = $('[data-entry-sale-only]');
    if (saleOnly) saleOnly.hidden = entryType !== 'sale';
    var save = $('[data-entry-save]');
    if (save) {
      save.textContent = entryType === 'sale' ? (save.getAttribute('data-label-sale') || 'Save sale') : (save.getAttribute('data-label-expense') || 'Save expense');
      save.classList.toggle('btn--gold', entryType === 'sale');
      save.classList.toggle('btn--primary', entryType !== 'sale');
    }
  }
  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!(t instanceof Element)) return;
    var typeBtn = t.closest('[data-entry-type]');
    if (typeBtn) { presetType(typeBtn.getAttribute('data-entry-type')); return; }
    var chip = t.closest('[data-cat]');
    if (chip) {
      $all('[data-cat]').forEach(function (c) { c.classList.remove('is-on'); });
      chip.classList.add('is-on');
      var catInput = $('[data-entry-cat-input]');
      if (catInput) catInput.value = chip.getAttribute('data-cat') || 'other';
      return;
    }
    var pay = t.closest('[data-pay]');
    if (pay) {
      $all('[data-pay]').forEach(function (c) { c.classList.remove('is-on'); });
      pay.classList.add('is-on');
      var payInput = $('[data-entry-pay-input]');
      if (payInput) payInput.value = pay.getAttribute('data-pay') || '';
    }
  });

  function uuid() {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
      var r = Math.random() * 16 | 0;
      return (c === 'x' ? r : (r & 3 | 8)).toString(16);
    });
  }
  function snack(text, actionLabel, onAction) {
    var old = $('.snackbar'); if (old && old.parentNode) old.parentNode.removeChild(old);
    var bar = document.createElement('div');
    bar.className = 'snackbar'; bar.setAttribute('role', 'status');
    var span = document.createElement('span'); span.textContent = text;
    bar.appendChild(span);
    if (actionLabel && onAction) {
      var btn = document.createElement('button');
      btn.type = 'button'; btn.className = 'btn btn--tonal'; btn.style.minHeight = '36px';
      btn.textContent = actionLabel;
      btn.addEventListener('click', function () { if (bar.parentNode) bar.parentNode.removeChild(bar); onAction(); });
      bar.appendChild(btn);
    }
    document.body.appendChild(bar);
    setTimeout(function () { if (bar.parentNode) bar.parentNode.removeChild(bar); }, 5000);
  }

  function validateAmount(raw) {
    var v = String(raw || '').replace(/[^\d.]/g, '');
    if (!v || !/^\d+(\.\d{1,2})?$/.test(v)) return null;
    var n = parseFloat(v);
    if (!(n > 0) || n > 9999999.99) return null;
    return v;
  }

  var form = $('[data-ledger-entry-form]');
  if (form) {
    var amountInput = $('[data-entry-amount]', form);
    var saveBtn = $('[data-entry-save]', form);
    if (saveBtn) {
      saveBtn.setAttribute('data-label-expense', saveBtn.textContent);
      saveBtn.setAttribute('data-label-sale', saveBtn.getAttribute('data-label-sale') || (document.documentElement.getAttribute('data-lang') === 'sw' ? 'Hifadhi mauzo' : 'Save sale'));
    }
    if (amountInput) {
      amountInput.addEventListener('input', function () {
        var ok = validateAmount(amountInput.value) !== null;
        if (saveBtn) saveBtn.disabled = !ok;
        var err = $('[data-entry-amount-err]', form);
        if (err) err.textContent = amountInput.value && !ok ? (form.getAttribute('data-msg-amount') || 'Enter an amount above 0 (max 2 decimals).') : '';
      });
    }
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var amount = validateAmount(amountInput && amountInput.value);
      if (!amount) return;
      var fd = new FormData(form);
      var payload = {
        type: fd.get('type') || 'expense',
        farm_id: parseInt(fd.get('farm_id') || '0', 10),
        amount: amount,
        category: fd.get('category') || 'other',
        crop_id: parseInt(fd.get('crop_id') || '0', 10),
        quantity: fd.get('quantity') || null,
        unit: fd.get('unit') || '',
        occurred_on: fd.get('occurred_on') || '',
        payment_method: fd.get('payment_method') || '',
        note: fd.get('note') || '',
        client_uuid: fd.get('client_uuid') || uuid(),
        id: parseInt(fd.get('entry_id') || '0', 10) || undefined,
        csrf_token: form.getAttribute('data-csrf') || ''
      };
      var originalSaveLabel = saveBtn ? saveBtn.textContent : '';
      if (saveBtn) { saveBtn.disabled = true; saveBtn.setAttribute('aria-busy', 'true'); saveBtn.textContent = saveBtn.getAttribute('data-saving') || 'Saving…'; }
      var announce = function (text, isError) {
        var status = $('[data-ledger-save-status]', form);
        if (!status) {
          status = document.createElement('p');
          status.setAttribute('data-ledger-save-status', '');
          status.setAttribute('aria-live', 'polite');
          form.appendChild(status);
        }
        if (window.VayumaFeedback) window.VayumaFeedback.setStatus(status, text, isError ? 'error' : 'saved');
        else status.textContent = text;
      };
      var userFailure = function (code, status) {
        return window.VayumaFeedback
          ? window.VayumaFeedback.failureText(code, status)
          : 'We couldn’t save this entry. Your details are still here; please try again.';
      };
      var finishConfirmed = function (summary) {
        presetType(payload.type);
        if (amountInput) amountInput.value = '';
        var uuidInput = $('[name="client_uuid"]', form);
        if (uuidInput) uuidInput.value = uuid();
        closeSheet($('#ledger-entry'));
        if (summary && summary.ok !== false && summary.sales && summary.expenses) renderAll(summary);
        else refreshSummary();
        var label = payload.type === 'sale'
          ? (form.getAttribute('data-msg-added-sale') || 'Sale added')
          : (form.getAttribute('data-msg-added-expense') || 'Expense added');
        snack(label, form.getAttribute('data-msg-undo') || 'Undo', function () {
          fetch('api/ledger/entry.php', {
            method: 'DELETE', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ type: payload.type, id: summary && summary.entry ? summary.entry.id : 0, farm_id: payload.farm_id, csrf_token: payload.csrf_token })
          }).then(function (r) { return r.ok ? r.json() : null; }).then(function (j) { if (j && j.ok && j.summary) renderAll(j.summary); else refreshSummary(); }).catch(function () { refreshSummary(); });
        });
        if (saveBtn) { saveBtn.disabled = false; saveBtn.removeAttribute('aria-busy'); saveBtn.textContent = originalSaveLabel; presetType(payload.type); }
      };
      var finishQueued = function () {
        pending += 1;
        if (lastSum) renderLegends(lastSum);
        else $all('[data-money-waiting]').forEach(function (el) {
          el.hidden = false;
          var count = $('[data-money-waiting-count]', el);
          if (count) count.textContent = String(pending);
        });
        presetType(payload.type);
        if (amountInput) amountInput.value = '';
        var uuidInput = $('[name="client_uuid"]', form);
        if (uuidInput) uuidInput.value = uuid();
        closeSheet($('#ledger-entry'));
        announce(form.getAttribute('data-msg-queued') || 'Saved on this device. It will sync when you’re back online.', false);
        snack(form.getAttribute('data-msg-queued') || 'Saved on this device. It will sync when you’re back online.');
        if (saveBtn) { saveBtn.disabled = false; saveBtn.removeAttribute('aria-busy'); saveBtn.textContent = originalSaveLabel; presetType(payload.type); }
      };
      var finishFailed = function (code, status) {
        announce(userFailure(code, status), true);
        if (saveBtn) { saveBtn.disabled = false; saveBtn.removeAttribute('aria-busy'); saveBtn.textContent = originalSaveLabel; }
      };

      fetch('api/ledger/entry.php', {
        method: payload.id ? 'PATCH' : 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'Idempotency-Key': payload.client_uuid },
        body: JSON.stringify(payload)
      }).then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (j) { return { response: r, json: j }; });
      }).then(function (result) {
        var j = result.json;
        if (result.response.ok && j && j.ok) { finishConfirmed(j.summary); return; }
        var status = result.response.status;
        var code = j && j.error && j.error.code;
        // Idempotent entries may be queued for transient failures only. Auth
        // and validation failures stay in the open form for correction/retry.
        if ((status === 0 || status >= 500) && window.VayumaQueue && VayumaQueue.enqueue) {
          return VayumaQueue.enqueue('api/ledger/entry.php', payload).then(function (key) {
            if (key) finishQueued(); else finishFailed(code || 'server', status);
          });
        }
        finishFailed(code || 'server', status);
      }).catch(function () {
        if (window.VayumaQueue && VayumaQueue.enqueue) {
          VayumaQueue.enqueue('api/ledger/entry.php', payload).then(function (key) {
            if (key) finishQueued(); else finishFailed('offline', 0);
          }).catch(function () { finishFailed('offline', 0); });
        } else finishFailed('offline', 0);
      });
    });
  }

  /* waiting badge opens the sync queue sheet (pending list, Retry/Delete) */
  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!(t instanceof Element)) return;
    if (t.closest('[data-money-waiting]')) {
      ev.preventDefault();
      snack((form && form.getAttribute('data-msg-waiting')) || 'Entries will sync when you are back online.');
    }
  });

  function openEntry(type, data) {
    presetType(type || 'expense');
    var idInput = $('[data-entry-id]');
    if (idInput) idInput.value = (data && data.id) ? String(data.id) : '';
    var a = $('[data-entry-amount]'); if (a && data && data.amount) a.value = data.amount;
    if (data && data.category) {
      var cat = $('[data-entry-cat-input]');
      if (cat) cat.value = data.category;
      $all('[data-cat]').forEach(function (c) { c.classList.toggle('is-on', c.getAttribute('data-cat') === data.category); });
    }
    var crop = $('[name="crop_id"]');
    if (crop && data && data.crop_id) crop.value = String(data.crop_id);
    var note = $('[name="note"]'); if (note && data && data.note) note.value = data.note;
    var date = $('[name="occurred_on"]'); if (date && data && data.occurred_on) date.value = data.occurred_on;
    var sv = $('[data-entry-save]'); if (sv) sv.disabled = false;
    openSheet('ledger-entry');
  }
  window.VayumaLedger = { refresh: refreshSummary, render: renderAll, openEntry: openEntry, summary: function () { return lastSum; } };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', refreshSummary);
  else refreshSummary();
})();
