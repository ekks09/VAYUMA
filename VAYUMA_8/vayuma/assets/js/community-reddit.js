/*
 * VAYUMA — community feed interactions (2026-12-10 Reddit-style rebuild).
 *
 * Everything stays on the page: votes post to api/community/vote.php and
 * update the score pill in place (no full page reload), the comment pill
 * opens a slide-up thread drawer backed by api/community/comments.php,
 * share uses the native share sheet with a clipboard fallback, and the
 * endless scroll fetches the next 15 posts from api/community/feed.php when
 * the reader nears the bottom (with a plain "Load more posts" fallback).
 */
(function () {
  'use strict';

  function qsa(sel, root) {
    return Array.prototype.slice.call((root || document).querySelectorAll(sel));
  }

  function csrfToken() {
    var field = document.querySelector('input[name="csrf_token"]');
    return field ? field.value : '';
  }

  /* ---------- composer sheet ---------- */
  var openBtn = document.querySelector('[data-vc-composer-open]');
  var sheet = document.getElementById('vc-composer');
  var photoInput = sheet ? sheet.querySelector('input[type="file"]') : null;
  var preview = sheet ? sheet.querySelector('[data-vc-preview]') : null;

  if (openBtn && sheet) {
    openBtn.addEventListener('click', function () {
      sheet.hidden = false;
      var ta = sheet.querySelector('textarea');
      if (ta) { ta.focus(); }
    });
    qsa('[data-vc-composer-close]', sheet).forEach(function (btn) {
      btn.addEventListener('click', function () { sheet.hidden = true; });
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && !sheet.hidden) { sheet.hidden = true; }
    });
  }
  if (photoInput && preview) {
    photoInput.addEventListener('change', function () {
      var file = photoInput.files && photoInput.files[0];
      if (!file) {
        preview.hidden = true;
        preview.removeAttribute('src');
        return;
      }
      preview.src = URL.createObjectURL(file);
      preview.hidden = false;
    });
  }

  /* ---------- votes (AJAX, no reload) ---------- */
  qsa('[data-vc-vote-form]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var postId = form.getAttribute('data-post-id');
      var pressed = e.submitter ? e.submitter : form.querySelector('[data-vc-vote]');
      var value = pressed ? parseInt(pressed.getAttribute('data-vc-vote'), 10) : 1;
      var body = new FormData();
      body.append('csrf_token', csrfToken());
      body.append('post_id', postId);
      body.append('value', String(value));
      fetch('api/community/vote.php', { method: 'POST', body: body, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data || !data.ok) { return; }
          var score = form.querySelector('[data-vc-score]');
          if (score) { score.textContent = String(data.score); }
          qsa('[data-vc-vote]', form).forEach(function (btn) {
            var mine = parseInt(btn.getAttribute('data-vc-vote'), 10) === value;
            btn.setAttribute('aria-pressed', mine ? 'true' : 'false');
          });
        })
        .catch(function () { /* offline: keep the local score */ });
    });
  });

  /* ---------- comment thread drawer ---------- */
  var drawer = document.getElementById('vc-comments-sheet');
  var drawerList = drawer ? drawer.querySelector('[data-vc-thread]') : null;
  var drawerForm = drawer ? drawer.querySelector('[data-vc-comment-form]') : null;
  var drawerPost = drawer ? drawer.querySelector('[name="post_id"]') : null;
  var drawerParent = drawer ? drawer.querySelector('[name="parent_comment_id"]') : null;

  function loadComments(postId) {
    if (!drawerList) { return; }
    fetch('api/community/comments.php?post_id=' + encodeURIComponent(postId), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data || !data.ok) { return; }
        drawerList.innerHTML = data.html;
      })
      .catch(function () {});
  }

  qsa('[data-vc-comments]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (!drawer) { return; }
      var postId = btn.getAttribute('data-post-id');
      if (drawerPost) { drawerPost.value = postId; }
      if (drawerParent) { drawerParent.value = ''; }
      drawer.hidden = false;
      btn.setAttribute('aria-expanded', 'true');
      loadComments(postId);
    });
  });
  if (drawer) {
    qsa('[data-vc-drawer-close]', drawer).forEach(function (btn) {
      btn.addEventListener('click', function () { drawer.hidden = true; });
    });
  }
  if (drawerList) {
    drawerList.addEventListener('click', function (e) {
      var reply = e.target ? e.target.closest('[data-vc-reply]') : null;
      if (!reply || !drawerParent) { return; }
      drawerParent.value = reply.getAttribute('data-vc-reply');
      var ta = drawerForm ? drawerForm.querySelector('textarea') : null;
      if (ta) { ta.focus(); }
    });
  }
  if (drawerForm) {
    drawerForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var postId = drawerPost ? drawerPost.value : '0';
      var body = new FormData(drawerForm);
      body.append('csrf_token', csrfToken());
      fetch('api/community/comments.php', { method: 'POST', body: body, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data || !data.ok) { return; }
          if (drawerList) { drawerList.innerHTML = data.html; }
          var count = document.querySelector('#vc-post-' + postId + ' [data-vc-comment-count]');
          if (count) { count.textContent = String(data.count); }
          if (drawerParent) { drawerParent.value = ''; }
          drawerForm.reset();
        })
        .catch(function () {});
    });
  }

  /* ---------- share ---------- */
  qsa('[data-vc-share]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var card = btn.closest('.vc-post');
      var title = card && card.querySelector('.vc-post__title')
        ? card.querySelector('.vc-post__title').textContent
        : 'VAYUMA community post';
      var url = window.location.href.split('#')[0] + '#' + (card ? card.id : '');
      if (navigator.share) {
        navigator.share({ title: title, url: url }).catch(function () {});
        return;
      }
      if (navigator.clipboard) {
        navigator.clipboard.writeText(url).catch(function () {});
      }
    });
  });

  /* ---------- endless scroll: next 15 posts near the bottom ---------- */
  var feed = document.getElementById('vc-feed');
  var sentinel = document.getElementById('vc-feed-sentinel');
  var moreBtn = document.getElementById('vc-load-more');
  var loading = false;
  var offset = parseInt((feed && feed.getAttribute('data-vc-offset')) || '15', 10);
  var hasMore = true;

  function loadMore() {
    if (loading || !hasMore || !feed) { return; }
    loading = true;
    if (moreBtn) { moreBtn.setAttribute('data-busy-label', 'Loading...'); }
    var params = new URLSearchParams(window.location.search);
    var sort = params.get('sort') || 'hot';
    var topic = params.get('topic') || 'all';
    fetch('api/community/feed.php?sort=' + encodeURIComponent(sort) + '&topic=' + encodeURIComponent(topic) + '&offset=' + offset, { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data || !data.ok) { hasMore = false; return; }
        feed.insertAdjacentHTML('beforeend', data.html);
        offset += 15;
        hasMore = !!data.hasMore;
        if (moreBtn) {
          moreBtn.hidden = !hasMore;
          moreBtn.removeAttribute('data-busy-label');
        }
      })
      .catch(function () {})
      .then(function () { loading = false; });
  }

  if (moreBtn) {
    moreBtn.addEventListener('click', loadMore);
  }
  if (sentinel && feed && typeof IntersectionObserver === 'function') {
    var io = new IntersectionObserver(function (entries) {
      if (entries.length && entries[0].isIntersecting) {
        loadMore();
      }
    }, { rootMargin: '600px 0px' });
    io.observe(sentinel);
  }
})();
