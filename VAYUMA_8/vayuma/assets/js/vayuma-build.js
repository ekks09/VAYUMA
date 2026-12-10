/* VAYUMA — build classification (web vs PWA) on the client.
 *
 * The installed app runs in standalone display mode; a browser visit does not.
 * This script classifies the visit before paint:
 *   - sets <html data-vayuma-build="web|pwa"> (CSS and install prompts key off it)
 *   - exposes window.vayumaBuild / window.vayumaIsPwa for page scripts
 *   - remembers the last build in localStorage so server hints can see it
 * The detection is the same one used by the PWA router (start.php) and the
 * install flow (frontend/js/pwa.js). No private data is read or stored.
 */
(function () {
  'use strict';
  var standalone = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
    || window.navigator.standalone === true
    || (window.matchMedia && window.matchMedia('(display-mode: window-controls-overlay)').matches);
  var build = standalone ? 'pwa' : 'web';
  try { localStorage.setItem('vayuma_build', build); } catch (_) { /* storage can be disabled */ }
  document.documentElement.setAttribute('data-vayuma-build', build);
  window.vayumaBuild = build;
  window.vayumaIsPwa = standalone;
  // Build-aware links: shared screens point back at the welcome screen of the
  // build the visitor is actually in (data-build-web-href / data-build-pwa-href).
  var attr = build === 'pwa' ? 'data-build-pwa-href' : 'data-build-web-href';
  document.querySelectorAll('[' + attr + ']').forEach(function (link) {
    link.setAttribute('href', link.getAttribute(attr));
  });
})();
