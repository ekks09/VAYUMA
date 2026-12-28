<?php
/**
 * VAYUMA Agri Store — My Cart + checkout (2026-12-13 online-store build).
 * Kilimall/Jumia-style cart page: item rows with quantity steppers, KES
 * totals (DECIMAL), pickup/delivery choice, and one-tap checkout that creates
 * real mp_orders rows (VM-XXXXXX codes) through the T36 order engine.
 * Cart lives in localStorage; the server always re-prices at checkout.
 */
declare(strict_types=1);
session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/payment_gate.php';
require_once __DIR__ . '/lib/market_store.php';
$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$paystackMarketplaceEnabled = vayuma_payment_processing_enabled();
$sw = function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw();
// Reflect the operator-configured platform fee (e.g. 2.99%) instead of a
// hard-coded percentage; falls back to a generic phrase when unset/invalid.
$feePercent = vayuma_marketplace_fee_bps();
$feeLabel = $feePercent === null ? null : vayuma_marketplace_fee_label();
$sellerSettlementNotice = $sw
    ? 'Malipo ya mteja yakithibitishwa, Paystack hutumia akaunti ndogo iliyothibitishwa ya muuzaji kwa mgawanyo uliosanidiwa. Hii haimaanishi kuwa fedha tayari zimeingia benki ya muuzaji; muda wa malipo hutegemea Paystack. Ada ya jukwaa ya VAYUMA' . ($feeLabel !== null ? ' ya ' . $feeLabel : '') . ' inatumika. Mikokoteni yenye wauzaji wengi hutumia malipo tofauti mfululizo.'
    : 'After customer payment is verified, Paystack uses the verified seller subaccount for the configured split. This does not mean funds have reached the seller’s bank; settlement timing depends on Paystack. VAYUMA’s' . ($feeLabel !== null ? ' ' . $feeLabel : '') . ' platform fee applies. Multi-seller carts use separate sequential checkouts.';
