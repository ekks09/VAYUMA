/* VAYUMA — Setup strip dismissal.
 *
 * The dashboard setup strip is deliberately slim, and the farmer can
 * dismiss it ("Not now" ×). The dismissal is stored against the exact
 * done/total signature: completing another step changes the signature,
 * so the strip comes back until setup reaches 100% (then the server
 * stops rendering it entirely). localStorage only — works offline and
 * never blocks the first paint of field-critical content. */
(function () {
  'use strict';
  var el = document.querySelector('[data-fd-setup]');
  if (!el) return;
  var key = 'vayuma_setup_dismissed';
  var sig = (el.getAttribute('data-done') || '') + '/' + (el.getAttribute('data-total') || '');
  try {
    var saved = JSON.parse(window.localStorage.getItem(key) || 'null');
    if (saved && saved.sig === sig) { el.remove(); return; }
  } catch (e) { /* storage unavailable: strip simply stays */ }
  var btn = el.querySelector('[data-fd-setup-dismiss]');
  if (!btn) return;
  btn.addEventListener('click', function () {
    try { window.localStorage.setItem(key, JSON.stringify({ sig: sig, at: Date.now() })); } catch (e) {}
    el.remove();
  });
})();
