// VAYUMA — Add Produce form helpers: tappable photo card with instant
// preview + validation, and one-tap quick-select chips for crops/units.
(function () {
  'use strict';
  var MAX_BYTES = 5 * 1024 * 1024;
  var OK_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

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

/* Extra gallery photos (mp_listing_images): live thumbnails, max 4. */
(function () {
  var input = document.getElementById('extraPhotos');
  var out = document.getElementById('extraPhotosPreview');
  if (!input || !out) return;
  var MAX = 4;
  function render() {
    out.innerHTML = '';
    var files = Array.prototype.slice.call(input.files || []);
    if (files.length > MAX) {
      try { input.value = ''; } catch (e) { /* ignore */ }
      out.innerHTML = '<small style="color:#a32121;font-weight:700">Choose at most 4 extra photos.</small>';
      return;
    }
    files.forEach(function (f) {
      var img = document.createElement('img');
      img.src = URL.createObjectURL(f);
      img.alt = '';
      img.style.cssText = 'width:72px;height:72px;object-fit:cover;border-radius:10px;border:1px solid var(--va-border)';
      img.onload = function () { URL.revokeObjectURL(img.src); };
      out.appendChild(img);
    });
  }
  input.addEventListener('change', render);
})();
