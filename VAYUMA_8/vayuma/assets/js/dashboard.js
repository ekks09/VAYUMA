/* ============================================================
   VAYUMA — farmer command deck (dashboard v2).
   Crop context, playbooks, 3-second quick entry, task Remind/Done
   with GPS + field photo, price ticker, cadence, error states.
   No external dependencies; works on low-end Android WebViews.
   ============================================================ */
(function () {
  'use strict';
    function vaGlyph(n) {
      return '<svg class="va-icon" width="1em" height="1em" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261210#va-icon-' + n + '"></use></svg>';
    }
  var deck = document.querySelector('[data-dck]');
  if (!deck) return;

  var csrf = deck.getAttribute('data-csrf-token') || '';
  var playbooks = [];
  try {
    var pbEl = deck.querySelector('[data-dck-playbooks]');
    if (pbEl) playbooks = JSON.parse(pbEl.textContent || '[]');
  } catch (e) { playbooks = []; }

  var selectedCrop = 0;

  /* ---------------------------------------------- tiny helpers */
  function note(el, msg, cls) {
    if (!el) return;
    el.textContent = msg || '';
    el.classList.remove('is-error', 'is-ok');
    if (cls) el.classList.add(cls);
  }
  function tryAgain(container, retry) {
    if (!container) return;
    var old = container.querySelector('[data-dck-retry]');
    if (old) old.remove();
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'dck-btn dck-btn--ghost';
    btn.setAttribute('data-dck-retry', '');
    btn.textContent = 'Try again';
    btn.addEventListener('click', function () { btn.remove(); retry(); });
    container.appendChild(btn);
  }
  function gps(timeoutMs) {
    return new Promise(function (resolve) {
      if (!navigator.geolocation) { resolve(null); return; }
      var done = false;
      var timer = setTimeout(function () { if (!done) { done = true; resolve(null); } }, timeoutMs || 2500);
      navigator.geolocation.getCurrentPosition(function (pos) {
        if (done) return; done = true; clearTimeout(timer);
        resolve({ lat: pos.coords.latitude, lng: pos.coords.longitude });
      }, function () { if (done) return; done = true; clearTimeout(timer); resolve(null); }, { enableHighAccuracy: true, maximumAge: 60000 });
    });
  }
  function post(url, data) {
    var body = new FormData();
    body.append('csrf_token', csrf);
    Object.keys(data || {}).forEach(function (k) { if (data[k] !== null && data[k] !== undefined) body.append(k, data[k]); });
    return fetch(url, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) {
      return r.json().catch(function () { return { ok: false }; }).then(function (j) {
        if (!r.ok || !j.ok) throw new Error(j && j.error ? j.error : 'Request failed');
        return j;
      });
    });
  }

  /* ---------------------------------------------- crop context */
  var playbookBox = deck.querySelector('[data-dck-playbook]');
  var playbookTitle = deck.querySelector('[data-dck-playbook-title]');
  var playbookList = deck.querySelector('[data-dck-playbook-list]');

  function openPlaybook(cropId, cropName) {
    if (!playbookBox) return;
    var entry = null;
    playbooks.forEach(function (p) { if (String(p.id) === String(cropId)) entry = p; });
    if (playbookTitle) playbookTitle.textContent = (cropName || 'Crop') + ' — Quick-Start Playbook';
    if (playbookList && entry) {
      playbookList.innerHTML = '';
      (entry.steps || []).forEach(function (s) {
        var li = document.createElement('li');
        li.textContent = s;
        playbookList.appendChild(li);
      });
    }
    playbookBox.hidden = false;
  }
  function filterFeed(cropId) {
    deck.querySelectorAll('[data-dck-task]').forEach(function (card) {
      var taskCrop = parseInt(card.getAttribute('data-dck-crop') || '0', 10);
      card.style.display = (!cropId || !taskCrop || taskCrop === cropId) ? '' : 'none';
    });
    var feedNote = deck.querySelector('[data-dck-feed-note]');
    if (feedNote) feedNote.textContent = cropId ? 'Filtered by selected crop' : '';
  }
  function selectCrop(tile) {
    deck.querySelectorAll('[data-dck-crop]').forEach(function (t) {
      t.classList.toggle('is-active', t === tile);
      t.setAttribute('aria-selected', t === tile ? 'true' : 'false');
    });
    selectedCrop = parseInt(tile.getAttribute('data-dck-crop') || '0', 10) || 0;
    openPlaybook(selectedCrop, tile.getAttribute('data-dck-crop-name'));
    filterFeed(selectedCrop);
    var quickCrop = document.querySelector('[data-dck-quick-crop]');
    if (quickCrop && selectedCrop) quickCrop.value = String(selectedCrop);
    post('api/fd_task_actions.php', { action: 'select_crop', crop_id: selectedCrop }).catch(function () { /* preference only */ });
  }
  deck.querySelectorAll('.dck-tile').forEach(function (tile) {
    tile.addEventListener('click', function (ev) {
      var sell = ev.target.closest ? ev.target.closest('[data-dck-sell]') : null;
      if (sell) {
        ev.preventDefault(); ev.stopPropagation();
        window.location.href = 'market_connect.php?action=create&crop=' + encodeURIComponent(sell.getAttribute('data-dck-sell') || '');
        return;
      }
      var play = ev.target.closest ? ev.target.closest('[data-dck-pill-play], .dck-pill--play') : null;
      if (play) { ev.preventDefault(); ev.stopPropagation(); }
      selectCrop(tile);
    });
  });
  var pbClose = deck.querySelector('[data-dck-playbook-close]');
  if (pbClose) pbClose.addEventListener('click', function () { if (playbookBox) playbookBox.hidden = true; });

  /* ---------------------------------------------- quick entry modal */
  var modal = document.querySelector('[data-dck-modal]');
  var fab = document.querySelector('[data-dck-open-modal]');
  function openModal() { if (!modal) return; modal.hidden = false; if (selectedCrop) { var s = modal.querySelector('[data-dck-quick-crop]'); if (s) s.value = String(selectedCrop); } }
  function closeModal() { if (modal) modal.hidden = true; }
  if (fab) fab.addEventListener('click', openModal);
  document.querySelectorAll('[data-dck-close-modal]').forEach(function (b) { b.addEventListener('click', closeModal); });

  var quickForm = document.querySelector('[data-dck-quick-form]');
  if (quickForm) {
    quickForm.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var quickNote = quickForm.querySelector('[data-dck-quick-note]');
      var btn = quickForm.querySelector('button[type="submit"]');
      if (btn) btn.disabled = true;
      note(quickNote, 'Saving…');
      gps().then(function (pos) {
        if (pos) {
          var la = quickForm.querySelector('[data-dck-gps-lat]'); var ln = quickForm.querySelector('[data-dck-gps-lng]');
          if (la) la.value = String(pos.lat); if (ln) ln.value = String(pos.lng);
        }
        var data = new FormData(quickForm);
        data.append('csrf_token', csrf);
        return fetch('api/fd_activity_quick.php', { method: 'POST', credentials: 'same-origin', body: data });
      }).then(function (r) { return r.json().catch(function () { return { ok: false }; }); }).then(function (j) {
        if (btn) btn.disabled = false;
        if (j && j.ok) {
          note(quickNote, 'Saved to your farm records' + (j.gps ? ' · GPS tagged' : ''), 'is-ok');
          setTimeout(function () { closeModal(); note(quickNote, ''); }, 700);
        } else {
          note(quickNote, (j && j.error) || 'Could not save. Try again.', 'is-error');
          tryAgain(quickForm.querySelector('.dck-sheet__actions'), function () { quickForm.requestSubmit ? quickForm.requestSubmit() : quickForm.dispatchEvent(new Event('submit', { cancelable: true })); });
        }
      }).catch(function () {
        if (btn) btn.disabled = false;
        note(quickNote, 'Network error. Try again.', 'is-error');
      });
    });
  }

  /* ---------------------------------------------- task actions */
  deck.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!t || !t.closest) return;

    var remindBtn = t.closest('[data-dck-remind]');
    if (remindBtn) {
      var rid = remindBtn.getAttribute('data-dck-remind');
      var on = remindBtn.getAttribute('aria-pressed') !== 'true';
      remindBtn.disabled = true;
      post('api/fd_task_actions.php', { action: 'remind', task_id: rid, on: on ? '1' : '0' }).then(function () {
        remindBtn.disabled = false;
        remindBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
      }).catch(function () { remindBtn.disabled = false; });
      return;
    }

    var doneBtn = t.closest('[data-dck-done]');
    if (doneBtn) {
      var did = doneBtn.getAttribute('data-dck-done');
      doneBtn.disabled = true;
      gps(3000).then(function (pos) {
        return post('api/fd_task_actions.php', {
          action: 'done', task_id: did,
          gps_lat: pos ? pos.lat : '', gps_lng: pos ? pos.lng : ''
        });
      }).then(function () {
        var card = doneBtn.closest('[data-dck-task]');
        if (card) {
          card.style.opacity = '0.6';
          doneBtn.innerHTML = 'Done ' + vaGlyph('checkmark');
          var photo = document.createElement('input');
          photo.type = 'file'; photo.accept = 'image/*'; photo.capture = 'environment';
          photo.setAttribute('data-dck-done-photo', did);
          photo.style.display = 'none';
          var photoBtn = document.createElement('button');
          photoBtn.type = 'button'; photoBtn.className = 'dck-btn dck-btn--ghost';
          photoBtn.textContent = 'Add field photo';
          photoBtn.addEventListener('click', function () { photo.click(); });
          photo.addEventListener('change', function () {
            if (!photo.files || !photo.files[0]) return;
            var fd = new FormData();
            fd.append('csrf_token', csrf);
            fd.append('action', 'photo');
            fd.append('task_id', did);
            fd.append('photo', photo.files[0]);
            fetch('api/fd_task_actions.php', { method: 'POST', credentials: 'same-origin', body: fd })
              .then(function () { photoBtn.innerHTML = 'Photo saved ' + vaGlyph('checkmark'); photoBtn.disabled = true; })
              .catch(function () { photoBtn.textContent = 'Photo failed — Try again'; });
          });
          var actions = card.querySelector('.dck-task__actions');
          if (actions) { actions.appendChild(photoBtn); actions.appendChild(photo); }
        }
      }).catch(function () {
        doneBtn.disabled = false;
        var feedNote = deck.querySelector('[data-dck-feed-note]');
        if (feedNote) { feedNote.textContent = 'Could not mark done — Try again'; }
      });
      return;
    }

    var sched = t.closest('[data-dck-schedule]');
    if (sched) {
      sched.disabled = true;
      post('api/fd_task_actions.php', { action: 'schedule', date: sched.getAttribute('data-dck-schedule') || '' }).then(function () {
        sched.innerHTML = 'Scheduled ' + vaGlyph('checkmark');
      }).catch(function () { sched.disabled = false; sched.textContent = 'Try again'; });
      return;
    }

    var cad = t.closest('[data-dck-cadence-set]');
    if (cad) {
      var value = cad.getAttribute('data-dck-cadence-set');
      deck.querySelectorAll('[data-dck-cadence-set]').forEach(function (b) {
        var on = b === cad;
        b.classList.toggle('is-on', on);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
      deck.setAttribute('data-dck-cadence', value);
      post('api/fd_task_actions.php', { action: 'cadence', cadence: value }).catch(function () { /* preference only */ });
    }
  });

  /* ---------------------------------------------- live price ticker */
  var tickerBtns = [];
  function loadTicker() {
    fetch('api/fd_market_prices.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j || !j.ok) throw new Error('bad ticker');
        (j.prices || []).forEach(function (p) {
          deck.querySelectorAll('[data-dck-crop-name]').forEach(function (tile) {
            var name = (tile.getAttribute('data-dck-crop-name') || '').toLowerCase();
            if (name && p.crop && p.crop.toLowerCase().indexOf(name) !== -1) {
              var badge = tile.querySelector('.dck-tile__price');
              if (badge) badge.textContent = 'KES ' + p.avg + '/' + (p.unit || 'kg') + ' ';
              badge.insertAdjacentHTML('beforeend', vaGlyph(p.trend === 'down' ? 'trend-down' : 'trend-up'));
            }
          });
        });
      })
      .catch(function () {
        var tiles = deck.querySelector('.dck-tiles');
        if (tiles && !tiles.querySelector('[data-dck-retry]')) {
          tryAgain(tiles, loadTicker);
        }
      });
  }
  loadTicker();
})();
