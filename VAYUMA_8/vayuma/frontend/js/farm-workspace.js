/* VAYUMA — farmer workspace interactions (Step 2).
 * Honest offline status, farm selector navigation, safe confirmations and
 * conditional fields for enterprise forms. No data is stored client-side. */
(function () {
  'use strict';

  /* ---------- Honest offline indicator ---------- */
  var net = document.getElementById('vaNetStatus');
  if (net) {
    var show = function (online) {
      net.classList.toggle('is-visible', !online);
      net.classList.toggle('va-netstatus--online', online);
      net.textContent = online ? 'Back online.' : 'You are offline. Pages will not load or save until you reconnect — nothing is lost.';
    };
    var update = function () { show(navigator.onLine); };
    window.addEventListener('offline', function () { show(false); });
    window.addEventListener('online', function () { show(true); setTimeout(function () { show(true); net.classList.remove('is-visible'); }, 2500); });
    if (!navigator.onLine) update();
  }

  /* ---------- Farm selector: navigate on change (noscript button fallback) ---------- */
  var farmSelect = document.getElementById('fwFarmSelect');
  if (farmSelect) {
    farmSelect.addEventListener('change', function () {
      var base = farmSelect.dataset.base || 'farmer_dashboard.php';
      var id = farmSelect.value;
      if (!id) return;
      var sep = base.indexOf('?') === -1 ? '?' : '&';
      window.location.href = base + sep + 'farm_id=' + encodeURIComponent(id);
    });
  }

  /* ---------- Confirmation for destructive actions ---------- */
  document.querySelectorAll('[data-confirm]').forEach(function (el) {
    el.addEventListener('click', function (event) {
      if (!window.confirm(el.getAttribute('data-confirm'))) {
        event.preventDefault();
        event.stopPropagation();
      }
    });
  });

  /* ---------- Enterprise form: conditional fields from the shared catalogue ---------- */
  var cropSel = document.getElementById('fwCropSelect');
  if (cropSel) {
    var cropMap = {};
    var mapEl = document.getElementById('fwCropMap');
    if (mapEl) { try { cropMap = JSON.parse(mapEl.textContent || '{}'); } catch (e) { cropMap = {}; } }
    var otherWrap = document.getElementById('fwCropOtherWrap');
    var typeWrap = document.getElementById('fwCropTypeWrap');
    var perWrap = document.getElementById('fwPerennialWrap');

    function sync() {
      var v = cropSel.value;
      var isOther = v === '__other__';
      var meta = cropMap[v] || null;
      if (otherWrap) otherWrap.hidden = !isOther;
      if (typeWrap) typeWrap.hidden = !isOther;
      var perennial = meta ? (meta.p === 'perennial' && meta.c !== 'livestock') : false;
      if (isOther) {
        var checked = document.querySelector('input[name="crop_type"]:checked');
        perennial = !!checked && checked.value === 'perennial';
      }
      if (perWrap) perWrap.hidden = !perennial;
    }
    cropSel.addEventListener('change', sync);
    document.querySelectorAll('input[name="crop_type"]').forEach(function (r) {
      r.addEventListener('change', sync);
    });
    sync();
  }
})();
