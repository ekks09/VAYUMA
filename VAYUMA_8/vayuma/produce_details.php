<?php
/**
 * VAYUMA — Produce Details (clean design).
 */
session_start();
require_once __DIR__ . '/includes/language.php';
$simpleShellOnly = true;
$showSidebarMenu = true;
$showNav = false;
$hideDashboardTopbar = true;
$hideWorkspaceBack = true;
require_once __DIR__ . '/includes/ui_simple.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/payment_gate.php';
require_once __DIR__ . '/lib/ratings.php';

$paystackMarketplaceEnabled = vayuma_payment_processing_enabled();
$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$currentRole = strtolower(trim($_SESSION['role'] ?? ''));
$canPlaceOrder = in_array($currentRole, ['buyer', 'farmer', 'consumer', 'cooperative', 'manufacturer', 'retailer', 'agribusiness', 'input_supplier'], true);
$orderError = (string)($_SESSION['order_error'] ?? '');
unset($_SESSION['order_error']);
$dashboardLink = ($currentRole === 'farmer') ? 'farmer_dashboard.php' : (($currentRole === 'buyer') ? 'buyer_dashboard.php' : 'dashboard.php');

if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    die('Invalid produce listing.');
}
$produce_id = (int) $_GET['id'];

$stmt = $conn->prepare("
    SELECT p.*, u.full_name AS farmer_name, sp.verification_status AS farmer_verification
    FROM produce_listings p
    LEFT JOIN users u ON p.farmer_id = u.id
    LEFT JOIN stakeholder_profiles sp ON sp.user_id = p.farmer_id
    WHERE p.id = ?
    LIMIT 1");
$stmt->bind_param("i", $produce_id);
$stmt->execute();
$result = $stmt->get_result();
if ($result->num_rows === 0) {
    die('Produce listing not found.');
}
$produce = $result->fetch_assoc();
$stmt->close();
$produceDescription = (string)($produce['description'] ?? '');
$produceCanDeliver = preg_match('/^\[Delivery: can deliver\]\s*/i', $produceDescription) === 1;
if ($produceCanDeliver) $produceDescription = preg_replace('/^\[Delivery: can deliver\]\s*/i', '', $produceDescription) ?? $produceDescription;

/** KES display: tabular, no forced decimals (storefront spec §4.1). */
function vayuma_pd_kes($value): string {
    $f = (float)$value;
    return 'KES ' . number_format($f, $f === floor($f) ? 0 : 2);
}

/* Message Seller (storefront spec §4.1): role-contextual inquiry to the
   listing owner through the community inquiry store (inbox threading
   §5.3). CSRF + profile-setup gate mirror farmer_community.php. */
$msgSellerNotice = (string)($_SESSION['msg_seller_notice'] ?? '');
unset($_SESSION['msg_seller_notice']);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string)($_POST['listing_action'] ?? '') === 'message_seller') {
    require_once __DIR__ . '/lib/value_chain_community.php';
    $sellerId = (int)($produce['farmer_id'] ?? 0);
    $msgBody = trim((string)($_POST['message'] ?? ''));
    if (!vayuma_csrf_valid() || $currentUserId < 1 || $sellerId < 1 || $sellerId === $currentUserId) {
        $_SESSION['msg_seller_notice'] = 'error';
    } elseif (!vayuma_vc_setup_complete($conn, $currentUserId)) {
        $_SESSION['msg_seller_notice'] = 'gate';
    } else {
        $subject = 'Listing: ' . (string)($produce['produce_name'] ?? 'Produce');
        $_SESSION['msg_seller_notice'] = vayuma_vc_send_inquiry($conn, $currentUserId, $sellerId, 0, $subject, $msgBody) ? 'sent' : 'error';
    }
    header('Location: produce_details.php?id=' . $produce_id . '#message-seller');
    exit;
}

$navLinks = [
    'Dashboard' => $dashboardLink,
    'Marketplace' => 'market_connect.php',
];

/* Marketplace store data (spec §7.4/§7.6): seller shop, listing extras,
 * favourite state — feeds the sticky action bar and the Request-to-Buy modal. */
$mpSellerId = (int)($produce['farmer_id'] ?? 0);
$mpShop = null; $mpMeta = null; $mpSellerPhone = ''; $mpSellerWhatsapp = ''; $mpMinQty = 1.0; $mpIsFav = false;
if ($mpSellerId > 0) {
    $mpSt = $conn->prepare('SELECT shop_name, phone, whatsapp, is_verified FROM mp_seller_profiles WHERE user_id = ? LIMIT 1');
    $mpSt->bind_param('i', $mpSellerId);
    $mpSt->execute();
    $mpShop = $mpSt->get_result()->fetch_assoc();
    $mpSt->close();
    if ($mpShop) {
        $mpSellerPhone = (string)$mpShop['phone'];
        $mpSellerWhatsapp = trim((string)($mpShop['whatsapp'] ?? '')) !== '' ? (string)$mpShop['whatsapp'] : $mpSellerPhone;
    }
    $mmSt = $conn->prepare('SELECT min_order_qty FROM mp_listing_meta WHERE listing_id = ? LIMIT 1');
    $mmSt->bind_param('i', $produce_id);
    $mmSt->execute();
    $mmRow = $mmSt->get_result()->fetch_assoc();
    $mmSt->close();
    if ($mmRow) $mpMinQty = max(0.01, (float)$mmRow['min_order_qty']);
}
if ($currentUserId > 0) {
    $fvSt = $conn->prepare('SELECT id FROM saved_items WHERE user_id = ? AND produce_listing_id = ? LIMIT 1');
    $fvSt->bind_param('ii', $currentUserId, $produce_id);
    $fvSt->execute();
    $mpIsFav = (bool)$fvSt->get_result()->fetch_assoc();
    $fvSt->close();
}
$mpShopName = $mpShop !== null && trim((string)$mpShop['shop_name']) !== '' ? (string)$mpShop['shop_name'] : (string)($produce['farmer_name'] ?? '');
$mpShopVerified = $mpShop !== null && (int)($mpShop['is_verified'] ?? 0) === 1;

