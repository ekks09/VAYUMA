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
