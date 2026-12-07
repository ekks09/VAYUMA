/* VAYUMA — Interactive avatar uploader (profile page).
 *
 * Selecting a photo shows a circular live preview immediately, uploads to
 * api/profile/avatar.php with a progress bar (server validates true MIME
 * via finfo and centre-crops to 400x400), then swaps every avatar surface
 * on the page ([data-avatar-for="<uid>"]) to the new photo. The file input
 * is cleared afterwards so the classic form POST cannot double-upload;
 * without JavaScript the existing form-save path still applies. */
(function () {
  'use strict';
  var wrap = document.querySelector('[data-avatar-uploader]');
  if (!wrap) return;
  var input = wrap.querySelector('input[type="file"][name="avatar"]');
  var status = wrap.querySelector('#vy-photo-status');
  var bar = wrap.querySelector('.va-avatar-uploader__progress');
  var barFill = bar ? bar.querySelector('span') : null;
  if (!input) return;

  var isSw = (document.documentElement.lang || 'en').toLowerCase().indexOf('sw') === 0;
  function setStatus(text) { if (status) status.textContent = text || ''; }
  function setProgress(pct) {
    if (!bar || !barFill) return;
    bar.hidden = pct === null;
    if (pct !== null) barFill.style.width = pct + '%';
  }

  input.addEventListener('change', function () {
    var file = input.files && input.files[0];
    if (!file) return;
    var form = input.form;
    var csrf = form ? (form.querySelector('input[name="csrf_token"]') || {}).value || '' : '';
    var uid = (wrap.querySelector('[data-avatar-for]') || {}).getAttribute
      ? wrap.querySelector('[data-avatar-for]').getAttribute('data-avatar-for') : '';

    // Instant circular preview from the just-picked file.
    var previewUrl = URL.createObjectURL(file);
    var previewBox = wrap.querySelector('.va-avatar-uploader__preview');
    if (previewBox) {
      var img = document.createElement('img');
      img.className = 'vc-avatar';
      img.src = previewUrl;
      img.alt = '';
      img.setAttribute('data-avatar-for', uid);
      previewBox.innerHTML = '';
      previewBox.appendChild(img);
    }

    var body = new FormData();
    body.append('avatar', file);
    body.append('csrf_token', csrf);
    var xhr = new XMLHttpRequest();
    xhr.open('POST', 'api/profile/avatar.php', true);
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.upload.onprogress = function (e) {
      if (e.lengthComputable) setProgress(Math.round((e.loaded / e.total) * 100));
    };
    xhr.onload = function () {
      setProgress(null);
      var json = null;
      try { json = JSON.parse(xhr.responseText || '{}'); } catch (err) {}
      if (xhr.status >= 200 && xhr.status < 300 && json && json.ok && json.url) {
        // Replace every avatar surface for this user on the page.
        document.querySelectorAll('[data-avatar-for="' + uid + '"]').forEach(function (el) {
          var fresh = document.createElement('img');
          fresh.className = el.className || 'vc-avatar';
          fresh.src = json.url;
          fresh.alt = '';
          fresh.loading = 'lazy';
          fresh.setAttribute('data-avatar-for', uid);
          el.replaceWith(fresh);
        });
        setStatus(isSw ? 'Picha imesasishwa.' : 'Photo updated.');
      } else {
        setStatus((json && json.error) || (isSw ? 'Picha haikupakiwa. Jaribu tena.' : 'Photo could not be uploaded. Please try again.'));
      }
      input.value = ''; // classic form save must not re-upload the same file
    };
    xhr.onerror = function () {
      setProgress(null);
      setStatus(isSw ? 'Picha haikupakiwa. Jaribu tena ukiwa mtandaoni.' : 'Photo could not be uploaded. Please try again when online.');
      input.value = '';
    };
    setStatus(isSw ? 'Inapakia…' : 'Uploading…');
    xhr.send(body);
  });
})();
