<?php
/**
 * VAYUMA Marketplace — buyer pages (spec §7.9): My Orders with the status
 * timeline and cancel action, plus Favourites (saved_items).
 */
session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/payment_gate.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/lib/market_store.php';
require_once __DIR__ . '/lib/market_orders.php';

$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$sw = function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw();
$tr = static fn($en, $kiswahili) => $sw ? $kiswahili : $en;
$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId < 1 || empty($_SESSION['logged_in'])) { header('Location: login.php'); exit; }
$csrf = (string)($_SESSION['vayuma_csrf_token'] ?? '');
$paymentProcessingEnabled = vayuma_payment_processing_enabled();
$paymentNoticeKey = (string)($_SESSION['market_payment_notice'] ?? '');
unset($_SESSION['market_payment_notice']);
$paymentNoticeLabels = [
    'checkout_complete' => $tr('Checkout is complete. Review each order to confirm its payment status.', 'Malipo yamekamilika. Kagua hali ya malipo ya kila agizo.'),
    'checkout_unverified' => $tr('The checkout session could not be verified. Review your orders before retrying.', 'Hatukuweza kuthibitisha kipindi cha malipo. Kagua maagizo yako kabla ya kujaribu tena.'),
    'checkout_steps_complete' => $tr('Checkout steps are complete. Review the status of each order before arranging fulfilment.', 'Hatua za malipo zimekamilika. Kagua hali ya kila agizo kabla ya kupanga kupokea bidhaa.'),
    'receipt_email_invalid' => $tr('Enter a valid receipt email to pay this order.', 'Weka barua pepe sahihi ya kupokea risiti ili kulipia agizo hili.'),
    'checkout_unavailable' => $tr('Could not resume payment. Check the order status before trying again.', 'Hatukuweza kuendelea na malipo. Kagua hali ya agizo kabla ya kujaribu tena.'),
    'reference_missing' => $tr('The payment reference is missing. Check your order status before retrying.', 'Nambari ya kumbukumbu ya malipo haipo. Kagua hali ya agizo kabla ya kujaribu tena.'),
    'reference_unmatched' => $tr('This payment reference does not belong to your account.', 'Kumbukumbu hii ya malipo haihusiani na akaunti yako.'),
    'payment_confirmed' => $tr('Paystack confirmed your order payment.', 'Paystack imethibitisha malipo ya agizo lako.'),
    'refund_pending' => $tr('Payment was received, but the item could not be reserved. A refund is being processed.', 'Malipo yamepokelewa, lakini bidhaa haikuweza kuhifadhiwa. Marejesho ya pesa yanashughulikiwa.'),
    'payment_not_verified' => $tr('Paystack has not confirmed this payment yet. Do not pay again; your order will update after verification.', 'Paystack bado haijathibitisha malipo haya. Usilipe tena; agizo litasasishwa baada ya uthibitisho.'),
    'payment_failed' => $tr('Paystack confirmed this payment did not complete. Your reserved stock was released; you can retry from this order.', 'Paystack imethibitisha kuwa malipo hayakukamilika. Bidhaa iliyohifadhiwa imerudishwa; unaweza kujaribu tena kutoka kwenye agizo hili.'),
    'payment_refunded' => $tr('This payment has been refunded.', 'Malipo haya yamerejeshwa.'),
    'payment_already_confirmed' => $tr('Payment already confirmed.', 'Malipo tayari yamethibitishwa.'),
    'verification_unavailable' => $tr('We could not confirm this payment yet. Check the order status before trying again.', 'Hatukuweza kuthibitisha malipo haya kwa sasa. Kagua hali ya agizo kabla ya kujaribu tena.'),
];
$paymentNotice = $paymentNoticeLabels[$paymentNoticeKey] ?? ($paymentNoticeKey !== '' && !preg_match('/^[a-z_]+$/', $paymentNoticeKey) ? $paymentNoticeKey : '');
$paymentStatusLabels = [
    'unpaid' => $tr('Unpaid', 'Haijalipwa'), 'pending' => $tr('Pending', 'Inasubiri'),
    'paid' => $tr('Paid', 'Imelipwa'), 'payment_failed' => $tr('Payment failed', 'Malipo yameshindwa'),
    'refund_pending' => $tr('Refund pending', 'Marejesho yanasubiri'), 'refunded' => $tr('Refunded', 'Imerejeshwa'),
];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string)($_POST['mkt_mark_notifications'] ?? '') === '1' && vayuma_csrf_valid()) {
    vayuma_mo_mark_notifications_read($conn, $userId);
}

