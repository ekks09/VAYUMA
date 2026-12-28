/*
 * VAYUMA — agri store interactions (2026-12-11 online-store rebuild).
 *
 * Smart search: as the reader types, category suggestions (crops,
 * fertilizers, seeds, ...) and matching products drop down under the search
 * box; picking one submits the normal GET search. The product grid feeds
 * endlessly — the next 20 cards load from api/market/feed.php near the
 * bottom (with a plain "Load more" fallback). Everything else stays plain
 * GET/POST forms so the store works without JavaScript too.
 */
(function () {
  'use strict';

  // Missing listing photos get the same branded tile as listings without a
  // photo. Keep the product link, badge, and card geometry intact.
  document.addEventListener('error', function (event) {
    var image = event.target;
    if (!image || image.tagName !== 'IMG' || !image.hasAttribute('data-market-image-fallback')) return;
    image.removeAttribute('data-market-image-fallback');
    var fallback = document.createElement('span');
    fallback.className = 'mkt-image-fallback';
    fallback.setAttribute('aria-hidden', 'true');
    fallback.innerHTML = '<svg viewBox="0 0 48 48" focusable="false"><path d="M37 9C23 9 12 14 10 25c-1 7 4 12 11 11 11-2 16-13 16-27ZM11 37c5-8 11-14 19-20"/></svg>';
    image.replaceWith(fallback);
  }, true);

  function qsa(sel, root) {
    return Array.prototype.slice.call((root || document).querySelectorAll(sel));
  }

  /* ---------- smart search suggestions ---------- */
  var search = document.getElementById('mktSearchInput');
  var suggestBox = document.getElementById('mktSuggest');
  var suggestTimer = null;

  function hideSuggest() {
    if (suggestBox) { suggestBox.hidden = true; }
  }

  // 2026-12-13 PWA inspection: names come from the database and were pasted
  // into innerHTML raw ("Murang'a <b>..." would break or inject markup).
  function escHtml(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function renderSuggest(data) {
    if (!suggestBox) { return; }
    var isSwahili = document.documentElement.lang.toLowerCase().indexOf('sw') === 0;
    var labels = isSwahili
      ? { categories: 'Makundi', products: 'Bidhaa', category: 'Kundi', product: 'Bidhaa' }
      : { categories: 'Categories', products: 'Products', category: 'Category', product: 'Product' };
    var html = '';
    if (data.categories && data.categories.length) {
      html += '<div class="mkt-suggest__label">' + labels.categories + '</div>';
      data.categories.forEach(function (c) {
        html += '<a class="mkt-suggest__item" href="market_connect.php?category_id=' + encodeURIComponent(c.id) + '">' +
          '<span class="mkt-suggest__kind">' + labels.category + '</span>' + escHtml(c.name) + '</a>';
      });
    }
    if (data.products && data.products.length) {
      html += '<div class="mkt-suggest__label">' + labels.products + '</div>';
      data.products.forEach(function (p) {
        html += '<a class="mkt-suggest__item" href="produce_details.php?id=' + encodeURIComponent(p.id) + '">' +
          '<span class="mkt-suggest__kind">' + labels.product + '</span>' + escHtml(p.produce_name) + '</a>';
      });
    }
    if (html === '') {
      hideSuggest();
      return;
    }
    suggestBox.innerHTML = html;
    suggestBox.hidden = false;
  }

  if (search && suggestBox) {
    search.addEventListener('input', function () {
      var q = search.value.trim();
      if (suggestTimer) { clearTimeout(suggestTimer); }
      if (q.length < 2) { hideSuggest(); return; }
      suggestTimer = setTimeout(function () {
        fetch('api/market/suggest.php?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (data) {
            if (data && data.ok) { renderSuggest(data); }
          })
          .catch(function () {});
      }, 220);
    });
    document.addEventListener('click', function (e) {
      if (suggestBox.hidden) { return; }
      if (!suggestBox.contains(e.target) && e.target !== search) { hideSuggest(); }
    });
    search.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { hideSuggest(); }
    });
  }

  /* ---------- endless product feed (next 20 near the bottom) ---------- */
  var grid = document.getElementById('mktFeed');
  var sentinel = document.getElementById('mktFeedSentinel');
  var moreBtn = document.getElementById('mktLoadMore');
  var loading = false;
  var autoLoadPaused = false;
  var offset = parseInt((grid && grid.getAttribute('data-vc-offset')) || (grid && grid.getAttribute('data-offset')) || '20', 10);
  var hasMore = true;
  var feedStatus = null;
  function showFeedFailure(response) {
    autoLoadPaused = true;
    if (!feedStatus && grid) {
      feedStatus = document.createElement('p');
      feedStatus.setAttribute('data-market-feed-status', '');
      feedStatus.setAttribute('role', 'alert');
      feedStatus.setAttribute('aria-live', 'polite');
      grid.insertAdjacentElement('afterend', feedStatus);
    }
    var status = response && (response._httpStatus || response.status);
    var text = window.VayumaFeedback
      ? window.VayumaFeedback.responseText({ status: status, error: response && response.error }, response && response.error && response.error.code)
      : 'We couldn’t load more listings. Please try again.';
    if (status !== 401 && status !== 403 && status !== 422) text += document.documentElement.lang.toLowerCase().indexOf('sw') === 0
      ? ' Orodha zilizopo bado zinaonekana.' : ' The listings already shown are still here.';
    if (feedStatus) { feedStatus.textContent = text; feedStatus.hidden = false; }
    if (moreBtn) { moreBtn.hidden = false; moreBtn.disabled = false; moreBtn.textContent = document.documentElement.lang.toLowerCase().indexOf('sw') === 0 ? 'Jaribu tena' : 'Try again'; }
  }

  function loadMore(manual) {
    if (loading || !hasMore || !grid || (autoLoadPaused && !manual)) { return; }
    loading = true;
    if (moreBtn) { moreBtn.disabled = true; moreBtn.textContent = document.documentElement.lang.toLowerCase().indexOf('sw') === 0 ? 'Inapakia…' : 'Loading…'; }
    var params = new URLSearchParams(window.location.search);
    var qs = new URLSearchParams();
    ['search', 'category_id', 'sort', 'location', 'min_price', 'max_price', 'availability', 'verified'].forEach(function (k) {
      if (params.get(k)) { qs.set(k === 'search' ? 'q' : k, params.get(k)); }
    });
    qs.set('offset', String(offset));
    fetch('api/market/feed.php?' + qs.toString(), { credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (data) { data._httpStatus = r.status; data._httpOk = r.ok; return data; }); })
      .then(function (data) {
        if (!data || !data._httpOk || !data.ok || typeof data.html !== 'string') { showFeedFailure(data); return; }
        grid.insertAdjacentHTML('beforeend', data.html);
        offset += 20;
        hasMore = !!data.hasMore;
        autoLoadPaused = false;
        if (feedStatus) { feedStatus.textContent = ''; feedStatus.hidden = true; }
        if (moreBtn) {
          moreBtn.hidden = !hasMore;
          moreBtn.disabled = false;
          moreBtn.textContent = document.documentElement.lang.toLowerCase().indexOf('sw') === 0 ? 'Pakia zaidi' : 'Load more';
        }
      })
      .catch(function () { showFeedFailure({ status: 0, error: { code: 'offline' } }); })
      .then(function () { loading = false; if (moreBtn && !moreBtn.hidden) moreBtn.disabled = false; });
  }

  if (moreBtn) {
    moreBtn.addEventListener('click', loadMore);
  }
  if (sentinel && grid && typeof IntersectionObserver === 'function') {
    var io = new IntersectionObserver(function (entries) {
      if (entries.length && entries[0].isIntersecting) {
        loadMore();
      }
    }, { rootMargin: '600px 0px' });
    io.observe(sentinel);
  }
})();

