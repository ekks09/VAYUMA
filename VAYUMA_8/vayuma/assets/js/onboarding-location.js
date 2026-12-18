/* Staff onboarding location cascade: county -> sub-county -> ward, with
 * optional GPS capture and a live "weather point" preview. Loads options from
 * /api/location_options.php; manual typing keeps working with no network. */
(function () {
  'use strict';
  var chain = document.querySelector('[data-loc-chain]');
  if (!chain) return;
  var countyInput = document.getElementById('onboarding-county');
  var countySelect = document.getElementById('county-fallback');
  var subInput = document.getElementById('onboarding-sub-county');
  var wardInput = document.getElementById('onboarding-ward');
  var subList = document.getElementById('sub-county-options');
  var wardList = document.getElementById('ward-options');
  var ids = {
    county: chain.querySelector('input[name="county_unit_id"]'),
    sub: chain.querySelector('input[name="sub_county_unit_id"]'),
    ward: chain.querySelector('input[name="ward_unit_id"]')
  };
  var preview = chain.querySelector('[data-loc-preview]');
  var note = chain.querySelector('[data-gps-note]');

  /* Feedback must never be silent: if a page forgot the [data-gps-note]
     element, create one beside the GPS button so capture results and every
     error (permission denied, timeout, no GPS) surface visibly. */
  function ensureNote() {
    if (note && note.isConnected) return note;
    note = chain.querySelector('[data-gps-note]');
    if (note && note.isConnected) return note;
    if (!gpsBtn || !gpsBtn.parentNode) return null;
    note = document.createElement('p');
    note.className = 'onboard-gps-note';
    note.setAttribute('data-gps-note', '');
    note.hidden = true;
    gpsBtn.parentNode.appendChild(note);
    return note;
  }

  function setNote(message, tone) {
    var el = ensureNote();
    if (!el) return;
    el.textContent = message;
    el.hidden = !message;
    el.setAttribute('data-tone', tone || 'neutral');
    el.classList.toggle('is-error', tone === 'error');
    el.classList.toggle('is-success', tone === 'success');
  }
  var base = (document.querySelector('script[src*="onboarding-location.js"]') || {}).src || '';
  var api = base.replace(/assets\/js\/onboarding-location\.js.*$/, 'api/location_options.php');

  function countyName() {
    return (countyInput && !countyInput.disabled ? countyInput.value : (countySelect ? countySelect.value : '')).trim();
  }
  function countyKey(name) { return String(name || '').toLowerCase().replace(/[^a-z]/g, ''); }
  function canonicalCounty(name) {
    var key = countyKey(name), options = document.getElementById('county-options');
    var option = options && Array.prototype.find.call(options.options, function (item) { return countyKey(item.value) === key; });
    if (!option && countySelect) option = Array.prototype.find.call(countySelect.options, function (item) { return countyKey(item.value) === key; });
    return option ? option.value : '';
  }
  function fill(list, items) {
    if (!list) return;
    list.innerHTML = '';
    (items || []).forEach(function (it) {
      var o = document.createElement('option');
      o.value = it.name;
      o.dataset.id = it.id;
      list.appendChild(o);
    });
  }
  function optionId(list, name) {
    var opt = list && Array.prototype.find.call(list.options, function (o) { return o.value === name; });
    return opt && opt.dataset.id ? opt.dataset.id : '';
  }
  function load(type, parentId, list, done) {
    fetch(api + '?type=' + type + (parentId ? '&parent_id=' + encodeURIComponent(parentId) : ''), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) { if (j && j.success) fill(list, j.items); if (done) done(); })
      .catch(function () { /* offline: manual entry keeps working */ });
  }
  function refreshPreview() {
    syncLocationLabel();
    if (!preview) return;
    var parts = [wardInput && wardInput.value, subInput && subInput.value, countyName()].filter(Boolean);
    var lat = chain.querySelector('input[name="latitude"]').value;
    var lon = chain.querySelector('input[name="longitude"]').value;
    if (!parts.length && !lat) { preview.hidden = true; return; }
    var where = parts.join(' › ');
    var how = lat ? 'GPS · ' + lat + ', ' + lon : (wardInput && wardInput.value ? 'ward centroid (approximate)' : 'county centroid (approximate)');
    preview.hidden = false;
    preview.textContent = 'Weather point for this person: ' + where + ' — ' + how;
  }

  // County changes reload sub-counties (from the county option or the API).
  function onCounty() {
    var name = countyName();
    ids.county.value = '';
    subList && (subList.innerHTML = '');
    if (subInput) subInput.value = '';
    if (wardInput) wardInput.value = '';
    ids.sub.value = ''; ids.ward.value = '';
    if (!name) { refreshPreview(); return; }
    load('county', 0, null, null);
    // Resolve the county's unit id, then its children.
    fetch(api + '?type=county', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        var hit = ((j && j.items) || []).filter(function (it) { return countyKey(it.name) === countyKey(name); })[0];
        if (hit) {
          var canonical = canonicalCounty(hit.name) || canonicalCounty(name) || hit.name;
          if (countyInput && !countyInput.disabled) countyInput.value = canonical;
          if (countySelect) countySelect.value = canonical;
          ids.county.value = hit.id;
          load('sub_county', hit.id, subList);
        }
        refreshPreview();
      })
      .catch(refreshPreview);
  }
  function onSub() {
    var name = subInput ? subInput.value.trim() : '';
    ids.sub.value = optionId(subList, name);
    ids.ward.value = '';
    if (wardInput) wardInput.value = '';
    wardList && (wardList.innerHTML = '');
    if (ids.sub.value) load('ward', ids.sub.value, wardList);
    refreshPreview();
  }
  function onWard() {
    ids.ward.value = optionId(wardList, wardInput ? wardInput.value.trim() : '');
    refreshPreview();
  }

  if (countyInput) countyInput.addEventListener('change', onCounty);
  if (countyInput) countyInput.addEventListener('input', function () { if (!countyInput.disabled) onCounty(); });
  if (countySelect) countySelect.addEventListener('change', onCounty);
  if (subInput) subInput.addEventListener('change', onSub);
  if (subInput) subInput.addEventListener('input', onSub);
  if (wardInput) wardInput.addEventListener('change', onWard);
  if (wardInput) wardInput.addEventListener('input', onWard);

  var gpsBtn = chain.querySelector('[data-gps-capture]');
  if (gpsBtn) gpsBtn.addEventListener('click', function () {
    if (!navigator.geolocation) {
      setNote('This device cannot capture GPS. Use the ward list instead.', 'error');
      return;
    }
    gpsBtn.disabled = true;
    gpsBtn.setAttribute('aria-busy', 'true');
    setNote('Capturing your location…', 'neutral');
    navigator.geolocation.getCurrentPosition(function (pos) {
      var lat = pos.coords.latitude.toFixed(6), lon = pos.coords.longitude.toFixed(6);
      chain.querySelector('input[name="latitude"]').value = lat;
      chain.querySelector('input[name="longitude"]').value = lon;
      gpsBtn.disabled = false;
      gpsBtn.removeAttribute('aria-busy');
      setNote('GPS captured: ' + lat + ', ' + lon + '. Matching the ward and county…', 'success');
      refreshPreview();
      if (window.__vayumaMapPin && window.__vayumaMapPin.applyFix) window.__vayumaMapPin.applyFix(lat, lon);
      onFixEvent(lat, lon);
    }, function (err) {
      gpsBtn.disabled = false;
      gpsBtn.removeAttribute('aria-busy');
      var msg = 'GPS unavailable. Stand on the farm and try again, or rely on the ward.';
      if (err && err.code === 1) {
        msg = 'Location permission denied. Allow location for this site in your browser, then tap Capture GPS again.';
      } else if (err && (err.code === 2 || err.code === 3)) {
        msg = 'We could not read a location fix. Step outside or near a window and tap Capture GPS again.';
      }
      setNote(msg, 'error');
    }, { enableHighAccuracy: true, timeout: 12000, maximumAge: 60000 });
  });

  /* ---- 2026-12-12 staff rework: optional "Use location" vs "Enter manually".
   * Choosing Use location activates the Maps UI; every recorded fix (GPS
   * capture, Locate me, map tap, pin drag) resolves to the nearest Kenyan
   * ward/sub-county/county and fills the shared fields. Manual typing is the
   * fallback for inconsistent map times and never depends on the network. */
  var modeWrap = chain.querySelector('.onboard-loc-mode');
  var mapPanel = chain.querySelector('[data-loc-mode-panel="map"]');
  function setMode(mode) {
    if (!modeWrap) return;
    Array.prototype.forEach.call(modeWrap.querySelectorAll('[data-loc-mode-choice]'), function (btn) {
      var on = btn.getAttribute('data-loc-mode-choice') === mode;
      btn.classList.toggle('is-active', on);
      btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    if (mapPanel) mapPanel.hidden = mode !== 'map';
    if (mode === 'map') {
      if (window.__vayumaMapPin && window.__vayumaMapPin.refresh) window.__vayumaMapPin.refresh();
      setNote('Map active: tap the map, drag the pin or capture GPS — the ward and county fill in for you.', 'neutral');
    }
  }
  if (modeWrap) {
    modeWrap.addEventListener('click', function (e) {
      var btn = e.target && e.target.closest ? e.target.closest('[data-loc-mode-choice]') : null;
      if (btn) setMode(btn.getAttribute('data-loc-mode-choice'));
    });
  }

  function syncLocationLabel() {
    var label = chain.querySelector('input[name="farmer_location"]');
    if (!label) return;
    var parts = [wardInput && wardInput.value.trim(), subInput && subInput.value.trim()].filter(Boolean);
    if (parts.length) label.value = parts.join(', ');
    else if (countyName()) label.value = countyName();
  }

  var resolveBusy = false;
  function resolveFix(lat, lon) {
    if (!lat || !lon) return;
    // Smart Kenyan coordinate recognition: coordinates -> ward + sub-county +
    // county. Out-of-Kenya or unmatched points fall back to manual entry.
    fetch(api + '?resolve=1&lat=' + encodeURIComponent(lat) + '&lon=' + encodeURIComponent(lon), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j || !j.matched) {
          setNote((j && j.message) || 'No Kenyan ward matches these coordinates. Type the county, sub-county and ward manually.', 'neutral');
          syncLocationLabel();
          return;
        }
        var canonical = canonicalCounty(j.county) || j.county || '';
        if (countyInput && !countyInput.disabled) countyInput.value = canonical;
        if (countySelect) countySelect.value = canonical;
        if (subInput) subInput.value = j.sub_county || '';
        if (wardInput) wardInput.value = j.ward || '';
        ids.county.value = j.county_unit_id || '';
        ids.sub.value = j.sub_county_unit_id || '';
        ids.ward.value = j.ward_unit_id || '';
        if (ids.county.value) load('sub_county', ids.county.value, subList);
        if (ids.sub.value) load('ward', ids.sub.value, wardList);
        var where = [j.ward, j.sub_county, j.county].filter(Boolean).join(', ');
        setNote('Matched from your location: ' + where + '. Tap a field to adjust.', 'success');
        syncLocationLabel();
        refreshPreview();
      })
      .catch(function () { /* offline: manual entry keeps working */ });
  }

  function onFixEvent(lat, lon) {
    if (resolveBusy) return;
    resolveBusy = true;
    setTimeout(function () { resolveBusy = false; }, 300);
    resolveFix(lat, lon);
  }
  window.addEventListener('vayuma:location-fix', function (e) {
    var d = (e && e.detail) || {};
    onFixEvent(d.lat, d.lon);
  });
  ['latitude', 'longitude'].forEach(function (n) {
    var el = chain.querySelector('input[name="' + n + '"]');
    if (el) el.addEventListener('change', function () {
      var lat = chain.querySelector('input[name="latitude"]').value;
      var lon = chain.querySelector('input[name="longitude"]').value;
      onFixEvent(lat, lon);
    });
  });

  // Initial state: seed datalists for whatever is already typed.
  if (countyName()) onCounty();
  refreshPreview();
})();
