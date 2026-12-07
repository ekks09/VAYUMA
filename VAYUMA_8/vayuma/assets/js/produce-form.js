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

  // Crop chips fill the produce name; typing stays available afterwards.
  var nameInput = document.getElementById('produce_name');
  document.querySelectorAll('[data-chip-value]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (!nameInput) return;
      nameInput.value = btn.getAttribute('data-chip-value') || '';
      nameInput.dispatchEvent(new Event('input', { bubbles: true }));
      nameInput.focus();
    });
  });

  // Unit chips set the unit select; bag chips also prefill quantity
  // when it is still empty (custom values are never overwritten).
  var unitSelect = document.getElementById('unit');
  var qtyInput = document.getElementById('quantity');
  document.querySelectorAll('[data-chip-unit]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (unitSelect) {
        unitSelect.value = btn.getAttribute('data-chip-unit') || '';
        unitSelect.dispatchEvent(new Event('change', { bubbles: true }));
      }
      var qty = btn.getAttribute('data-chip-qty');
      if (qty && qtyInput && !qtyInput.value) qtyInput.value = qty;
    });
  });
})();
