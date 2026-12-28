/* VAYUMA — farm setup wizard interactions.
 * Public-safe: no session data is stored or read beyond DOM state.
 * Step 2: device location capture (GPS) + official county list / manual entry.
 * Step 3: main crop conditional fields + compact searchable crop picker. */
(function () {
  'use strict';

  function readJson(id, fallback) {
    var el = document.getElementById(id);
    if (!el) return fallback;
    try { return JSON.parse(el.textContent || '') || fallback; } catch (e) { return fallback; }
  }
  function fmt(template, value) { return String(template || '').replace(/%[sd]/, String(value)); }
  function countyKey(name) { return String(name || '').toLowerCase().replace(/[^a-z]/g, ''); }

  /* A single-flight lock for farm identity/location writes prevents rapid
     double-clicks and duplicate listeners from posting competing snapshots. */
  document.querySelectorAll('form[action*="save_farm_step.php"], form[action*="update_farm.php"]').forEach(function (form) {
    if (form.dataset.vayumaSubmitLock === '1') return;
    form.dataset.vayumaSubmitLock = '1';
    var busy = false;
    var submitButtons = Array.prototype.slice.call(form.querySelectorAll('button[type="submit"], input[type="submit"]'));
    var saveStatus = form.querySelector('[data-save-status]');
    var original = submitButtons.map(function (button) { return { disabled: button.disabled, text: button.tagName === 'BUTTON' ? button.textContent : button.value }; });
    form.addEventListener('vayuma:save-unlocked', function () {
      busy = false;
      form.removeAttribute('aria-busy');
      if (saveStatus) { saveStatus.hidden = true; saveStatus.textContent = ''; }
      form.querySelectorAll('input[data-submitter-proxy="1"]').forEach(function (proxy) { proxy.remove(); });
      submitButtons.forEach(function (button, index) {
        button.disabled = original[index].disabled;
        if (button.tagName === 'BUTTON') button.textContent = original[index].text;
      });
    });
    form.addEventListener('submit', function (event) {
      if (busy) { event.preventDefault(); return; }
      busy = true;
      var submitter = event.submitter;
      if (submitter && submitter.name && submitter.value) {
        var proxy = document.createElement('input');
        proxy.type = 'hidden'; proxy.name = submitter.name; proxy.value = submitter.value;
        proxy.dataset.submitterProxy = '1'; form.appendChild(proxy);
      }
      form.setAttribute('aria-busy', 'true');
      if (saveStatus) {
        saveStatus.textContent = 'Saving farm details and location…';
        saveStatus.hidden = false;
      }
      submitButtons.forEach(function (button) {
        button.disabled = true;
        if (button.tagName === 'BUTTON') {
          var label = button.getAttribute('data-busy-label');
          if (label) button.textContent = label;
        }
      });
    });
    window.addEventListener('pageshow', function () {
      busy = false;
      form.removeAttribute('aria-busy');
      if (saveStatus) { saveStatus.hidden = true; saveStatus.textContent = ''; }
      form.querySelectorAll('input[data-submitter-proxy="1"]').forEach(function (proxy) { proxy.remove(); });
      submitButtons.forEach(function (button, index) {
        button.disabled = original[index].disabled;
        if (button.tagName === 'BUTTON') button.textContent = original[index].text;
      });
    });
  });

  /* Choose one clear location method while retaining its entered values. */
  var locationMethod = document.getElementById('location_method');
  var locationChoices = document.querySelectorAll('[data-location-choice]');
  if (locationMethod && locationChoices.length) {
    var setLocationMethod = function (method) {
      method = method === 'area' ? 'area' : 'gps';
      locationMethod.value = method;
      document.querySelectorAll('[data-location-option]').forEach(function (panel) {
        panel.hidden = panel.getAttribute('data-location-option') !== method;
      });
      locationChoices.forEach(function (button) {
        var selected = button.getAttribute('data-location-choice') === method;
        button.classList.toggle('is-active', selected);
        button.setAttribute('aria-pressed', selected ? 'true' : 'false');
      });
    };
    locationChoices.forEach(function (button) {
      button.addEventListener('click', function () { setLocationMethod(button.getAttribute('data-location-choice')); });
    });
    setLocationMethod(locationMethod.value || 'gps');
  }

  /* ---------- Step 2: location mode + dependent selects ---------- */
  var modeInput = document.getElementById('location_mode');
  var countySel = document.getElementById('county_id');
  var manualCountySel = document.getElementById('county_name');
  var pendingCountyKey = '';
  var applyGpsLocation = null;

  function selectCountyByKey(key) {
    if (!key) return false;
    var matched = false;
    if (countySel && countySel.dataset.loaded && !countySel.value) {
      Array.prototype.forEach.call(countySel.options, function (o) {
        if (!matched && o.value && countyKey(o.textContent) === key) {
          countySel.value = o.value; matched = true;
          countySel.dispatchEvent(new Event('change'));
        }
      });
    }
    if (manualCountySel && !manualCountySel.value) {
      Array.prototype.forEach.call(manualCountySel.options, function (o) {
        if (o.value && (o.getAttribute('data-key') || countyKey(o.value)) === key) { manualCountySel.value = o.value; matched = true; }
      });
    }
    return matched;
  }

  if (modeInput && countySel) {
    var catWrap = document.getElementById('loc-catalogue');
    var manWrap = document.getElementById('loc-manual');
    var subSel = document.getElementById('sub_county_id');
    var wardSel = document.getElementById('ward_id');
    var prefill = readJson('locPrefill', { c: 0, s: 0, w: 0 });

    var setMode = function (mode) {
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
    };

    var fillSelect = function (sel, items, placeholder, selectedId) {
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
    };

    var emptySelect = function (sel, placeholder, disabled) {
      sel.innerHTML = '';
      var opt = document.createElement('option');
      opt.value = ''; opt.textContent = placeholder;
      sel.appendChild(opt);
      sel.disabled = !!disabled;
    };

    var noteManual = function () {
      if (manWrap.hidden) return;
      var note = manWrap.querySelector('.fs-note');
      if (note && !note.dataset.shown) {
        note.dataset.shown = '1';
        note.textContent = 'The official location list could not load (check your connection and reload to try again), so manual entry is active. Your sub-county and ward are typed, not verified.';
      }
    };

    var loadChildren = function (parentSel, targetSel, type, selectedId) {
      var pid = parseInt(parentSel.value, 10) || 0;
      if (!pid) {
        emptySelect(targetSel, type === 'sub_county' ? 'Select county first' : 'Select sub-county first', true);
        if (type === 'sub_county') emptySelect(wardSel, 'Select sub-county first', true);
        return;
      }
      emptySelect(targetSel, 'Loading…', true);
      fetch('api/location_options.php?type=' + type + '&parent_id=' + pid, { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data || !data.success || !data.items || !data.items.length) {
            emptySelect(targetSel, 'Could not load this list — use manual entry', true);
            // With a GPS fix the coordinates already pin the farm: keep the
            // verified county instead of forcing manual entry.
            if (!hasGpsFix()) { setMode('manual'); noteManual(); }
            return;
          }
          fillSelect(targetSel, data.items, 'Select…', selectedId || 0);
          if (selectedId && type === 'sub_county') loadChildren(targetSel, wardSel, 'ward', prefill.w);
        })
        .catch(function () { if (!hasGpsFix()) { setMode('manual'); noteManual(); } });
    };

    var loadCounties = function () {
      if (countySel.dataset.loaded || countySel.dataset.loading) return;
      countySel.dataset.loading = '1';
      emptySelect(subSel, 'Select county first', true);
      emptySelect(wardSel, 'Select sub-county first', true);
      fetch('api/location_options.php?type=county', { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data || !data.success || !data.items || !data.items.length) throw new Error('empty');
          fillSelect(countySel, data.items, 'Select county', prefill.c);
          countySel.dataset.loaded = '1';
          if (prefill.c) loadChildren(countySel, subSel, 'sub_county', prefill.s);
          else if (pendingCountyKey) selectCountyByKey(pendingCountyKey);
        })
        .catch(function () { setMode('manual'); noteManual(); if (pendingCountyKey) selectCountyByKey(pendingCountyKey); })
        .then(function () { delete countySel.dataset.loading; });
    };

    applyGpsLocation = function (lat, lon) {
      if (!lat || !lon) return;
      fetch('api/location_options.php?resolve=1&lat=' + encodeURIComponent(lat) + '&lon=' + encodeURIComponent(lon), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data || !data.success || !data.matched || !(parseInt(data.county_unit_id, 10) > 0)) {
            setState('ok', 'GPS saved. ' + ((data && data.message) || 'Choose the county, sub-county and ward from the official list before saving.'));
            return;
          }
          prefill = {
            c: parseInt(data.county_unit_id, 10) || 0,
            s: parseInt(data.sub_county_unit_id, 10) || 0,
            w: parseInt(data.ward_unit_id, 10) || 0
          };
          pendingCountyKey = countyKey(data.county || '');
          setMode('catalogue');
          if (countySel.dataset.loaded) {
            countySel.value = String(prefill.c);
            loadChildren(countySel, subSel, 'sub_county', prefill.s);
          } else {
            loadCounties();
          }
          var matchedArea = [data.ward, data.sub_county, data.county].filter(Boolean).join(', ');
          setState('ok', 'GPS matched to ' + matchedArea + '. Review the selected areas, then save farm details.');
        })
        .catch(function () {
          setState('ok', 'GPS saved. We could not match the county, sub-county and ward automatically; choose them from the official list before saving.');
        });
    };

    countySel.addEventListener('change', function () { prefill.s = 0; prefill.w = 0; loadChildren(countySel, subSel, 'sub_county', 0); });
    subSel.addEventListener('change', function () { prefill.w = 0; loadChildren(subSel, wardSel, 'ward', 0); });
    document.querySelectorAll('.fs-mode').forEach(function (b) {
      b.addEventListener('click', function () { setMode(b.dataset.mode); });
    });
    setMode(modeInput.value === 'manual' ? 'manual' : 'catalogue');
    if (modeInput.value === 'manual') noteManual();
  }

  /* ---------- Step 2: device location (GPS) ---------- */
  var gpsCard = document.getElementById('gpsCard');
  function hasGpsFix() {
    var lat = document.getElementById('latitude');
    return !!(gpsCard && lat && lat.value !== '');
  }

  if (gpsCard) {
    var S = readJson('gpsStrings', {});
    var centroids = readJson('countyCentroids', []);
    var form = document.getElementById('locationForm');
    var latIn = document.getElementById('latitude');
    var lonIn = document.getElementById('longitude');
    var btn = document.getElementById('gpsBtn');
    var btnLabel = document.getElementById('gpsBtnLabel');
    var clearBtn = document.getElementById('gpsClear');
    var statusEl = document.getElementById('gpsStatus');
    var areaNote = document.getElementById('areaNote');
    var clearFlag = document.getElementById('gpsClearFlag'); // farm_edit only
    var busy = false;

    var nearestCounty = function (lat, lon) {
      var best = null;
      var rad = Math.PI / 180;
      centroids.forEach(function (c) {
        var dLat = (c.a - lat) * rad, dLon = (c.o - lon) * rad;
        var h = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(lat * rad) * Math.cos(c.a * rad) * Math.sin(dLon / 2) * Math.sin(dLon / 2);
        var km = 12742 * Math.atan2(Math.sqrt(h), Math.sqrt(1 - h));
        if (!best || km < best.km) best = { name: c.n, key: c.k, km: km };
      });
      return best;
    };

    var inKenya = function (lat, lon) { return lat >= -5.1 && lat <= 5.7 && lon >= 33.4 && lon <= 42.1; };

    var setState = function (state, message) {
      gpsCard.setAttribute('data-state', state);
      if (message !== undefined) statusEl.textContent = message;
      var fixed = latIn.value !== '';
      if (form) form.classList.toggle('is-gps', fixed);
      if (areaNote) areaNote.textContent = fixed ? areaNote.getAttribute('data-gps') : areaNote.getAttribute('data-nogps');
      clearBtn.hidden = !fixed;
      btnLabel.textContent = fixed ? (S.again || 'Capture again') : (S.capture || 'Capture location');
      btn.disabled = state === 'locating';
      btn.setAttribute('aria-busy', state === 'locating' ? 'true' : 'false');
    };

    var onFix = function (pos) {
      busy = false;
      var lat = pos.coords.latitude, lon = pos.coords.longitude, acc = pos.coords.accuracy;
      if (!inKenya(lat, lon)) {
        setState(latIn.value ? 'ok' : 'error', S.unavailable || 'Location unavailable');
        statusEl.textContent = 'That location is outside Kenya. Capture it again on the farm, or choose the county below.';
        return;
      }
      latIn.value = lat.toFixed(6);
      lonIn.value = lon.toFixed(6);
      if (clearFlag) clearFlag.disabled = true;
      var parts = [S.ok || 'Location captured'];
      if (isFinite(acc)) parts.push(fmt(S.accuracy, Math.max(1, Math.round(acc))));
      var near = nearestCounty(lat, lon);
      if (near) {
        parts.push(fmt(S.near, near.name));
        pendingCountyKey = near.key;
        selectCountyByKey(near.key);
      }
      var msg = parts.join(' · ');
      if (isFinite(acc) && acc > 1500) msg += '. ' + (S.low || '');
      setState(isFinite(acc) && acc > 1500 ? 'low' : 'ok', msg);
      if (applyGpsLocation) {
        setState('locating', 'GPS captured. Finding the county, sub-county and ward…');
        applyGpsLocation(lat.toFixed(6), lon.toFixed(6));
      }
    };

    var onError = function (err) {
      busy = false;
      var map = { 1: S.denied, 2: S.unavailable, 3: S.timeout };
      setState(latIn.value ? 'ok' : 'error', (err && map[err.code]) || S.unavailable || 'Location unavailable');
    };

    var capture = function () {
      if (busy) return;
      if (!('geolocation' in navigator)) { setState('error', S.unsupported); return; }
      if (window.isSecureContext === false) { setState('error', S.insecure); return; }
      busy = true;
      setState('locating', S.locating || 'Finding your location…');
      navigator.geolocation.getCurrentPosition(onFix, function (err) {
        // A slow high-accuracy fix can time out indoors: retry once with the
        // network-based (low-accuracy) provider before giving up.
        if (err && err.code === 3) {
          navigator.geolocation.getCurrentPosition(onFix, onError, { enableHighAccuracy: false, timeout: 15000, maximumAge: 300000 });
          return;
        }
        onError(err);
      }, { enableHighAccuracy: true, timeout: 20000, maximumAge: 60000 });
    };

    btn.addEventListener('click', capture);
    window.addEventListener('vayuma:location-fix', function (event) {
      var detail = event && event.detail ? event.detail : {};
      if (!detail.lat || !detail.lon) return;
      latIn.value = String(detail.lat);
      lonIn.value = String(detail.lon);
      if (clearFlag) clearFlag.disabled = true;
      setState('locating', 'GPS captured. Finding the county, sub-county and ward…');
      if (applyGpsLocation) applyGpsLocation(String(detail.lat), String(detail.lon));
    });
    clearBtn.addEventListener('click', function () {
      latIn.value = ''; lonIn.value = '';
      if (clearFlag) clearFlag.disabled = false;
      setState('idle', S.hint || '');
    });

    // Already permitted (e.g. returning farmer): capture straight away so the
    // farmer only has to confirm. Never prompts — prompts need a tap.
    if (!latIn.value && navigator.permissions && navigator.permissions.query) {
      navigator.permissions.query({ name: 'geolocation' }).then(function (p) {
        if (p && p.state === 'granted') capture();
      }).catch(function () { /* permissions API unavailable: wait for the tap */ });
    }
    if (latIn.value && lonIn.value && applyGpsLocation && modeInput.value !== 'manual'
      && (!prefill.c || !prefill.s || !prefill.w)) {
      setState('locating', 'Checking your saved GPS for the county, sub-county and ward…');
      applyGpsLocation(latIn.value, lonIn.value);
    }
  }

  /* ---------- Step 3: baseline conditional fields ---------- */
  var primarySel = document.getElementById('primary_crop');
  if (primarySel) {
    var cropMap = readJson('cropMap', {});
    var otherWrap = document.getElementById('primary-other-wrap');
    var customWrap = document.getElementById('custom-type-wrap');
    var perWrap = document.getElementById('perennial-fields');
    var seasonWrap = document.getElementById('seasonal-date-field');

    var setDisabled = function (wrap, disabled) {
      if (!wrap) return;
      wrap.querySelectorAll('input, select').forEach(function (el) { el.disabled = disabled; });
    };

    var syncBaseline = function () {
      var v = primarySel.value;
      var isOther = v === '__other__';
      var meta = cropMap[v] || null;
      otherWrap.hidden = !isOther;
      customWrap.hidden = !isOther;
      var perennial = false, livestock = false;
      if (meta) { perennial = meta.p === 'perennial'; livestock = meta.c === 'livestock'; }
      else if (isOther) {
        var checked = document.querySelector('input[name="primary_crop_type"]:checked');
        perennial = !!checked && checked.value !== 'seasonal';
        livestock = !!checked && checked.value === 'livestock';
      }
      var showPerennial = perennial && !livestock;
      var showSeasonal = !livestock && !showPerennial && v !== '';
      perWrap.hidden = !showPerennial;
      seasonWrap.hidden = !showSeasonal;
      // Hidden fields are not submitted, so they can never fail validation.
      setDisabled(perWrap, !showPerennial);
      setDisabled(seasonWrap, !showSeasonal);
      if (window.VayumaCropPicker) window.VayumaCropPicker.setMain(isOther ? '' : v);
    };
    primarySel.addEventListener('change', syncBaseline);
    document.querySelectorAll('input[name="primary_crop_type"]').forEach(function (r) {
      r.addEventListener('change', syncBaseline);
    });

    /* ---------- Step 3: compact searchable crop picker ---------- */
    var picker = document.getElementById('cropPicker');
    if (picker) {
      var P = readJson('pickerStrings', {});
      var max = parseInt(picker.getAttribute('data-max'), 10) || 10;
      var plantMin = picker.getAttribute('data-plant-min') || '';
      var plantMax = picker.getAttribute('data-plant-max') || '';
      var list = document.getElementById('secondaryGrid');
      var selectedUl = document.getElementById('pickerSelected');
      var noneLi = document.getElementById('pickerNone');
      var search = document.getElementById('cropSearch');
      var emptyMsg = document.getElementById('pickerEmpty');
      var counter = document.getElementById('secCount');
      var limitMsg = document.getElementById('pickerLimit');
      var filter = 'all';
      var mainName = '';
      var opts = Array.prototype.slice.call(list.querySelectorAll('.fs-picker__opt'));

      var optFor = function (name) {
        for (var i = 0; i < opts.length; i++) if (opts[i].querySelector('input').value === name) return opts[i];
        return null;
      };
      var pillFor = function (name) {
        var pills = selectedUl.querySelectorAll('.fs-picker__pill');
        for (var i = 0; i < pills.length; i++) if (pills[i].getAttribute('data-name') === name) return pills[i];
        return null;
      };
      var checkedCount = function () { return list.querySelectorAll('input:checked').length; };

      var buildPill = function (name) {
        var meta = cropMap[name] || {};
        var li = document.createElement('li');
        li.className = 'fs-picker__pill';
        li.setAttribute('data-name', name);
        var nm = document.createElement('span');
        nm.className = 'fs-picker__pill-name';
        nm.textContent = name;
        li.appendChild(nm);
        if (meta.c === 'crop' && meta.p === 'seasonal') {
          var lab = document.createElement('label');
          lab.className = 'fs-picker__date';
          var sp = document.createElement('span');
          sp.textContent = P.planted || 'Planted';
          var inp = document.createElement('input');
          inp.type = 'date'; inp.name = 'secondary_dates[' + name + ']';
          if (plantMin) inp.min = plantMin;
          if (plantMax) inp.max = plantMax;
          lab.appendChild(sp); lab.appendChild(inp);
          li.appendChild(lab);
        }
        var rm = document.createElement('button');
        rm.type = 'button'; rm.className = 'fs-picker__remove';
        rm.setAttribute('data-remove', name);
        rm.setAttribute('aria-label', fmt(P.remove || 'Remove %s', name));
        rm.innerHTML = '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18"/></svg>';
        li.appendChild(rm);
        return li;
      };

      var refreshMeta = function () {
        var n = checkedCount();
        counter.textContent = fmt(counter.getAttribute('data-template') || P.count, n);
        noneLi.hidden = selectedUl.querySelectorAll('.fs-picker__pill').length > 0;
        var full = n >= max;
        limitMsg.hidden = !full;
        opts.forEach(function (o) {
          var input = o.querySelector('input');
          var isMain = input.value === mainName;
          input.disabled = isMain || (full && !input.checked);
          o.classList.toggle('is-main', isMain);
          o.querySelector('.fs-picker__opt-main').hidden = !isMain;
        });
      };

      var applyFilter = function () {
        var q = (search.value || '').trim().toLowerCase();
        var visible = 0;
        list.querySelectorAll('.fs-picker__group').forEach(function (g) {
          var groupVisible = 0;
          var groupKey = g.getAttribute('data-group');
          g.querySelectorAll('.fs-picker__opt').forEach(function (o) {
            var show = (filter === 'all' || filter === groupKey) && (!q || o.getAttribute('data-search').indexOf(q) !== -1);
            o.hidden = !show;
            if (show) groupVisible++;
          });
          g.hidden = groupVisible === 0;
          visible += groupVisible;
        });
        emptyMsg.hidden = visible > 0;
      };

      var addSelected = function (name) {
        if (!pillFor(name)) selectedUl.insertBefore(buildPill(name), noneLi);
      };
      var removeSelected = function (name) {
        var pill = pillFor(name);
        if (pill) pill.parentNode.removeChild(pill);
        var o = optFor(name);
        if (o) o.querySelector('input').checked = false;
      };

      list.addEventListener('change', function (e) {
        var input = e.target;
        if (!input || input.type !== 'checkbox') return;
        if (input.checked) {
          if (checkedCount() > max) { input.checked = false; limitMsg.hidden = false; return; }
          addSelected(input.value);
        } else {
          removeSelected(input.value);
        }
        refreshMeta();
      });
      selectedUl.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-remove]') : null;
        if (!b) return;
        removeSelected(b.getAttribute('data-remove'));
        refreshMeta();
        search.focus();
      });
      search.addEventListener('input', applyFilter);
      search.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
      picker.querySelectorAll('.fs-picker__filter').forEach(function (b) {
        b.addEventListener('click', function () {
          filter = b.getAttribute('data-filter');
          picker.querySelectorAll('.fs-picker__filter').forEach(function (x) {
            var on = x === b;
            x.classList.toggle('is-active', on);
            x.setAttribute('aria-pressed', on ? 'true' : 'false');
          });
          applyFilter();
          list.scrollTop = 0;
        });
      });

      window.VayumaCropPicker = {
        setMain: function (name) {
          mainName = name || '';
          if (mainName) removeSelected(mainName);
          refreshMeta();
        }
      };
      applyFilter();
      refreshMeta();
    }
    syncBaseline();
  }
})();
