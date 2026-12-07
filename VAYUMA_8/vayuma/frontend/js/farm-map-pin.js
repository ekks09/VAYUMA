/* VAYUMA — Farm GPS pin on the location editor (Leaflet + OpenStreetMap).
 * Loads only when #farmMapPin exists (farm_edit.php). If the Leaflet CDN is
 * unreachable the map stays empty and the device-GPS button in
 * farm-setup.js keeps working — the pin is an enhancement, never a
 * requirement. Clicking the map or dragging the marker writes the same
 * hidden latitude/longitude inputs the form already posts. */
(function () {
  'use strict';
  var mapEl = document.getElementById('farmMapPin');
  var latIn = document.getElementById('latitude');
  var lonIn = document.getElementById('longitude');
  if (!mapEl || !latIn || !lonIn || typeof window.L === 'undefined') return;

  var hasFix = function () { return latIn.value !== '' && lonIn.value !== ''; };
  var start = hasFix() ? [parseFloat(latIn.value), parseFloat(lonIn.value)] : [-0.5, 37.5];
  var zoom = hasFix() ? 15 : 7;

  var map = window.L.map(mapEl).setView(start, zoom);
  window.L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
  }).addTo(map);

  var marker = null;
  var card = document.getElementById('gpsCard');
  var statusEl = document.getElementById('gpsStatus');
  var clearFlag = document.getElementById('gpsClearFlag');

  var inKenya = function (lat, lon) { return lat >= -5.1 && lat <= 5.7 && lon >= 33.4 && lon <= 42.1; };

  var applyFix = function (lat, lon, source) {
    if (!inKenya(lat, lon)) return;
    latIn.value = lat.toFixed(6);
    lonIn.value = lon.toFixed(6);
    if (clearFlag) clearFlag.disabled = true;
    if (card) card.setAttribute('data-state', 'ok');
    if (statusEl) {
      statusEl.textContent = (source === 'pin' ? 'Pinned on map' : 'Location saved') +
        ' · ' + lat.toFixed(6) + ', ' + lon.toFixed(6);
    }
    var clearBtn = document.getElementById('gpsClear');
    if (clearBtn) clearBtn.hidden = false;
  };

  var placeMarker = function (lat, lon) {
    if (marker) {
      marker.setLatLng([lat, lon]);
    } else {
      marker = window.L.marker([lat, lon], { draggable: true }).addTo(map);
      marker.on('dragend', function () {
        var pos = marker.getLatLng();
        applyFix(pos.lat, pos.lng, 'pin');
      });
    }
  };

  if (hasFix()) placeMarker(parseFloat(latIn.value), parseFloat(lonIn.value));

  map.on('click', function (e) {
    placeMarker(e.latlng.lat, e.latlng.lng);
    applyFix(e.latlng.lat, e.latlng.lng, 'pin');
  });

  /* Device-GPS captures (farm-setup.js) write the same inputs: keep the
     marker in sync without fighting the user while they drag. */
  var lastSynced = latIn.value + ',' + lonIn.value;
  setInterval(function () {
    var current = latIn.value + ',' + lonIn.value;
    if (current === lastSynced || !hasFix()) return;
    if (marker && marker.dragging && marker.dragging._moving) return;
    lastSynced = current;
    var lat = parseFloat(latIn.value), lon = parseFloat(lonIn.value);
    placeMarker(lat, lon);
    map.setView([lat, lon], Math.max(map.getZoom(), 13));
  }, 800);
})();
