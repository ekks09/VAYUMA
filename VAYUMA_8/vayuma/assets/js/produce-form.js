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
  var photoProcessing = false;
  var SW = String(document.documentElement.lang || '').toLowerCase().indexOf('sw') === 0;
  function copy(en, sw) { return SW ? sw : en; }

  function compressPhoto(file) {
    if (!file || !/^image\//i.test(file.type)) return Promise.reject(new Error('image'));
    var source = typeof createImageBitmap === 'function'
      ? createImageBitmap(file)
      : new Promise(function (resolve, reject) {
          var image = new Image(); var url = URL.createObjectURL(file);
          image.onload = function () { URL.revokeObjectURL(url); resolve(image); };
          image.onerror = function () { URL.revokeObjectURL(url); reject(new Error('decode')); };
          image.src = url;
        });
    return source.then(function (bitmap) {
      var scale = Math.min(1, 1200 / Math.max(bitmap.width, bitmap.height));
      var canvas = document.createElement('canvas');
      canvas.width = Math.max(1, Math.round(bitmap.width * scale));
      canvas.height = Math.max(1, Math.round(bitmap.height * scale));
      var context = canvas.getContext('2d');
      if (!context) throw new Error('canvas');
      context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
      if (bitmap.close) bitmap.close();
      return new Promise(function (resolve, reject) {
        canvas.toBlob(function (blob) {
          if (!blob || blob.size > MAX_BYTES) { reject(new Error('size')); return; }
          var base = file.name.replace(/\.[^.]+$/, '') || 'produce-photo';
          resolve(new File([blob], base + '.jpg', { type: 'image/jpeg', lastModified: Date.now() }));
        }, 'image/jpeg', 0.84);
      });
    });
  }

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
      countEl.textContent = parts.length ? copy('Photo ready to upload', 'Picha iko tayari kupakiwa') : (mainThumbTagged ? copy('Take a new photo to replace the current one, or keep it as is.', 'Piga picha mpya kubadilisha ya sasa, au uiache kama ilivyo.') : copy('Take a photo or choose one from your gallery. Photo is optional.', 'Piga picha au chagua kutoka kwenye simu. Picha si lazima.'));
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
          showError(copy('Choose a photo under 5 MB.', 'Chagua picha isiyozidi MB 5.'));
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
    if (mainInput) mainInput.addEventListener('change', function () {
      var selected = mainInput.files && mainInput.files[0];
      if (!selected) { renderThumbs(); return; }
      clearError();
      if (!/^image\//i.test(selected.type)) { showError(copy('Choose an image file.', 'Chagua faili ya picha.')); return; }
      photoProcessing = true;
      var trigger = strip.querySelector('[data-photo-trigger]');
      if (trigger) trigger.setAttribute('aria-busy', 'true');
      compressPhoto(selected).then(function (compressed) {
        try {
          var transfer = new DataTransfer(); transfer.items.add(compressed); mainInput.files = transfer.files;
          renderThumbs();
        } catch (e) {
          if (compressed.size <= MAX_BYTES && OK_TYPES.indexOf(compressed.type) !== -1) renderThumbs();
          else showError(copy('This phone could not prepare the photo. Choose a smaller JPG, PNG, or WEBP image.', 'Simu haikuweza kuandaa picha. Chagua picha ndogo ya JPG, PNG au WEBP.'));
        }
      }).catch(function () {
        showError(copy('Could not prepare that photo. Choose a JPG, PNG, or WEBP image under 5 MB.', 'Picha haikuweza kuandaliwa. Chagua picha ya JPG, PNG au WEBP isiyozidi MB 5.'));
      }).then(function () { photoProcessing = false; if (trigger) trigger.removeAttribute('aria-busy'); });
    });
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

  var form = document.getElementById('produceForm');
  var priceInput = document.getElementById('price_per_unit');
  var preview = document.querySelector('[data-price-preview]');
  function refreshPricePreview() {
    if (!preview) return;
    var price = Number(priceInput && priceInput.value);
    var unit = unitSelect && unitSelect.value ? unitSelect.options[unitSelect.selectedIndex].text : copy('unit', 'kipimo');
    preview.textContent = price > 0
      ? copy('Buyers pay: ', 'Wanunuzi hulipa: ') + 'KES ' + price.toLocaleString('en-KE') + ' / ' + unit
      : copy('Buyers pay the price you set for each unit.', 'Wanunuzi hulipa bei uliyoweka kwa kila kipimo.');
  }
  if (priceInput) priceInput.addEventListener('input', refreshPricePreview);
  if (unitSelect) unitSelect.addEventListener('change', refreshPricePreview);
  refreshPricePreview();

  if (form) {
    var requiredFields = ['produce_name', 'category_id', 'quantity', 'unit', 'price_per_unit', 'location'];
    function validateField(name) {
      var field = form.elements[name];
      if (!field) return true;
      var value = String(field.value || '').trim();
      var valid = value !== '';
      if (name === 'quantity' || name === 'price_per_unit') valid = valid && Number(value) > 0;
      var error = form.querySelector('[data-error-for="' + name + '"]');
      if (!valid) {
        field.setAttribute('aria-invalid', 'true');
        if (error) {
          var messages = {
            produce_name: copy('Enter the produce name.', 'Andika jina la zao.'),
            category_id: copy('Choose a category.', 'Chagua aina ya zao.'),
            quantity: copy('Enter how much stock you have.', 'Weka kiasi cha bidhaa ulicho nacho.'),
            unit: copy('Choose a unit for your stock.', 'Chagua kipimo cha bidhaa.'),
            price_per_unit: copy('Enter a price greater than zero.', 'Weka bei iliyo zaidi ya sifuri.'),
            location: copy('Add a pickup county or location.', 'Weka kaunti au eneo la kuchukulia bidhaa.')
          };
          error.textContent = messages[name]; error.hidden = false;
        }
        return false;
      }
      field.removeAttribute('aria-invalid');
      if (error) { error.textContent = ''; error.hidden = true; }
      return true;
    }
    requiredFields.forEach(function (name) {
      var field = form.elements[name];
      if (field) field.addEventListener(field.tagName === 'SELECT' ? 'change' : 'input', function () { validateField(name); });
    });
    form.addEventListener('submit', function (event) {
      var valid = true; var firstInvalid = null;
      requiredFields.forEach(function (name) {
        if (!validateField(name)) { valid = false; if (!firstInvalid) firstInvalid = form.elements[name]; }
      });
      if (!valid || photoProcessing) {
        event.preventDefault();
        if (firstInvalid) firstInvalid.focus();
        return;
      }
      var submit = form.querySelector('.mkt-submit');
      if (submit) {
        submit.disabled = true;
        submit.setAttribute('aria-busy', 'true');
        submit.textContent = submit.getAttribute('data-busy-label') || copy('Publishing…', 'Inachapisha…');
      }
    });
  }
})();
