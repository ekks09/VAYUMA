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
  }).then((r) => r.json());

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
        if (j && j.ok) fav.classList.toggle('is-active', !!j.data.favourite);
        else if (j && j.error && j.error.code === 'auth_required') location.href = 'login.php';
      }).catch(() => { fav.disabled = false; });
      return;
    }
    const cancel = e.target.closest('[data-cancel-order]');
    if (cancel) {
      e.preventDefault();
      const id = parseInt(cancel.getAttribute('data-cancel-order'), 10) || 0;
      if (!id || !confirm('Cancel this order?')) return;
      cancel.disabled = true;
      post('api/market/order_update.php', { order_id: id, action: 'cancel' }).then((j) => {
        if (j && j.ok) location.reload();
        else { cancel.disabled = false; alert((j && j.error && j.error.message) || 'Could not cancel.'); }
      }).catch(() => { cancel.disabled = false; });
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
        if (j && j.ok) location.reload();
        else { trans.disabled = false; alert((j && j.error && j.error.message) || 'Could not update.'); }
      }).catch(() => { trans.disabled = false; });
      return;
    }
    const report = e.target.closest('[data-report-listing]');
    if (report) {
      e.preventDefault();
      const id = parseInt(report.getAttribute('data-report-listing'), 10) || 0;
      const reason = prompt('Reason (scam / wrong_price / prohibited / duplicate / inappropriate / other):', 'scam');
      if (!reason) return;
      post('api/market/report.php', { listing_id: id, reason: reason.trim().slice(0, 60) }).then((j) => {
        alert(j && j.ok ? 'Thank you — the listing was reported.' : ((j && j.error && j.error.message) || 'Could not report.'));
      }).catch(() => {});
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
      if (totalEl) totalEl.textContent = 'KES ' + (unitPrice * q).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + (unit ? '  (' + q + ' ' + unit + ')' : '');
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
    const form = modal.querySelector('form');
    if (form) form.addEventListener('submit', (e) => {
      e.preventDefault();
      if (modal.getAttribute('data-payments-enabled') !== '1') {
        alert('Paystack checkout is temporarily unavailable. No order was placed.');
        return;
      }
      const emailInput = form.querySelector('[name="email"]');
      if (!emailInput || !emailInput.reportValidity()) return;
      const btn = form.querySelector('button[type="submit"]');
      if (btn) { btn.disabled = true; btn.textContent = 'Opening Paystack…'; }
      post('api/market/order_create.php', {
        listing_id: parseInt(form.querySelector('[name="listing_id"]').value, 10) || 0,
        quantity: parseFloat(qty.value || '0') || 0,
        fulfilment: fulfilSel ? fulfilSel.value : 'pickup',
        delivery_address: (form.querySelector('[name="delivery_address"]') || {}).value || '',
        buyer_note: (form.querySelector('[name="buyer_note"]') || {}).value || '',
        email: emailInput.value.trim(),
      }).then((j) => {
        if (j && j.ok && j.data && j.data.checkout && /^https:\/\/checkout\.paystack\.com\//i.test(j.data.checkout.authorization_url || '')) {
          window.location.assign(j.data.checkout.authorization_url);
          return;
        }
        if (j && j.ok) {
          modal.querySelector('.mkt-modal__done').hidden = false;
          modal.querySelector('.mkt-modal__form').hidden = true;
          const codeEl = modal.querySelector('[data-order-code]');
          if (codeEl) codeEl.textContent = j.data.order.order_code;
        } else {
          if (btn) { btn.disabled = false; btn.textContent = btn.getAttribute('data-label') || 'Send request'; }
          alert((j && j.error && j.error.message) || 'Could not place the order.');
        }
      }).catch(() => {
        if (btn) { btn.disabled = false; btn.textContent = btn.getAttribute('data-label') || 'Send request'; }
        alert('Network problem — please try again.');
      });
    });
  }
})();