$orders = [];
$stmt = $conn->prepare("SELECT o.*, pl.produce_name, pl.image, pl.location, su.full_name AS seller_name
    FROM mp_orders o
    LEFT JOIN produce_listings pl ON pl.id = o.listing_id
    LEFT JOIN users su ON su.id = o.seller_id
    WHERE o.buyer_id = ? ORDER BY o.created_at DESC LIMIT 40");
$stmt->bind_param('i', $userId);
$stmt->execute();
$res = $stmt->get_result();
while ($res && ($r = $res->fetch_assoc())) $orders[] = $r;
$stmt->close();
$latestPaystackPayment = [];
if ($paymentProcessingEnabled) {
    try {
        $paymentStmt = $conn->prepare('SELECT order_id, reference, authorization_url, status FROM mp_paystack_payments WHERE buyer_id=? ORDER BY id DESC LIMIT 100');
        $paymentStmt->bind_param('i', $userId);
        $paymentStmt->execute();
        $paymentRows = $paymentStmt->get_result();
        while ($paymentRows && ($paymentRow = $paymentRows->fetch_assoc())) {
            $paymentOrderId = (int)$paymentRow['order_id'];
            if (!isset($latestPaystackPayment[$paymentOrderId])) $latestPaystackPayment[$paymentOrderId] = $paymentRow;
        }
        $paymentStmt->close();
    } catch (Throwable $e) {
        error_log('VAYUMA marketplace payment status lookup unavailable.');
    }
}

$favourites = [];
$stmt = $conn->prepare("SELECT pl.*, u.full_name AS farmer_name, sp.verification_status AS farmer_verification
    FROM saved_items si
    JOIN produce_listings pl ON pl.id = si.produce_listing_id
    LEFT JOIN users u ON pl.farmer_id = u.id
    LEFT JOIN stakeholder_profiles sp ON sp.user_id = pl.farmer_id
    WHERE si.user_id = ? AND pl.status != 'removed'
    ORDER BY si.created_at DESC LIMIT 24");
$stmt->bind_param('i', $userId);
$stmt->execute();
$res = $stmt->get_result();
while ($res && ($r = $res->fetch_assoc())) $favourites[] = $r;
$stmt->close();

$statusLabels = ['pending' => $tr('Pending', 'Inasubiri'), 'accepted' => $tr('Accepted', 'Imekubaliwa'), 'declined' => $tr('Declined', 'Imekataliwa'), 'completed' => $tr('Completed', 'Imekamilika'), 'cancelled' => $tr('Cancelled', 'Imeghairiwa')];
?><!doctype html>
<html lang="<?= $h($current_language ?? 'en') ?>">
<head>
<?php require __DIR__ . '/includes/pwa.php'; ?>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
<meta name="csrf-token" content="<?= $h($csrf) ?>">
<title><?= $h($tr('My Orders', 'Maagizo Yangu')) ?> · VAYUMA</title>
<link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="assets/css/storefront.css?v=20261226-store2">
</head>
<body class="mkt-page">
<header class="mkt-topbar">
  <a class="mkt-back" href="market_connect.php" aria-label="<?= $h($tr('Back to Soko', 'Rudi Sokoni')) ?>"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg></a>
  <h1 class="mkt-topbar__title"><?= $h($tr('My Orders', 'Maagizo Yangu')) ?></h1>
  <div class="mkt-topbar__lang"><?php vayuma_language_selector(true); ?></div>
</header>
<main class="mkt-orders">
  <?php if ($paymentNotice !== ''): ?><p class="mkt-cart-pay" role="status"><?= $h($paymentNotice) ?></p><?php endif; ?>
  <section aria-labelledby="mkt-orders-h">
    <h2 id="mkt-orders-h" class="mkt-shop__section"><?= $h($tr('Requests to buy', 'Maombi ya kununua')) ?></h2>
    <?php if (!$orders): ?>
    <div class="mkt-empty">
      <h3><?= $h($tr('No orders yet', 'Bado hakuna maagizo')) ?></h3>
      <p><?= $h($tr('Browse Soko and tap Request to Buy on any produce.', 'Vinjari Sokoni na ubofye Ombi la Kununua kwenye mazao yoyote.')) ?></p>
      <a class="mkt-btn mkt-btn--primary" href="market_connect.php"><?= $h($tr('Browse Soko', 'Vinjari Sokoni')) ?></a>
    </div>
    <?php else: foreach ($orders as $o): ?>
    <article class="mkt-order-row" data-order-id="<?= (int)$o['id'] ?>">
      <img class="mkt-order-row__img" src="<?= $h($o['image'] ?? 'assets/images/brand/shield-source.png') ?>" alt="" width="64" height="64" loading="lazy">
      <div class="mkt-order-row__body">
        <div class="mkt-order-row__title"><?= $h($o['produce_name'] ?? 'Produce') ?></div>
        <div class="mkt-order-row__meta"><?= $h($o['order_code']) ?> · <?= $h($o['quantity']) ?> <?= $h($o['unit']) ?> · KES <?= number_format((float)$o['total_amount'], 2) ?></div>
        <div class="mkt-order-row__meta"><?= $h($tr('Seller', 'Muuza')) ?>: <?= $h($o['seller_name'] ?? '—') ?> · <?= $h($statusLabels[(string)$o['status']] ?? ucfirst((string)$o['status'])) ?> · <?= $h($tr('Payment', 'Malipo') . ': ' . ($paymentStatusLabels[(string)($o['payment_status'] ?? 'unpaid')] ?? $tr('Unknown', 'Haijulikani'))) ?></div>
      </div>
      <div class="mkt-timeline" aria-label="<?= $h($tr('Order progress', 'Maendeleo ya agizo')) ?>">
        <?php
        $oStatus = (string)$o['status'];
        $oDead = in_array($oStatus, ['declined', 'cancelled'], true);
        $oStage = ['pending' => 1, 'accepted' => 2, 'completed' => 3][$oStatus] ?? 0;
        foreach ([1 => $tr('Requested', 'Ombi'), 2 => $tr('Accepted', 'Imekubaliwa'), 3 => $tr('Completed', 'Imekamilika')] as $oN => $oLabel): ?>
          <span class="mkt-timeline__step<?= !$oDead && $oStage >= $oN ? ' is-done' : '' ?><?= !$oDead && $oStage === $oN ? ' is-current' : '' ?>"><?= $h($oLabel) ?></span>
          <?php if ($oN < 3): ?><span class="mkt-timeline__bar<?= !$oDead && $oStage > $oN ? ' is-done' : '' ?>"></span><?php endif; ?>
        <?php endforeach; ?>
        <?php if ($oDead): ?><span class="mkt-timeline__dead"><?= $h($statusLabels[$oStatus] ?? ucfirst($oStatus)) ?></span><?php endif; ?>
      </div>
      <div class="mkt-order-row__actions">
        <a class="mkt-btn mkt-btn--ghost mkt-btn--sm" href="produce_details.php?id=<?= (int)$o['listing_id'] ?>"><?= $h($tr('View', 'Tazama')) ?></a>
        <?php if ($paymentProcessingEnabled && (string)$o['status'] === 'pending' && in_array((string)($o['payment_status'] ?? 'unpaid'), ['unpaid', 'pending'], true)): ?>
          <form method="post" action="api/market/paystack_resume.php" style="display:inline-flex;gap:6px;flex-wrap:wrap;align-items:center;">
            <?= vayuma_csrf_field() ?><input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
            <label class="sr-only" for="mp-pay-email-<?= (int)$o['id'] ?>">Email for Paystack receipt</label>
            <input id="mp-pay-email-<?= (int)$o['id'] ?>" name="email" type="email" maxlength="254" required autocomplete="email" value="<?= $h($_SESSION['email'] ?? '') ?>" placeholder="Receipt email">
            <button type="submit" class="mkt-btn mkt-btn--primary mkt-btn--sm"><?= ($o['payment_status'] ?? '') === 'pending' ? 'Resume Paystack' : 'Pay with Paystack' ?></button>
          </form>
        <?php endif; ?>
        <?php if (in_array((string)$o['status'], ['pending', 'accepted'], true)): ?>
        <button class="mkt-btn mkt-btn--danger mkt-btn--sm" data-cancel-order="<?= (int)$o['id'] ?>"><?= $h($tr('Cancel', 'Ghairi')) ?></button>
        <?php endif; ?>
      </div>
    </article>
    <?php endforeach; endif; ?>
  </section>

  <?= vayuma_mo_notifications_html($conn, $userId, $sw) ?>

  <section aria-labelledby="mkt-fav-h">
    <h2 id="mkt-fav-h" class="mkt-shop__section"><?= $h($tr('Favourites', 'Vipendwa')) ?></h2>
    <?php if ($favourites): ?>
    <div class="mkt-feed">
      <?php foreach ($favourites as $p) { echo vayuma_ms_render_card($p, $sw ? 'sw' : 'en', $userId); } ?>
    </div>
    <?php else: ?>
    <div class="mkt-empty">
      <h3><?= $h($tr('No favourites yet', 'Bado hakuna vipendwa')) ?></h3>
      <p><?= $h($tr('Tap the heart on any product to save it here.', 'Bofya moyo kwenye bidhaa yoyote kuihifadhi hapa.')) ?></p>
    </div>
    <?php endif; ?>
  </section>
</main>
<script src="assets/js/market-orders.js?v=3" defer></script>
<script src="assets/js/vayuma-language.js?v=language-5" defer></script>
</body>
</html>
