/**
 * VAYUMA — Mobile UI helpers (Step 5).
 * Progressive enhancement only: every interaction works without JavaScript.
 *  - Bottom sheets (<details class="m-sheet">) close on backdrop tap / Escape.
 *  - Honours prefers-reduced-motion (CSS handles the rest).
 */
(function () {
  'use strict';

  function closeSheet(sheet) {
    var summary = sheet.querySelector(':scope > summary');
    sheet.open = false;
    if (summary) summary.focus();
  }

  document.addEventListener('click', function (e) {
    var closer = e.target.closest('[data-sheet-close]');
    if (closer) {
      var sheet = closer.closest('details.m-sheet');
      if (sheet) { sheet.open = false; var summary = sheet.querySelector(':scope > summary'); if (summary) summary.focus(); }
      return;
    }
    var openSheet = e.target.closest('details.m-sheet[open]');
    if (!openSheet) return;
    // A click on the ::before backdrop reports as a click on the sheet itself,
    // not on any inner element of the panel.
    var panel = openSheet.querySelector('.m-sheet--panel');
    if (panel && panel.contains(e.target)) return;
    if (e.target.closest('summary')) return; // summary toggle handles itself
    closeSheet(openSheet);
  });

  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    var openSheets = document.querySelectorAll('details.m-sheet[open]');
    if (openSheets.length) closeSheet(openSheets[openSheets.length - 1]);
  });

  // Context selects submit their form on change (server renders from GET params).
  document.querySelectorAll('select[data-autosubmit]').forEach(function (select) {
    select.addEventListener('change', function () {
      if (select.form) select.form.submit();
    });
  });
})();