?>

<meta name="csrf-token" content="<?= htmlspecialchars($_SESSION['vayuma_csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
<link rel="stylesheet" href="assets/css/storefront.css?v=20261226-store3">
<main class="va-page-main vayuma-store" id="va-main-content">
  <div class="va-container">

    <?php if (empty($hideWorkspaceBack)) { $workspaceBackMenu = false; require __DIR__ . '/includes/workspace_back.php'; } ?>
    <?php if ($orderError !== ''): ?>
      <div class="va-alert va-alert--error" role="alert"><?= h($orderError) ?></div>
    <?php endif; ?>
    <?php if ($currentUserId > 0): ?>
    <div class="va-sidebar-overlay" id="vaSidebarOverlay" onclick="vaCloseSidebar()"></div>
    <aside class="va-sidebar" id="vaSidebar">
      <div class="va-sidebar--logo">
        <a href="<?= htmlspecialchars($platformHomeUrl, ENT_QUOTES, 'UTF-8') ?>" aria-label="VAYUMA TRIX home">
          <img src="assets/images/brand/app-icon-192.png" alt="VAYUMA TRIX">
          <div><strong>VAYUMA TRIX</strong><small>Agritech Innovations Kenya</small></div>
        </a>
      </div>
      <nav class="va-sidebar--nav">
        <?php foreach ($navLinks as $label => $href): ?>
          <?php $isActive = ($activePage === $href); ?>
          <a href="<?= htmlspecialchars($href) ?>" class="va-nav-item<?= $isActive ? ' va-nav-item--active' : '' ?>" <?= $isActive ? 'aria-current="page"' : '' ?>>
            <span class="va-nav-icon"><?= $label === 'Dashboard' ? '<svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-dashboard"/></svg>' : '<svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-marketplace"/></svg>' ?></span>
            <span><?= htmlspecialchars($label) ?></span>
          </a>
        <?php endforeach; ?>
      </nav>
      <div class="va-sidebar--bottom">
        <a href="auth/logout.php" class="va-logout-item"><svg class="va-icon" width="18" height="18" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261218#va-icon-logout"/></svg>Logout</a>
      </div>
    </aside>
    <?php endif; ?>

    <div class="va-main--content">
      <div class="va-section va-mb-4">
        <div class="va-d-flex va-justify-between va-items-center">
          <div>
            <a href="market_connect.php" data-mkt-back class="va-btn va-btn--outline va-btn--sm va-mb-2" style="display:inline-block;"><svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>Back to Market Connect</a>
            <h1 class="va-section--title"><?= h($produce['produce_name']) ?></h1>
          </div>
          <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;justify-content:flex-end;">
            <span class="va-badge va-badge--paid"><?= h($produce['status']) ?></span>
            <span class="mkt-topbar__lang"><?php vayuma_language_selector(true); ?></span>
          </div>
        </div>
      </div>

      <div class="va-card va-card--p va-mb-6">
        <?php if (!empty($produce['image'])): ?>
          <?php
          $pdGallery = [(string)$produce['image']];
          try {
              $gSt = $conn->prepare('SELECT image_url FROM mp_listing_images WHERE listing_id = ? ORDER BY sort_order, id LIMIT 8');
              if ($gSt) {
                  $gSt->bind_param('i', $produce_id);
                  $gSt->execute();
                  $gRes = $gSt->get_result();
                  while ($gRes && ($gRow = $gRes->fetch_assoc())) {
                      if (!empty($gRow['image_url'])) { $pdGallery[] = (string)$gRow['image_url']; }
                  }
                  $gSt->close();
              }
          } catch (Throwable $e) { /* gallery table optional until setup runs */ }
          $pdGallery = array_values(array_unique($pdGallery));
          ?>
          <div class="mkt-gallery" data-gallery>
            <div class="mkt-gallery__stage">
              <img id="mktGalleryMain" src="<?= h($pdGallery[0]) ?>" alt="<?= h($produce['produce_name']) ?>" style="background:#edf4ed;">
              <?php if (count($pdGallery) > 1): ?>
              <span class="mkt-gallery__count" data-gallery-count>1 / <?= count($pdGallery) ?></span>
              <button type="button" class="mkt-gallery__nav mkt-gallery__nav--prev" data-gallery-prev aria-label="Previous photo"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg></button>
              <button type="button" class="mkt-gallery__nav mkt-gallery__nav--next" data-gallery-next aria-label="Next photo"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg></button>
              <?php endif; ?>
            </div>
            <?php if (count($pdGallery) > 1): ?>
            <div class="mkt-gallery__thumbs" role="tablist" aria-label="Listing photos">
              <?php foreach ($pdGallery as $pdI => $pdUrl): ?>
              <button type="button" class="mkt-gallery__thumb<?= $pdI === 0 ? ' is-active' : '' ?>" data-gallery-thumb data-gallery-src="<?= h($pdUrl) ?>" aria-label="Photo <?= $pdI + 1 ?>"><img src="<?= h($pdUrl) ?>" alt="" loading="lazy"></button>
              <?php endforeach; ?>
            </div>
            <?php endif; ?>
          </div>
          <?php if (count($pdGallery) > 1): ?>
          <script>
          (function () {
            var root = document.querySelector('[data-gallery]');
            if (!root) return;
            var main = root.querySelector('#mktGalleryMain');
            var count = root.querySelector('[data-gallery-count]');
            var thumbs = Array.prototype.slice.call(root.querySelectorAll('[data-gallery-thumb]'));
            var idx = 0;
            function show(i) {
              idx = (i + thumbs.length) % thumbs.length;
              var src = thumbs[idx].getAttribute('data-gallery-src');
              if (src) main.src = src;
              thumbs.forEach(function (t, n) { t.classList.toggle('is-active', n === idx); });
              if (count) count.textContent = (idx + 1) + ' / ' + thumbs.length;
            }
            thumbs.forEach(function (t, n) { t.addEventListener('click', function () { show(n); }); });
            var prev = root.querySelector('[data-gallery-prev]');
            var next = root.querySelector('[data-gallery-next]');
            if (prev) prev.addEventListener('click', function () { show(idx - 1); });
            if (next) next.addEventListener('click', function () { show(idx + 1); });
          })();
          </script>
          <?php endif; ?>
        <?php endif; ?>

        <div class="va-d-flex va-justify-between va-items-start va-mb-4">
          <div>
            <h2 class="va-text-2xl va-font-bold va-text-primary"><?= h($produce['produce_name']) ?></h2>
            <?php
              $catBadgeColor = '#087d42';
              $catBadgeLabel = 'Agricultural Produce';
              $catBadgeLink = 'market_connect.php';
              if (!empty($produce['category_id'])) {
                  $catBadgeStmt = $conn->prepare('SELECT name, color_hex, slug FROM produce_categories WHERE id = ? LIMIT 1');
                  $catBadgeId = (int)$produce['category_id'];
                  $catBadgeStmt->bind_param('i', $catBadgeId);
                  $catBadgeStmt->execute();
                  $catBadgeRow = $catBadgeStmt->get_result()->fetch_assoc();
                  $catBadgeStmt->close();
                  if ($catBadgeRow) {
                      $catBadgeColor = $catBadgeRow['color_hex'];
                      $catBadgeLabel = $catBadgeRow['name'];
                      $catBadgeLink = 'category.php?slug=' . urlencode($catBadgeRow['slug']);
                  }
              } elseif (!empty($produce['category'])) {
                  $catBadgeLabel = $produce['category'];
              }
              ?>
              <a href="<?= $catBadgeLink ?>" class="va-badge va-badge--paid va-text-xs" style="background:<?= $catBadgeColor ?>;color:#fff;"><?= h($catBadgeLabel) ?></a>
          </div>
          <span class="va-badge va-badge--paid">Available</span>
        </div>

        <div class="va-d-grid va-gap-4 va-mb-6" style="grid-template-columns:repeat(auto-fit,minmax(200px,1fr));">
          <div>
            <div class="va-text-xs va-text-muted va-font-semibold va-text-uppercase">Quantity Available</div>
            <div class="va-font-semibold va-text-primary"><?= h($produce['quantity']) ?> <?= h($produce['unit']) ?></div>
          </div>
          <div>
            <div class="va-text-xs va-text-muted va-font-semibold va-text-uppercase">Price Per Unit</div>
            <div class="va-font-semibold va-text-primary va-text-lg"><?= h(vayuma_pd_kes($produce['price_per_unit'])) ?></div>
          </div>
          <div>
            <div class="va-text-xs va-text-muted va-font-semibold va-text-uppercase">Location</div>
            <div class="va-font-semibold va-text-sm"><?= h($produce['location'] ?? 'Location not specified') ?></div>
          </div>
          <?php if (($produce['availability'] ?? 'ready') === 'preharvest'): ?>
          <div>
            <div class="va-text-xs va-text-muted va-font-semibold va-text-uppercase">Availability</div>
            <div class="va-font-semibold va-text-sm" style="color:#B45309;">Pre-harvest — book now, pay at harvest</div>
          </div>
          <?php endif; ?>
        </div>

        <!-- 2026-12-13 online-store build: quantity + Add to Cart / Buy Now (Kilimall-style) -->
        <?php if (($produce['status'] ?? '') === 'available' && (int)($produce['farmer_id'] ?? 0) !== $currentUserId): ?>
        <div class="vayuma-store vayuma-store--light">
          <div class="mkt-buyrow">
            <label class="mkt-buyrow__qty" for="pdQty">
              <span>Quantity (<?= h($produce['unit']) ?>)</span>
              <span class="mkt-stepper">
                <button type="button" class="mkt-stepper__btn" data-qty-step="-1" aria-label="Reduce quantity">−</button>
                <input id="pdQty" class="mkt-buyrow__qtyin tnum" type="number" min="0.01" max="<?= h($produce['quantity']) ?>" step="0.01" value="1" inputmode="decimal">
                <button type="button" class="mkt-stepper__btn" data-qty-step="1" data-qty-bigstep="1" aria-label="Increase quantity">+</button>
              </span>
            </label>
            <div class="mkt-buyrow__actions">
              <button type="button" class="mkt-card-order mkt-buyrow__cart" data-cart-add="<?= (int)$produce_id ?>" data-cart-qty="pdQty">Add to Cart</button>
              <button type="button" class="mkt-card-order" data-cart-add="<?= (int)$produce_id ?>" data-cart-qty="pdQty" data-cart-buy="1">Buy Now</button>
            </div>
          </div>
        </div>
        <?php endif; ?>

        <div class="va-divider va-mb-4"></div>

        <div class="va-mb-6">
          <h3 class="va-font-semibold va-text-primary va-mb-2">About This Produce</h3>
          <div class="va-text-secondary va-text-sm" style="line-height:1.7;background:#f8fafc;padding:var(--va-space-4);border-radius:var(--va-radius);border:1px solid var(--va-border);">
            <?php if ($produceCanDeliver): ?><strong><?= h(vayuma_lang_is_sw() ? 'Muuzaji anaweza kupeleka' : 'Seller can deliver') ?></strong><?php endif; ?>
            <?php if ($produceDescription !== ''): ?><?= $produceCanDeliver ? '<br>' : '' ?><?= nl2br(h($produceDescription)) ?><?php elseif (!$produceCanDeliver): ?><?= h(vayuma_lang_is_sw() ? 'Hakuna maelezo ya ziada.' : 'No extra note from the farmer.') ?><?php endif; ?>
          </div>
        </div>

        <div class="va-card va-card--p va-mb-6" style="background:#ecfdf5;border-color:#d1fae5;">
          <h3 class="va-font-semibold va-text-success va-mb-2"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-crops"/></svg> Farmer Information</h3>
          <div class="va-text-sm va-text-secondary va-mb-1">
            <strong>Name:</strong> <?= h($produce['farmer_name'] ?? 'Farmer') ?>
          </div>
          <?php
            $pdTrust = (string)($produce['farmer_verification'] ?? 'unverified');
            $pdTrustLabel = $pdTrust === 'verified' ? 'Verified' : ($pdTrust === 'pending' ? 'Verification pending' : 'Verification not started');
            $trust_status = $pdTrust;
            $trust_label = $pdTrustLabel;
            require __DIR__ . '/includes/trust_badge.php';
          ?>
          <?php
            $farmerId = (int)($produce['farmer_id'] ?? 0);
            if ($farmerId > 0):
              $rating = vayuma_rating_get_average($conn, $farmerId);
          ?>
          <div class="va-d-flex va-justify-between va-items-center va-mt-3" style="gap:10px;">
            <div class="vy-rating">
              <?php for ($s = 1; $s <= 5; $s++): ?>
              <span class="vy-rating__star vy-rating__star<?= $s <= round($rating['avg']) ? '--filled' : '--empty' ?>" aria-hidden="true"></span>
              <?php endfor; ?>
            </div>
            <span class="va-text-sm va-font-semibold"><?= number_format($rating['avg'], 1) ?></span>
            <span class="va-text-xs va-text-muted">(<?= $rating['count'] ?> review<?= $rating['count'] !== 1 ? 's' : '' ?>)</span>
          </div>
          <?php endif; ?>
          <?php if ((int)($produce['farmer_id'] ?? 0) === $currentUserId): ?>
            <p class="va-text-sm va-text-secondary" style="margin:6px 0 0;">This is your listing. Buyer requests appear in your Produce Requests queue with the buyer's contact details.</p>
          <?php else: ?>
            <p class="va-text-sm va-text-secondary" style="margin:6px 0 0;">
              Contact happens through VAYUMA produce requests — farmer phone numbers and emails stay private.
              Orders must use Paystack checkout; unpaid legacy requests are no longer accepted.
            </p>
            <?php if ($canPlaceOrder && (int)($produce['farmer_id'] ?? 0) !== $currentUserId && ($produce['status'] ?? '') === 'available'): ?>
              <button type="button" data-open-order-modal class="va-btn va-btn--success va-btn--sm" style="margin-top:10px;">Continue to Paystack checkout <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
            <?php endif; ?>
          <?php endif; ?>
        </div>

        <?php if ($currentUserId > 0 && $canPlaceOrder && (int)$produce['farmer_id'] !== $currentUserId && $produce['status'] === 'available'): ?>
        <div class="va-card va-card--p va-mb-6" id="request-produce" style="background:#f8fafc;border-color:#e2e8f0;">
          <h3 class="va-font-semibold va-text-primary va-mb-2"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-marketplace"/></svg> Paystack Produce Checkout</h3>
          <p class="va-text-muted va-text-sm va-mb-3">All new produce orders must use Paystack checkout. Cash and unpaid order requests are not available.</p>
          <?php $pdCheckoutMethods = vayuma_checkout_methods(); ?>
          <?php if ($pdCheckoutMethods): ?>
          <div class="mkt-cart-methods" role="list" aria-label="Payment methods at checkout">
            <?php foreach ($pdCheckoutMethods as $pdMethod): ?><span class="mkt-cart-methods__chip" role="listitem"><?= h($pdMethod) ?></span><?php endforeach; ?>
          </div>
          <?php endif; ?>
          <button type="button" data-open-order-modal class="va-btn va-btn--primary va-btn--lg va-w-full" <?= $paystackMarketplaceEnabled ? '' : 'disabled' ?>><?= $paystackMarketplaceEnabled ? 'Continue to Paystack checkout' : 'Paystack checkout temporarily unavailable' ?></button>
        </div>
        <?php elseif ($currentUserId > 0 && (int)$produce['farmer_id'] === $currentUserId): ?>
        <div class="va-card va-card--p va-mb-6" style="background:#fffbeb;border-color:#fde3a7;">
          <h3 class="va-font-semibold va-text-warning va-mb-2">This is Your Listing</h3>
          <p class="va-text-muted va-text-sm">You cannot purchase your own produce listing. Manage it from My Produce.</p>
          <a href="my_produce.php" class="va-btn va-btn--primary va-btn--sm" style="margin-top:10px;"><?= h(t('mkt_manage_listing')) ?></a>
        </div>
        <?php elseif ($currentUserId === 0): ?>
        <div class="va-card va-card--p va-mb-6" style="background:#f8fafc;border-color:#e2e8f0;">
          <h3 class="va-font-semibold va-text-primary va-mb-2">Want to buy this produce?</h3>
          <p class="va-text-muted va-text-sm">Please log in first to send a purchase request to the farmer.</p>
          <a href="login.php" class="va-btn va-btn--primary va-btn--sm">Log In to Request</a>
        </div>
        <?php elseif (!$canPlaceOrder): ?>
        <div class="va-card va-card--p va-mb-6" style="background:#f8fafc;border-color:#e2e8f0;" role="status">
          <h3 class="va-font-semibold va-text-primary va-mb-2">Purchasing is unavailable for this account</h3>
          <p class="va-text-muted va-text-sm">Your current account role cannot submit produce requests.</p>
        </div>
        <?php endif; ?>

        <?php if ($currentUserId > 0 && (int)($produce['farmer_id'] ?? 0) !== $currentUserId): ?>
        <div class="va-card va-card--p va-mb-6" id="message-seller">
          <h3 class="va-font-semibold va-text-primary va-mb-2"><?= h(t('msg_seller_title')) ?></h3>
          <?php if ($msgSellerNotice === 'sent'): ?>
            <p class="va-alert va-alert--success" role="status"><?= h(t('msg_seller_sent')) ?></p>
          <?php elseif ($msgSellerNotice === 'gate'): ?>
            <p class="va-alert" role="status"><?= h(t('msg_seller_gate')) ?></p>
          <?php elseif ($msgSellerNotice === 'error'): ?>
            <p class="va-alert va-alert--error" role="alert"><?= h(vayuma_lang_is_sw() ? 'Ujumbe huo haukutumwa. Tafadhali jaribu tena.' : 'That message could not be sent. Please try again.') ?></p>
          <?php endif; ?>
          <?php
          require_once __DIR__ . '/lib/value_chain_community.php';
          if (vayuma_vc_setup_complete($conn, $currentUserId)):
          ?>
          <form method="post" action="produce_details.php?id=<?= $produce_id ?>">
            <?= vayuma_csrf_field() ?>
            <input type="hidden" name="listing_action" value="message_seller">
            <div class="va-field">
              <label class="va-field-label" for="seller-message"><?= h(t('msg_seller_title')) ?></label>
              <textarea id="seller-message" name="message" rows="3" maxlength="2000" required class="va-input" placeholder="<?= h(t('msg_seller_ph')) ?>"></textarea>
            </div>
            <button type="submit" class="va-btn va-btn--primary va-btn--sm" style="margin-top:10px;"><?= h(t('msg_seller_send')) ?></button>
          </form>
          <?php else: ?>
            <p class="va-text-muted va-text-sm"><?= h(t('msg_seller_gate')) ?></p>
            <a href="profile.php" class="va-btn va-btn--outline va-btn--sm" style="margin-top:10px;"><?= h(t('msg_seller_title')) ?> →</a>
          <?php endif; ?>
        </div>
        <?php endif; ?>

      </div>
    </div>
  </div>
  <?php
  /* 2026-12-13 user order: "make Contacting farmers easier" — one tap.
     Phone numbers stay hidden from logged-out visitors (standing rule). */
  $contactPhone = trim((string)($mpSellerPhone ?? ''));
  $contactWa = trim((string)($mpSellerWhatsapp ?? ''));
  $isOwn = (int)($produce['farmer_id'] ?? 0) === (int)$currentUserId;
  ?>
  <nav class="mkt-contact-bar" aria-label="Contact farmer">
    <?php if ($currentUserId <= 0): ?>
      <a class="mkt-contact-bar__btn mkt-contact-bar__btn--msg" href="login.php">Log in to contact the farmer</a>
    <?php elseif (!$isOwn): ?>
      <?php if ($contactPhone !== ''): ?><a class="mkt-contact-bar__btn mkt-contact-bar__btn--call" href="tel:<?= h($contactPhone) ?>">Call farmer</a><?php endif; ?>
      <?php if ($contactWa !== ''): ?><a class="mkt-contact-bar__btn mkt-contact-bar__btn--wa" href="https://wa.me/<?= h(preg_replace('/\D+/', '', $contactWa)) ?>" target="_blank" rel="noopener">WhatsApp</a><?php endif; ?>
      <a class="mkt-contact-bar__btn mkt-contact-bar__btn--msg" href="#message-seller">Message farmer</a>
    <?php endif; ?>
  </nav>

  <!-- Sticky action bar (spec §7.4/§7.5): contact + Request to Buy, one thumb away.
       2026-12-26 premium UX: the live total now rides in the bar, and a share
       button spreads the listing (Web Share with clipboard fallback). -->
  <div class="mkt-actionbar" role="region" aria-label="<?= h(vayuma_lang_is_sw() ? 'Vitendo vya tangazo' : 'Listing actions') ?>">
    <?php if (($produce['status'] ?? '') === 'available'): ?>
      <span class="mkt-actionbar__price tnum" aria-label="<?= h(vayuma_lang_is_sw() ? 'Bei' : 'Price') ?>"><?= h(vayuma_pd_kes((float)$produce['price_per_unit'])) ?><small>/<?= h($produce['unit']) ?></small></span>
    <?php endif; ?>
    <button class="mkt-fav<?= $mpIsFav ? ' is-active' : '' ?>" data-fav="<?= (int)$produce['id'] ?>" data-fav-on="<?= $mpIsFav ? '1' : '0' ?>" aria-pressed="<?= $mpIsFav ? 'true' : 'false' ?>" aria-label="<?= h(vayuma_lang_is_sw() ? 'Hifadhi' : 'Save') ?>">
      <svg viewBox="0 0 24 24" width="22" height="22" fill="currentColor" aria-hidden="true"><path d="M12 21s-7.5-4.6-10-9.3C.6 8.6 2.2 5 5.6 5c2 0 3.3 1.1 4.4 2.5h.1C11.2 6.1 12.5 5 14.4 5c3.4 0 5 3.6 3.6 6.7C19.5 16.4 12 21 12 21z"/></svg>
    </button>
    <button class="mkt-share" type="button" data-share data-share-title="<?= h($produce['produce_name']) ?>" aria-label="<?= h(vayuma_lang_is_sw() ? 'Shiriki' : 'Share') ?>">
      <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="M8.6 10.5l6.8-3.9M8.6 13.5l6.8 3.9"/></svg>
    </button>
    <?php /* 2026-12-13 PWA inspection: Call/WhatsApp moved to the one-tap
             contact bar below — one home for contact, no duplicate buttons
             stacked over each other on mobile. */ ?>
    <?php if ($currentUserId > 0 && $canPlaceOrder && $mpSellerId !== $currentUserId && ($produce['status'] ?? '') === 'available'): ?>
      <button class="mkt-btn mkt-btn--primary mkt-btn--grow" data-open-order-modal><?= h(vayuma_lang_is_sw() ? 'Ombi la Kununua' : 'Request to Buy') ?></button>
    <?php elseif ($currentUserId === 0): ?>
      <a class="mkt-btn mkt-btn--primary mkt-btn--grow" href="login.php"><?= h(vayuma_lang_is_sw() ? 'Ingia kuwasiliana / kununua' : 'Sign in to contact or buy') ?></a>
    <?php endif; ?>
    <a class="mkt-btn mkt-btn--ghost mkt-btn--sm" href="marketplace_shop.php?id=<?= (int)$mpSellerId ?>"><?= h(vayuma_lang_is_sw() ? 'Duka' : 'Shop') ?></a>
    <?php if ($currentUserId > 0 && $mpSellerId !== $currentUserId): ?>
      <button class="mkt-report" data-report-listing="<?= (int)$produce['id'] ?>"><?= h(vayuma_lang_is_sw() ? 'Ripoti' : 'Report') ?></button>
    <?php endif; ?>
  </div>
