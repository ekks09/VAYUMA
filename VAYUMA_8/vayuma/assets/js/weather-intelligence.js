(function () {
  'use strict';

  function initWeatherDashboard() {
    var root = document.getElementById('wxDashboardRoot');
    if (!root) return;

    var userId = parseInt(root.getAttribute('data-user-id') || '0', 10);
    var farmId = parseInt(root.getAttribute('data-farm-id') || '0', 10);
    var csrfToken = root.getAttribute('data-csrf') || '';
    var initialBundleEl = document.getElementById('wxInitialBundle');
    var initialBundle = null;
    if (initialBundleEl && initialBundleEl.textContent) {
      try {
        initialBundle = JSON.parse(initialBundleEl.textContent);
      } catch (_) {
        initialBundle = null;
      }
    }

    // Initialize Lucide icons if loaded
    if (window.lucide && typeof window.lucide.createIcons === 'function') {
      window.lucide.createIcons();
    }

    // 1. Persist live server-rendered bundle into IndexedDB (never Cache Storage)
    if (window.VayumaOfflineStore && userId > 0 && farmId > 0 && initialBundle && initialBundle.current) {
      window.VayumaOfflineStore.saveWeatherSnapshot(userId, farmId, initialBundle);
    }

    // 2. Connectivity & Offline IndexedDB Snapshot Banner
    var offlineBanner = document.getElementById('wxOfflineBanner');
    var offlineBannerText = document.getElementById('wxOfflineBannerText');

    function friendlyFailure(code, status) {
      return window.VayumaFeedback
        ? window.VayumaFeedback.failureText(code, status)
        : (document.documentElement.lang.toLowerCase().indexOf('sw') === 0
          ? 'Hatukuweza kukamilisha ombi hili. Jaribu tena.'
          : 'We couldn’t complete that just now. Please try again.');
    }
    function refreshStatus(button, message) {
      if (!button || !button.parentNode) return;
      var node = button.parentNode.querySelector('[data-wx-refresh-status]');
      if (!node) {
        node = document.createElement('span');
        node.setAttribute('data-wx-refresh-status', '');
        button.parentNode.appendChild(node);
      }
      if (window.VayumaFeedback) window.VayumaFeedback.setStatus(node, message, 'error');
      else node.textContent = message;
    }
    function actionStatus(card, message, isError) {
      if (!card) return;
      var node = card.querySelector('[data-wx-action-status]');
      if (!node) {
        node = document.createElement('p');
        node.setAttribute('data-wx-action-status', '');
        card.appendChild(node);
      }
      if (window.VayumaFeedback) window.VayumaFeedback.setStatus(node, message, isError ? 'error' : 'saved');
      else node.textContent = message;
    }
    function syncConnectivityBanner() {
      if (!offlineBanner || !offlineBannerText) return;
      if (!navigator.onLine) {
        offlineBanner.hidden = false;
        if (window.VayumaOfflineStore && userId > 0 && farmId > 0) {
          window.VayumaOfflineStore.getWeatherSnapshot(userId, farmId).then(function (snap) {
            if (snap && snap.fetched_at) {
              var savedAt = new Date(snap.fetched_at);
              var sw = document.documentElement.lang.toLowerCase().indexOf('sw') === 0;
              var locale = sw ? 'sw-KE' : 'en-KE';
              var savedTime = Number.isFinite(savedAt.getTime()) ? savedAt.toLocaleString(locale) : '';
              offlineBannerText.textContent = savedTime
                ? (sw ? 'Huna mtandao. Tunaonyesha utabiri uliohifadhiwa: ' + savedTime + '.' : 'You’re offline. Showing your last saved forecast from ' + savedTime + '.')
                : (sw ? 'Huna mtandao. Tunaonyesha utabiri uliohifadhiwa; muda wa sasisho haupatikani.' : 'You’re offline. Showing your last saved forecast; its update time is unavailable.');
            } else {
              offlineBannerText.textContent = document.documentElement.lang.toLowerCase().indexOf('sw') === 0
                ? 'Huna mtandao. Utabiri utaonyeshwa muunganisho utakaporudi.'
                : 'You’re offline. Forecast information will refresh when your connection returns.';
            }
          });
        }
      } else if (root.getAttribute('data-is-stale') !== '1') {
        offlineBanner.hidden = true;
      }
    }
    window.addEventListener('online', syncConnectivityBanner);
    window.addEventListener('offline', syncConnectivityBanner);
    syncConnectivityBanner();

    // 3. Expandable AI Agronomic Weather Briefing Card
    var briefingBtn = document.getElementById('wxBriefingToggle');
    var briefingDrawer = document.getElementById('wxBriefingDrawer');
    if (briefingBtn && briefingDrawer) {
      briefingBtn.addEventListener('click', function () {
        var expanded = briefingBtn.getAttribute('aria-expanded') === 'true';
        briefingBtn.setAttribute('aria-expanded', expanded ? 'false' : 'true');
        briefingDrawer.hidden = expanded;
      });
    }

    // 4. AJAX Manual Refresh via POST api/weather/refresh.php
    var refreshBtns = document.querySelectorAll('[data-wx-refresh]');
    refreshBtns.forEach(function (btn) {
      btn.addEventListener('click', function (ev) {
        if (farmId < 1) return;
        if (!navigator.onLine) {
          ev.preventDefault();
          refreshStatus(btn, friendlyFailure('offline', 0));
          return;
        }
        ev.preventDefault();
        btn.classList.add('is-loading');
        btn.disabled = true;

        fetch('api/weather/refresh.php', {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-Token': csrfToken
          },
          body: JSON.stringify({ farm_id: farmId, csrf_token: csrfToken })
        })
          .then(function (r) { return r.json().catch(function () { return {}; }).then(function (json) { return { response: r, json: json }; }); })
          .then(function (result) {
            var json = result.json;
            if (json && json.ok && json.data) {
              if (window.VayumaOfflineStore && userId > 0) {
                window.VayumaOfflineStore.saveWeatherSnapshot(userId, farmId, json.data);
              }
              window.location.href = 'weather.php?farm=' + encodeURIComponent(String(farmId));
            } else {
              btn.classList.remove('is-loading');
              btn.disabled = false;
              refreshStatus(btn, friendlyFailure(json && json.error && json.error.code, result.response.status));
            }
          })
          .catch(function () {
            btn.classList.remove('is-loading');
            btn.disabled = false;
            refreshStatus(btn, friendlyFailure('offline', 0));
          });
      });
    });

    // 5. First-hand rain observations are stored separately from model cache.
    var groundReport = document.querySelector('[data-wx-ground-report]');
    if (groundReport && farmId > 0) {
      var groundStatus = groundReport.querySelector('[data-wx-ground-status]');
      groundReport.querySelectorAll('[data-wx-rain-observed]').forEach(function (button) {
        button.addEventListener('click', function () {
          if (!navigator.onLine) {
            if (groundStatus) groundStatus.textContent = 'You are offline. Reconnect to submit a ground observation.';
            return;
          }
          var buttons = groundReport.querySelectorAll('[data-wx-rain-observed]');
          buttons.forEach(function (item) { item.disabled = true; });
          if (groundStatus) groundStatus.textContent = 'Saving your observation…';
          fetch('api/weather/ground-report.php', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrfToken },
            body: JSON.stringify({ farm_id: farmId, rain_observed: button.getAttribute('data-wx-rain-observed') === '1', csrf_token: csrfToken })
          }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (json) { return { response: response, json: json }; });
          }).then(function (result) {
            var json = result.json;
            if (result.response.ok && json && json.ok) {
              if (groundStatus) groundStatus.textContent = document.documentElement.lang.toLowerCase().indexOf('sw') === 0
                ? 'Uchunguzi wako umehifadhiwa.'
                : 'Your observation is saved.';
              window.setTimeout(function () { window.location.reload(); }, 250);
              return;
            }
            if (groundStatus) groundStatus.textContent = friendlyFailure(json && json.error && json.error.code, result.response.status);
            buttons.forEach(function (item) { item.disabled = false; });
          }).catch(function () {
            if (groundStatus) groundStatus.textContent = friendlyFailure('offline', 0);
            buttons.forEach(function (item) { item.disabled = false; });
          });
        });
      });
    }

    // 6. Interactive 24h Precipitation / Radar Timeline Bar (Play/Pause)
    var playBtn = document.getElementById('wxRadarPlay');
    var playLabel = document.getElementById('wxRadarPlayLabel');
    var radarReadout = document.getElementById('wxRadarReadout');
    var radarCols = Array.prototype.slice.call(document.querySelectorAll('.wx-radar-col'));
    var radarTimer = null;
    var radarIndex = 0;

    function highlightRadarSlot(idx) {
      if (!radarCols.length) return;
      radarCols.forEach(function (col, i) {
        col.classList.toggle('is-active', i === idx);
      });
      var active = radarCols[idx];
      if (active && radarReadout) {
        var tLabel = active.getAttribute('data-time') || '';
        var mm = active.getAttribute('data-mm') || '0.0';
        var pop = active.getAttribute('data-pop') || '0';
        radarReadout.textContent = tLabel + ' · ' + mm + ' mm (' + pop + '% prob)';
      }
    }

    if (playBtn && radarCols.length) {
      radarCols.forEach(function (col, idx) {
        col.addEventListener('click', function () {
          radarIndex = idx;
          highlightRadarSlot(idx);
        });
      });

      playBtn.addEventListener('click', function () {
        if (radarTimer !== null) {
          clearInterval(radarTimer);
          radarTimer = null;
          if (playLabel) playLabel.textContent = 'Play 24h';
          playBtn.setAttribute('aria-pressed', 'false');
          return;
        }
        playBtn.setAttribute('aria-pressed', 'true');
        if (playLabel) playLabel.textContent = 'Pause';
        highlightRadarSlot(radarIndex);
        radarTimer = setInterval(function () {
          radarIndex = (radarIndex + 1) % radarCols.length;
          highlightRadarSlot(radarIndex);
        }, 650);
      });
    }

    // 6. Actionable Advisories: Dismiss & Reschedule Task buttons
    document.querySelectorAll('[data-wx-dismiss-adv]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var card = btn.closest('.wx-advisory-card');
        var recId = parseInt(btn.getAttribute('data-rec-id') || '0', 10);
        var dedupeKey = btn.getAttribute('data-dedupe-key') || '';
        btn.disabled = true;

        fetch('api/calendar/recommendations.php', {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-Token': csrfToken
          },
          body: JSON.stringify({
            action: 'dismiss',
            id: recId > 0 ? recId : null,
            dedupe_key: dedupeKey,
            csrf_token: csrfToken
          })
        })
          .then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (json) { return { response: response, json: json }; });
          })
          .then(function (result) {
            if (result.response.ok && result.json && result.json.ok) {
              if (card) card.remove();
              return;
            }
            btn.disabled = false;
            actionStatus(card, friendlyFailure(result.json && result.json.error && result.json.error.code, result.response.status), true);
          })
          .catch(function () {
            btn.disabled = false;
            actionStatus(card, friendlyFailure('offline', 0), true);
          });
      });
    });

    document.querySelectorAll('[data-wx-reschedule-adv]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var eventId = parseInt(btn.getAttribute('data-event-id') || '0', 10);
        var suggestedDate = btn.getAttribute('data-suggested-date') || '';
        var recId = parseInt(btn.getAttribute('data-rec-id') || '0', 10);
        var dedupeKey = btn.getAttribute('data-dedupe-key') || '';
        if (eventId < 1 || !suggestedDate) return;

        var originalLabel = btn.textContent;
        btn.disabled = true;
        btn.textContent = document.documentElement.lang.toLowerCase().indexOf('sw') === 0 ? 'Inasogeza…' : 'Rescheduling…';

        fetch('api/calendar/recommendations.php', {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-Token': csrfToken
          },
          body: JSON.stringify({
            action: 'reschedule',
            event_id: eventId,
            suggested_date: suggestedDate,
            id: recId > 0 ? recId : null,
            dedupe_key: dedupeKey,
            csrf_token: csrfToken
          })
        })
          .then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (json) { return { response: response, json: json }; });
          })
          .then(function (result) {
            var card = btn.closest('.wx-advisory-card');
            if (result.response.ok && result.json && result.json.ok) {
              btn.textContent = document.documentElement.lang.toLowerCase().indexOf('sw') === 0 ? 'Imehamishwa' : 'Rescheduled';
              if (card) setTimeout(function () { card.remove(); }, 900);
            } else {
              btn.disabled = false;
              btn.textContent = originalLabel;
              actionStatus(card, friendlyFailure(result.json && result.json.error && result.json.error.code, result.response.status), true);
            }
          })
          .catch(function () {
            btn.disabled = false;
            btn.textContent = originalLabel;
            actionStatus(btn.closest('.wx-advisory-card'), friendlyFailure('offline', 0), true);
          });
      });
    });

    // 7. Chart.js Agronomic Analytics
    renderAgronomicCharts(initialBundle);

    // 8. Optional Town / County Search (Open-Meteo Geocoding / Mukoko fallback)
    initTownSearch();
  }

  function renderAgronomicCharts(bundle) {
    if (!bundle || !Array.isArray(bundle.daily_7d) || !bundle.daily_7d.length || typeof window.Chart === 'undefined') {
      return;
    }

    var days = bundle.daily_7d;
    var labels = days.map(function (d, idx) {
      if (idx === 0) return 'Today';
      var dt = new Date(d.date + 'T12:00:00');
      return dt.toLocaleDateString('en-KE', { weekday: 'short' });
    });

    var rainMm = days.map(function (d) { return d.rain_mm != null ? d.rain_mm : 0; });
    var rainProb = days.map(function (d) { return d.rain_prob_pct != null ? d.rain_prob_pct : 0; });
    var tempMax = days.map(function (d) { return d.temp_max_c; });
    var feelsMax = days.map(function (d) { return d.feels_max_c != null ? d.feels_max_c : d.temp_max_c; });
    var et0Daily = days.map(function (d) { return d.et0_mm; });

    var fontSpec = { family: '"Plus Jakarta Sans", system-ui, sans-serif', size: 11 };
    var gridColor = 'rgba(167, 243, 208, 0.07)';
    var tickColor = '#9CA3AF';

    // Chart 1: Rainfall Accumulation (mm bar) + Probability (% line)
    var rainCanvas = document.getElementById('wxChartRain');
    if (rainCanvas) {
      new window.Chart(rainCanvas.getContext('2d'), {
        type: 'bar',
        data: {
          labels: labels,
          datasets: [
            {
              type: 'bar',
              label: 'Rainfall (mm)',
              data: rainMm,
              backgroundColor: 'rgba(96, 165, 250, 0.52)',
              borderColor: '#60A5FA',
              borderWidth: 1,
              borderRadius: 6,
              yAxisID: 'yMm'
            },
            {
              type: 'line',
              label: 'Probability (%)',
              data: rainProb,
              borderColor: '#A3E635',
              backgroundColor: 'rgba(163, 230, 53, 0.14)',
              borderWidth: 2.2,
              pointRadius: 3,
              pointBackgroundColor: '#A3E635',
              tension: 0.35,
              yAxisID: 'yPct'
            }
          ]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          interaction: { mode: 'index', intersect: false },
          plugins: {
            legend: { labels: { color: '#D1FAE5', font: fontSpec, boxWidth: 12 } }
          },
          scales: {
            x: { ticks: { color: tickColor, font: fontSpec }, grid: { color: gridColor } },
            yMm: {
              position: 'left',
              beginAtZero: true,
              ticks: { color: '#93C5FD', font: fontSpec },
              grid: { color: gridColor }
            },
            yPct: {
              position: 'right',
              beginAtZero: true,
              max: 100,
              ticks: { color: '#A3E635', font: fontSpec },
              grid: { drawOnChartArea: false }
            }
          }
        }
      });
    }

    // Chart 2: 2m Temp vs Apparent Temp + Daily ET0 Trend
    var tempCanvas = document.getElementById('wxChartTempEt0');
    if (tempCanvas) {
      new window.Chart(tempCanvas.getContext('2d'), {
        type: 'line',
        data: {
          labels: labels,
          datasets: [
            {
              label: '2m High (°C)',
              data: tempMax,
              borderColor: '#FBBF24',
              backgroundColor: 'rgba(251, 191, 36, 0.12)',
              borderWidth: 2.2,
              pointRadius: 3,
              tension: 0.35,
              yAxisID: 'yTemp'
            },
            {
              label: 'Apparent Temp (°C)',
              data: feelsMax,
              borderColor: '#10B981',
              borderWidth: 2,
              pointRadius: 2.5,
              tension: 0.35,
              yAxisID: 'yTemp'
            },
            {
              label: 'ET₀ (mm/day)',
              data: et0Daily,
              borderColor: '#A7F3D0',
              borderDash: [4, 4],
              borderWidth: 2,
              pointRadius: 2.5,
              tension: 0.3,
              yAxisID: 'yEt0'
            }
          ]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          interaction: { mode: 'index', intersect: false },
          plugins: {
            legend: { labels: { color: '#D1FAE5', font: fontSpec, boxWidth: 12 } }
          },
          scales: {
            x: { ticks: { color: tickColor, font: fontSpec }, grid: { color: gridColor } },
            yTemp: {
              position: 'left',
              ticks: { color: '#FDE68A', font: fontSpec },
              grid: { color: gridColor }
            },
            yEt0: {
              position: 'right',
              beginAtZero: true,
              ticks: { color: '#A7F3D0', font: fontSpec },
              grid: { drawOnChartArea: false }
            }
          }
        }
      });
    }
  }

  function initTownSearch() {
    var input = document.getElementById('wxPlaceSearchInput');
    var btn = document.getElementById('wxPlaceSearchBtn');
    var list = document.getElementById('wxPlaceSearchResults');
    var searchStatus = document.getElementById('wxPlaceSearchStatus');
    if (!input || !btn || !list) return;

    function esc(s) {
      var d = document.createElement('div');
      d.textContent = String(s || '');
      return d.innerHTML;
    }

    function runSearch() {
      var q = input.value.trim();
      if (q.length < 2) {
        list.hidden = true;
        list.innerHTML = '';
        if (searchStatus) { searchStatus.hidden = true; searchStatus.textContent = ''; }
        return;
      }
      btn.disabled = true;
      if (searchStatus) { searchStatus.hidden = true; searchStatus.textContent = ''; }
      fetch('https://geocoding-api.open-meteo.com/v1/search?' + new URLSearchParams({
        name: q,
        count: '6',
        language: 'en',
        format: 'json'
      }))
        .then(function (r) {
          if (!r.ok) throw new Error('place search unavailable');
          return r.json();
        })
        .then(function (data) {
          var items = (data && Array.isArray(data.results)) ? data.results : [];
          list.innerHTML = '';
          if (!items.length) {
            list.hidden = true;
            if (searchStatus) {
              searchStatus.textContent = document.documentElement.lang.toLowerCase().indexOf('sw') === 0
                ? 'Hakuna eneo lililopatikana. Kagua tahajia ujaribu tena.'
                : 'No places found. Check the spelling and try again.';
              searchStatus.hidden = false;
            }
            return;
          }
          items.forEach(function (item) {
            if (item.latitude == null || item.longitude == null) return;
            var label = item.name + (item.admin1 ? ', ' + item.admin1 : '');
            var a = document.createElement('a');
            a.className = 'wx-place-result';
            a.href = 'weather.php?lat=' + encodeURIComponent(item.latitude) +
              '&lon=' + encodeURIComponent(item.longitude) +
              '&label=' + encodeURIComponent(label);
            a.innerHTML =
              '<span><strong>' + esc(item.name) + '</strong>' +
              (item.admin1 ? ' · <span style="color:#9CA3AF">' + esc(item.admin1) + '</span>' : '') +
              (item.country_code ? ' <span style="color:#A7F3D0">(' + esc(item.country_code) + ')</span>' : '') +
              '</span>' +
              '<span style="font-variant-numeric:tabular-nums;color:#9CA3AF">' +
              Number(item.latitude).toFixed(3) + ', ' + Number(item.longitude).toFixed(3) +
              '</span>';
            list.appendChild(a);
          });
          list.hidden = false;
        })
        .catch(function () {
          list.hidden = true;
          if (searchStatus) {
            searchStatus.textContent = document.documentElement.lang.toLowerCase().indexOf('sw') === 0
              ? 'Hatukuweza kutafuta eneo sasa. Jaribu tena ukiwa na mtandao.'
              : 'We couldn’t search for a place just now. Please try again when connected.';
            searchStatus.hidden = false;
          }
        })
        .finally(function () {
          btn.disabled = false;
        });
    }

    btn.addEventListener('click', runSearch);
    input.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter') {
        ev.preventDefault();
        runSearch();
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initWeatherDashboard);
  } else {
    initWeatherDashboard();
  }
})();
