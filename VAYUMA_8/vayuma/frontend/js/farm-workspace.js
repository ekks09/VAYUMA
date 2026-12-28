/* VAYUMA — farmer workspace interactions (Step 2).
 * Honest offline status, farm selector navigation, safe confirmations and
 * conditional fields for enterprise forms. No data is stored client-side. */
(function () {
  'use strict';

  /* ---------- Honest offline indicator ---------- */
  var net = document.getElementById('vaNetStatus');
  if (net) {
    var show = function (online) {
      net.classList.toggle('is-visible', !online);
      net.classList.toggle('va-netstatus--online', online);
      net.textContent = online ? 'Back online.' : 'You are offline. Pages will not load or save until you reconnect — nothing is lost.';
    };
    var update = function () { show(navigator.onLine); };
    window.addEventListener('offline', function () { show(false); });
    window.addEventListener('online', function () { show(true); setTimeout(function () { show(true); net.classList.remove('is-visible'); }, 2500); });
    if (!navigator.onLine) update();
  }

  /* ---------- Farm selector: navigate on change (noscript button fallback) ---------- */
  var farmSelect = document.getElementById('fwFarmSelect');
  if (farmSelect) {
    farmSelect.addEventListener('change', function () {
      var base = farmSelect.dataset.base || 'farmer_dashboard.php';
      var id = farmSelect.value;
      if (!id) return;
      var sep = base.indexOf('?') === -1 ? '?' : '&';
      window.location.href = base + sep + 'farm_id=' + encodeURIComponent(id);
    });
  }

  /* ---------- Confirmation for destructive actions ---------- */
  document.querySelectorAll('[data-confirm]').forEach(function (el) {
    el.addEventListener('click', function (event) {
      if (!window.confirm(el.getAttribute('data-confirm'))) {
        event.preventDefault();
        event.stopPropagation();
      }
    });
  });

  /* Crop action menus are mobile bottom sheets; keep one open and dismiss it
     with Escape or a tap outside the sheet. Native details remain the fallback. */
  var cropPage = document.querySelector('.fw-crops-page');
  if (cropPage) {
    var openSheet = function (sheet) {
      if (!sheet) return;
      if (typeof sheet.showModal === 'function') sheet.showModal(); else sheet.setAttribute('open', '');
    };
    cropPage.querySelectorAll('[data-sheet-open]').forEach(function (button) {
      button.addEventListener('click', function () { openSheet(document.getElementById(button.getAttribute('data-sheet-open'))); });
    });
    cropPage.querySelectorAll('.fw-sheet').forEach(function (sheet) {
      sheet.querySelectorAll('[data-sheet-close]').forEach(function (button) {
        button.addEventListener('click', function () { if (sheet.close) sheet.close(); else sheet.removeAttribute('open'); });
      });
      sheet.addEventListener('click', function (event) {
        if (event.target === sheet && sheet.close) sheet.close();
      });
    });
    var addSheet = document.getElementById('add-crop');
    if (addSheet && addSheet.open && typeof addSheet.showModal === 'function' && !addSheet.matches(':modal')) {
      addSheet.removeAttribute('open');
      openSheet(addSheet);
    }

    cropPage.querySelectorAll('[data-remove-open]').forEach(function (button) {
      button.addEventListener('click', function () {
        var confirm = button.parentElement.querySelector('.fw-remove-confirm');
        if (confirm) confirm.hidden = false;
        button.hidden = true;
      });
    });
    cropPage.querySelectorAll('[data-remove-cancel]').forEach(function (button) {
      button.addEventListener('click', function () {
        var form = button.closest('[data-remove-crop]');
        if (!form) return;
        var trigger = form.querySelector('[data-remove-open]');
        var confirm = form.querySelector('.fw-remove-confirm');
        if (trigger) trigger.hidden = false;
        if (confirm) confirm.hidden = true;
      });
    });

    /* Stage saves are server-confirmed: the card only changes after the
       server confirms the write. A failed or stale save keeps the last
       confirmed stage, shows the reason, and never advances the farmer. */
    var toast = cropPage.querySelector('[data-stage-toast]');
    var toastTimer = 0;
    function showToast(text, isError) {
      if (!toast) return;
      window.clearTimeout(toastTimer);
      toast.replaceChildren(document.createTextNode(text));
      toast.classList.toggle('is-error', !!isError);
      toast.hidden = false;
      toastTimer = window.setTimeout(function () { toast.hidden = true; }, isError ? 8000 : 4000);
    }
    function parseCard(card) {
      try {
        return { labels: JSON.parse(card.getAttribute('data-stage-labels') || '[]'), keys: JSON.parse(card.getAttribute('data-stage-keys') || '[]') };
      } catch (error) { return null; }
    }
    function updateCard(card, index) {
      var parsed = parseCard(card);
      if (!parsed) return;
      var labels = parsed.labels, keys = parsed.keys;
      index = Math.max(0, Math.min(labels.length - 1, index));
      card.dataset.stageIndex = String(index);
      var locked = card.dataset.locked === '1';
      var busy = card.dataset.pending === '1';
      var current = card.querySelector('[data-stage-current]');
      var count = card.querySelector('[data-stage-count]');
      if (current) current.textContent = labels[index];
      if (count) count.textContent = 'Step ' + (index + 1) + ' of ' + labels.length;
      card.querySelectorAll('.fw-growth__track i').forEach(function (segment, step) {
        segment.classList.toggle('is-done', step < index);
        segment.classList.toggle('is-active', step === index);
      });
      card.querySelectorAll('.fw-growth__labels span').forEach(function (label, step) { label.classList.toggle('is-active', step === index); });
      var back = card.querySelector('.fw-stage-back');
      var next = card.querySelector('[data-stage-next]');
      var backForm = card.querySelector('[data-stage-direction="back"] input[name="stage"]');
      var nextForm = card.querySelector('[data-stage-direction="next"] input[name="stage"]');
      if (back) back.disabled = index === 0 || locked || busy;
      if (next) {
        next.disabled = index >= labels.length - 1 || locked || busy;
        next.textContent = 'Next';
      }
      if (backForm) backForm.value = index > 0 ? keys[index - 1] : '';
      if (nextForm) nextForm.value = index < keys.length - 1 ? keys[index + 1] : '';
      card.setAttribute('aria-busy', busy ? 'true' : 'false');
    }
    function makeKey() { return (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'crop-' + Date.now() + '-' + Math.random().toString(36).slice(2, 12); }
    function stageRequest(card, targetIndex) {
      var parsed = parseCard(card);
      if (!parsed) return;
      if (card.dataset.locked === '1') {
        showToast('This crop\'s growth stage is locked, so it cannot be changed here. Contact the VAYUMA Administrator for changes.', true);
        return;
      }
      /* One save at a time per crop: rapid clicks cannot race or double-apply. */
      if (card.dataset.pending === '1') return;
      if (targetIndex < 0 || targetIndex >= parsed.keys.length) return;
      var form = card.querySelector('[data-stage-direction="next"]') || card.querySelector('[data-stage-direction="back"]');
      if (!form) return;
      var body = new FormData(form);
      body.set('action', 'set_stage');
      body.set('stage', parsed.keys[targetIndex]);
      body.set('expected_stage', card.dataset.storedStage || '');
      var key = makeKey();
      body.set('idempotency_key', key);
      /* Display labels only, for the recovery panel if this change is later rejected. */
      var fromIndex = parseInt(card.dataset.stageIndex || '0', 10);
      var meta = { crop_name: card.dataset.cropName || '', from_label: parsed.labels[fromIndex] || '', to_label: parsed.labels[targetIndex] || '' };
      var queue = window.vayumaOfflineQueue;
      var queueable = !!(queue && typeof queue.enqueueForm === 'function');
      /* One outcome per tap: queued (one toast) or sent online (one toast). Never both. */
      var queueIt = function (reason) {
        var payload = {};
        body.forEach(function (v, k) { if (typeof v === 'string') payload[k] = v; });
        payload.client_request_uuid = key;
        var saved = queue.enqueueForm(form, payload, meta);
        card.dataset.pending = '0';
        updateCard(card, parseInt(card.dataset.stageIndex || '0', 10));
        if (saved) showToast(reason + ' Saved on this device. It will sync when you reconnect.', false);
        else showToast('Could not save this stage change on this device. Your previous stage is unchanged.', true);
        return saved;
      };
      if (navigator.onLine === false && queueable) { queueIt('You are offline.'); return; }
      card.dataset.pending = '1';
      updateCard(card, parseInt(card.dataset.stageIndex || '0', 10));
      showToast('Saving ' + (card.dataset.cropName || 'crop') + '…', false);
      fetch('api/field_action.php', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (response) {
          return response.json().catch(function () { return { ok: false, error: 'Unexpected response from the server.' }; })
            .then(function (data) { return { status: response.status, data: data }; });
        })
        .then(function (res) {
          var data = res.data || {};
          if (data.ok) {
            card.dataset.storedStage = parsed.keys[targetIndex];
            updateCard(card, targetIndex);
            showToast((card.dataset.cropName || 'Crop') + ' moved to ' + parsed.labels[targetIndex] + '. Saved.', false);
            return;
          }
          if (res.status === 409 || res.status === 423) {
            /* Resync to what the server actually stores. */
            if (typeof data.stage === 'string') card.dataset.storedStage = data.stage;
            if (res.status === 423) card.dataset.locked = '1';
            var idx = parsed.keys.indexOf(typeof data.stage === 'string' ? data.stage : '');
            if (idx >= 0) updateCard(card, idx);
          }
          showToast(data.error || 'Could not save the stage change. Your previous stage is unchanged.', true);
        })
        .catch(function () {
          /* Network failure after the request was sent: the queue replays it with the same key,
             so the server applies it at most once. */
          if (queueable) { queueIt('The connection dropped.'); return; }
          showToast('Could not save. Check your connection and try again. Your previous stage is unchanged.', true);
        })
        .then(function () {
          card.dataset.pending = '0';
          updateCard(card, parseInt(card.dataset.stageIndex || '0', 10));
        });
    }
    /* ---------- Recovery for rejected stage saves ----------
     * Rejected changes stay in the canonical queue (needs_attention). The farmer
     * sees why each one was not applied and chooses: check the crop again, or
     * discard. A retry never happens without a fresh server check and an explicit
     * confirmation. Locks are never bypassed: a locked crop offers discard only. */
    var recovery = cropPage.querySelector('[data-recovery]');
    var recoveryList = recovery ? recovery.querySelector('[data-recovery-list]') : null;
    var recoveryCount = recovery ? recovery.querySelector('[data-recovery-count]') : null;
    var queue = window.vayumaOfflineQueue;
    var REASONS = {
      stale: "The crop's stage changed elsewhere, so this change was not applied.",
      locked: 'This crop is locked at its growth stage, so this change cannot be saved.',
      invalid: "This change does not fit the crop's current stage, so it was not applied.",
      auth: 'Your sign-in expired, so this change was not saved.',
      unconfirmed: "We could not confirm whether this change was saved. Check the crop's current stage before you try again."
    };
    var CAN_CHECK = { stale: true, auth: true, unconfirmed: true };
    function isStageOp(item) {
      return item.endpoint === 'update_farm_crops' && !!item.payload && item.payload.action === 'set_stage';
    }
    function el(tag, className, text) {
      var node = document.createElement(tag);
      if (className) node.className = className;
      if (text !== undefined) node.textContent = text;
      return node;
    }
    function button(text, className, onClick) {
      var b = el('button', className, text);
      b.type = 'button';
      b.addEventListener('click', onClick);
      return b;
    }
    function countText(n) { return n === 1 ? '1 change needs attention' : n + ' changes need attention'; }
    function renderRecovery() {
      if (!recovery || !queue || !recoveryList) return;
      var items = queue.attention().filter(isStageOp);
      recoveryList.replaceChildren();
      recovery.hidden = items.length === 0;
      if (recoveryCount) recoveryCount.textContent = countText(items.length);
      items.forEach(function (item) { recoveryList.appendChild(renderItem(item)); });
    }
    function renderItem(item) {
      var key = queue.keyOf(item);
      var meta = item.meta || {};
      var cat = queue.classify(item);
      var li = el('li', 'fw-recovery__item');
      li.setAttribute('data-recovery-key', key);
      li.appendChild(el('strong', 'fw-recovery__title', meta.crop_name || 'Crop'));
      var change = meta.from_label && meta.to_label
        ? 'Planned change: ' + meta.from_label + ' → ' + meta.to_label
        : 'Planned stage: ' + (meta.to_label || 'unknown');
      li.appendChild(el('p', 'fw-recovery__change', change));
      li.appendChild(el('p', 'fw-recovery__reason', REASONS[cat] || REASONS.unconfirmed));
      var status = el('p', 'fw-recovery__status');
      status.setAttribute('role', 'status');
      li.appendChild(status);
      var detail = el('div', 'fw-recovery__detail');
      li.appendChild(detail);
      var actions = el('div', 'fw-recovery__actions');
      if (CAN_CHECK[cat]) actions.appendChild(button('Check and try again', 'va-btn va-btn--outline va-btn--sm', function () { checkCurrent(item, li); }));
      actions.appendChild(button('Discard change', 'va-btn va-btn--outline va-btn--sm fw-recovery__discard', function () { confirmDiscard(item, li); }));
      li.appendChild(actions);
      return li;
    }
    function setItemStatus(li, text) {
      var status = li.querySelector('.fw-recovery__status');
      if (status) status.textContent = text || '';
    }
    function setBusy(li, busy) {
      li.querySelectorAll('button').forEach(function (b) { b.disabled = busy; });
    }
    function confirmDiscard(item, li) {
      var detail = li.querySelector('.fw-recovery__detail');
      detail.replaceChildren();
      detail.appendChild(el('p', 'fw-recovery__confirm', 'Discard this change? The crop keeps the stage it has now.'));
      var row = el('div', 'fw-recovery__actions');
      row.appendChild(button('Yes, discard', 'va-btn va-btn--primary va-btn--sm', function () {
        if (queue.discard(queue.keyOf(item))) {
          renderRecovery();
          showToast('Change discarded.', false);
        } else {
          setItemStatus(li, 'This change was already resolved. Refresh the page.');
        }
      }));
      row.appendChild(button('Keep it', 'va-btn va-btn--outline va-btn--sm', function () { detail.replaceChildren(); }));
      detail.appendChild(row);
    }
    function checkCurrent(item, li) {
      var key = queue.keyOf(item);
      var farmId = String((item.payload && item.payload.farm_id) || '');
      var cropId = String((item.payload && item.payload.crop_id) || '');
      setBusy(li, true);
      setItemStatus(li, 'Checking the current stage…');
      fetch('crops_enterprises.php?farm_id=' + encodeURIComponent(farmId), {
        credentials: 'same-origin', redirect: 'follow', headers: { 'Accept': 'text/html' }
      }).then(function (response) {
        if (!response.ok || /login\.php/i.test(response.url || '')) throw new Error('signed-out');
        return response.text();
      }).then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var card = doc.querySelector('[data-crop-card][data-crop-id="' + cropId.replace(/[^0-9]/g, '') + '"]');
        var csrf = doc.querySelector('input[name="csrf_token"]');
        if (!card || !csrf || !csrf.value) {
          queue.update(key, { attention_status: 422 });
          setBusy(li, false);
          renderRecovery();
          return;
        }
        var stored = card.dataset.storedStage || '';
        var labels = [];
        var keys = [];
        try {
          labels = JSON.parse(card.getAttribute('data-stage-labels') || '[]');
          keys = JSON.parse(card.getAttribute('data-stage-keys') || '[]');
        } catch (error) { labels = []; keys = []; }
        var labelOf = function (k) { var i = keys.indexOf(k); return i >= 0 ? labels[i] : (k || 'not set yet'); };
        if (card.dataset.locked === '1') {
          queue.update(key, { attention_status: 423, attention_stage: stored });
          setBusy(li, false);
          renderRecovery();
          return;
        }
        if (stored === item.payload.stage) {
          // The server already holds the farmer's chosen stage: nothing to apply.
          queue.discard(key);
          renderRecovery();
          showToast((item.meta && item.meta.crop_name ? item.meta.crop_name : 'Crop') + ' is already at that stage.', false);
          return;
        }
        var detail = li.querySelector('.fw-recovery__detail');
        detail.replaceChildren();
        detail.appendChild(el('p', 'fw-recovery__confirm', 'Current stage: ' + labelOf(stored) + '. Your change will move the crop to ' + ((item.meta && item.meta.to_label) || labelOf(item.payload.stage)) + '.'));
        var row = el('div', 'fw-recovery__actions');
        row.appendChild(button('Apply my change', 'va-btn va-btn--primary va-btn--sm', function () {
          var payload = Object.assign({}, item.payload, { expected_stage: stored, csrf_token: csrf.value });
          if (queue.requeue(key, payload, item.meta)) {
            setItemStatus(li, 'Sending…');
            queue.replay().then(renderRecovery);
          }
        }));
        row.appendChild(button('Discard change', 'va-btn va-btn--outline va-btn--sm fw-recovery__discard', function () { confirmDiscard(item, li); }));
        detail.appendChild(row);
        setItemStatus(li, '');
        setBusy(li, false);
        li.querySelectorAll('.fw-recovery__actions')[0].hidden = true;
      }).catch(function (error) {
        setBusy(li, false);
        setItemStatus(li, error && error.message === 'signed-out'
          ? 'Sign in again to check this change. It is still kept on this device.'
          : 'Could not check the crop right now. Your change is still kept on this device.');
      });
    }
    renderRecovery();

    /* Replay results from the canonical queue. */
    document.addEventListener('vayuma:offline-queue-replayed', function (event) {
      var d = (event && event.detail) || {};
      renderRecovery();
      if (d.needs_attention > 0) showToast(d.needs_attention + ' saved crop change(s) were not applied and need review. Refresh the page to see the current stages.', true);
      else if (d.synced > 0) showToast(d.synced + ' saved crop change(s) synced. Refresh the page to see the current stages.', false);
    });

    cropPage.querySelectorAll('[data-stage-form]').forEach(function (form) {
      form.addEventListener('submit', function (event) {
        if (!window.fetch) return;
        event.preventDefault();
        var card = form.closest('[data-crop-card]');
        if (!card && form.dataset.cropCardId) card = cropPage.querySelector('[data-crop-card][data-crop-id="' + form.dataset.cropCardId + '"]');
        if (!card) return;
        var oldIndex = parseInt(card.dataset.stageIndex || '0', 10);
        var nextIndex = form.dataset.stageDirection === 'back' ? oldIndex - 1 : oldIndex + 1;
        stageRequest(card, nextIndex);
      });
    });

    /* Explicit lock: confirmation dialog with Cancel / Confirm & Lock. */
    cropPage.querySelectorAll('[data-lock-open]').forEach(function (button) {
      button.addEventListener('click', function () {
        var dialog = button.parentNode && button.parentNode.querySelector('[data-lock-dialog]');
        if (!dialog) return;
        if (typeof dialog.showModal === 'function') dialog.showModal(); else dialog.setAttribute('open', '');
      });
    });
    cropPage.querySelectorAll('[data-lock-cancel]').forEach(function (button) {
      button.addEventListener('click', function () {
        var dialog = button.closest('[data-lock-dialog]');
        if (!dialog) return;
        if (typeof dialog.close === 'function') dialog.close(); else dialog.removeAttribute('open');
      });
    });
  }

  /* ---------- Enterprise form: conditional fields from the shared catalogue ---------- */
  var cropSel = document.getElementById('fwCropSelect');
  if (cropSel) {
    document.querySelectorAll('[data-crop-pick]').forEach(function (button) {
      button.addEventListener('click', function () {
        var name = button.getAttribute('data-crop-pick') || '';
        var option = Array.prototype.find.call(cropSel.options, function (item) { return item.value.toLowerCase() === name.toLowerCase(); });
        if (option) { cropSel.value = option.value; cropSel.dispatchEvent(new Event('change', { bubbles: true })); }
      });
    });
    var cropMap = {};
    var mapEl = document.getElementById('fwCropMap');
    if (mapEl) { try { cropMap = JSON.parse(mapEl.textContent || '{}'); } catch (e) { cropMap = {}; } }
    var otherWrap = document.getElementById('fwCropOtherWrap');
    var typeWrap = document.getElementById('fwCropTypeWrap');
    var perWrap = document.getElementById('fwPerennialWrap');

    function sync() {
      var v = cropSel.value;
      var isOther = v === '__other__';
      var meta = cropMap[v] || null;
      if (otherWrap) otherWrap.hidden = !isOther;
      if (typeWrap) typeWrap.hidden = !isOther;
      var perennial = meta ? (meta.p === 'perennial' && meta.c !== 'livestock') : false;
      if (isOther) {
        var checked = document.querySelector('input[name="crop_type"]:checked');
        perennial = !!checked && checked.value === 'perennial';
      }
      if (perWrap) perWrap.hidden = !perennial;
    }
    cropSel.addEventListener('change', sync);
    document.querySelectorAll('input[name="crop_type"]').forEach(function (r) {
      r.addEventListener('change', sync);
    });
    sync();
  }
})();
