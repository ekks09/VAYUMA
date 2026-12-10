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
  var base = (document.querySelector('script[src*="onboarding-location.js"]') || {}).src || '';
  var api = base.replace(/assets\/js\/onboarding-location\.js.*$/, 'api/location_options.php');

  function countyName() {
    return (countyInput && !countyInput.disabled ? countyInput.value : (countySelect ? countySelect.value : '')).trim();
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
        var hit = ((j && j.items) || []).filter(function (it) { return it.name.toLowerCase() === name.toLowerCase(); })[0];
        if (hit) {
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
    if (!navigator.geolocation) { if (note) note.textContent = 'This device cannot capture GPS.'; return; }
    gpsBtn.disabled = true;
    if (note) note.textContent = 'Capturing…';
    navigator.geolocation.getCurrentPosition(function (pos) {
      var lat = pos.coords.latitude.toFixed(6), lon = pos.coords.longitude.toFixed(6);
      chain.querySelector('input[name="latitude"]').value = lat;
      chain.querySelector('input[name="longitude"]').value = lon;
      gpsBtn.disabled = false;
      if (note) note.textContent = 'GPS captured.';
      refreshPreview();
    }, function () {
      gpsBtn.disabled = false;
      if (note) note.textContent = 'GPS unavailable. Stand on the farm and try again, or rely on the ward.';
    }, { enableHighAccuracy: true, timeout: 12000, maximumAge: 60000 });
  });

  // Initial state: seed datalists for whatever is already typed.
  if (countyName()) onCounty();
  refreshPreview();
})();
