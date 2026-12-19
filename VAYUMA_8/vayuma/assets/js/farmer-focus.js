(function () {
  'use strict';

  document.querySelectorAll('[data-fd-task-complete]').forEach(function (button) {
    var focusRow = button.closest('[data-fd-focus-task]');
    var status = focusRow && focusRow.parentElement
      ? focusRow.parentElement.querySelector('[data-fd-task-status]')
      : null;
    var activityId = button.getAttribute('data-activity-id') || '';
    var csrfToken = button.getAttribute('data-csrf-token') || '';

    function friendlyFailure(code, httpStatus) {
      return window.VayumaFeedback
        ? window.VayumaFeedback.failureText(code, httpStatus)
        : (document.documentElement.lang.toLowerCase().indexOf('sw') === 0 ? 'Haikuhifadhiwa. Jaribu tena.' : 'Not saved yet. Please try again.');
    }
    function queueStatus(message, stateName) {
      if (status) {
        if (window.VayumaFeedback) window.VayumaFeedback.setStatus(status, message, stateName);
        else status.textContent = message;
      }
    }
    function applyConfirmed(payload) {
      var done = payload.done === true;
      button.setAttribute('data-action', done ? 'reopen' : 'complete');
      button.setAttribute('aria-pressed', done ? 'true' : 'false');
      button.textContent = payload.label || button.getAttribute('data-error-message');
      button.disabled = false;
      button.removeAttribute('data-pending-key');
      queueStatus(done ? button.getAttribute('data-done-message') : button.getAttribute('data-reopen-message'), 'saved');
    }
    document.addEventListener('vayuma:queuesynced', function (event) {
      if (button.getAttribute('data-pending-key') && event.detail && event.detail.idempotency_key === button.getAttribute('data-pending-key')) {
        // Server confirmation arrived after reconnect; reload the server-rendered
        // checklist so its state is authoritative, never optimistic.
        window.location.reload();
      }
    });
    document.addEventListener('vayuma:queuefailed', function (event) {
      if (button.getAttribute('data-pending-key') && event.detail && event.detail.idempotency_key === button.getAttribute('data-pending-key')) {
        queueStatus(friendlyFailure('server', event.detail.status) + ' ' + (document.documentElement.lang.toLowerCase().indexOf('sw') === 0 ? 'Mabadiliko yako bado yamehifadhiwa kwenye kifaa.' : 'Your change is still saved on this device.'), 'error');
      }
    });
    function queuePending(payload, mutationKey) {
      if (!window.VayumaQueue || !window.VayumaQueue.enqueue) {
        button.disabled = false;
        queueStatus(friendlyFailure('offline', 0), 'error');
        return Promise.resolve(false);
      }
      return window.VayumaQueue.enqueue('api/calendar_task.php', payload, mutationKey).then(function (queuedKey) {
        if (!queuedKey) {
          button.disabled = false;
          queueStatus(friendlyFailure('offline', 0), 'error');
          return false;
        }
        button.setAttribute('data-pending-key', queuedKey);
        button.disabled = true;
        queueStatus(document.documentElement.lang.toLowerCase().indexOf('sw') === 0
          ? 'Imehifadhiwa kwenye kifaa. Itasawazishwa mtandao ukirudi.'
          : 'Saved on this device. It will sync when you’re connected.', 'pending');
        if (navigator.onLine) setTimeout(function () { window.VayumaQueue.flush(); }, 300);
        return true;
      }).catch(function () {
        button.disabled = false;
        queueStatus(friendlyFailure('offline', 0), 'error');
        return false;
      });
    }

    button.addEventListener('click', function () {
      if (button.disabled || !activityId || !csrfToken) return;

      button.disabled = true;
      queueStatus('', 'saving');
      var action = button.getAttribute('data-action') || 'complete';
      var mutationKey = window.VayumaQueue && window.VayumaQueue.uuid ? window.VayumaQueue.uuid() : '';
      var fields = { csrf_token: csrfToken, activity_id: activityId, action: action };
      var body = new URLSearchParams(fields);
      if (mutationKey) body.append('idempotency_key', mutationKey);

      fetch('api/calendar_task.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' },
        body: body
      }).then(function (response) {
        return response.json().catch(function () { return {}; }).then(function (payload) {
          return { response: response, payload: payload };
        });
      }).then(function (result) {
        if (result.response.ok && result.payload && result.payload.ok === true) {
          applyConfirmed(result.payload);
          return;
        }
        if (result.response.status >= 500 && mutationKey) {
          return queuePending(fields, mutationKey);
        }
        button.disabled = false;
        queueStatus(friendlyFailure(result.payload && result.payload.code, result.response.status), 'error');
      }).catch(function () {
        if (mutationKey) return queuePending(fields, mutationKey);
        button.disabled = false;
        queueStatus(friendlyFailure('offline', 0), 'error');
      });
    });
  });

  var calendar = document.querySelector('[data-fd-calendar]');
  var calendarCard = calendar && calendar.closest('.fd-calendar');
  var calendarData = calendarCard && calendarCard.querySelector('[data-fd-calendar-data]');
  var agenda = calendarCard && calendarCard.querySelector('[data-fd-calendar-agenda]');
  if (calendar && calendarData && agenda) {
    var activitiesByDate = {};
    try {
      activitiesByDate = JSON.parse(calendarData.textContent || '{}');
    } catch (error) {
      activitiesByDate = {};
      var calendarStatus = agenda.querySelector('[data-fd-calendar-empty]');
      if (calendarStatus) {
        calendarStatus.hidden = false;
        calendarStatus.textContent = calendarCard.getAttribute('data-error-message') || '';
      }
    }

    function renderCalendarDay(button) {
      var date = button.getAttribute('data-date') || '';
      if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) return;
      calendar.querySelectorAll('[data-fd-calendar-day]').forEach(function (day) {
        var selected = day === button;
        day.classList.toggle('is-selected', selected);
        day.setAttribute('aria-pressed', selected ? 'true' : 'false');
      });

      var tasks = Array.isArray(activitiesByDate[date]) ? activitiesByDate[date] : [];
      var heading = agenda.querySelector('[data-fd-calendar-date]');
      var list = agenda.querySelector('[data-fd-calendar-tasks]');
      var empty = agenda.querySelector('[data-fd-calendar-empty]');
      if (heading) {
        var dateValue = new Date(date + 'T12:00:00');
        var locale = calendarCard.getAttribute('data-calendar-locale') || 'en-KE';
        var dateLabel = isNaN(dateValue.getTime()) ? date : dateValue.toLocaleDateString(locale, { weekday: 'short', day: 'numeric', month: 'short' });
        var countPattern = calendarCard.getAttribute('data-count-pattern') || '%d scheduled';
        heading.textContent = dateLabel + ' · ' + countPattern.replace('%d', String(tasks.length));
      }
      if (list) {
        list.textContent = '';
        tasks.forEach(function (task) {
          if (!task || typeof task.title !== 'string') return;
          var item = document.createElement('li');
          var dot = document.createElement('span');
          dot.className = 'fd-calendar__task-dot';
          dot.setAttribute('aria-hidden', 'true');
          var link = document.createElement('a');
          link.href = 'calendar.php?view=day&date=' + encodeURIComponent(date);
          link.textContent = task.title;
          item.appendChild(dot);
          item.appendChild(link);
          list.appendChild(item);
        });
      }
      if (empty) {
        empty.hidden = tasks.length > 0;
        if (tasks.length === 0) empty.textContent = calendarCard.getAttribute('data-empty-message') || empty.textContent;
      }
    }

    calendar.addEventListener('click', function (event) {
      var button = event.target.closest('[data-fd-calendar-day]');
      if (button && calendar.contains(button) && !button.classList.contains('is-outside')) renderCalendarDay(button);
    });

    calendar.addEventListener('keydown', function (event) {
      var button = event.target.closest('[data-fd-calendar-day]');
      if (!button || !calendar.contains(button)) return;
      var delta = event.key === 'ArrowLeft' ? -1 : (event.key === 'ArrowRight' ? 1 : (event.key === 'ArrowUp' ? -7 : (event.key === 'ArrowDown' ? 7 : 0)));
      if (!delta) return;
      var currentDate = new Date((button.getAttribute('data-date') || '') + 'T12:00:00');
      if (isNaN(currentDate.getTime())) return;
      currentDate.setDate(currentDate.getDate() + delta);
      var targetIso = currentDate.getFullYear() + '-' + String(currentDate.getMonth() + 1).padStart(2, '0') + '-' + String(currentDate.getDate()).padStart(2, '0');
      var target = calendar.querySelector('[data-fd-calendar-day][data-date="' + targetIso + '"]');
      if (target && !target.classList.contains('is-outside')) {
        event.preventDefault();
        target.focus();
        renderCalendarDay(target);
      }
    });
    var initialDay = calendar.querySelector('[data-fd-calendar-day][aria-pressed="true"]');
    if (initialDay) renderCalendarDay(initialDay);
  }
})();
