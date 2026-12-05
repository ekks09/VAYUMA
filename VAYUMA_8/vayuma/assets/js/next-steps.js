/* VAYUMA — "Later" on next steps (lib/next_steps.php).
 * Progressive enhancement: without JavaScript the form posts and the page
 * reloads with the step hidden for 24 hours. With JavaScript the step fades
 * out in place; when the main step is hidden the page reloads so the next
 * step can take its place (the three-step cap is applied after snoozing). */
(function () {
  'use strict';
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || !form.matches || !form.matches('form[data-ns-later]') || !window.fetch || !window.FormData) return;
    event.preventDefault();
    var button = form.querySelector('button');
    if (button) button.disabled = true;
    fetch(form.action, {
      method: 'POST',
      body: new FormData(form),
      credentials: 'same-origin',
      headers: { Accept: 'application/json' }
    }).then(function (res) {
      return res.json().catch(function () { return { ok: false }; });
    }).then(function (data) {
      if (!data || !data.ok) { form.submit(); return; }
      var card = form.closest('[data-next-steps]');
      var item = form.closest('[data-ns-tier="secondary"]');
      if (!card) return;
      if (item) {
        var list = item.parentNode;
        item.remove();
        if (list && !list.children.length) {
          var then = card.querySelector('.vy-ns__then');
          if (then) then.remove();
          list.remove();
        }
        return;
      }
      card.classList.add('is-leaving');
      window.setTimeout(function () { window.location.reload(); }, 220);
    }).catch(function () {
      form.submit();
    });
  });
})();

/* ── Next steps: telemetry beacon + snooze/complete/dismiss via API ──
   Progressive enhancement; the form POST fallback in api/next_steps/action.php
   works without JavaScript. ── */
(function () {
  'use strict';
  if (!window.fetch || !window.FormData) return;

  var apiRoot = window.location.origin + window.location.pathname
    .replace(/\/[^\/]*$/, '') + '/api/next_steps/';

  // Snooze / complete / dismiss via fetch (new widget uses data-ns-snooze).
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || !form.matches || !form.matches('form[data-ns-snooze]')) return;
    event.preventDefault();
    var button = form.querySelector('button');
    var orig = button ? button.textContent : '';
    if (button) { button.disabled = true; button.textContent = '…'; }
    var data = {};
    new FormData(form).forEach(function (v, k) { data[k] = v; });
    fetch(apiRoot + 'action.php', {
      method: 'POST', headers: { Accept: 'application/json' },
      credentials: 'same-origin', body: new FormData(form)
    }).then(function (res) { return res.json().catch(function () { return { ok: false }; }); })
      .then(function (res) {
        if (res && res.ok) {
          var card = form.closest('.vayuma-ns, .vayuma-ns__queue-item');
          if (card) {
            card.style.opacity = '0';
            card.style.transition = 'opacity 0.3s ease';
            setTimeout(function () {
              card.remove();
              var parent = card.parentElement;
              if (parent && parent.children.length === 0 && parent.parentElement) {
                parent.parentElement.remove();
              }
            }, 300);
          }
        } else {
          form.submit();
        }
      }).catch(function () { form.submit(); })
      .finally(function () { if (button) { button.disabled = false; button.textContent = orig; } });
  });

  // Telemetry beacon for the current module (best-effort, silent on failure).
  var moduleEl = document.querySelector('[data-ns-module]');
  var labelEl = document.querySelector('[data-ns-label]');
  var module = moduleEl ? moduleEl.getAttribute('data-ns-module') : '';
  var label = labelEl ? labelEl.getAttribute('data-ns-label') : '';
  if (module) {
    var fd = new FormData();
    fd.append('module', module);
    fd.append('url', window.location.pathname);
    if (label) fd.append('label', label);
    var tokenMeta = document.querySelector('meta[name="vayuma-csrf-token"]');
    if (tokenMeta) fd.append('csrf_token', tokenMeta.getAttribute('content'));
    fetch(apiRoot + 'telemetry.php', { method: 'POST', body: fd, credentials: 'same-origin' })
      .catch(function () { /* silent */ });
  }
})();
