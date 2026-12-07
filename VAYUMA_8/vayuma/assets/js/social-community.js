(function () {
  'use strict';

  var root = document.getElementById('vc-social-app');
  if (!root) return;

  var status = document.querySelector('[data-vc-social-status]');
  var presenceTimer = null;
  var presenceSync = null;
  var navigationPending = false;

  function setStatus(message) {
    if (!status) return;
    status.textContent = message || '';
    status.hidden = !message;
  }

  function openThreadFromHash() {
    var match = /^#vc-thread-(\d+)$/.exec(window.location.hash);
    if (!match) return;
    var thread = document.getElementById('vc-thread-' + match[1]);
    if (thread && thread.tagName === 'DETAILS') thread.open = true;
  }

  function shiftOnlineCount(change) {
    var count = root.querySelector('.vc-online-total');
    if (!count) return;
    var current = parseInt(count.textContent, 10) || 0;
    var next = String(Math.max(0, current + change));
    if (count.lastChild && count.lastChild.nodeType === 3) count.lastChild.textContent = next;
    else count.appendChild(document.createTextNode(next));
  }

  function setOwnPresenceOnline() {
    var userId = root.getAttribute('data-vc-current-user');
    var row = root.querySelector('[data-vc-presence-user="' + userId + '"]');
    if (!row) return;
    if (row.getAttribute('data-presence-state') !== 'online') shiftOnlineCount(1);
    row.setAttribute('data-presence-state', 'online');
    var state = row.querySelector('.vc-presence-person__state');
    if (state) {
      state.className = 'vc-presence-person__state is-online';
      var dot = document.createElement('i');
      dot.setAttribute('aria-hidden', 'true');
      state.replaceChildren(dot, document.createTextNode(state.getAttribute('data-online-label') || 'Here now'));
    }
  }

  function setOwnPresencePrivate() {
    var userId = root.getAttribute('data-vc-current-user');
    var row = root.querySelector('[data-vc-presence-user="' + userId + '"]');
    if (!row) return;
    if (row.getAttribute('data-presence-state') === 'online') shiftOnlineCount(-1);
    row.setAttribute('data-presence-state', 'private');
    var state = row.querySelector('.vc-presence-person__state');
    if (state) {
      state.className = 'vc-presence-person__state is-private';
      var dot = document.createElement('i');
      dot.setAttribute('aria-hidden', 'true');
      state.replaceChildren(dot, document.createTextNode(state.getAttribute('data-private-label') || 'Private'));
    }
  }

  function setupPresence() {
    if (presenceTimer) window.clearInterval(presenceTimer);
    presenceTimer = null;
    presenceSync = null;
    var form = root.querySelector('[data-vc-presence-setting]');
    if (!form) return;
    var checkbox = form.querySelector('input[type="checkbox"][name="visible"]');
    var token = form.querySelector('[name="csrf_token"]');
    var feedback = form.querySelector('[data-vc-presence-feedback]');
    if (!checkbox || !token) return;
    var savedVisible = checkbox.checked;
    var requestPending = false;
    var requestQueued = false;

    function syncPresenceTimer() {
      if (checkbox.checked && !presenceTimer) {
        presenceTimer = window.setInterval(function () { sendPresence(false); }, 60000);
      } else if (!checkbox.checked && presenceTimer) {
        window.clearInterval(presenceTimer);
        presenceTimer = null;
      }
    }

    function sendPresence(force) {
      if (!force && document.visibilityState === 'hidden') return;
      if (requestPending) {
        requestQueued = true;
        return;
      }
      var requestedVisible = checkbox.checked;
      requestPending = true;
      var body = new URLSearchParams();
      body.set('csrf_token', token.value);
      body.set('visible', requestedVisible ? '1' : '0');
      fetch(root.getAttribute('data-vc-presence-url'), {
        method: 'POST',
        body: body,
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' }
      }).then(function (response) {
        return response.json().then(function (data) {
          if (!response.ok || !data || !data.ok) throw new Error('presence unavailable');
          savedVisible = requestedVisible;
          if (feedback) feedback.textContent = root.getAttribute('data-vc-presence-saved');
          if (checkbox.checked === requestedVisible) {
            if (requestedVisible) setOwnPresenceOnline();
            else setOwnPresencePrivate();
          }
        });
      }).catch(function () {
        if (checkbox.checked === requestedVisible && requestedVisible !== savedVisible) {
          checkbox.checked = savedVisible;
          if (savedVisible) setOwnPresenceOnline();
          else setOwnPresencePrivate();
        }
        if (feedback) feedback.textContent = root.getAttribute('data-vc-presence-error');
      }).finally(function () {
        requestPending = false;
        syncPresenceTimer();
        if (requestQueued) {
          requestQueued = false;
          sendPresence(true);
        }
      });
    }
    presenceSync = sendPresence;

    checkbox.addEventListener('change', function () {
      if (!checkbox.checked) setOwnPresencePrivate();
      sendPresence(true);
      syncPresenceTimer();
    });
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      sendPresence(true);
    });

    if (checkbox.checked) {
      sendPresence(true);
      presenceTimer = window.setInterval(function () { sendPresence(false); }, 60000);
    }
  }

  function loadCommunity(url, addHistory, scrollToFeed) {
    if (navigationPending) return;
    navigationPending = true;
    root.setAttribute('aria-busy', 'true');
    root.classList.add('is-loading');
    fetch(url, {
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    }).then(function (response) {
      if (!response.ok) throw new Error('community navigation failed');
      return response.text();
    }).then(function (html) {
      var parsed = new DOMParser().parseFromString(html, 'text/html');
      var incoming = parsed.getElementById('vc-social-app');
      if (!incoming) throw new Error('community view missing');
      root.innerHTML = incoming.innerHTML;
      if (addHistory) window.history.pushState({}, '', url);
      document.title = parsed.title;
      root.setAttribute('aria-busy', 'false');
      root.classList.remove('is-loading');
      navigationPending = false;
      setupPresence();
      openThreadFromHash();
      if (scrollToFeed) {
        var feed = root.querySelector('#vc-feed');
        if (feed) feed.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    }).catch(function () {
      window.location.assign(url);
    });
  }

  root.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || !form.matches('form[data-vc-reaction-form]')) return;
    event.preventDefault();
    var button = form.querySelector('button[type="submit"]');
    var count = form.querySelector('[data-vc-reaction-count]');
    var activeInput = form.querySelector('[name="active"]');
    if (!button || !count || !activeInput || button.disabled) return;

    var wasActive = button.getAttribute('aria-pressed') === 'true';
    var oldCount = parseInt(count.textContent, 10) || 0;
    var nextActive = activeInput.value === '1';
    button.disabled = true;
    button.setAttribute('aria-pressed', nextActive ? 'true' : 'false');
    button.classList.toggle('is-active', nextActive);
    count.textContent = String(Math.max(0, oldCount + (nextActive ? 1 : -1)));

    fetch(root.getAttribute('data-vc-reaction-url'), {
      method: 'POST',
      body: new URLSearchParams(new FormData(form)),
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }
    }).then(function (response) {
      return response.json().then(function (data) {
        if (!response.ok || !data || !data.ok) throw new Error('reaction unavailable');
        button.setAttribute('aria-pressed', data.active ? 'true' : 'false');
        button.classList.toggle('is-active', !!data.active);
        count.textContent = String(data.count);
        activeInput.value = data.active ? '0' : '1';
        setStatus('');
      });
    }).catch(function () {
      button.setAttribute('aria-pressed', wasActive ? 'true' : 'false');
      button.classList.toggle('is-active', wasActive);
      count.textContent = String(oldCount);
      activeInput.value = wasActive ? '0' : '1';
      setStatus(root.getAttribute('data-vc-reaction-error'));
    }).finally(function () {
      button.disabled = false;
    });
  });

  root.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || !form.matches('form.vc-filters[method="get"]')) return;
    event.preventDefault();
    var params = new URLSearchParams(new FormData(form));
    var url = new URL(form.action, window.location.href);
    url.search = params.toString();
    loadCommunity(url.href, true, true);
  });

  document.addEventListener('click', function (event) {
    var threadSummary = event.target.closest('.vc-thread > summary');
    if (threadSummary) {
      var openableThread = threadSummary.parentElement;
      window.requestAnimationFrame(function () {
        var target = window.location.pathname + window.location.search;
        if (openableThread.open) target += '#' + openableThread.id;
        window.history.replaceState({}, '', target);
      });
      return;
    }

    var discussionLink = event.target.closest('[data-vc-open-thread]');
    if (discussionLink) {
      event.preventDefault();
      var threadId = discussionLink.getAttribute('data-vc-open-thread');
      var thread = document.getElementById('vc-thread-' + threadId);
      if (thread) {
        thread.open = true;
        window.history.replaceState({}, '', '#vc-thread-' + threadId);
        thread.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
      return;
    }

    var profileLink = event.target.closest('a[data-vc-profile-trigger]');
    if (profileLink && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
      var dialog = document.getElementById('vc-profile-dialog');
      if (!dialog || typeof dialog.showModal !== 'function') return;
      event.preventDefault();
      var values = {
        name: profileLink.getAttribute('data-profile-name') || '',
        role: profileLink.getAttribute('data-profile-role') || '',
        bio: profileLink.getAttribute('data-profile-bio') || '',
        location: profileLink.getAttribute('data-profile-location') || '',
        posts: profileLink.getAttribute('data-profile-posts') || '0'
      };
      dialog.querySelector('[data-profile-name]').textContent = values.name;
      dialog.querySelector('[data-profile-role]').textContent = values.role;
      dialog.querySelector('[data-profile-bio]').textContent = values.bio;
      dialog.querySelector('[data-profile-location]').textContent = values.location;
      dialog.querySelector('[data-profile-posts]').textContent = values.posts;
      dialog.querySelector('[data-profile-avatar]').textContent = values.name
        .split(/\s+/).filter(Boolean).slice(0, 2).map(function (part) { return part.charAt(0); }).join('').toUpperCase();
      dialog.querySelector('[data-profile-full-link]').setAttribute('href', profileLink.href);
      dialog.showModal();
      return;
    }

    var circleLink = event.target.closest('a[href*="farmer_community.php?circle="]');
    if (circleLink && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
      var circleUrl = new URL(circleLink.href, window.location.href);
      if (circleUrl.origin === window.location.origin) {
        event.preventDefault();
        loadCommunity(circleUrl.href, true, true);
      }
    }
  });

  document.addEventListener('click', function (event) {
    if (event.target.closest('[data-vc-profile-close]')) {
      var dialog = document.getElementById('vc-profile-dialog');
      if (dialog && typeof dialog.close === 'function') dialog.close();
    }
    var dialog = document.getElementById('vc-profile-dialog');
    if (dialog && event.target === dialog) dialog.close();
  });

  window.addEventListener('popstate', function () {
    loadCommunity(window.location.href, false, false);
  });
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible' && presenceSync) presenceSync(false);
  });
  window.addEventListener('hashchange', openThreadFromHash);
  setupPresence();
  openThreadFromHash();
})();
