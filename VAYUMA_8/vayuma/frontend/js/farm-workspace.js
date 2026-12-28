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

    var toast = cropPage.querySelector('[data-stage-toast]');
    var toastTimer = 0;
    function updateCard(card, index) {
      var labels, keys;
      try { labels = JSON.parse(card.getAttribute('data-stage-labels') || '[]'); keys = JSON.parse(card.getAttribute('data-stage-keys') || '[]'); } catch (error) { return; }
      index = Math.max(0, Math.min(labels.length - 1, index));
      card.dataset.stageIndex = String(index);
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
      if (back) back.disabled = index === 0;
      if (next) {
        next.disabled = index >= labels.length - 1;
        next.textContent = next.disabled ? '✓ Complete' : 'Next: ' + labels[index + 1] + ' →';
      }
      if (backForm) backForm.value = index > 0 ? keys[index - 1] : '';
      if (nextForm) nextForm.value = index < keys.length - 1 ? keys[index + 1] : '';
    }
    function makeKey() { return (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'crop-' + Date.now() + '-' + Math.random().toString(36).slice(2, 12); }
    function announce(card, oldIndex, newIndex, undoStage) {
      if (!toast) return;
      window.clearTimeout(toastTimer);
      toast.replaceChildren();
      toast.hidden = false;
      toast.appendChild(document.createTextNode(card.dataset.cropName + ' moved to ' + JSON.parse(card.dataset.stageLabels)[newIndex]));
      if (undoStage) {
        var undo = document.createElement('button'); undo.type = 'button'; undo.textContent = 'Undo';
        undo.addEventListener('click', function () { stageRequest(card, newIndex, oldIndex, false); });
        toast.appendChild(undo);
      }
      toastTimer = window.setTimeout(function () { toast.hidden = true; }, 5000);
    }
    function stageRequest(card, oldIndex, newIndex, allowUndo) {
      var keys;
      try { keys = JSON.parse(card.dataset.stageKeys || '[]'); } catch (error) { return; }
      if (newIndex < 0 || newIndex >= keys.length) return;
      var stage = keys[newIndex];
      var form = card.querySelector('[data-stage-direction="next"]');
      if (!form) return;
      var body = new FormData(form);
      body.set('action', 'set_stage'); body.set('stage', stage); body.set('idempotency_key', makeKey());
      updateCard(card, newIndex);
      announce(card, oldIndex, newIndex, allowUndo);
      fetch('api/field_action.php', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (response) { return response.json().then(function (data) { if (!response.ok || !data.ok) throw new Error(data.error || 'Stage update failed.'); }); })
        .catch(function () { updateCard(card, oldIndex); if (toast) { toast.textContent = 'Could not save the stage change. Please try again.'; toast.hidden = false; } });
    }
    cropPage.querySelectorAll('[data-stage-form]').forEach(function (form) {
      form.addEventListener('submit', function (event) {
        if (!window.fetch) return;
        event.preventDefault();
        var card = form.closest('[data-crop-card]');
        if (!card && form.dataset.cropCardId) card = cropPage.querySelector('[data-crop-card][data-crop-id="' + form.dataset.cropCardId + '"]');
        if (!card) return;
        var oldIndex = parseInt(card.dataset.stageIndex || '0', 10);
        var nextIndex = form.dataset.stageDirection === 'back' ? oldIndex - 1 : oldIndex + 1;
        stageRequest(card, oldIndex, nextIndex, form.dataset.stageDirection === 'next');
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
