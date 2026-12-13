/* A URL fragment is not sent to the server or written in HTTP access logs. */
(() => {
  const match = /^#token=([a-f0-9]{64})$/.exec(window.location.hash);
  if (!match) return;
  const input = document.getElementById('resetToken');
  if (!input) return;
  input.value = match[1];
  // Remove the credential from the address bar and the current history entry.
  try { history.replaceState(null, '', window.location.pathname + window.location.search); } catch (_) { /* The form remains usable. */ }
  // 2026-12-13 (user: the reset page was "incorrect"): when the link carried
  // the code, hide the manual entry field and confirm it was read — the page
  // becomes "choose a new password", not "hunt for a 64-character code".
  try {
    const wrap = document.getElementById('resetTokenField');
    if (wrap && wrap.style) wrap.style.display = 'none';
    const note = document.getElementById('resetTokenAuto');
    if (note && note.style) note.style.display = '';
  } catch (_) { /* Cosmetic only; the form stays usable. */
  }
})();