</main>

<!-- Request-to-Buy modal (spec §7.5) -->
<div class="mkt-modal" id="mktOrderModal" data-price="<?= h($produce['price_per_unit'] ?? '0') ?>" data-unit="<?= h($produce['unit'] ?? '') ?>" data-payments-enabled="<?= $paystackMarketplaceEnabled ? '1' : '0' ?>" hidden>
  <div class="mkt-modal__scrim" data-close></div>
  <div class="mkt-modal__panel" role="dialog" aria-modal="true" aria-label="<?= h(vayuma_lang_is_sw() ? 'Ombi la Kununua' : 'Request to Buy') ?>">
    <div class="mkt-modal__form">
      <h2 class="mkt-modal__title"><?= h(vayuma_lang_is_sw() ? 'Ombi la Kununua' : 'Request to Buy') ?></h2>
      <p class="mkt-modal__sub"><?= h($produce['produce_name'] ?? '') ?> · KES <?= number_format((float)($produce['price_per_unit'] ?? 0), 2) ?> / <?= h($produce['unit'] ?? '') ?></p>
      <form>
        <?= vayuma_csrf_field() ?>
        <input type="hidden" name="listing_id" value="<?= (int)$produce['id'] ?>">
        <label class="mkt-field"><?= h(vayuma_lang_is_sw() ? 'Kiasi' : 'Quantity') ?> (<?= h($produce['unit'] ?? '') ?>)
          <input type="number" name="quantity" min="<?= h($mpMinQty) ?>" max="<?= h($produce['quantity'] ?? '') ?>" step="0.01" value="<?= h($mpMinQty) ?>" required inputmode="decimal">
        </label>
        <label class="mkt-field"><?= h(vayuma_lang_is_sw() ? 'Njia ya kupokea' : 'Fulfilment') ?>
          <select name="fulfilment">
            <option value="pickup"><?= h(vayuma_lang_is_sw() ? 'Kuchukua mwenyewe' : 'Pickup') ?></option>
            <option value="delivery"><?= h(vayuma_lang_is_sw() ? 'Kuletewa' : 'Delivery') ?></option>
          </select>
        </label>
        <div data-address-wrap hidden>
          <label class="mkt-field"><?= h(vayuma_lang_is_sw() ? 'Anwani ya kuletewa' : 'Delivery address') ?>
            <input type="text" name="delivery_address" maxlength="255" placeholder="<?= h(vayuma_lang_is_sw() ? 'Mtaa, mji' : 'Street, town') ?>">
          </label>
        </div>
        <label class="mkt-field"><?= h(vayuma_lang_is_sw() ? 'Ujumbe (hiari)' : 'Note (optional)') ?>
          <textarea name="buyer_note" rows="2" maxlength="300" placeholder="<?= h(vayuma_lang_is_sw() ? 'Mahitaji maalum' : 'Anything the seller should know') ?>"></textarea>
        </label>
        <p class="mkt-modal__total"><?= h(vayuma_lang_is_sw() ? 'Makadirio ya sasa' : 'Current estimate') ?>: <strong data-order-total>KES 0.00</strong></p>
        <section class="mkt-order-quote" data-order-quote hidden aria-live="polite">
          <h3><?= h(vayuma_lang_is_sw() ? 'Uchanganuzi wa bei' : 'Price breakdown') ?></h3>
          <p><span data-quote-product></span><strong data-quote-subtotal></strong></p>
          <p><span><?= h(vayuma_lang_is_sw() ? 'Usafirishaji' : 'Delivery') ?></span><strong data-quote-delivery></strong></p>
          <small data-quote-delivery-note></small>
          <p><span><?= h(vayuma_lang_is_sw() ? 'Ada' : 'Fees') ?></span><strong data-quote-fees></strong></p>
          <p><span><?= h(vayuma_lang_is_sw() ? 'Punguzo' : 'Discount') ?></span><strong data-quote-discount></strong></p>
          <p class="mkt-order-quote__total"><span><?= h(vayuma_lang_is_sw() ? 'Jumla ya kulipa' : 'Total payable') ?></span><strong data-quote-total></strong></p>
          <p class="mkt-order-quote__status" role="status" data-quote-status></p>
        </section>
        <?php if ($paystackMarketplaceEnabled): ?>
          <label class="mkt-field"><?= h(vayuma_lang_is_sw() ? 'Barua pepe ya risiti ya Paystack' : 'Email for Paystack receipt') ?>
            <input type="email" name="email" maxlength="254" autocomplete="email" required value="<?= h($_SESSION['email'] ?? '') ?>">
          </label>
          <p class="mkt-modal__note"><?= h(vayuma_lang_is_sw() ? 'Lipa kupitia ukurasa salama wa Paystack kwa njia za malipo zilizothibitishwa kwa akaunti hii. Usafirishaji hupangwa na muuzaji na haulipwi hapa.' : 'Pay through Paystack’s secure checkout using payment methods confirmed for this merchant. Delivery is arranged with the seller and is not charged here.') ?></p>
        <?php else: ?>
          <p class="mkt-modal__note"><?= h(vayuma_lang_is_sw() ? 'Maagizo ya sokoni hutumia njia za Paystack zilizothibitishwa kwa akaunti hii. Malipo hayapatikani kwa sasa; hakuna agizo wala malipo litakaloundwa.' : 'Marketplace orders use Paystack checkout with this merchant’s confirmed payment methods. Checkout is temporarily unavailable; no order or payment will be created.') ?></p>
        <?php endif; ?>
        <button type="submit" class="mkt-btn mkt-btn--primary mkt-btn--grow" data-label="<?= h($paystackMarketplaceEnabled ? (vayuma_lang_is_sw() ? 'Kagua bei na uendelee' : 'Review price & continue') : (vayuma_lang_is_sw() ? 'Malipo ya Paystack hayapatikani' : 'Paystack checkout unavailable')) ?>" <?= $paystackMarketplaceEnabled ? '' : 'disabled' ?>><?= h($paystackMarketplaceEnabled ? (vayuma_lang_is_sw() ? 'Kagua bei na uendelee' : 'Review price & continue') : (vayuma_lang_is_sw() ? 'Malipo ya Paystack hayapatikani' : 'Paystack checkout unavailable')) ?></button>
        <button type="button" class="mkt-btn mkt-btn--ghost mkt-btn--grow" data-close><?= h(vayuma_lang_is_sw() ? 'Ghairi' : 'Cancel') ?></button>
      </form>
    </div>
    <div class="mkt-modal__done" hidden>
      <h2 class="mkt-modal__title"><?= h(vayuma_lang_is_sw() ? 'Ombi limetumwa' : 'Request sent') ?></h2>
      <p class="mkt-modal__sub"><?= h(vayuma_lang_is_sw() ? 'Agizo' : 'Order') ?> <strong data-order-code>VM-XXXXXX</strong> — <?= h(vayuma_lang_is_sw() ? 'linasubiri kuthibitishwa na muuzaji.' : 'pending the seller’s confirmation.') ?></p>
      <a class="mkt-btn mkt-btn--primary mkt-btn--grow" href="marketplace_orders.php"><?= h(vayuma_lang_is_sw() ? 'Maagizo Yangu' : 'My Orders') ?></a>
      <button type="button" class="mkt-btn mkt-btn--ghost mkt-btn--grow" data-close><?= h(vayuma_lang_is_sw() ? 'Funga' : 'Close') ?></button>
    </div>
  </div>
