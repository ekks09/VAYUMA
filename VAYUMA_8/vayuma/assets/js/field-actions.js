/* VAYUMA — Offline-capable field actions.
 *
 * Forms marked data-field-action="advance_stage|log_livestock|
 * community_follow|community_comment|community_inquiry" POST to
 * api/field_action.php. Online they apply immediately; offline (or on
 * any network/5xx failure) the exact fields are queued in IndexedDB via
 * VayumaQueue with a client UUID idempotency_key and replayed when
 * connectivity returns — no duplicate stage advances, livestock logs,
 * follows, comments or inquiries. Without JavaScript (or if the queue
 * failed to load) the forms keep their classic full-page POST targets.
 */
(function () {
  'use strict';
  if (!window.VayumaQueue) return;
  var ENDPOINT = 'api/field_action.php';

  function flipFollow(form) {
    var btn = form.querySelector('[data-vc-follow-toggle]');
    if (!btn) return;
    var alt = btn.getAttribute('data-follow-alt');
    if (!alt) return;
    btn.setAttribute('data-follow-alt', btn.textContent);
    btn.textContent = alt;
    btn.setAttribute('aria-pressed', btn.getAttribute('aria-pressed') === 'true' ? 'false' : 'true');
  }

  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form || typeof form.getAttribute !== 'function') return;
    var action = form.getAttribute('data-field-action');
    if (!action) return;
    e.preventDefault();

    var fields = { action: action };
    try {
      new FormData(form).forEach(function (value, name) {
        if (name === 'fd_action' || name === 'comm_action') return;
        fields[name] = value;
      });
    } catch (err) { return; }
    if (!fields.csrf_token && fields.fd_csrf) fields.csrf_token = fields.fd_csrf;
    delete fields.fd_csrf;

    var btn = form.querySelector('button[type="submit"], button:not([type])');
    function queue() {
      // Without a signed-in account nothing is stored, so do not claim it was saved.
      if (!window.VayumaQueue.canQueue()) { if (btn) btn.disabled = false; return; }
      window.VayumaQueue.enqueue(ENDPOINT, fields).then(function (key) {
        if (!key) { if (btn) btn.disabled = false; return; }
        if (action === 'community_follow') flipFollow(form);
        if (btn) { btn.disabled = true; btn.textContent = window.VayumaQueue.queuedText(); }
      });
    }

    if (!navigator.onLine) { queue(); return; }
    var body = new URLSearchParams();
    Object.keys(fields).forEach(function (k) { body.append(k, fields[k]); });
    fetch(ENDPOINT, {
      method: 'POST', body: body, credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }
    }).then(function (r) {
      if (!r.ok) throw new Error('http ' + r.status);
      return r.json();
    }).then(function (json) {
      if (json && json.ok) {
        if (action === 'community_follow') { flipFollow(form); return; }
        window.location.reload();
      } else {
        queue();
      }
    }).catch(queue);
  });
})();
