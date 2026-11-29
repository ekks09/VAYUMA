/* VAYUMA — farm setup wizard interactions.
 * Public-safe: no session data is stored or read beyond DOM state. */
(function () {
  'use strict';

  /* ---------- Step 2: location mode + dependent selects ---------- */
  var modeInput = document.getElementById('location_mode');
  if (modeInput) {
    var catWrap = document.getElementById('loc-catalogue');
    var manWrap = document.getElementById('loc-manual');
    var countySel = document.getElementById('county_id');
    var subSel = document.getElementById('sub_county_id');
    var wardSel = document.getElementById('ward_id');
    var prefill = { c: 0, s: 0, w: 0 };
    var prefillEl = document.getElementById('locPrefill');
    if (prefillEl) { try { prefill = JSON.parse(prefillEl.textContent || '{}'); } catch (e) { /* keep zeros */ } }

    function setMode(mode) {
      modeInput.value = mode;
      if (mode === 'manual') { catWrap.hidden = true; manWrap.hidden = false; }
      else {
        catWrap.hidden = false; manWrap.hidden = true;
        loadCounties();
      }
      document.querySelectorAll('.fs-mode').forEach(function (b) {
        b.classList.toggle('is-active', b.dataset.mode === mode);
        b.setAttribute('aria-pressed', b.dataset.mode === mode ? 'true' : 'false');
      });
    }

    function fillSelect(sel, items, placeholder, selectedId) {
      sel.innerHTML = '';
      var opt = document.createElement('option');
      opt.value = ''; opt.textContent = placeholder;
      sel.appendChild(opt);
      items.forEach(function (it) {
        var o = document.createElement('option');
        o.value = String(it.id); o.textContent = it.name;
        if (selectedId && it.id === selectedId) o.selected = true;
        sel.appendChild(o);
      });
      sel.disabled = false;
    }

    function emptySelect(sel, placeholder, disabled) {
      sel.innerHTML = '<option value="">' + placeholder + '</option>';
      sel.disabled = !!disabled;
    }

    function loadCounties() {
      if (!countySel.dataset.loaded) {
        emptySelect(subSel, 'Select county first', true);
        emptySelect(wardSel, 'Select sub-county first', true);
        fetch('api/location_options.php?type=county', { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (data) {
            if (!data || !data.success || !data.items || !data.items.length) throw new Error('empty');
            fillSelect(countySel, data.items, 'Select county', prefill.c);
            countySel.dataset.loaded = '1';
            if (prefill.c) loadChildren(countySel, subSel, 'sub_county', prefill.s);
          })
          .catch(function () { setMode('manual'); noteManual(); });
      }
    }

    function loadChildren(parentSel, targetSel, type, selectedId) {
      var pid = parseInt(parentSel.value, 10) || 0;
      if (!pid) { emptySelect(targetSel, type === 'sub_county' ? 'Select county first' : 'Select sub-county first', true); if (type === 'sub_county') emptySelect(wardSel, 'Select sub-county first', true); return; }
      emptySelect(targetSel, 'Loading…', true);
      fetch('api/location_options.php?type=' + type + '&parent_id=' + pid, { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data || !data.success || !data.items || !data.items.length) {
            emptySelect(targetSel, 'No official list for this area — use manual entry', true);
            setMode('manual'); noteManual();
            return;
          }
          fillSelect(targetSel, data.items, 'Select…', selectedId || 0);
          if (selectedId && type === 'sub_county') loadChildren(targetSel, wardSel, 'ward', prefill.w);
        })
        .catch(function () { setMode('manual'); noteManual(); });
    }

    function noteManual() {
      if (manWrap.hidden) return;
      var note = manWrap.querySelector('.fs-note');
      if (note && !note.dataset.shown) {
        note.dataset.shown = '1';
        note.textContent = 'The official list is unavailable right now, so manual entry is active. Your sub-county and ward are typed, not verified.';
      }
    }

    countySel.addEventListener('change', function () { prefill.s = 0; prefill.w = 0; loadChildren(countySel, subSel, 'sub_county', 0); });
    subSel.addEventListener('change', function () { prefill.w = 0; loadChildren(subSel, wardSel, 'ward', 0); });
    document.querySelectorAll('.fs-mode').forEach(function (b) {
      b.addEventListener('click', function () { setMode(b.dataset.mode); });
    });
    setMode(modeInput.value === 'manual' ? 'manual' : 'catalogue');
    if (modeInput.value === 'manual') noteManual();
  }

  /* ---------- Step 3: baseline conditional fields ---------- */
  var primarySel = document.getElementById('primary_crop');
  if (primarySel) {
    var cropMap = {};
    var mapEl = document.getElementById('cropMap');
    if (mapEl) { try { cropMap = JSON.parse(mapEl.textContent || '{}'); } catch (e) { cropMap = {}; } }
    var otherWrap = document.getElementById('primary-other-wrap');
    var customWrap = document.getElementById('custom-type-wrap');
    var perWrap = document.getElementById('perennial-fields');
    var seasonWrap = document.getElementById('seasonal-date-field');

    function syncBaseline() {
      var v = primarySel.value;
      var isOther = v === '__other__';
      var meta = cropMap[v] || null;
      otherWrap.hidden = !isOther;
      customWrap.hidden = !isOther;
      var perennial = false, livestock = false;
      if (meta) { perennial = meta.p === 'perennial'; livestock = meta.c === 'livestock'; }
      else if (isOther) {
        perennial = !!document.querySelector('input[name="primary_crop_type"]:checked') &&
          document.querySelector('input[name="primary_crop_type"]:checked').value !== 'seasonal';
        livestock = !!document.querySelector('input[name="primary_crop_type"]:checked') &&
          document.querySelector('input[name="primary_crop_type"]:checked').value === 'livestock';
      }
      perWrap.hidden = !(perennial && !livestock);
      seasonWrap.hidden = livestock || (perennial && !livestock);
    }
    primarySel.addEventListener('change', syncBaseline);
    document.querySelectorAll('input[name="primary_crop_type"]').forEach(function (r) {
      r.addEventListener('change', syncBaseline);
    });
    syncBaseline();

    /* secondary crop cap */
    var grid = document.getElementById('secondaryGrid');
    var counter = document.getElementById('secCount');
    if (grid && counter) {
      grid.addEventListener('change', function () {
        var boxes = Array.prototype.slice.call(grid.querySelectorAll('input:checked'));
        if (boxes.length > 6) { boxes[boxes.length - 1].checked = false; boxes.pop(); }
        counter.textContent = String(boxes.length);
      });
      counter.textContent = String(grid.querySelectorAll('input:checked').length);
    }
  }
})();
