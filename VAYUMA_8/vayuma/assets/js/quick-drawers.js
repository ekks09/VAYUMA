/* VAYUMA quick-log drawers: open/close + the money type swap. Triggers are
   real links, so without JS the full pages open instead. No dependencies. */
(function () {
  var doc = document;

  function open(id, options) {
    var d = doc.getElementById('vy-drawer-' + id);
    if (!d) return;
    options = options || {};
    if (id === 'money') {
      var mode = options.moneyMode === 'sale' ? 'sale' : 'expense';
      var modeInput = d.querySelector('input[name="entry_type"][value="' + mode + '"]');
      if (modeInput) modeInput.checked = true;
      var moneyCrop = doc.getElementById('vyMoneyCrop');
      if (moneyCrop) moneyCrop.value = options.cropId ? String(options.cropId) : '';
      moneyMode();
    } else if (id === 'activity') {
      var activityCrop = doc.getElementById('vyActCrop');
      if (activityCrop) activityCrop.value = options.cropId ? String(options.cropId) : '';
    }
    /* The trigger may live inside the dock Log sheet — close any open
       bottom sheet so it never stays layered over the drawer. */
    var sheets = doc.querySelectorAll('.m-sheet[open]');
    for (var i = 0; i < sheets.length; i++) sheets[i].removeAttribute('open');
    d.removeAttribute('hidden');
    if (doc.body) doc.body.classList.add('vy-drawer-open');
    var panel = d.querySelector('.vy-drawer__panel');
    if (panel) {
      if (!panel.hasAttribute('tabindex')) panel.setAttribute('tabindex', '-1');
      if (panel.focus) panel.focus({ preventScroll: true });
    }
  }

  function close(root) {
    var d = typeof root === 'string'
      ? doc.getElementById('vy-drawer-' + root)
      : (root && root.closest ? root.closest('.vy-drawer') : null);
    if (!d) return;
    d.setAttribute('hidden', '');
    if (!doc.querySelector('.vy-drawer:not([hidden])') && doc.body) {
      doc.body.classList.remove('vy-drawer-open');
    }
  }

  // A cached page can return with its transient drawer markup restored but
  // without the JS close path having run. Close stale overlays on history
  // restoration so the body scroll lock cannot strand the underlying page.
  window.addEventListener('pageshow', function (event) {
    if (!event.persisted) return;
    var drawers = doc.querySelectorAll('.vy-drawer:not([hidden])');
    for (var i = 0; i < drawers.length; i++) drawers[i].setAttribute('hidden', '');
    if (doc.body) doc.body.classList.remove('vy-drawer-open');
  });

  doc.addEventListener('click', function (e) {
    if (!e.target || !e.target.closest) return;
    var trigger = e.target.closest('[data-drawer]');
    if (trigger) {
      if (!doc.getElementById('vy-drawer-' + trigger.getAttribute('data-drawer'))) return;
      e.preventDefault();
      open(trigger.getAttribute('data-drawer'), {
        moneyMode: trigger.getAttribute('data-money-mode'),
        cropId: trigger.getAttribute('data-crop-id')
      });
      return;
    }
    var closer = e.target.closest('[data-drawer-close]');
    if (closer) close(closer);
  });

  doc.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape' && e.key !== 'Esc') return;
    var openDrawers = doc.querySelectorAll('.vy-drawer:not([hidden])');
    for (var i = 0; i < openDrawers.length; i++) close(openDrawers[i]);
  });

  /* Money drawer: expense/sale swaps the action, category set, quantity
     row, name/date field names and the name hint. */
  function moneyMode() {
    var form = doc.getElementById('vyMoneyForm');
    if (!form) return;
    var sale = false;
    var picked = form.querySelector('input[name="entry_type"]:checked');
    if (picked) sale = picked.value === 'sale';
    var action = doc.getElementById('vyMoneyAction');
    if (action) action.setAttribute('name', sale ? 'sale_action' : 'expense_action');
    var catExp = doc.getElementById('vyMoneyCatExp');
    var catSale = doc.getElementById('vyMoneyCatSale');
    if (catExp) {
      if (sale) { catExp.setAttribute('hidden', ''); catExp.setAttribute('disabled', ''); }
      else { catExp.removeAttribute('hidden'); catExp.removeAttribute('disabled'); }
    }
    if (catSale) {
      if (sale) { catSale.removeAttribute('hidden'); catSale.removeAttribute('disabled'); }
      else { catSale.setAttribute('hidden', ''); catSale.setAttribute('disabled', ''); }
    }
    var qty = doc.getElementById('vyMoneyQty');
    if (qty) { if (sale) qty.removeAttribute('hidden'); else qty.setAttribute('hidden', ''); }
    var name = doc.getElementById('vyMoneyName');
    if (name) {
      name.setAttribute('name', sale ? 'sale_name' : 'expense_name');
      name.setAttribute('placeholder', sale ? 'e.g. Maize to NCPB' : 'e.g. DAP fertiliser');
    }
    var date = doc.getElementById('vyMoneyDate');
    if (date) date.setAttribute('name', sale ? 'sale_date' : 'expense_date');
  }

  doc.addEventListener('change', function (e) {
    if (e.target && e.target.name === 'entry_type') moneyMode();
  });
  if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', moneyMode);
  else moneyMode();

  /* Public API for notification actions + deep links (#drawer-money). Only
     allowlisted drawer keys open; anything else is ignored. */
  var DRAWERS = ['activity', 'money', 'produce', 'scout'];
  function openAllowed(id) {
    if (DRAWERS.indexOf(String(id)) === -1) return false;
    if (!doc.getElementById('vy-drawer-' + id)) return false;
    open(id, { moneyMode: id === 'money' ? 'expense' : null });
    return true;
  }
  window.vayumaQuickDrawer = { open: openAllowed, close: close };
  function openFromHash() {
    var m = /^#drawer-(activity|money|produce|scout)$/.exec(window.location.hash || '');
    if (m) openAllowed(m[1]);
  }
  window.addEventListener('hashchange', openFromHash);
  if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', openFromHash);
  else openFromHash();
})();

/* Suggestion chips: tap to fill the paired field (progressive enhancement —
   without JS the native datalists on the inputs still suggest values). */
(function () {
  var doc = document;
  doc.addEventListener('click', function (ev) {
    var chip = ev.target && ev.target.closest ? ev.target.closest('[data-vy-fill]') : null;
    if (!chip) return;
    var sel = chip.getAttribute('data-vy-fill');
    var field = sel ? doc.querySelector(sel) : null;
    if (!field) return;
    field.value = chip.getAttribute('data-vy-value') || chip.textContent.trim();
    field.dispatchEvent(new Event('input', { bubbles: true }));
    field.dispatchEvent(new Event('change', { bubbles: true }));
    if (field.focus) field.focus({ preventScroll: true });
    var row = chip.parentElement;
    if (row) {
      var chips = row.querySelectorAll('.vy-chip');
      for (var i = 0; i < chips.length; i++) {
        var on = chips[i] === chip;
        chips[i].classList.toggle('is-picked', on);
        chips[i].setAttribute('aria-pressed', on ? 'true' : 'false');
      }
    }
  });
})();