$pageTitle = 'My Cart · VAYUMA Agri Store';
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(function_exists('vayuma_html_lang') ? vayuma_html_lang() : 'en', ENT_QUOTES, 'UTF-8') ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="<?= htmlspecialchars($_SESSION['vayuma_csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
<title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
<?php require __DIR__ . '/includes/pwa.php'; ?>
<link rel="stylesheet" href="assets/css/storefront.css?v=20261228-market-premium-4">
</head>
<body>
<main class="va-page-main vayuma-store" id="va-main-content">
  <div class="va-container">
    <header class="mkt-store-head">
      <a class="mkt-store-head__back" href="market_connect.php" aria-label="Back to marketplace">
        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>
      </a>
      <h1 class="mkt-cart-title">My Cart</h1>
      <a class="mkt-store-head__sell" href="market_connect.php">+ Sell</a>
      <div class="mkt-store-head__lang"><?php vayuma_language_selector(true); ?></div>
    </header>

    <div id="mktCartApp" data-user="<?= $currentUserId > 0 ? '1' : '0' ?>" data-payments-enabled="<?= $paystackMarketplaceEnabled ? '1' : '0' ?>">
      <!-- rows rendered by store-cart.js -->
      <div class="mkt-cart-rows" id="mktCartRows"></div>

      <div class="mkt-empty-card" id="mktCartEmpty" hidden>
        <div class="va-empty--title">Your cart is empty</div>
        <div class="va-empty--desc">Browse fresh produce from Kenyan farmers and add what you need.</div>
        <a href="market_connect.php" class="va-btn va-btn--primary va-btn--sm">Browse the Store</a>
      </div>

      <!-- checkout form (≤6 fields, marketplace spec) -->
      <section class="mkt-cart-checkout" id="mktCartCheckout" hidden aria-label="Checkout">
        <h2 class="mkt-cart-h2">Checkout</h2>
        <div class="mkt-cart-total-row"><span>Current estimate (KES)</span><strong class="tnum" id="mktCartTotal">0</strong></div>
        <section class="mkt-cart-quote" id="mktCartQuote" hidden aria-live="polite" aria-labelledby="mktCartQuoteTitle">
          <h3 id="mktCartQuoteTitle">Confirmed price breakdown</h3>
          <div id="mktCartQuoteLines"></div>
          <div class="mkt-cart-quote__row"><span>Products</span><strong id="mktCartQuoteSubtotal"></strong></div>
          <div class="mkt-cart-quote__row"><span>Delivery</span><strong id="mktCartQuoteDelivery"></strong></div>
          <p id="mktCartQuoteDeliveryNote"></p>
          <div class="mkt-cart-quote__row"><span>Fees</span><strong id="mktCartQuoteFees"></strong></div>
          <div class="mkt-cart-quote__row"><span>Discount</span><strong id="mktCartQuoteDiscount"></strong></div>
          <div class="mkt-cart-quote__row mkt-cart-quote__total"><span>Total payable</span><strong id="mktCartQuoteTotal"></strong></div>
          <p id="mktCartQuoteStatus" role="status"></p>
        </section>
        <fieldset class="mkt-cart-fset">
          <legend>How will you get it?</legend>
          <label class="mkt-cart-radio"><input type="radio" name="fulfilment" value="pickup" checked> Pickup from the farmer</label>
          <label class="mkt-cart-radio"><input type="radio" name="fulfilment" value="delivery"> Delivery (arranged with the seller)</label>
        </fieldset>
        <label class="mkt-cart-field" id="mktCartAddressWrap" hidden>
          <span>Delivery address</span>
          <input type="text" id="mktCartAddress" maxlength="300" placeholder="Town, landmark or stage">
        </label>
        <label class="mkt-cart-field">
          <span>Note for the seller (optional)</span>
          <input type="text" id="mktCartNote" maxlength="300" placeholder="e.g. I can pick up on Saturday morning">
        </label>
        <?php if ($paystackMarketplaceEnabled): ?>
          <label class="mkt-cart-field" for="mktCartPaymentEmail"><span>Email for Paystack receipts</span><input type="email" id="mktCartPaymentEmail" maxlength="254" autocomplete="email" required></label>
          <?php $checkoutMethods = vayuma_checkout_methods(); ?>
          <?php if ($checkoutMethods): ?>
          <div class="mkt-cart-methods" role="list" aria-label="Payment methods at checkout">
            <?php foreach ($checkoutMethods as $methodLabel): ?><span class="mkt-cart-methods__chip" role="listitem"><?= h($methodLabel) ?></span><?php endforeach; ?>
          </div>
          <?php endif; ?>
          <p class="mkt-cart-pay"><?= h($sw ? 'Lipa kupitia Paystack kwa njia zilizowezeshwa kwa akaunti hii ya VAYUMA. Makubaliano ya uwasilishaji yanafanywa na muuzaji na hayajajumuishwa kwenye jumla hii. ' : 'Pay through Paystack’s secure hosted checkout using methods enabled for this VAYUMA account. Delivery is arranged with the seller and is not included in this total. ') ?><?= h($sellerSettlementNotice) ?> <?= h($sw ? 'Maagizo yaliyolipiwa yakikataliwa au kughairiwa huingia kwenye mchakato wa kurejesha fedha wa Paystack.' : 'Declined or cancelled paid orders enter Paystack refund processing.') ?></p>
        <?php else: ?>
          <p class="mkt-cart-pay">All marketplace orders use Paystack checkout with payment methods confirmed for this merchant account. Checkout is temporarily unavailable until the account configuration is verified.</p>
        <?php endif; ?>
        <button type="button" class="mkt-card-order" id="mktCartPlace" <?= $paystackMarketplaceEnabled ? '' : 'disabled' ?>><?= $paystackMarketplaceEnabled ? 'Review price & continue' : 'Paystack checkout unavailable' ?></button>
        <p class="mkt-cart-signin" id="mktCartSignin" hidden><a href="login.php?next=cart.php">Sign in</a> to place your order.</p>
      </section>

      <!-- success panel -->
      <section class="mkt-cart-success" id="mktCartSuccess" hidden aria-live="polite">
        <h2 class="mkt-cart-h2">Order placed successfully!</h2>
        <div id="mktCartCodes"></div>
        <p class="mkt-cart-pay">Your order has been initiated securely through Paystack. An official payment receipt and transaction confirmation have been generated. Track your orders and view digital receipts under My Orders.</p>
        <div class="mkt-product-card__subactions">
          <a class="mkt-card-order" href="marketplace_orders.php">View My Orders & Receipts</a>
          <a class="mkt-mini-btn" href="market_connect.php">Continue Shopping</a>
        </div>
      </section>
    </div>
  </div>
</main>
<script src="assets/js/store-cart.js?v=4" defer></script>
<script src="assets/js/market-premium.js?v=1" defer></script>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
</body>
</html>
