/* VAYUMA — Reddit-style post voting with optimistic UI.
   Forms fall back to full POST submits without JS; with JS we prevent the
   reload, call api/community/vote.php, and update the score in place. */
(function () {
  var doc = document;

  function csrfToken() {
    var input = doc.querySelector('input[name="csrf_token"]');
    return input ? input.value : '';
  }

  function setPressed(rail, mine) {
    var up = rail.querySelector('.vc-vote__up');
    var down = rail.querySelector('.vc-vote__down');
    if (up) up.setAttribute('aria-pressed', mine === 1 ? 'true' : 'false');
    if (down) down.setAttribute('aria-pressed', mine === -1 ? 'true' : 'false');
    rail.classList.toggle('is-upvoted', mine === 1);
    rail.classList.toggle('is-downvoted', mine === -1);
  }

  doc.addEventListener('submit', function (ev) {
    var form = ev.target && ev.target.closest ? ev.target.closest('form[data-vc-vote]') : null;
    if (!form) return;
    ev.preventDefault();
    var rail = form.closest('.vc-vote');
    var postId = form.getAttribute('data-post-id');
    var value = parseInt(form.getAttribute('data-vote-value') || '0', 10);
    if (!rail || !postId) return;
    var scoreEl = rail.querySelector('[data-vc-score]');
    var previous = scoreEl ? parseInt(scoreEl.getAttribute('data-vc-score') || '0', 10) : 0;
    var mineNow = rail.getAttribute('data-mine') === String(value) ? 0 : value;
    var optimistic = previous + (mineNow === 0 ? (rail.getAttribute('data-mine') === '1' ? -1 : 1) : (mineNow === 1 ? (rail.getAttribute('data-mine') === '-1' ? 2 : 1) : (rail.getAttribute('data-mine') === '1' ? -2 : -1)));
    if (scoreEl) scoreEl.textContent = String(optimistic);
    rail.setAttribute('data-mine', String(mineNow));
    setPressed(rail, mineNow);

    var body = new URLSearchParams();
    body.set('post_id', postId);
    body.set('value', String(mineNow));
    body.set('csrf_token', csrfToken());
    body.set('feed_scope', (doc.querySelector('[data-vc-feed-scope]') || {}).getAttribute ? (doc.querySelector('[data-vc-feed-scope]').getAttribute('data-vc-feed-scope') || 'local') : 'local');
    fetch('api/community/vote.php', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString()
    }).then(function (r) { return r.json(); }).then(function (data) {
      if (data && data.ok && typeof data.score === 'number' && scoreEl) {
        scoreEl.textContent = String(data.score);
        rail.setAttribute('data-mine', data.mine === null ? '0' : String(data.mine));
        setPressed(rail, data.mine);
      } else if (data && data.unavailable && scoreEl) {
        scoreEl.textContent = String(previous);
        rail.setAttribute('data-mine', '0');
        setPressed(rail, 0);
      } else {
        scoreEl.textContent = String(previous);
        setPressed(rail, 0);
      }
    }).catch(function () {
      if (scoreEl) scoreEl.textContent = String(previous);
      rail.setAttribute('data-mine', '0');
      setPressed(rail, 0);
    });
  });
})();