</div>
<script src="assets/js/store-cart.js?v=4" defer></script>
<script src="assets/js/market-orders.js?v=4" defer></script>
<script src="assets/js/market-premium.js?v=1" defer></script>

<!-- Related Produce -->
<?php
$relatedCategoryId = !empty($produce['category_id']) ? (int)$produce['category_id'] : null;
$relatedCategoryText = !empty($produce['category']) ? $produce['category'] : '';
$relatedListings = [];
$relatedProduceId = (int)$produce['id'];
if ($relatedCategoryId > 0) {
    $relStmt = $conn->prepare(
        'SELECT pl.id, pl.produce_name, pl.category, pl.image, pl.location,
                pl.quantity, pl.unit, pl.price_per_unit, u.full_name AS farmer_name
         FROM produce_listings pl
         LEFT JOIN users u ON pl.farmer_id = u.id
         WHERE pl.category_id = ? AND pl.id != ? AND pl.status = "available"
         ORDER BY pl.created_at DESC
         LIMIT 4'
    );
    $relStmt->bind_param('ii', $relatedCategoryId, $relatedProduceId);
} elseif ($relatedCategoryText !== '') {
    $relStmt = $conn->prepare(
        'SELECT pl.id, pl.produce_name, pl.category, pl.image, pl.location,
                pl.quantity, pl.unit, pl.price_per_unit, u.full_name AS farmer_name
         FROM produce_listings pl
         LEFT JOIN users u ON pl.farmer_id = u.id
         WHERE pl.category = ? AND pl.id != ? AND pl.status = "available"
         ORDER BY pl.created_at DESC
         LIMIT 4'
    );
    $relStmt->bind_param('si', $relatedCategoryText, $relatedProduceId);
}
if (isset($relStmt)) {
    $relStmt->execute();
    $relResult = $relStmt->get_result();
    while ($row = $relResult->fetch_assoc()) {
        $relatedListings[] = $row;
    }
    $relStmt->close();
}
?>
<?php if (!empty($relatedListings)): ?>
<div class="va-section va-mb-6">
  <div class="va-section--title">Related Produce</h2>
  <p class="va-text-muted va-text-sm">More from this category</p>
