/* VAYUMA Marketplace — order + favourite actions (spec §7.5/§7.9/§8).
   Small, dependency-free, mobile-first. CSRF travels in X-CSRF-Token. */
(() => {
  const tokenMeta = document.querySelector('meta[name="csrf-token"]');
  const token = tokenMeta ? tokenMeta.content : (document.querySelector('input[name="csrf_token"]') || {}).value || '';
  const post = (url, body) => fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token },
    body: JSON.stringify(body),
    credentials: 'same-origin',
  }).then((r) => r.json().catch(() => ({})).then((json) => Object.assign({}, json || {}, { _httpStatus: r.status, _httpOk: r.ok })));
  const failureText = (j) => window.VayumaFeedback
    ? window.VayumaFeedback.responseText({ error: j && j.error, status: j && j._httpStatus }, j && j.error && j.error.code)
    : 'We couldn’t complete that just now. Please try again.';
  const showStatus = (target, message, isError) => {
    if (!target) return;
    let node = target.parentElement && target.parentElement.querySelector(':scope > [data-market-action-status]');
    if (!node) {
      node = document.createElement('p');
      node.setAttribute('data-market-action-status', '');
      target.insertAdjacentElement('afterend', node);
    }
    if (window.VayumaFeedback) window.VayumaFeedback.setStatus(node, message, isError ? 'error' : 'saved');
    else node.textContent = message;
  };

  /* Favourite hearts (cards + detail page). */
  document.addEventListener('click', (e) => {
    const fav = e.target.closest('[data-fav]');
    if (fav) {
      e.preventDefault();
      const id = parseInt(fav.getAttribute('data-fav'), 10) || 0;
      if (!id) return;
      fav.disabled = true;
      post('api/market/favourite.php', { listing_id: id }).then((j) => {
        fav.disabled = false;
        if (j && j._httpOk && j.ok) {
          fav.classList.toggle('is-active', !!j.data.favourite);
          if (typeof fav.setAttribute === 'function') {
            fav.setAttribute('aria-pressed', j.data.favourite ? 'true' : 'false');
            if (fav.hasAttribute('data-fav-on')) fav.setAttribute('data-fav-on', j.data.favourite ? '1' : '0');
          }
          // 2026-12-26 premium UX: pop the heart and confirm with a toast
          // (the inline status text stays as the no-toast fallback).
          fav.classList.add('is-pop');
          setTimeout(() => fav.classList.remove('is-pop'), 500);
          if (window.vayumaToast) {
            const sw = document.documentElement.lang.toLowerCase().indexOf('sw') === 0;
            window.vayumaToast(j.data.favourite ? (sw ? 'Imehifadhiwa kwenye vipendwa.' : 'Saved to your favourites.') : (sw ? 'Imeondolewa kwenye vipendwa.' : 'Removed from your favourites.'), { heart: true });
          } else {
            showStatus(fav, document.documentElement.lang.toLowerCase().indexOf('sw') === 0 ? 'Imehifadhiwa.' : 'Saved.', false);
          }
        } else if (j && j.error && j.error.code === 'auth_required') location.href = 'login.php';
        else showStatus(fav, failureText(j), true);
      }).catch(() => { fav.disabled = false; showStatus(fav, failureText({ error: { code: 'offline' }, _httpStatus: 0 }), true); });
      return;
    }
    const cancel = e.target.closest('[data-cancel-order]');
    if (cancel) {
      e.preventDefault();
      const id = parseInt(cancel.getAttribute('data-cancel-order'), 10) || 0;
      if (!id || !confirm('Cancel this order?')) return;
      cancel.disabled = true;
      post('api/market/order_update.php', { order_id: id, action: 'cancel' }).then((j) => {
        if (j && j._httpOk && j.ok) location.reload();
        else { cancel.disabled = false; showStatus(cancel, failureText(j), true); }
      }).catch(() => { cancel.disabled = false; showStatus(cancel, failureText({ error: { code: 'offline' }, _httpStatus: 0 }), true); });
      return;
    }
    const trans = e.target.closest('[data-order-action]');
    if (trans) {
      e.preventDefault();
      const id = parseInt(trans.getAttribute('data-order-action'), 10) || 0;
      const action = trans.getAttribute('data-order-verb') || '';
      if (!id || !action) return;
      trans.disabled = true;
      post('api/market/order_update.php', { order_id: id, action }).then((j) => {
        if (j && j._httpOk && j.ok) location.reload();
        else { trans.disabled = false; showStatus(trans, failureText(j), true); }
      }).catch(() => { trans.disabled = false; showStatus(trans, failureText({ error: { code: 'offline' }, _httpStatus: 0 }), true); });
      return;
    }
    const report = e.target.closest('[data-report-listing]');
    if (report) {
      e.preventDefault();
      const id = parseInt(report.getAttribute('data-report-listing'), 10) || 0;
      showReportSheet(id, function(reason) {
        post('api/market/report.php', { listing_id: id, reason: reason.trim().slice(0, 60) }).then((j) => {
          if (j && j._httpOk && j.ok) showStatus(report, document.documentElement.lang.toLowerCase().indexOf('sw') === 0 ? 'Asante, ripoti yako imepokelewa.' : 'Thank you. Your report was received.', false);
          else showStatus(report, failureText(j), true);
        }).catch(() => showStatus(report, failureText({ error: { code: 'offline' }, _httpStatus: 0 }), true));
      });
      return;
    }
  });

  /* Request-to-Buy modal (spec §7.5) with live total. */
  const modal = document.getElementById('mktOrderModal');
  if (modal) {
    const qty = modal.querySelector('[name="quantity"]');
    const unitPrice = parseFloat(modal.getAttribute('data-price') || '0');
    const unit = modal.getAttribute('data-unit') || '';
    const totalEl = modal.querySelector('[data-order-total]');
    const fulfilSel = modal.querySelector('[name="fulfilment"]');
    const addressWrap = modal.querySelector('[data-address-wrap]');
    const recalc = () => {
      const q = Math.max(0, parseFloat(qty.value || '0') || 0);
      if (totalEl) totalEl.textContent = 'KES ' + (unitPrice * q).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' (estimate)' + (unit ? '  (' + q + ' ' + unit + ')' : '');
      if (addressWrap && fulfilSel) addressWrap.hidden = fulfilSel.value !== 'delivery';
    };
    modal.addEventListener('input', recalc);
    modal.addEventListener('change', recalc);
    recalc();
    const openers = document.querySelectorAll('[data-open-order-modal]');
    openers.forEach((b) => b.addEventListener('click', (e) => {
      e.preventDefault();
      modal.hidden = false;
      document.body.style.overflow = 'hidden';
    }));
    modal.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', () => {
      modal.hidden = true;
      document.body.style.overflow = '';
    }));
    const quoteBox = modal.querySelector('[data-order-quote]');
    const quoteStatus = modal.querySelector('[data-quote-status]');
    let quoteToken = '';
    const sw = document.documentElement.lang.toLowerCase().indexOf('sw') === 0;
    const clearQuote = () => {
      if (quoteToken !== '') {
        quoteToken = '';
        if (quoteBox) quoteBox.hidden = true;
        const button = form && form.querySelector('button[type="submit"]');
        if (button) button.textContent = button.getAttribute('data-label') || 'Review price & continue';
      }
    };
    const quoteBody = () => ({
      items: [{ listing_id: parseInt(modal.querySelector('[name="listing_id"]').value, 10) || 0, quantity: parseFloat(qty.value || '0') || 0 }],
      fulfilment: fulfilSel ? fulfilSel.value : 'pickup',
      address: (modal.querySelector('[name="delivery_address"]') || {}).value || '',
    });
    const displayQuote = (quote, token, changed) => {
      if (!quote || !Array.isArray(quote.items) || !quote.items.length) return;
      const line = quote.items[0];
      const quoteProduct = modal.querySelector('[data-quote-product]');
      if (quoteProduct) quoteProduct.textContent = line.product_name + ' · ' + line.quantity + ' ' + line.unit + ' × KES ' + line.unit_price;
      const set = (selector, text) => { const node = modal.querySelector(selector); if (node) node.textContent = text; };
      set('[data-quote-subtotal]', 'KES ' + line.subtotal);
      set('[data-quote-delivery]', 'KES ' + quote.delivery);
      set('[data-quote-delivery-note]', quote.delivery_note || '');
      set('[data-quote-fees]', 'KES ' + quote.fees);
      set('[data-quote-discount]', '− KES ' + quote.discount);
      set('[data-quote-total]', 'KES ' + quote.total);
      if (totalEl) totalEl.textContent = 'KES ' + quote.total;
      quoteToken = token || '';
      if (quoteBox) quoteBox.hidden = false;
      if (quoteStatus) quoteStatus.textContent = changed
        ? (sw ? 'Bei au upatikanaji umebadilika. Kagua jumla hii mpya kabla ya kuendelea.' : 'Price or availability changed. Review this updated total before continuing.')
        : (sw ? 'Bei na kiasi kilichopo vimehakikiwa. Thibitisha jumla hii ili kuendelea.' : 'Current price and stock checked. Confirm this total to continue.');
    };
    const form = modal.querySelector('form');
    if (form) {
      form.addEventListener('input', clearQuote);
      form.addEventListener('change', clearQuote);
      form.addEventListener('submit', (e) => {
        e.preventDefault();
        if (modal.getAttribute('data-payments-enabled') !== '1') {
          const disabledSubmit = form.querySelector('button[type="submit"]');
          showStatus(disabledSubmit, sw ? 'Malipo hayapatikani kwa sasa. Hakuna agizo lililowekwa.' : 'Paystack checkout is unavailable. No order was placed.', true);
          return;
        }
        const emailInput = form.querySelector('[name="email"]');
        if (!emailInput || !emailInput.reportValidity()) return;
        const btn = form.querySelector('button[type="submit"]');
        if (!quoteToken) {
          if (btn) { btn.disabled = true; btn.textContent = sw ? 'Inakagua bei…' : 'Checking current price…'; }
          post('api/market/quote.php', quoteBody()).then((j) => {
            if (j && j._httpOk && j.ok && j.data) {
              displayQuote(j.data.quote, j.data.quote_token, false);
              if (btn) { btn.disabled = false; btn.textContent = sw ? 'Thibitisha jumla · KES ' + j.data.quote.total : 'Confirm total · KES ' + j.data.quote.total; }
            } else {
              if (btn) { btn.disabled = false; btn.textContent = btn.getAttribute('data-label') || 'Review price & continue'; }
              showStatus(btn, failureText(j), true);
            }
          }).catch(() => {
            if (btn) { btn.disabled = false; btn.textContent = btn.getAttribute('data-label') || 'Review price & continue'; }
            showStatus(btn, failureText({ error: { code: 'offline' }, _httpStatus: 0 }), true);
          });
          return;
        }
        if (btn) { btn.disabled = true; btn.textContent = sw ? 'Inafungua malipo salama…' : 'Opening secure checkout…'; }
        const body = quoteBody();
        body.quote_token = quoteToken;
        body.email = emailInput.value.trim();
        body.delivery_address = body.address;
        body.buyer_note = (form.querySelector('[name="buyer_note"]') || {}).value || '';
        delete body.address;
        post('api/market/order_create.php', body).then((j) => {
          if (j && !j.ok && j.error && j.error.code === 'quote_changed' && j.error.quote) {
            displayQuote(j.error.quote, j.error.quote_token, true);
            if (btn) { btn.disabled = false; btn.textContent = sw ? 'Thibitisha jumla mpya · KES ' + j.error.quote.total : 'Confirm updated total · KES ' + j.error.quote.total; }
            return;
          }
          if (j && j._httpOk && j.ok && j.data && j.data.checkout
              && /^https:\/\/checkout\.paystack\.com\//i.test(j.data.checkout.authorization_url || '')) {
            location.assign(j.data.checkout.authorization_url);
            return;
          }
          if (btn) { btn.disabled = false; btn.textContent = btn.getAttribute('data-label') || 'Review price & continue'; }
          showStatus(btn, (j && j.error && j.error.message) || failureText(j), true);
        }).catch(() => {
          if (btn) { btn.disabled = false; btn.textContent = btn.getAttribute('data-label') || 'Review price & continue'; }
          showStatus(btn, sw ? 'Muunganisho umekatika. Kagua Maagizo Yangu kabla ya kujaribu tena.' : 'Connection interrupted. Check My Orders before retrying.', true);
        });
      });
    }
  }

  /* In-page report reason sheet (replaces native prompt). */
  var reportSheet = null;
  var reportCallback = null;
  function showReportSheet(listingId, onReason) {
    reportCallback = onReason;
    if (!reportSheet) {
      reportSheet = document.createElement('div');
      reportSheet.className = 'va-report-sheet';
      reportSheet.style.cssText = 'position:fixed;inset:0;z-index:2000;display:flex;align-items:center;justify-content:center;';
      reportSheet.innerHTML =
        '<div style="position:absolute;inset:0;background:rgba(0,0,0,0.5);backdrop-filter:blur(4px);" onclick="vaReportSheetHide()"></div>' +
        '<div style="background:#fff;border-radius:12px;padding:20px;min-width:280px;max-width:90vw;box-shadow:0 20px 60px rgba(0,0,0,0.3);position:relative;">' +
        '<h3 style="margin:0 0 12px;font-size:16px;">Report listing</h3>' +
        '<button style="display:block;width:100%;text-align:left;padding:10px 14px;border:1px solid #ddd;background:#fff;border-radius:8px;cursor:pointer;margin-bottom:6px;font-size:14px;" onclick="vaReportSheetPick(\'scam\')">Scam / fake listing</button>' +
        '<button style="display:block;width:100%;text-align:left;padding:10px 14px;border:1px solid #ddd;background:#fff;border-radius:8px;cursor:pointer;margin-bottom:6px;font-size:14px;" onclick="vaReportSheetPick(\'wrong_price\')">Wrong price</button>' +
        '<button style="display:block;width:100%;text-align:left;padding:10px 14px;border:1px solid #ddd;background:#fff;border-radius:8px;cursor:pointer;margin-bottom:6px;font-size:14px;" onclick="vaReportSheetPick(\'prohibited\')">Prohibited item</button>' +
        '<button style="display:block;width:100%;text-align:left;padding:10px 14px;border:1px solid #ddd;background:#fff;border-radius:8px;cursor:pointer;margin-bottom:6px;font-size:14px;" onclick="vaReportSheetPick(\'duplicate\')">Duplicate listing</button>' +
        '<button style="display:block;width:100%;text-align:left;padding:10px 14px;border:1px solid #ddd;background:#fff;border-radius:8px;cursor:pointer;margin-bottom:6px;font-size:14px;" onclick="vaReportSheetPick(\'inappropriate\')">Inappropriate content</button>' +
        '<button style="display:block;width:100%;text-align:left;padding:10px 14px;border:1px solid #ddd;background:#fff;border-radius:8px;cursor:pointer;margin-bottom:12px;font-size:14px;" onclick="vaReportSheetPick(\'other\')">Other</button>' +
        '<button style="width:100%;padding:10px;border:1px solid #ddd;background:#f5f5f5;border-radius:8px;cursor:pointer;font-size:14px;" onclick="vaReportSheetHide()">Cancel</button>' +
        '</div>';
      document.body.appendChild(reportSheet);
    }
    reportSheet.hidden = false;
  }
  window.vaReportSheetPick = function(reason) {
    if (reportCallback) reportCallback(reason);
    vaReportSheetHide();
  };
  window.vaReportSheetHide = function() {
    if (reportSheet) reportSheet.hidden = true;
    reportCallback = null;
  };
})();
