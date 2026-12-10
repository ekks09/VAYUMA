(function () {
  'use strict';

  // Africa/Nairobi calendar date (YYYY-MM-DD). toISOString() is UTC and can be
  // a day off during EAT evenings / early mornings, so it must never anchor "today".
  function nairobiToday() {
    try {
      var parts = new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Nairobi', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date());
      var y = '', m = '', d = '';
      parts.forEach(function (p) { if (p.type === 'year') y = p.value; else if (p.type === 'month') m = p.value; else if (p.type === 'day') d = p.value; });
      if (/^\d{4}$/.test(y) && /^\d{2}$/.test(m) && /^\d{2}$/.test(d)) return y + '-' + m + '-' + d;
    } catch (_) { /* Intl unavailable — fall through to device-local date */ }
    var now = new Date();
    return now.getFullYear() + '-' + ('0' + (now.getMonth() + 1)).slice(-2) + '-' + ('0' + now.getDate()).slice(-2);
  }

  function initSmartCalendar() {
    var root = document.getElementById('scAppRoot');
    var calEl = document.getElementById('scFullCalendar');
    if (!root || !calEl || typeof window.FullCalendar === 'undefined') {
      return;
    }

    if (window.lucide && typeof window.lucide.createIcons === 'function') {
      window.lucide.createIcons();
    }

    var userId = parseInt(root.getAttribute('data-user-id') || '0', 10);
    var csrfToken = root.getAttribute('data-csrf') || '';
    var initialDate = root.getAttribute('data-initial-date') || nairobiToday();
    var requestedView = root.getAttribute('data-initial-view') || '';

    var cropsByFarmEl = document.getElementById('scCropsByFarmJson');
    var cropsByFarm = {};
    if (cropsByFarmEl && cropsByFarmEl.textContent) {
      try {
        cropsByFarm = JSON.parse(cropsByFarmEl.textContent) || {};
      } catch (_) {
        cropsByFarm = {};
      }
    }

    // Filter state
    var filterFarmEl = document.getElementById('scFilterFarm');
    var filterCropEl = document.getElementById('scFilterCrop');
    var statusTabs = Array.prototype.slice.call(document.querySelectorAll('[data-sc-status-tab]'));
    var catChips = Array.prototype.slice.call(document.querySelectorAll('[data-sc-cat-chip]'));

    var activeStatusTab = root.getAttribute('data-initial-status') || 'all';
    var activeCategory = root.getAttribute('data-initial-category') || '';

    // Sync banner & offline queue counter
    var syncBar = document.getElementById('scSyncBanner');
    var syncText = document.getElementById('scSyncBannerText');
    var syncFlushBtn = document.getElementById('scSyncFlushBtn');

    function updateSyncBanner() {
      if (!syncBar || !syncText || !window.VayumaOfflineStore) return;
      window.VayumaOfflineStore.pendingCount().then(function (count) {
        if (!navigator.onLine) {
          syncBar.hidden = false;
          syncText.textContent = count > 0
            ? 'Offline mode · ' + count + ' task change(s) queued in IndexedDB and will sync automatically when online.'
            : 'Offline mode · Viewing locally cached calendar events. New changes will queue safely on this device.';
        } else if (count > 0) {
          syncBar.hidden = false;
          syncText.textContent = 'Syncing ' + count + ' queued offline task change(s)…';
        } else {
          syncBar.hidden = true;
        }
      });
    }

    function flushOfflineMutations() {
      if (!window.VayumaOfflineStore || !navigator.onLine) {
        updateSyncBanner();
        return;
      }
      window.VayumaOfflineStore.flushQueue(csrfToken, function (summary) {
        updateSyncBanner();
        if (summary.synced > 0 && calendar) {
          calendar.refetchEvents();
        }
      });
    }

    window.addEventListener('online', flushOfflineMutations);
    window.addEventListener('offline', updateSyncBanner);
    if (syncFlushBtn) {
      syncFlushBtn.addEventListener('click', flushOfflineMutations);
    }

    // Choose responsive default view (<=640px defaults to listWeek or timeGridDay)
    var isSmallViewport = window.innerWidth <= 640;
    var viewMap = {
      month: 'dayGridMonth',
      week: 'timeGridWeek',
      day: 'timeGridDay',
      agenda: 'listWeek'
    };
    var initialFcView = viewMap[requestedView] || (isSmallViewport ? 'listWeek' : 'dayGridMonth');

    function currentScopeKey() {
      var f = filterFarmEl ? filterFarmEl.value : '';
      var c = filterCropEl ? filterCropEl.value : '';
      return [f || 'all', c || 'all', activeCategory || 'all', activeStatusTab || 'all'].join(':');
    }

    var calendar = new window.FullCalendar.Calendar(calEl, {
      initialView: initialFcView,
      initialDate: initialDate,
      firstDay: 1,
      height: 'auto',
      nowIndicator: true,
      editable: true,
      selectable: true,
      dayMaxEvents: 3,
      headerToolbar: {
        left: 'prev,next today',
        center: 'title',
        right: 'dayGridMonth,timeGridWeek,timeGridDay,listWeek'
      },
      buttonText: {
        today: 'Today',
        dayGridMonth: 'Month',
        timeGridWeek: 'Week',
        timeGridDay: 'Day',
        listWeek: 'List'
      },
      events: function (fetchInfo, successCallback, failureCallback) {
        var params = new URLSearchParams({
          start: fetchInfo.startStr,
          end: fetchInfo.endStr
        });
        if (filterFarmEl && filterFarmEl.value) params.set('farm_id', filterFarmEl.value);
        if (filterCropEl && filterCropEl.value) params.set('crop_id', filterCropEl.value);
        if (activeCategory) params.set('category', activeCategory);
        if (activeStatusTab && activeStatusTab !== 'all') params.set('status_tab', activeStatusTab);

        if (!navigator.onLine && window.VayumaOfflineStore) {
          window.VayumaOfflineStore.getCalendarSnapshot(userId, currentScopeKey()).then(function (snap) {
            successCallback(snap && Array.isArray(snap.events) ? snap.events : []);
          });
          return;
        }

        fetch('api/calendar/events.php?' + params.toString(), {
          credentials: 'same-origin',
          headers: { Accept: 'application/json' }
        })
          .then(function (r) { return r.json(); })
          .then(function (json) {
            if (json && json.ok && json.data && Array.isArray(json.data.events)) {
              if (window.VayumaOfflineStore && userId > 0) {
                window.VayumaOfflineStore.saveCalendarSnapshot(userId, currentScopeKey(), json.data.events);
              }
              successCallback(json.data.events);
            } else {
              failureCallback(new Error((json && json.error) || 'Failed to load events'));
            }
          })
          .catch(function (err) {
            if (window.VayumaOfflineStore && userId > 0) {
              window.VayumaOfflineStore.getCalendarSnapshot(userId, currentScopeKey()).then(function (snap) {
                if (snap && Array.isArray(snap.events)) {
                  successCallback(snap.events);
                } else {
                  failureCallback(err);
                }
              });
            } else {
              failureCallback(err);
            }
          });
      },
      eventClassNames: function (arg) {
        var st = arg.event.extendedProps && arg.event.extendedProps.status;
        return st === 'completed' ? ['is-completed-task'] : [];
      },
      eventContent: function (arg) {
        var props = arg.event.extendedProps || {};
        var isDone = props.status === 'completed';

        var wrap = document.createElement('div');
        wrap.style.display = 'flex';
        wrap.style.alignItems = 'center';
        wrap.style.overflow = 'hidden';

        var checkBtn = document.createElement('button');
        checkBtn.type = 'button';
        checkBtn.className = 'sc-ev-check' + (isDone ? ' is-done' : '');
        checkBtn.title = isDone ? 'Completed (tap to reopen)' : 'Mark complete';
        checkBtn.setAttribute('aria-label', checkBtn.title);
        checkBtn.textContent = isDone ? '✓' : '';
        checkBtn.addEventListener('click', function (ev) {
          ev.stopPropagation();
          ev.preventDefault();
          toggleTaskComplete(arg.event, !isDone);
        });

        var titleSpan = document.createElement('span');
        titleSpan.style.overflow = 'hidden';
        titleSpan.style.textOverflow = 'ellipsis';
        titleSpan.style.whiteSpace = 'nowrap';
        titleSpan.textContent = arg.event.title;

        wrap.appendChild(checkBtn);
        wrap.appendChild(titleSpan);
        return { domNodes: [wrap] };
      },
      dateClick: function (info) {
        openTaskModalForCreate(info.dateStr, info.allDay);
      },
      eventClick: function (info) {
        info.jsEvent.preventDefault();
        openTaskModalForEdit(info.event);
      },
      eventDrop: function (info) {
        persistDragOrResize(info.event, info.revert);
      },
      eventResize: function (info) {
        persistDragOrResize(info.event, info.revert);
      }
    });

    calendar.render();
    flushOfflineMutations();
    updateSyncBanner();

    // Populate crop filter select based on selected farm
    function syncFilterCrops() {
      if (!filterCropEl) return;
      var fId = filterFarmEl ? filterFarmEl.value : '';
      var currentCrop = filterCropEl.value;
      filterCropEl.innerHTML = '<option value="">All Crops / Enterprises</option>';
      var list = fId && cropsByFarm[fId] ? cropsByFarm[fId] : [];
      if (!fId) {
        Object.keys(cropsByFarm).forEach(function (k) {
          list = list.concat(cropsByFarm[k] || []);
        });
      }
      list.forEach(function (c) {
        var opt = document.createElement('option');
        opt.value = String(c.id);
        opt.textContent = c.crop_name;
        if (String(c.id) === currentCrop) opt.selected = true;
        filterCropEl.appendChild(opt);
      });
    }
    syncFilterCrops();

    if (filterFarmEl) {
      filterFarmEl.addEventListener('change', function () {
        syncFilterCrops();
        calendar.refetchEvents();
      });
    }
    if (filterCropEl) {
      filterCropEl.addEventListener('change', function () {
        calendar.refetchEvents();
      });
    }

    statusTabs.forEach(function (tab) {
      tab.addEventListener('click', function () {
        activeStatusTab = tab.getAttribute('data-sc-status-tab') || 'all';
        statusTabs.forEach(function (t) {
          var on = t === tab;
          t.classList.toggle('is-active', on);
          t.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        calendar.refetchEvents();
      });
    });

    catChips.forEach(function (chip) {
      chip.addEventListener('click', function () {
        var cat = chip.getAttribute('data-sc-cat-chip') || '';
        activeCategory = (activeCategory === cat) ? '' : cat;
        catChips.forEach(function (c) {
          c.classList.toggle('is-active', c.getAttribute('data-sc-cat-chip') === activeCategory && activeCategory !== '');
        });
        calendar.refetchEvents();
      });
    });

    // ==================== MODAL / SLIDE-UP SHEET LOGIC ====================
    var backdrop = document.getElementById('scTaskModalBackdrop');
    var form = document.getElementById('scTaskForm');
    var modalTitle = document.getElementById('scModalHeading');
    var closeBtn = document.getElementById('scModalCloseBtn');
    var newTaskBtn = document.getElementById('scNewTaskBtn');
    var deleteBtn = document.getElementById('scModalDeleteBtn');
    var completeBtn = document.getElementById('scModalCompleteBtn');
    var formError = document.getElementById('scModalError');

    var fEventId = document.getElementById('scFieldId');
    var fOccDate = document.getElementById('scFieldOccurrenceDate');
    var fTitle = document.getElementById('scFieldTitle');
    var fDesc = document.getElementById('scFieldDescription');
    var fFarm = document.getElementById('scFieldFarm');
    var fCrop = document.getElementById('scFieldCrop');
    var fAllDay = document.getElementById('scFieldAllDay');
    var fStart = document.getElementById('scFieldStart');
    var fEnd = document.getElementById('scFieldEnd');
    var fRecurrence = document.getElementById('scFieldRecurrence');
    var fRruleWrap = document.getElementById('scCustomRruleWrap');
    var fRrule = document.getElementById('scFieldRrule');
    var fRecUntil = document.getElementById('scFieldRecUntil');
    var fPriority = document.getElementById('scFieldPriority');
    var fReminder = document.getElementById('scFieldReminder');
    var fStatus = document.getElementById('scFieldStatus');
    var fNotes = document.getElementById('scFieldNotes');
    var scopeBox = document.getElementById('scRecurringScopeBox');

    function populateModalCrops(farmIdVal, selectedCropId) {
      if (!fCrop) return;
      fCrop.innerHTML = '<option value="">— Whole farm (no specific crop) —</option>';
      var items = cropsByFarm[String(farmIdVal)] || [];
      items.forEach(function (c) {
        var opt = document.createElement('option');
        opt.value = String(c.id);
        opt.textContent = c.crop_name;
        if (selectedCropId != null && String(c.id) === String(selectedCropId)) {
          opt.selected = true;
        }
        fCrop.appendChild(opt);
      });
    }

    if (fFarm) {
      fFarm.addEventListener('change', function () {
        populateModalCrops(fFarm.value, null);
      });
    }

    if (fRecurrence && fRruleWrap) {
      fRecurrence.addEventListener('change', function () {
        fRruleWrap.hidden = fRecurrence.value !== 'custom';
      });
    }

    function toDatetimeLocalValue(isoOrDate, defaultHour) {
      if (!isoOrDate) return '';
      var s = String(isoOrDate).trim();
      if (/^\d{4}-\d{2}-\d{2}$/.test(s)) {
        return s + 'T' + (defaultHour || '08:00');
      }
      return s.replace(' ', 'T').slice(0, 16);
    }

    function setCategoryRadio(catValue) {
      var radios = form ? form.querySelectorAll('input[name="category"]') : [];
      var matched = false;
      Array.prototype.forEach.call(radios, function (r) {
        if (r.value === catValue) {
          r.checked = true;
          matched = true;
        }
      });
      if (!matched && radios.length) {
        radios[0].checked = true;
      }
    }

    function getSelectedCategory() {
      var checked = form ? form.querySelector('input[name="category"]:checked') : null;
      return checked ? checked.value : 'personal_reminder';
    }

    function getSelectedScope() {
      var checked = form ? form.querySelector('input[name="edit_scope"]:checked') : null;
      return checked ? checked.value : 'single';
    }

    function openModal() {
      if (!backdrop) return;
      if (formError) {
        formError.hidden = true;
        formError.textContent = '';
      }
      backdrop.hidden = false;
      if (fTitle) setTimeout(function () { fTitle.focus(); }, 40);
    }

    function closeModal() {
      if (backdrop) backdrop.hidden = true;
    }

    function openTaskModalForCreate(dateStr, isAllDay) {
      if (!form) return;
      form.reset();
      fEventId.value = '';
      fOccDate.value = '';
      modalTitle.textContent = 'Schedule Farm Task';
      if (scopeBox) scopeBox.hidden = true;
      if (deleteBtn) deleteBtn.hidden = true;
      if (completeBtn) completeBtn.hidden = true;
      if (fRruleWrap) fRruleWrap.hidden = true;

      var defaultFarm = (filterFarmEl && filterFarmEl.value) ? filterFarmEl.value : (fFarm && fFarm.options[0] ? fFarm.options[0].value : '');
      if (fFarm && defaultFarm) fFarm.value = defaultFarm;
      populateModalCrops(defaultFarm, filterCropEl ? filterCropEl.value : null);

      fAllDay.checked = isAllDay !== false;
      var baseDate = dateStr ? String(dateStr).slice(0, 10) : nairobiToday();
      fStart.value = toDatetimeLocalValue(dateStr || baseDate, '08:00');
      fEnd.value = '';
      fPriority.value = 'medium';
      fReminder.value = '60';
      fStatus.value = 'planned';
      setCategoryRadio(activeCategory || 'planting');
      openModal();
    }

    function openTaskModalForEdit(fcEvent) {
      if (!form) return;
      var props = fcEvent.extendedProps || {};
      fEventId.value = fcEvent.id;
      fOccDate.value = props.occurrence_date || (fcEvent.startStr ? fcEvent.startStr.slice(0, 10) : '');
      modalTitle.textContent = 'Edit Agricultural Task';

      fTitle.value = fcEvent.title || '';
      fDesc.value = props.description || '';
      if (fFarm && props.farm_id) {
        fFarm.value = String(props.farm_id);
        populateModalCrops(props.farm_id, props.crop_id);
      }
      setCategoryRadio(props.category || 'personal_reminder');
      fAllDay.checked = Boolean(fcEvent.allDay);
      fStart.value = toDatetimeLocalValue(fcEvent.startStr || '', '08:00');
      fEnd.value = fcEvent.endStr ? toDatetimeLocalValue(fcEvent.endStr, '09:00') : '';
      fRecurrence.value = props.recurrence_type || 'none';
      fRrule.value = props.recurrence_rule || '';
      fRecUntil.value = props.recurrence_until || '';
      if (fRruleWrap) fRruleWrap.hidden = fRecurrence.value !== 'custom';
      fPriority.value = props.priority || 'medium';
      fReminder.value = props.reminder_offset_minutes != null ? String(props.reminder_offset_minutes) : 'none';
      fStatus.value = props.status || 'planned';
      fNotes.value = props.notes || '';

      var isSeriesItem = Boolean(props.is_recurring && String(fcEvent.id).indexOf('@') !== -1);
      if (scopeBox) scopeBox.hidden = !isSeriesItem;
      if (deleteBtn) deleteBtn.hidden = false;
      if (completeBtn) {
        completeBtn.hidden = false;
        completeBtn.textContent = props.status === 'completed' ? 'Reopen Task' : 'Mark Completed';
      }
      openModal();
    }

    /* Weather -> Calendar prefill: calendar.php?wx_date=&wx_title=&wx_cat=&wx_reminder=
       Opens the custom task modal with the forecast day already filled in. */
    function applyWeatherPrefill() {
      var raw = null;
      var tag = document.getElementById('wxCalPrefill');
      if (tag && tag.textContent) {
        try { raw = JSON.parse(tag.textContent); } catch (e) { raw = null; }
      }
      if (!raw || !raw.date) {
        try {
          var qs = new URLSearchParams(window.location.search || '');
          if (qs.get('wx_date')) {
            raw = {
              date: qs.get('wx_date'),
              title: qs.get('wx_title') || '',
              cat: qs.get('wx_cat') || '',
              reminder: qs.get('wx_reminder') || '60'
            };
          }
        } catch (e) { raw = null; }
      }
      if (!raw || !raw.date) return;
      openTaskModalForCreate(String(raw.date).slice(0, 10), true);
      if (raw.title && fTitle) fTitle.value = String(raw.title).slice(0, 180);
      if (raw.cat) setCategoryRadio(String(raw.cat));
      if (raw.reminder && fReminder) fReminder.value = String(raw.reminder);
    }
    window.vayumaCalApplyWeatherPrefill = applyWeatherPrefill;
    if (document.getElementById('wxCalPrefill') || /wx_date=/.test(window.location.search || '')) {
      if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', applyWeatherPrefill);
      } else {
        applyWeatherPrefill();
      }
    }

    if (newTaskBtn) {
      newTaskBtn.addEventListener('click', function () {
        openTaskModalForCreate(nairobiToday(), true);
      });
    }
    if (closeBtn) closeBtn.addEventListener('click', closeModal);
    if (backdrop) {
      backdrop.addEventListener('click', function (ev) {
        if (ev.target === backdrop) closeModal();
      });
    }
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && backdrop && !backdrop.hidden) closeModal();
    });

    // Helper: POST JSON with automatic offline IndexedDB queue fallback
    function postCalendarAction(endpoint, payload, optimisticCallback) {
      var mutationId = window.VayumaOfflineStore ? window.VayumaOfflineStore.uuid() : String(Date.now());
      var body = Object.assign({}, payload, {
        client_mutation_id: mutationId,
        csrf_token: csrfToken
      });

      if (!navigator.onLine && window.VayumaOfflineStore) {
        return window.VayumaOfflineStore.enqueueMutation(endpoint, body).then(function () {
          updateSyncBanner();
          if (typeof optimisticCallback === 'function') optimisticCallback(body, true);
          return { ok: true, queued: true };
        });
      }

      return fetch(endpoint, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-CSRF-Token': csrfToken
        },
        body: JSON.stringify(body)
      })
        .then(function (r) { return r.json(); })
        .then(function (json) {
          if (json && json.ok) {
            if (typeof optimisticCallback === 'function') optimisticCallback(json.data || {}, false);
            calendar.refetchEvents();
          }
          return json;
        })
        .catch(function () {
          if (window.VayumaOfflineStore) {
            return window.VayumaOfflineStore.enqueueMutation(endpoint, body).then(function () {
              updateSyncBanner();
              if (typeof optimisticCallback === 'function') optimisticCallback(body, true);
              return { ok: true, queued: true };
            });
          }
          return { ok: false, error: 'Network error while saving task.' };
        });
    }

    if (form) {
      form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var isEdit = Boolean(fEventId.value);
        var endpoint = isEdit ? 'api/calendar/update.php' : 'api/calendar/create.php';
        var payload = {
          id: isEdit ? fEventId.value : undefined,
          occurrence_date: fOccDate.value || undefined,
          edit_scope: getSelectedScope(),
          title: fTitle.value.trim(),
          description: fDesc.value.trim(),
          category: getSelectedCategory(),
          farm_id: parseInt(fFarm.value || '0', 10),
          crop_id: fCrop.value ? parseInt(fCrop.value, 10) : null,
          all_day: fAllDay.checked ? 1 : 0,
          start_at: fStart.value.replace('T', ' '),
          end_at: fEnd.value ? fEnd.value.replace('T', ' ') : null,
          recurrence_type: fRecurrence.value,
          recurrence_rule: fRecurrence.value === 'custom' ? fRrule.value.trim() : null,
          recurrence_until: fRecUntil.value || null,
          priority: fPriority.value,
          reminder_offset_minutes: fReminder.value === 'none' ? null : parseInt(fReminder.value, 10),
          status: fStatus.value,
          notes: fNotes.value.trim()
        };

        postCalendarAction(endpoint, payload, function (resData, wasQueued) {
          if (wasQueued && !isEdit) {
            calendar.addEvent({
              id: 'offline-' + Date.now(),
              title: payload.title + ' (Queued)',
              start: payload.all_day ? payload.start_at.slice(0, 10) : payload.start_at.replace(' ', 'T'),
              allDay: Boolean(payload.all_day),
              backgroundColor: '#10B981',
              borderColor: '#10B981',
              textColor: '#052E16',
              extendedProps: payload
            });
          }
          closeModal();
        }).then(function (res) {
          if (!res || !res.ok) {
            if (formError) {
              formError.textContent = (res && res.error) || 'Please check the required fields and try again.';
              formError.hidden = false;
            }
          }
        });
      });
    }

    if (deleteBtn) {
      deleteBtn.addEventListener('click', function () {
        if (!fEventId.value) return;
        postCalendarAction('api/calendar/delete.php', {
          id: fEventId.value,
          occurrence_date: fOccDate.value || undefined,
          delete_scope: getSelectedScope()
        }, function () {
          var existingEv = calendar.getEventById(fEventId.value);
          if (existingEv) existingEv.remove();
          closeModal();
        });
      });
    }

    if (completeBtn) {
      completeBtn.addEventListener('click', function () {
        if (!fEventId.value) return;
        var markDone = fStatus.value !== 'completed';
        postCalendarAction('api/calendar/complete.php', {
          id: fEventId.value,
          occurrence_date: fOccDate.value || undefined,
          completed: markDone,
          notes: fNotes.value.trim()
        }, function () {
          closeModal();
        });
      });
    }

    function toggleTaskComplete(fcEvent, markDone) {
      var props = fcEvent.extendedProps || {};
      postCalendarAction('api/calendar/complete.php', {
        id: fcEvent.id,
        occurrence_date: props.occurrence_date || undefined,
        completed: markDone
      }, function () {
        fcEvent.setExtendedProp('status', markDone ? 'completed' : 'planned');
      });
    }

    function persistDragOrResize(fcEvent, revertFn) {
      var props = fcEvent.extendedProps || {};
      var startIso = fcEvent.startStr || '';
      var endIso = fcEvent.endStr || null;
      postCalendarAction('api/calendar/update.php', {
        id: fcEvent.id,
        occurrence_date: props.occurrence_date || undefined,
        edit_scope: 'single',
        start_at: startIso.replace('T', ' ').slice(0, 19),
        end_at: endIso ? endIso.replace('T', ' ').slice(0, 19) : null,
        all_day: fcEvent.allDay ? 1 : 0
      }).then(function (res) {
        if (!res || !res.ok) {
          if (typeof revertFn === 'function') revertFn();
        }
      });
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initSmartCalendar);
  } else {
    initSmartCalendar();
  }
})();
