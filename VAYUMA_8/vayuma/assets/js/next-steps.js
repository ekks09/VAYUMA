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
