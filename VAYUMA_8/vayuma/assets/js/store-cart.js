/* VAYUMA Agri Store — cart + checkout client (2026-12-13 online-store build).
   Cart storage is localStorage ('vayuma_store_cart_v1'); the server re-prices
   every line at checkout (api/market/checkout.php -> vayuma_mo_create). */
(function () {
  'use strict';
  var KEY = 'vayuma_store_cart_v1';
  var SW = String(document.documentElement.lang || '').toLowerCase().indexOf('sw') === 0;
  function copy(en, sw) { return SW ? sw : en; }
  function esc(value) {
    return String(value == null ? '' : value).replace(/&/g, '&amp;').replace(/</g, '&lt;')
      .replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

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
    var n = readCart().reduce(function (sum, line) { return sum + (Number(line.qty) || 0); }, 0);
    var label = n > 99 ? '99+' : String(Math.ceil(n));
    var badges = document.querySelectorAll('.mkt-cart-badge');
    for (var i = 0; i < badges.length; i++) {
      badges[i].textContent = label;
      badges[i].hidden = n < 1;
    }
    syncProductActions();
  }

  function productQty(id) {
    var line = readCart().filter(function (x) { return Number(x.id) === Number(id); })[0];
    return line ? Number(line.qty) || 0 : 0;
  }

  function syncProductActions() {
    var controls = document.querySelectorAll('[data-market-add], [data-market-stepper]');
    for (var i = 0; i < controls.length; i++) {
      var button = controls[i];
      var id = Number(button.getAttribute('data-market-add') || button.getAttribute('data-market-stepper'));
      var qty = productQty(id);
      var name = button.getAttribute('data-market-name') || copy('Product', 'Bidhaa');
      if (qty <= 0) {
        if (button.hasAttribute('data-market-stepper')) {
          var addButton = document.createElement('button');
          addButton.type = 'button'; addButton.className = 'mkt-card-order mkt-card-add';
          addButton.setAttribute('data-market-add', String(id)); addButton.setAttribute('data-market-name', name);
          addButton.setAttribute('aria-label', copy('Add to Cart: ', 'Ongeza kwenye kapu: ') + name);
          addButton.textContent = copy('Add to Cart', 'Ongeza kwenye kapu');
          button.replaceWith(addButton);
        }
        continue;
      }
      if (button.hasAttribute('data-market-stepper')) {
        var valueNode = button.querySelector('.mkt-card-stepper__value');
        if (valueNode) valueNode.textContent = String(qty);
        continue;
      }
      var stepper = document.createElement('div');
      stepper.className = 'mkt-card-stepper';
      stepper.setAttribute('data-market-stepper', String(id));
      stepper.setAttribute('data-market-name', name);
      stepper.setAttribute('role', 'group');
      stepper.setAttribute('aria-label', copy('Cart quantity', 'Idadi kwenye kapu'));
      var minus = document.createElement('button');
      minus.type = 'button'; minus.className = 'mkt-card-stepper__button';
      minus.setAttribute('data-market-dec', String(id)); minus.setAttribute('aria-label', copy('Remove one', 'Punguza moja'));
      minus.textContent = '−';
      var value = document.createElement('span');
      value.className = 'mkt-card-stepper__value tnum'; value.textContent = String(qty);
      var plus = document.createElement('button');
      plus.type = 'button'; plus.className = 'mkt-card-stepper__button';
      plus.setAttribute('data-market-inc', String(id)); plus.setAttribute('aria-label', copy('Add one', 'Ongeza moja'));
      plus.textContent = '+';
      stepper.appendChild(minus); stepper.appendChild(value); stepper.appendChild(plus);
      button.replaceWith(stepper);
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
        var img = it.image ? '<img src="' + esc(it.image) + '" alt="" width="64" height="64" loading="lazy">'
          : '<span class="mkt-cart-row__ph" aria-hidden="true"></span>';
        row.innerHTML =
          img +
          '<div class="mkt-cart-row__body">' +
            '<a class="mkt-cart-row__name" href="produce_details.php?id=' + Number(it.id) + '">' + esc(it.produce_name) + '</a>' +
            '<div class="mkt-cart-row__meta">' + kes(it.price_per_unit) + ' / ' + esc(it.unit) + ' · ' + esc(it.location) + '</div>' +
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
          btn.textContent = copy('Added to Cart', 'Imewekwa Kendeni');
          btn.classList.add('is-added');
          setTimeout(function () { btn.textContent = old; btn.classList.remove('is-added'); }, 1400);
          // 2026-12-26 premium UX: one-line toast confirms the cart count moved.
          if (window.vayumaToast) {
            window.vayumaToast(copy('Added to cart', 'Imewekwa kendeni') + ' · ' + readCart().length + copy(' item(s)', ' kipengele'), {});
          }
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

  /* Storefront cart drawer is a preview; cart.php remains the secure quote
     and checkout surface. Prices here are estimates only. */
  function initCartDrawer() {
    var drawer = document.getElementById('mktCartDrawer');
    var trigger = document.querySelector('[data-market-cart-drawer]');
    var itemsEl = document.getElementById('mktCartDrawerItems');
    var emptyEl = document.getElementById('mktCartDrawerEmpty');
    var footEl = document.getElementById('mktCartDrawerFoot');
    var subtotalEl = document.getElementById('mktCartDrawerSubtotal');
    if (!drawer || !trigger || !itemsEl) return;
    var panel = drawer.querySelector('.mkt-cart-drawer__panel');
    var previousFocus = null;
    var itemData = {};
    var renderVersion = 0;

    function close() {
      drawer.hidden = true; drawer.setAttribute('aria-hidden', 'true');
      document.body.style.overflow = '';
      if (previousFocus) previousFocus.focus();
    }
    function lineElement(line, item) {
      var row = document.createElement('article'); row.className = 'mkt-cart-drawer__line';
      if (item.image) {
        var image = document.createElement('img'); image.src = item.image; image.alt = ''; image.loading = 'lazy';
        image.addEventListener('error', function () { var fallback = document.createElement('span'); fallback.className = 'mkt-cart-drawer__image'; image.replaceWith(fallback); }, { once: true });
        row.appendChild(image);
      } else {
        var placeholder = document.createElement('span'); placeholder.className = 'mkt-cart-drawer__image'; row.appendChild(placeholder);
      }
      var body = document.createElement('div'); body.className = 'mkt-cart-drawer__line-body';
      var name = document.createElement('a'); name.href = 'produce_details.php?id=' + Number(item.id); name.textContent = item.produce_name || copy('Produce', 'Mazao');
      var meta = document.createElement('div'); meta.className = 'mkt-cart-drawer__meta';
      meta.textContent = kes(item.price_per_unit) + ' / ' + (item.unit || '') + (item.location ? ' · ' + item.location : '');
      var actions = document.createElement('div'); actions.className = 'mkt-cart-drawer__actions';
      var minus = document.createElement('button'); minus.type = 'button'; minus.textContent = '−'; minus.setAttribute('aria-label', copy('Decrease quantity', 'Punguza kiasi')); minus.setAttribute('data-drawer-dec', String(item.id));
      var quantity = document.createElement('span'); quantity.className = 'tnum'; quantity.textContent = String(line.qty);
      var plus = document.createElement('button'); plus.type = 'button'; plus.textContent = '+'; plus.setAttribute('aria-label', copy('Increase quantity', 'Ongeza kiasi')); plus.setAttribute('data-drawer-inc', String(item.id));
      var remove = document.createElement('button'); remove.type = 'button'; remove.className = 'mkt-cart-drawer__remove'; remove.textContent = copy('Remove', 'Ondoa'); remove.setAttribute('data-drawer-remove', String(item.id));
      actions.appendChild(minus); actions.appendChild(quantity); actions.appendChild(plus); actions.appendChild(remove);
      body.appendChild(name); body.appendChild(meta); body.appendChild(actions); row.appendChild(body);
      var amount = document.createElement('strong'); amount.className = 'mkt-cart-drawer__line-total tnum';
      amount.textContent = kes(Number(item.price_per_unit) * Number(line.qty)); row.appendChild(amount);
      return row;
    }
    function render() {
      var version = ++renderVersion;
      var lines = readCart();
      itemsEl.replaceChildren();
      if (!lines.length) {
        emptyEl.hidden = false; footEl.hidden = true; subtotalEl.textContent = kes(0); return Promise.resolve();
      }
      emptyEl.hidden = true; footEl.hidden = false;
      var ids = lines.map(function (line) { return Number(line.id); }).join(',');
      return fetch('api/market/items.php?ids=' + encodeURIComponent(ids), { credentials: 'same-origin' })
        .then(function (response) { return response.json(); })
        .then(function (payload) {
          if (version !== renderVersion || !payload || !payload.ok || !payload.data || !Array.isArray(payload.data.items)) return;
          itemData = {};
          payload.data.items.forEach(function (item) { itemData[Number(item.id)] = item; });
          var subtotal = 0;
          lines.forEach(function (line) {
            var item = itemData[Number(line.id)];
            if (!item) return;
            subtotal += Number(item.price_per_unit) * Number(line.qty);
            itemsEl.appendChild(lineElement(line, item));
          });
          subtotalEl.textContent = kes(subtotal);
        }).catch(function () {
          if (version === renderVersion) itemsEl.textContent = copy('Could not refresh cart items. Open the cart page to retry.', 'Imeshindikana kusasisha kapu. Fungua ukurasa wa kapu ujaribu tena.');
        });
    }
    trigger.addEventListener('click', function (event) {
      event.preventDefault(); previousFocus = trigger;
      drawer.hidden = false; drawer.setAttribute('aria-hidden', 'false');
      document.body.style.overflow = 'hidden'; render().then(function () { var closeButton = drawer.querySelector('.mkt-cart-drawer__close'); if (closeButton) closeButton.focus(); });
    });
    drawer.addEventListener('click', function (event) { if (event.target.closest('[data-market-drawer-close]')) close(); });
    document.addEventListener('keydown', function (event) {
      if (drawer.hidden) return;
      if (event.key === 'Escape') { close(); return; }
      if (event.key === 'Tab') {
        var focusable = panel.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), [tabindex="0"]');
        if (!focusable.length) return;
        var first = focusable[0]; var last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
      }
    });
    drawer.addEventListener('click', function (event) {
      var inc = event.target.closest('[data-drawer-inc]');
      var dec = event.target.closest('[data-drawer-dec]');
      var remove = event.target.closest('[data-drawer-remove]');
      var control = inc || dec || remove;
      if (!control) return;
      var id = Number(control.getAttribute(inc ? 'data-drawer-inc' : dec ? 'data-drawer-dec' : 'data-drawer-remove'));
      var current = productQty(id);
      setQty(id, remove ? 0 : current + (inc ? 1 : -1));
      render();
    });
    window.addEventListener('storage', function (event) { if (event.key === KEY && !drawer.hidden) render(); });
  }

  document.addEventListener('DOMContentLoaded', function () {
    updateBadges();
    initCartPage();
    initAddButtons();
    initCartDrawer();
    document.addEventListener('click', function (event) {
      var add = event.target.closest && event.target.closest('[data-market-add]');
      var inc = event.target.closest && event.target.closest('[data-market-inc]');
      var dec = event.target.closest && event.target.closest('[data-market-dec]');
      if (add) {
        var id = Number(add.getAttribute('data-market-add'));
        var name = add.getAttribute('data-market-name') || copy('Product', 'Bidhaa');
        addToCart(id, 1);
        if (window.vayumaToast) window.vayumaToast(copy('Added ', 'Imeongezwa ') + name + copy(' to cart', ' kwenye kapu'), {});
      } else if (inc || dec) {
        var control = inc || dec;
        var productId = Number(control.getAttribute(inc ? 'data-market-inc' : 'data-market-dec'));
        setQty(productId, productQty(productId) + (inc ? 1 : -1));
      }
    });
    window.addEventListener('storage', function (event) { if (event.key === KEY) updateBadges(); });
    if (typeof MutationObserver === 'function') {
      var feed = document.getElementById('mktFeed');
      if (feed) new MutationObserver(syncProductActions).observe(feed, { childList: true });
    }
    // 2026-12-14: back routing lives in market-store.js only — a second
    // binding here made one tap skip two pages (user: back misroutes).
  });
  window.vayumaStoreCart = { add: addToCart, read: readCart, badge: updateBadges };
})();
