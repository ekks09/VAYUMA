/* VAYUMA — Community post photos: instant thumbnails + lightbox.
 *
 * Picking files in the post composer immediately shows thumbnails and
 * uploads each photo to api/community/upload_media.php (server validates
 * true MIME via finfo, caps at 1280px). Successful uploads append a hidden
 * media_ids[] field so publishing links up to 3 photos to the post.
 * Feed thumbnails open a simple lightbox (click / Esc to close).
 * Without JavaScript the composer simply posts without photos. */
(function () {
  'use strict';
  var isSw = (document.documentElement.lang || 'en').toLowerCase().indexOf('sw') === 0;
  var MAX = 3;

  document.querySelectorAll('[data-post-media-input]').forEach(function (input) {
    var form = input.form;
    if (!form) return;
    var box = form.querySelector('[data-post-media-previews]');
    if (!box) return;
    var csrfInput = form.querySelector('input[name="csrf_token"]');
    var csrf = csrfInput ? csrfInput.value : '';
    var submit = form.querySelector('[data-photo-submit]');
    var message = form.querySelector('[data-photo-error]');
    var pending = 0;

    form.addEventListener('submit', function (event) {
      var uploaded = form.querySelectorAll('input[name="media_ids[]"]').length;
      var failed = box.querySelector('.vc-media-preview.is-error');
      if (pending > 0 || failed || uploaded < 1 || uploaded > MAX) {
        event.preventDefault();
        if (message) message.textContent = pending > 0
          ? (isSw ? 'Subiri picha zikamilishe kupakiwa.' : 'Wait for the photos to finish uploading, then share again.')
          : (isSw ? 'Ongeza picha 1 hadi 3 ili kushiriki.' : 'Add 1 to 3 photos before sharing.');
      }
    });

    input.addEventListener('change', function () {
      var files = Array.prototype.slice.call(input.files || []);
      files.forEach(function (file) {
        var existing = box.querySelectorAll('.vc-media-preview').length;
        if (existing >= MAX) {
          if (message) message.textContent = isSw ? 'Unaweza kuongeza picha tatu pekee.' : 'You can add up to 3 photos.';
          return;
        }
        var cell = document.createElement('div');
        cell.className = 'vc-media-preview';
        var img = document.createElement('img');
        img.src = URL.createObjectURL(file);
        img.alt = '';
        var bar = document.createElement('div');
        bar.className = 'vc-media-preview__bar';
        var fill = document.createElement('span');
        bar.appendChild(fill);
        var remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'vc-media-preview__remove';
        remove.setAttribute('aria-label', isSw ? 'Ondoa picha' : 'Remove photo');
        remove.textContent = '×';
        cell.appendChild(img);
        cell.appendChild(bar);
        cell.appendChild(remove);
        box.appendChild(cell);

        var hidden = null;
        remove.addEventListener('click', function () {
          if (hidden) hidden.remove();
          cell.remove();
        });

        var body = new FormData();
        body.append('media', file);
        body.append('csrf_token', csrf);
        pending++;
        if (submit) submit.disabled = true;
        var xhr = new XMLHttpRequest();
        xhr.open('POST', 'api/community/upload_media.php', true);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.upload.onprogress = function (e) {
          if (e.lengthComputable) fill.style.width = Math.round((e.loaded / e.total) * 100) + '%';
        };
        xhr.onload = function () {
          pending = Math.max(0, pending - 1);
          if (submit) submit.disabled = pending > 0;
          var json = null;
          try { json = JSON.parse(xhr.responseText || '{}'); } catch (err) {}
          if (xhr.status >= 200 && xhr.status < 300 && json && json.ok && json.id) {
            fill.style.width = '100%';
            bar.remove();
            hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = 'media_ids[]';
            hidden.value = json.id;
            form.appendChild(hidden);
            if (json.url) img.src = json.url;
          } else {
            cell.classList.add('is-error');
            bar.remove();
            remove.title = (json && json.error) || (isSw ? 'Picha haikupakiwa' : 'Photo could not be uploaded');
          }
        };
        xhr.onerror = function () {
          pending = Math.max(0, pending - 1);
          if (submit) submit.disabled = pending > 0;
          cell.classList.add('is-error');
          bar.remove();
        };
        xhr.send(body);
      });
      input.value = '';
    });
  });

  // Lightbox for feed photos.
  var lightbox = null;
  function closeLightbox() {
    if (lightbox) { lightbox.remove(); lightbox = null; document.removeEventListener('keydown', onKey); }
  }
  function onKey(e) { if (e.key === 'Escape') closeLightbox(); }
  document.addEventListener('click', function (e) {
    var trigger = e.target && e.target.closest ? e.target.closest('[data-lightbox-src]') : null;
    if (!trigger) return;
    e.preventDefault();
    closeLightbox();
    lightbox = document.createElement('div');
    lightbox.className = 'vc-lightbox';
    lightbox.setAttribute('role', 'dialog');
    lightbox.setAttribute('aria-modal', 'true');
    var img = document.createElement('img');
    img.src = trigger.getAttribute('data-lightbox-src');
    img.alt = '';
    var close = document.createElement('button');
    close.type = 'button';
    close.className = 'vc-lightbox__close';
    close.setAttribute('aria-label', isSw ? 'Funga' : 'Close');
    close.textContent = '×';
    close.addEventListener('click', closeLightbox);
    lightbox.appendChild(img);
    lightbox.appendChild(close);
    lightbox.addEventListener('click', function (ev) { if (ev.target === lightbox) closeLightbox(); });
    document.body.appendChild(lightbox);
    document.addEventListener('keydown', onKey);
    close.focus();
  });
})();