</div>
<div class="va-d-grid va-gap-4 va-mb-6" style="grid-template-columns:repeat(auto-fill,minmax(260px,1fr));">
  <?php foreach ($relatedListings as $rel): ?>
  <div class="va-card va-card--p va-mb-4" style="cursor:pointer;" onclick="window.location.href='produce_details.php?id=<?= (int)$rel['id'] ?>'">
    <?php if (!empty($rel['image'])): ?>
    <img src="<?= h($rel['image']) ?>" alt="<?= h($rel['produce_name']) ?>" style="width:100%;height:140px;object-fit:cover;border-radius:var(--va-radius);margin-bottom:var(--va-space-3);background:#edf4ed;">
    <?php else: ?>
    <div style="width:100%;height:140px;border-radius:var(--va-radius);background:#edf4ed;display:flex;align-items:center;justify-content:center;font-size:2rem;margin-bottom:var(--va-space-3);">🌾</div>
    <?php endif; ?>
    <div class="va-font-semibold va-text-primary va-text-lg"><?= h($rel['produce_name']) ?></div>
    <div class="va-text-muted va-text-sm"><?= h($rel['quantity'] ?? '1') ?> <?= h($rel['unit']) ?> · <?= h(vayuma_pd_kes($rel['price_per_unit'])) ?>/<?= h($rel['unit']) ?></div>
    <a href="produce_details.php?id=<?= (int)$rel['id'] ?>" class="va-btn va-btn--outline va-btn--sm va-w-full va-mt-3">View</a>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>

<?php
function h($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}
