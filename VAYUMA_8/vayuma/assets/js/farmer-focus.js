(function () {
  'use strict';

  function storageKey(button) {
    var title = button.getAttribute('data-focus-title') || 'today-focus';
    var date = button.getAttribute('data-focus-date') || '';
    return 'vayuma:farmer-focus:' + date + ':' + title;
  }

  document.querySelectorAll('[data-fd-focus-check]').forEach(function (button) {
    var key = storageKey(button);
    var saved = false;
    try { saved = localStorage.getItem(key) === '1'; } catch (_) {}
    button.setAttribute('aria-pressed', saved ? 'true' : 'false');

    button.addEventListener('click', function () {
      var pressed = button.getAttribute('aria-pressed') !== 'true';
      button.setAttribute('aria-pressed', pressed ? 'true' : 'false');
      try { localStorage.setItem(key, pressed ? '1' : '0'); } catch (_) {}
    });
  });
})();