// 2026-12-13 Kilimall store: back arrow (falls back to the store root).
// 2026-12-14 (user: "back button in Market is not configured to proper
// routing"): this is the ONLY binding (store-cart.js used to bind the same
// button too — one tap skipped two pages), and history.back() runs only when
// the previous page is ours; arriving from outside goes to the store root
// instead of leaving the app.
(function () {
  function sameOriginReferrer() {
    try { return document.referrer && new URL(document.referrer).origin === location.origin; } catch (e) { return false; }
  }
  function marketBack() {
    // 2026-12-14 (user: the back button "fail[s] to route correctly"): one tap,
    // one page — same-origin history first (never leaves the app); otherwise
    // subpages return to the market hub and the hub returns to the dashboard
    // (it used to fall back to ITSELF and do nothing).
    if (sameOriginReferrer() && window.history.length > 1) { window.history.back(); return; }
    var here = (window.location.pathname.split('/').pop() || '').toLowerCase();
    window.location.href = (here === '' || here === 'market_connect.php') ? 'farmer_dashboard.php' : 'market_connect.php';
  }
  var back = document.getElementById('mktStoreBack');
  if (back) { back.addEventListener('click', marketBack); }
  document.querySelectorAll('a[data-mkt-back]').forEach(function (a) {
    a.addEventListener('click', function (e) {
      if (sameOriginReferrer() && window.history.length > 1) { e.preventDefault(); window.history.back(); }
    });
  });
})();
