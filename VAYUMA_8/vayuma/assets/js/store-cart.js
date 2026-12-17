/* VAYUMA Agri Store — cart + checkout client (2026-12-13 online-store build).
   Cart storage is localStorage ('vayuma_store_cart_v1'); the server re-prices
   every line at checkout (api/market/checkout.php -> vayuma_mo_create). */
(function () {
  'use strict';
  var KEY = 'vayuma_store_cart_v1';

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
    var addressWrap = document.getElementById('mktCartAddressWrap');
    var fulfilRadios = app.querySelectorAll('input[name="fulfilment"]');
    var data = {}; // id -> item

    function total() {
      var t = 0;
      readCart().forEach(function (line) {
        var it = data[line.id];
        if (it) t += it.price_per_unit * Number(line.qty);
      });
      return Math.round(t * 100) / 100;
    }
    function render() {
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
      });
    }

    if (placeBtn) {
      placeBtn.addEventListener('click', function () {
        var lines = readCart();
        if (!lines.length) return;
        if (app.getAttribute('data-user') !== '1') { signinEl.hidden = false; return; }
        var fulfil = app.querySelector('input[name="fulfilment"]:checked').value;
        var address = (document.getElementById('mktCartAddress') || {}).value || '';
        var note = (document.getElementById('mktCartNote') || {}).value || '';
        var paystackEnabled = app.getAttribute('data-payments-enabled') === '1';
        if (!paystackEnabled) { alert('Paystack checkout is temporarily unavailable. No order was placed.'); return; }
        var receiptEmail = (document.getElementById('mktCartPaymentEmail') || {}).value || '';
        var atPos = receiptEmail.indexOf('@');
        var dotPos = receiptEmail.lastIndexOf('.');
        if (paystackEnabled && (atPos < 1 || dotPos <= atPos + 1 || dotPos >= receiptEmail.length - 1 || receiptEmail.indexOf(' ') >= 0)) {
          (document.getElementById('mktCartPaymentEmail') || {}).focus();
          return;
        }
        if (fulfil === 'delivery' && address.trim().length < 4) {
          addressWrap.hidden = false;
          (document.getElementById('mktCartAddress') || {}).focus();
          return;
        }
        placeBtn.disabled = true;
        placeBtn.textContent = 'Placing order…';
        api('api/market/checkout.php', {
          items: lines.map(function (x) { return { listing_id: Number(x.id), quantity: Number(x.qty) }; }),
          fulfilment: fulfil, address: address, note: note, payment_method: 'paystack', email: receiptEmail.trim()
        }).then(function (j) {
          if (j && j.ok && j.data && Array.isArray(j.data.orders) && j.data.orders.length) {
            if (paystackEnabled) {
              writeCart([]); // Orders now exist; avoid duplicate placement while hosted checkout runs.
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
                        throw new Error((result && result.error && result.error.message) || 'Could not start a seller payment.');
                      }
                      paymentQueue.push(result.data.checkout);
                    });
                });
              });
              starts.then(function () {
                if (paymentQueue.length) { window.location.assign(paymentQueue[0].authorization_url); return; }
                alert('Orders were created but no payment checkout started. Review them under My Orders before retrying.');
              }).catch(function (err) {
                if (paymentQueue.length) {
                  alert('Some seller payment checkouts could not be prepared. Complete the available checkout, then review all orders.');
                  window.location.assign(paymentQueue[0].authorization_url);
                } else {
                  alert(err.message || 'Could not start checkout. Review your orders before retrying.');
                }
              });
              return;
            }
            var codes = document.getElementById('mktCartCodes');
            codes.innerHTML = j.data.orders.map(function (o) {
              return '<div class="mkt-cart-codero"><strong class="tnum">' + o.order_code + '</strong><span>' + kes(o.total_amount) + '</span></div>';
            }).join('');
            rowsEl.innerHTML = '';
            checkoutEl.hidden = true;
            emptyEl.hidden = true;
            successEl.hidden = false;
            writeCart([]); // ordered lines are gone; failed lines could be kept, but the codes page is the simple truth
            window.scrollTo(0, 0);
          } else {
            alert((j && j.error && j.error.message) || 'Could not place the order. Please try again.');
          }
        }).catch(function () { alert('Could not place the order. Check your connection.'); })
          .then(function () {
            placeBtn.disabled = false;
            placeBtn.textContent = 'Place Order';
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
