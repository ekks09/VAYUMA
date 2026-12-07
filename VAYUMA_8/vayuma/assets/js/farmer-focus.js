(function () {
  'use strict';

  document.querySelectorAll('[data-fd-task-complete]').forEach(function (button) {
    var focusRow = button.closest('[data-fd-focus-task]');
    var status = focusRow && focusRow.parentElement
      ? focusRow.parentElement.querySelector('[data-fd-task-status]')
      : null;
    var activityId = button.getAttribute('data-activity-id') || '';
    var csrfToken = button.getAttribute('data-csrf-token') || '';

    button.addEventListener('click', function () {
      if (button.disabled || !activityId || !csrfToken) return;

      button.disabled = true;
      if (status) status.textContent = '';

      var body = new URLSearchParams({
        csrf_token: csrfToken,
        activity_id: activityId,
        action: button.getAttribute('data-action') || 'complete'
      });

      fetch('api/calendar_task.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' },
        body: body
      }).then(function (response) {
        return response.json().then(function (payload) {
          if (!response.ok || !payload || payload.ok !== true) {
            throw new Error(payload && payload.error ? payload.error : button.getAttribute('data-error-message'));
          }
          return payload;
        });
      }).then(function (payload) {
        var done = payload.done === true;
        button.setAttribute('data-action', done ? 'reopen' : 'complete');
        button.setAttribute('aria-pressed', done ? 'true' : 'false');
        button.textContent = payload.label || button.getAttribute('data-error-message');
        button.disabled = false;
        if (status) {
          status.textContent = done
            ? button.getAttribute('data-done-message')
            : button.getAttribute('data-reopen-message');
        }
      }).catch(function (error) {
        button.disabled = false;
        if (status) status.textContent = error.message || button.getAttribute('data-error-message');
      });
    });
  });
})();
