/* VAYUMA — farm map pin picker (Leaflet) + reliable location capture.
 *
 * Fails loudly, never silently: when the Leaflet CDN is unavailable the map
 * host shows a friendly fallback and the Locate control still writes the GPS
 * inputs. Permission problems and timeouts get specific messages.
 */
(function () {
  'use strict';
  var mapEl = document.getElementById('farmMapPin');
  if (!mapEl) return;

  var latIn = document.querySelector('input[name="latitude"]');
  var lonIn = document.querySelector('input[name="longitude"]');
  var statusEl = mapEl.parentNode ? mapEl.parentNode.querySelector('[data-map-note]') : null;

  if (!statusEl && mapEl.parentNode) {
    statusEl = document.createElement('p');
    statusEl.className = 'onboard-gps-note';
    statusEl.setAttribute('data-map-note', '');
    statusEl.hidden = true;
    mapEl.parentNode.appendChild(statusEl);
  }

  function say(message, tone) {
    if (!statusEl) return;
    statusEl.textContent = message;
    statusEl.hidden = !message;
    statusEl.setAttribute('data-tone', tone || 'neutral');
    statusEl.classList.toggle('is-error', tone === 'error');
    statusEl.classList.toggle('is-success', tone === 'success');
  }

  /* Locate control: the one action that must trigger a real location
     request on every map surface (staff capture and farmer edit alike). */
  var locateBtn = document.createElement('button');
  locateBtn.type = 'button';
  locateBtn.className = 'va-btn va-btn--outline va-btn--sm';
  locateBtn.setAttribute('data-locate-me', '');
  locateBtn.textContent = 'Locate me';
  if (mapEl.parentNode) mapEl.parentNode.insertBefore(locateBtn, mapEl.nextSibling);

  locateBtn.addEventListener('click', function () {
    if (!navigator.geolocation) {
      say('This device cannot share location. Type the coordinates or pick the ward instead.', 'error');
      return;
    }
    locateBtn.disabled = true;
    locateBtn.setAttribute('aria-busy', 'true');
    say('Finding your location…', 'neutral');
    navigator.geolocation.getCurrentPosition(function (pos) {
      var lat = pos.coords.latitude.toFixed(6), lon = pos.coords.longitude.toFixed(6);
      if (latIn) latIn.value = lat;
      if (lonIn) lonIn.value = lon;
      locateBtn.disabled = false;
      locateBtn.removeAttribute('aria-busy');
      say('Location pinned: ' + lat + ', ' + lon + '. Save to keep it.', 'success');
      if (window.__vayumaMapPin && window.__vayumaMapPin.applyFix) {
        window.__vayumaMapPin.applyFix(lat, lon);
      }
    }, function (err) {
      locateBtn.disabled = false;
      locateBtn.removeAttribute('aria-busy');
      var msg = 'We could not read a location fix. Step outside or near a window and try again.';
      if (err && err.code === 1) {
        msg = 'Location permission denied. Allow location for this site in your browser, then tap Locate me again.';
      } else if (err && (err.code === 2 || err.code === 3)) {
        msg = 'Location took too long or is unavailable right now. Tap Locate me to retry.';
      }
      say(msg, 'error');
    }, { enableHighAccuracy: true, timeout: 12000, maximumAge: 60000 });
  });

  if (!window.L) {
    mapEl.style.minHeight = '220px';
    mapEl.innerHTML = '<div style="display:flex;align-items:center;justify-content:center;height:100%;padding:18px;text-align:center;color:#52655A;font:600 13px/1.5 system-ui,sans-serif;">The live map could not load (offline or blocked). Tap “Locate me” or type the coordinates — saving works either way.</div>';
    say('Map preview unavailable — GPS capture still works.', 'neutral');
    return;
  }

  // Centre order (2026-12-10): saved coordinates, then the page's assigned
  // county/ward (data-map-center-*), and only then the Nairobi fallback.
  var startLat = parseFloat(latIn && latIn.value) || parseFloat(mapEl && mapEl.dataset && mapEl.dataset.mapCenterLat) || -1.2921;
  var startLon = parseFloat(lonIn && lonIn.value) || parseFloat(mapEl && mapEl.dataset && mapEl.dataset.mapCenterLon) || 36.8219;
  var hasFix = latIn && latIn.value && lonIn && lonIn.value;

  var map = L.map('farmMapPin').setView([startLat, startLon], hasFix ? 15 : 6);
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '&copy; OpenStreetMap contributors'
  }).addTo(map);

  var marker = null;
  if (hasFix) {
    marker = L.marker([startLat, startLon], { draggable: true }).addTo(map);
  }

  /* Every recorded fix announces itself so the onboarding cascade can resolve
     coordinates -> Kenyan ward/sub-county/county (2026-12-12 staff rework). */
  function notifyFix(lat, lon) {
    try {
      window.dispatchEvent(new CustomEvent('vayuma:location-fix', { detail: { lat: String(lat), lon: String(lon) } }));
    } catch (e) { /* older browsers: manual fields still work */ }
  }

  function applyFix(lat, lon) {
    var la = parseFloat(lat), lo = parseFloat(lon);
    if (isNaN(la) || isNaN(lo)) return;
    if (marker) {
      marker.setLatLng([la, lo]);
    } else {
      marker = L.marker([la, lo], { draggable: true }).addTo(map);
    }
    map.setView([la, lo], 16);
    if (latIn) latIn.value = la.toFixed(6);
    if (lonIn) lonIn.value = lo.toFixed(6);
    notifyFix(la.toFixed(6), lo.toFixed(6));
  }

  map.on('click', function (e) {
    if (!e || !e.latlng) return;
    applyFix(e.latlng.lat, e.latlng.lng);
  });

  if (marker) {
    marker.on('dragend', function () {
      var p = marker.getLatLng();
      if (latIn) latIn.value = p.lat.toFixed(6);
      if (lonIn) lonIn.value = p.lng.toFixed(6);
      notifyFix(p.lat.toFixed(6), p.lng.toFixed(6));
    });
  }

  window.__vayumaMapPin = {
    map: map,
    applyFix: applyFix,
    /* Tab switches can reveal a map that was initialized while hidden (zero
       size); callers invoke refresh() when the surface becomes visible. */
    refresh: function () { if (map) { try { map.invalidateSize(); } catch (e) {} } }
  };

  /* First-time help: tell the user the map is interactive. */
  if (!hasFix) {
    say('Tap the map, drag the pin, or use “Locate me” to set the exact farm point.', 'neutral');
  }
})();
