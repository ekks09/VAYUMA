// VAYUMA — List Produce form helpers.
// 2026-12-26 strip build: one photo surface handles the main shot AND the
// gallery — instant previews, per-thumb remove, and honest client-side
// validation (JPG/PNG/WEBP, 5 MB) before anything reaches the server.
// The legacy [data-photo-card] surface is still supported for offline queues.
// Chips: one-tap quick-select for crops/units with aria-pressed bookkeeping.
(function () {
  'use strict';
  var MAX_BYTES = 5 * 1024 * 1024;
  var OK_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
  var MAX_EXTRA = 4;

  function validFile(file) {
    return !!file && OK_TYPES.indexOf(file.type) !== -1 && file.size <= MAX_BYTES && file.size > 0;
  }

  /* ── Photo strip (2026-12-26): main + gallery with live thumbs ── */
  var strip = document.querySelector('[data-photo-strip]');
  if (strip) {
    var mainInput = document.getElementById('image');
    var extraInput = document.getElementById('extraPhotos');
    var newThumbs = strip.querySelector('[data-new-thumbs]');
    var errorEl = strip.querySelector('[data-photo-error]');
    var countEl = strip.querySelector('[data-photo-count]');
    var mainThumbTagged = strip.querySelector('[data-existing-main]');

    function showError(msg) {
      if (!errorEl) return;
      errorEl.textContent = msg;
      errorEl.hidden = false;
    }
    function clearError() {
      if (!errorEl) return;
      errorEl.hidden = true;
      errorEl.textContent = '';
    }
    function updateCount() {
      if (!countEl) return;
      var parts = [];
      if (mainInput && mainInput.files && mainInput.files[0]) parts.push('1 main');
      if (extraInput && extraInput.files && extraInput.files.length) parts.push(extraInput.files.length + ' extra');
      countEl.textContent = parts.length ? parts.join(' + ') + ' photo(s) ready to upload' : (mainThumbTagged ? 'Replace the main photo above, or add gallery photos.' : 'JPG, PNG or WEBP · up to 5 MB each');
    }
    function removeMain() {
      if (!mainInput) return;
      mainInput.value = '';
      renderThumbs();
    }
    function removeExtra(file) {
      if (!extraInput) return;
      try {
        var dt = new DataTransfer();
        Array.prototype.slice.call(extraInput.files || []).forEach(function (f) {
          if (f !== file) dt.items.add(f);
        });
        extraInput.files = dt.files;
      } catch (e) {
        // DataTransfer unavailable (older Safari): clear all rather than
        // silently upload something the farmer asked to remove.
        extraInput.value = '';
      }
      renderThumbs();
    }
    function renderThumbs() {
      clearError();
      if (!newThumbs) return;
      newThumbs.innerHTML = '';
      var mainFile = mainInput && mainInput.files && mainInput.files[0];
      if (mainFile) {
        if (!validFile(mainFile)) {
          mainInput.value = '';
          showError('The main photo must be a JPG, PNG or WEBP image up to 5MB.');
        } else {
          var fig = document.createElement('figure');
          fig.className = 'mkt-photo-thumb';
          var img = document.createElement('img');
          img.src = URL.createObjectURL(mainFile);
          img.alt = 'Main photo preview';
          img.onload = function () { URL.revokeObjectURL(img.src); };
          var tag = document.createElement('span');
          tag.className = 'mkt-photo-thumb__tag';
          tag.textContent = 'MAIN';
          var rm = document.createElement('button');
          rm.type = 'button';
          rm.className = 'mkt-photo-thumb__remove';
          rm.setAttribute('aria-label', 'Remove main photo');
          rm.textContent = '×';
          rm.addEventListener('click', function () { removeMain(); if (mainInput) mainInput.focus(); });
          fig.appendChild(img);
          fig.appendChild(tag);
          fig.appendChild(rm);
          newThumbs.appendChild(fig);
          if (mainThumbTagged) mainThumbTagged.hidden = true;
        }
      } else if (mainThumbTagged) {
        mainThumbTagged.hidden = false;
      }
      var extras = Array.prototype.slice.call((extraInput && extraInput.files) || []);
      if (extras.length > MAX_EXTRA) {
        if (extraInput) extraInput.value = '';
        showError('Choose at most 4 extra photos.');
      } else {
        extras.forEach(function (file) {
          if (!validFile(file)) {
            showError('Every extra photo must be a JPG, PNG or WEBP image up to 5MB.');
            return;
          }
          var fig = document.createElement('figure');
          fig.className = 'mkt-photo-thumb';
          var img = document.createElement('img');
          img.src = URL.createObjectURL(file);
          img.alt = '';
          img.onload = function () { URL.revokeObjectURL(img.src); };
          var rm = document.createElement('button');
          rm.type = 'button';
          rm.className = 'mkt-photo-thumb__remove';
          rm.setAttribute('aria-label', 'Remove this photo');
          rm.textContent = '×';
          rm.addEventListener('click', function () { removeExtra(file); });
          fig.appendChild(img);
          fig.appendChild(rm);
          newThumbs.appendChild(fig);
        });
      }
      updateCount();
    }
    if (mainInput) mainInput.addEventListener('change', renderThumbs);
    if (extraInput) extraInput.addEventListener('change', renderThumbs);
  }

  /* ── Legacy single photo card (offline queue surfaces) ── */
  var card = document.querySelector('[data-photo-card]');
  if (card) {
    var input = card.querySelector('input[type="file"]');
    var trigger = card.querySelector('[data-photo-trigger]');
    var preview = card.querySelector('[data-photo-preview]');
    var removeBtn = card.querySelector('[data-photo-remove]');
    var error = card.querySelector('[data-photo-error]');
    var invalidMsg = card.getAttribute('data-invalid-message') || 'Please choose a JPG, PNG or WEBP photo up to 5MB.';
    function showError() { if (error) { error.textContent = invalidMsg; error.hidden = false; } }
    function clearError() { if (error) { error.hidden = true; error.textContent = ''; } }
    if (input) {
      input.addEventListener('change', function () {
        var file = input.files && input.files[0];
        clearError();
        if (!file) return;
        if (OK_TYPES.indexOf(file.type) === -1 || file.size > MAX_BYTES) {
          input.value = '';
          showError();
          return;
        }
        var reader = new FileReader();
        reader.onload = function (e) {
          if (preview) { preview.src = String((e.target && e.target.result) || ''); preview.hidden = false; }
          if (trigger) trigger.hidden = true;
          if (removeBtn) removeBtn.hidden = false;
        };
        reader.readAsDataURL(file);
      });
    }
    if (removeBtn) {
      removeBtn.addEventListener('click', function () {
        if (input) input.value = '';
        if (preview) { preview.hidden = true; preview.removeAttribute('src'); }
        if (trigger) trigger.hidden = false;
        removeBtn.hidden = true;
        clearError();
        if (input) input.focus();
      });
    }
  }

  // Pressed-state bookkeeping for chip groups: exactly one chip (or
  // none, after a manual edit) carries aria-pressed="true".
  function markPressed(group, active) {
    if (!group) return;
    group.querySelectorAll('[data-chip-value], [data-chip-unit]').forEach(function (b) {
      b.setAttribute('aria-pressed', b === active ? 'true' : 'false');
    });
  }
  function clearPressed(group) { markPressed(group, null); }

  // Crop chips fill the produce name; typing stays available afterwards.
  var nameInput = document.getElementById('produce_name');
  var cropGroup = document.querySelector('[data-chip-group="crop"]');
  document.querySelectorAll('[data-chip-value]').forEach(function (btn) {
    btn.setAttribute('aria-pressed', 'false');
    btn.addEventListener('click', function () {
      if (!nameInput) return;
      nameInput.value = btn.getAttribute('data-chip-value') || '';
      nameInput.dispatchEvent(new Event('input', { bubbles: true }));
      markPressed(cropGroup, btn);
      nameInput.focus();
    });
  });
  if (nameInput) {
    nameInput.addEventListener('input', function () { clearPressed(cropGroup); });
  }

  // Unit chips set the unit select; bag chips also prefill quantity
  // when it is still empty (custom values are never overwritten).
  var unitSelect = document.getElementById('unit');
  var qtyInput = document.getElementById('quantity');
  var unitGroup = document.querySelector('[data-chip-group="unit"]');
  document.querySelectorAll('[data-chip-unit]').forEach(function (btn) {
    btn.setAttribute('aria-pressed', 'false');
    btn.addEventListener('click', function () {
      if (unitSelect) {
        unitSelect.value = btn.getAttribute('data-chip-unit') || '';
        unitSelect.dispatchEvent(new Event('change', { bubbles: true }));
      }
      var qty = btn.getAttribute('data-chip-qty');
      if (qty && qtyInput && !qtyInput.value) qtyInput.value = qty;
      markPressed(unitGroup, btn);
    });
  });
  if (unitSelect) {
    unitSelect.addEventListener('change', function () { clearPressed(unitGroup); });
  }
})();
