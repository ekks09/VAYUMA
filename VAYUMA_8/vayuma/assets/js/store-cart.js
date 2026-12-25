/* VAYUMA Agri Store — cart + checkout client (2026-12-13 online-store build).
   Cart storage is localStorage ('vayuma_store_cart_v1'); the server re-prices
   every line at checkout (api/market/checkout.php -> vayuma_mo_create). */
(function () {
  'use strict';
  var KEY = 'vayuma_store_cart_v1';
  var SW = String(document.documentElement.lang || '').toLowerCase().indexOf('sw') === 0;
  function copy(en, sw) { return SW ? sw : en; }

  function readCart() {
    try {
      var raw = JSON.parse(localStorage.getItem(KEY) || '[]');
      return Array.isArray(raw) ? raw.filter(function (x) { return x && Number(x.id) > 0 && Number(x.qty) > 0; }) : [];
    } catch (e) { return []; }
  }
  function writeCart(items) {
    localStorage.setItem(KEY, JSON.stringify(items));
    updateBadges();
  }
  function addToCart(id, qty) {
    id = Number(id); qty = Number(qty) || 1;
    var items = readCart();
    var found = items.filter(function (x) { return Number(x.id) === id; })[0];
    if (found) { found.qty = Math.max(0.01, (Number(found.qty) || 0) + qty); }
    else { items.push({ id: id, qty: qty }); }
    writeCart(items);
  }
  function setQty(id, qty) {
    id = Number(id); qty = Number(qty);
    var items = readCart();
    if (qty <= 0) { items = items.filter(function (x) { return Number(x.id) !== id; }); }
    else {
      items.forEach(function (x) { if (Number(x.id) === id) x.qty = qty; });
    }
    writeCart(items);
  }
  function removeFromCart(id) { setQty(id, 0); }

  function updateBadges() {
    var n = readCart().length;
    var badges = document.querySelectorAll('.mkt-cart-badge');
    for (var i = 0; i < badges.length; i++) {
      badges[i].textContent = String(n);
      badges[i].hidden = n < 1;
    }
  }

  function kes(n) {
    var v = Math.round((Number(n) || 0) * 100) / 100;
    return 'KES ' + v.toLocaleString('en-KE', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
  }

  function csrf() {
    var m = document.querySelector('meta[name="csrf-token"]');
    return m ? m.getAttribute('content') || '' : '';
  }

  function api(url, body) {
    return fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf() },
      body: JSON.stringify(body),
      credentials: 'same-origin'
    }).then(function (r) { return r.json(); });
  }

  /* ---------- cart page ---------- */
  function initCartPage() {
    var app = document.getElementById('mktCartApp');
    if (!app) return;
    var rowsEl = document.getElementById('mktCartRows');
    var emptyEl = document.getElementById('mktCartEmpty');
    var checkoutEl = document.getElementById('mktCartCheckout');
    var successEl = document.getElementById('mktCartSuccess');
    var totalEl = document.getElementById('mktCartTotal');
    var placeBtn = document.getElementById('mktCartPlace');
    var signinEl = document.getElementById('mktCartSignin');
    var quoteEl = document.getElementById('mktCartQuote');
    var quoteLinesEl = document.getElementById('mktCartQuoteLines');
    var quoteStatusEl = document.getElementById('mktCartQuoteStatus');
    var quoteToken = '';
    var quoteConfirmed = false;
    var addressWrap = document.getElementById('mktCartAddressWrap');
    var fulfilRadios = app.querySelectorAll('input[name="fulfilment"]');
    var data = {}; // id -> item

    function invalidateQuote() {
      quoteToken = ''; quoteConfirmed = false;
      if (quoteEl) quoteEl.hidden = true;
      if (quoteStatusEl) quoteStatusEl.textContent = '';
      if (placeBtn && app.getAttribute('data-payments-enabled') === '1') placeBtn.textContent = copy('Review price & continue', 'Kagua bei na uendelee');
    }
    function selectedFulfilment() {
      var selected = app.querySelector('input[name="fulfilment"]:checked');
      return selected ? selected.value : 'pickup';
    }
    function quoteItems() {
      return readCart().map(function (line) { return { listing_id: Number(line.id), quantity: Number(line.qty) }; });
    }
    function renderQuote(quote, token, changed) {
      if (!quote || !Array.isArray(quote.items) || !quoteEl) return;
      quoteLinesEl.textContent = '';
      quote.items.forEach(function (line) {
        var row = document.createElement('div'); row.className = 'mkt-cart-quote__line';
        var detail = document.createElement('span');
        detail.textContent = line.product_name + ' · ' + line.seller_name + ' · ' + line.quantity + ' ' + line.unit + ' × ' + kes(line.unit_price);
        var amount = document.createElement('strong'); amount.textContent = kes(line.subtotal);
        row.appendChild(detail); row.appendChild(amount); quoteLinesEl.appendChild(row);
      });
      document.getElementById('mktCartQuoteSubtotal').textContent = kes(quote.product_subtotal);
      document.getElementById('mktCartQuoteDelivery').textContent = kes(quote.delivery);
      document.getElementById('mktCartQuoteDeliveryNote').textContent = selectedFulfilment() === 'delivery'
        ? copy('Delivery is arranged with the seller and is not charged at checkout.', 'Usafirishaji hupangwa na muuzaji na haulipwi hapa.')
        : copy('Pickup; no delivery charge.', 'Kuchukua mwenyewe; hakuna ada ya usafirishaji.');
      document.getElementById('mktCartQuoteFees').textContent = kes(quote.fees);
      document.getElementById('mktCartQuoteDiscount').textContent = '-' + kes(quote.discount);
      document.getElementById('mktCartQuoteTotal').textContent = kes(quote.total);
      totalEl.textContent = kes(quote.total);
      quoteToken = token || ''; quoteConfirmed = false; quoteEl.hidden = false;
      quoteStatusEl.textContent = changed ? copy('The price or availability changed. Review this updated total, then confirm to continue.', 'Bei au upatikanaji umebadilika. Kagua jumla hii mpya, kisha uthibitishe ili kuendelea.') : copy('Prices and available quantity checked just now. Confirm this total to continue to Paystack.', 'Bei na kiasi kilichopo vimehakikiwa sasa. Thibitisha jumla hii ili kuendelea Paystack.');
      if (placeBtn) placeBtn.textContent = copy('Confirm total', 'Thibitisha jumla') + ' · ' + kes(quote.total);
    }
    function requestQuote() {
      if (quoteStatusEl) quoteStatusEl.textContent = copy('Checking current prices and availability…', 'Inakagua bei na upatikanaji…');
      return api('api/market/quote.php', { items: quoteItems(), fulfilment: selectedFulfilment(), address: (document.getElementById('mktCartAddress') || {}).value || '' })
        .then(function (result) {
          if (!result || !result.ok || !result.data) {
            if (quoteStatusEl) quoteStatusEl.textContent = (SW ? '' : (result && result.error && result.error.message)) || copy('We could not check current prices. Please try again.', 'Hatukuweza kukagua bei za sasa. Tafadhali jaribu tena.');
            throw new Error('quote');
          }
          renderQuote(result.data.quote, result.data.quote_token, false);
          return true;
        }).catch(function (err) {
          if (err && err.message !== 'quote' && quoteStatusEl) quoteStatusEl.textContent = copy('Connection interrupted. Your order has not been placed; check your connection and try again.', 'Muunganisho umekatika. Agizo halijawekwa; kagua muunganisho ujaribu tena.');
          return false;
        });
    }

    function total() {
      var t = 0;
      readCart().forEach(function (line) {
        var it = data[line.id];
        if (it) t += it.price_per_unit * Number(line.qty);
      });
      return Math.round(t * 100) / 100;
    }
    function render() {
      invalidateQuote();
      var lines = readCart();
      rowsEl.innerHTML = '';
      emptyEl.hidden = lines.length > 0;
      checkoutEl.hidden = lines.length === 0;
      if (!lines.length) { successEl.hidden = true; return; }
      lines.forEach(function (line) {
        var it = data[line.id];
        var row = document.createElement('div');
        row.className = 'mkt-cart-row';
        if (!it) { row.textContent = 'Loading…'; rowsEl.appendChild(row); return; }
        var img = it.image ? '<img src="' + it.image.replace(/"/g, '&quot;') + '" alt="" width="64" height="64" loading="lazy">'
          : '<span class="mkt-cart-row__ph" aria-hidden="true"></span>';
        row.innerHTML =
          img +
          '<div class="mkt-cart-row__body">' +
            '<a class="mkt-cart-row__name" href="produce_details.php?id=' + it.id + '">' + it.produce_name.replace(/</g, '&lt;') + '</a>' +
            '<div class="mkt-cart-row__meta">' + kes(it.price_per_unit) + ' / ' + it.unit.replace(/</g, '&lt;') + ' · ' + it.location.replace(/</g, '&lt;') + '</div>' +
            '<div class="mkt-cart-row__qty">' +
              '<button type="button" class="mkt-mini-btn" data-dec aria-label="Less">−</button>' +
              '<input class="mkt-cart-row__qtyin tnum" type="number" min="0.01" step="0.01" value="' + Number(line.qty) + '" inputmode="decimal" aria-label="Quantity">' +
              '<button type="button" class="mkt-mini-btn" data-inc aria-label="More">+</button>' +
              '<button type="button" class="mkt-mini-btn" data-del aria-label="Remove">Remove</button>' +
            '</div>' +
          '</div>';
        var qtyIn = row.querySelector('.mkt-cart-row__qtyin');
        row.querySelector('[data-inc]').addEventListener('click', function () { setQty(line.id, (Number(qtyIn.value) || 0) + 1); render(); });
        row.querySelector('[data-dec]').addEventListener('click', function () { setQty(line.id, (Number(qtyIn.value) || 0) - 1); render(); });
        row.querySelector('[data-del]').addEventListener('click', function () { removeFromCart(line.id); render(); });
        qtyIn.addEventListener('change', function () { setQty(line.id, Number(qtyIn.value)); render(); });
        rowsEl.appendChild(row);
      });
      totalEl.textContent = kes(total());
    }

    function load() {
      var lines = readCart();
      if (!lines.length) { render(); return; }
      var ids = lines.map(function (x) { return Number(x.id); }).join(',');
      fetch('api/market/items.php?ids=' + ids, { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (j && j.ok && j.data && Array.isArray(j.data.items)) {
            j.data.items.forEach(function (it) { data[it.id] = it; });
          }
          render();
        })
        .catch(render);
    }

    for (var i = 0; i < fulfilRadios.length; i++) {
      fulfilRadios[i].addEventListener('change', function () {
        var val = app.querySelector('input[name="fulfilment"]:checked').value;
        addressWrap.hidden = val !== 'delivery';
        invalidateQuote();
      });
    }
    var deliveryAddressInput = document.getElementById('mktCartAddress');
    if (deliveryAddressInput) deliveryAddressInput.addEventListener('input', invalidateQuote);

    if (placeBtn) {
      placeBtn.addEventListener('click', function () {
        var lines = readCart();
        if (!lines.length) return;
        if (app.getAttribute('data-user') !== '1') { signinEl.hidden = false; return; }
        var fulfil = selectedFulfilment();
        var address = (document.getElementById('mktCartAddress') || {}).value || '';
        var note = (document.getElementById('mktCartNote') || {}).value || '';
        if (app.getAttribute('data-payments-enabled') !== '1') {
          if (quoteStatusEl) quoteStatusEl.textContent = copy('Paystack checkout is temporarily unavailable. No order was placed.', 'Malipo ya Paystack hayapatikani kwa sasa. Hakuna agizo lililowekwa.');
          return;
        }
        var receiptEmail = (document.getElementById('mktCartPaymentEmail') || {}).value || '';
        var atPos = receiptEmail.indexOf('@');
        var dotPos = receiptEmail.lastIndexOf('.');
        if (atPos < 1 || dotPos <= atPos + 1 || dotPos >= receiptEmail.length - 1 || receiptEmail.indexOf(' ') >= 0) {
          (document.getElementById('mktCartPaymentEmail') || {}).focus();
          return;
        }
        if (fulfil === 'delivery' && address.trim().length < 4) {
          addressWrap.hidden = false;
          (document.getElementById('mktCartAddress') || {}).focus();
          if (quoteStatusEl) quoteStatusEl.textContent = copy('Add a delivery address before reviewing the total.', 'Weka anwani ya kuletewa kabla ya kukagua jumla.');
          return;
        }
        if (!quoteToken) {
          placeBtn.disabled = true; placeBtn.textContent = copy('Checking prices…', 'Inakagua bei…');
          requestQuote().then(function () { placeBtn.disabled = false; });
          return;
        }
        quoteConfirmed = true; // this click follows the displayed line-by-line total
        placeBtn.disabled = true; placeBtn.textContent = copy('Preparing secure checkout…', 'Inaandaa malipo salama…');
        api('api/market/checkout.php', {
          items: quoteItems(), quote_token: quoteToken, fulfilment: fulfil, address: address,
          note: note, payment_method: 'paystack', email: receiptEmail.trim()
        }).then(function (j) {
          if (j && !j.ok && j.error && j.error.code === 'quote_changed' && j.error.quote) {
            renderQuote(j.error.quote, j.error.quote_token, true);
            return;
          }
          if (!j || !j.ok || !j.data || !Array.isArray(j.data.orders) || !j.data.orders.length) {
            if (quoteStatusEl) quoteStatusEl.textContent = (SW ? '' : (j && j.error && j.error.message)) || copy('We could not place this order. Check My Orders before trying again.', 'Hatukuweza kuweka agizo. Kagua Maagizo Yangu kabla ya kujaribu tena.');
            if (quoteStatusEl) {
              var link = document.createElement('a');
              link.href = 'marketplace_orders.php';
              link.textContent = copy(' Check My Orders', ' Kagua Maagizo Yangu');
              link.style.cssText = 'color:inherit;text-decoration:underline;margin-left:6px;cursor:pointer;';
              quoteStatusEl.appendChild(link);
            }
            return;
          }
          writeCart([]); // the server has deduplicated and created these orders for this quote
          var batchId = '';
          if (window.crypto && window.crypto.getRandomValues) {
            var bytes = new Uint8Array(16); window.crypto.getRandomValues(bytes);
            batchId = Array.prototype.map.call(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
          } else {
            batchId = (Date.now().toString(16) + Math.random().toString(16).slice(2)).padEnd(32, '0').slice(0, 32);
          }
          var paymentQueue = [];
          var starts = Promise.resolve();
          j.data.orders.forEach(function (order) {
            starts = starts.then(function () {
              return api('api/market/paystack_start.php', { order_id: Number(order.id), email: receiptEmail.trim(), batch_id: batchId })
                .then(function (result) {
                  if (!result || !result.ok || !result.data || !result.data.checkout) {
                    throw new Error((result && result.error && result.error.message) || copy('Could not start a seller payment.', 'Hatukuweza kuanzisha malipo kwa muuzaji.'));
                  }
                  paymentQueue.push(result.data.checkout);
                });
            });
          });
          return starts.then(function () {
            if (paymentQueue.length) { window.location.assign(paymentQueue[0].authorization_url); return; }
            if (quoteStatusEl) quoteStatusEl.textContent = copy('Orders were saved. Check My Orders for their payment status before retrying.', 'Maagizo yamehifadhiwa. Kagua hali ya malipo katika Maagizo Yangu kabla ya kujaribu tena.');
          }).catch(function () {
            if (paymentQueue.length) {
              if (quoteStatusEl) quoteStatusEl.textContent = copy('Some payment steps need attention. Continue with the available checkout, then review every order in My Orders.', 'Baadhi ya hatua za malipo zinahitaji uangalizi. Endelea na malipo yaliyopo, kisha kagua maagizo yote katika Maagizo Yangu.');
              window.location.assign(paymentQueue[0].authorization_url);
            } else if (quoteStatusEl) {
              quoteStatusEl.textContent = copy('Your orders are saved, but checkout could not be started. Review My Orders before trying again.', 'Maagizo yako yamehifadhiwa, lakini malipo hayakuanzishwa. Kagua Maagizo Yangu kabla ya kujaribu tena.');
            }
          });
        }).catch(function () {
          if (quoteStatusEl) quoteStatusEl.textContent = copy('Connection interrupted. Check My Orders before retrying so you do not create a duplicate order.', 'Muunganisho umekatika. Kagua Maagizo Yangu kabla ya kujaribu tena ili kuepuka agizo linalojirudia.');
          if (quoteStatusEl) {
            var link = document.createElement('a');
            link.href = 'marketplace_orders.php';
            link.textContent = copy(' Check My Orders', ' Kagua Maagizo Yangu');
            link.style.cssText = 'color:inherit;text-decoration:underline;margin-left:6px;cursor:pointer;';
            quoteStatusEl.appendChild(link);
          }
        }).then(function () {
          placeBtn.disabled = false;
          if (quoteToken && quoteEl && !quoteEl.hidden) placeBtn.textContent = copy('Confirm total', 'Thibitisha jumla') + ' · ' + (document.getElementById('mktCartQuoteTotal').textContent || '');
        });
      });
    }
    load();
  }

  /* ---------- add-to-cart wiring (product detail) ---------- */
  function initAddButtons() {
    var btns = document.querySelectorAll('[data-cart-add]');
    for (var i = 0; i < btns.length; i++) {
      (function (btn) {
        btn.addEventListener('click', function () {
          var qtyEl = document.getElementById(btn.getAttribute('data-cart-qty') || '');
          var qty = qtyEl ? Number(qtyEl.value) : 1;
          addToCart(btn.getAttribute('data-cart-add'), qty > 0 ? qty : 1);
          if (btn.getAttribute('data-cart-buy') === '1') { window.location.href = 'cart.php'; return; }
          var old = btn.textContent;
          btn.textContent = 'Added to Cart';
          setTimeout(function () { btn.textContent = old; }, 1400);
        });
      })(btns[i]);
    }
    var buyBtns = document.querySelectorAll('[data-cart-buy]');
    for (var j = 0; j < buyBtns.length; j++) {
      (function (btn) {
        if (btn.hasAttribute('data-cart-add')) return; // handled above
        btn.addEventListener('click', function () { window.location.href = 'cart.php'; });
      })(buyBtns[j]);
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    updateBadges();
    initCartPage();
    initAddButtons();
    // 2026-12-14: back routing lives in market-store.js only — a second
    // binding here made one tap skip two pages (user: back misroutes).
  });
  window.vayumaStoreCart = { add: addToCart, read: readCart, badge: updateBadges };
})();
