(function () {
  'use strict';
  var SW = String(document.documentElement.lang || '').toLowerCase().indexOf('sw') === 0;
  function copy(en, sw) { return SW ? sw : en; }

  document.addEventListener('error', function (event) {
    var image = event.target;
    if (!image || image.tagName !== 'IMG' || !image.hasAttribute('data-listing-image')) return;
    var fallback = document.createElement('div');
    fallback.className = 'listing-photo listing-photo--empty';
    fallback.setAttribute('aria-hidden', 'true');
    fallback.innerHTML = '<svg viewBox="0 0 48 48" focusable="false"><path d="M37 9C23 9 12 14 10 25c-1 7 4 12 11 11 11-2 16-13 16-27ZM11 37c5-8 11-14 19-20"/></svg>';
    image.replaceWith(fallback);
  }, true);

  document.addEventListener('click', function (event) {
    var step = event.target.closest('[data-stock-step]');
    var zero = event.target.closest('[data-stock-zero]');
    if (!step && !zero) return;
    var form = event.target.closest('[data-stock-form]');
    var input = form && form.querySelector('[data-stock-value]');
    if (!form || !input) return;
    if (zero) input.value = '0';
    else input.value = String(Math.max(0, Math.round(((Number(input.value) || 0) + Number(step.getAttribute('data-stock-step'))) * 100) / 100));
    form.requestSubmit ? form.requestSubmit() : form.submit();
  });

  var dialog = document.getElementById('listingDeleteDialog');
  var pendingForm = null;
  if (dialog) {
    document.addEventListener('submit', function (event) {
      var form = event.target.closest && event.target.closest('[data-listing-delete]');
      if (!form || pendingForm === form) return;
      event.preventDefault(); pendingForm = form;
      var title = dialog.querySelector('[data-delete-title]');
      var body = dialog.querySelector('[data-delete-body]');
      if (title) title.textContent = copy('Remove this listing?', 'Uondoe tangazo hili?');
      if (body) body.textContent = copy('Buyers will no longer see it after removal.', 'Wanunuzi hawataliona baada ya kuliondoa.');
      if (dialog.showModal) dialog.showModal();
      else { pendingForm = null; HTMLFormElement.prototype.submit.call(form); }
    });
    dialog.addEventListener('click', function (event) {
      if (event.target.closest('[data-delete-cancel]')) { dialog.close(); pendingForm = null; }
      if (event.target.closest('[data-confirm-delete]') && pendingForm) {
        var form = pendingForm; pendingForm = null; dialog.close();
        HTMLFormElement.prototype.submit.call(form);
      }
    });
    dialog.addEventListener('cancel', function () { pendingForm = null; });
  }
})();
