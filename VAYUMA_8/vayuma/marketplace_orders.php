<?php
/**
 * VAYUMA Marketplace — buyer pages (spec §7.9): My Orders with the status
 * timeline and cancel action, plus Favourites (saved_items).
 */
session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/lib/market_store.php';
require_once __DIR__ . '/lib/market_orders.php';

$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$sw = function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw();
$tr = static fn($en, $kiswahili) => $sw ? $kiswahili : $en;
$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId < 1 || empty($_SESSION['logged_in'])) { header('Location: login.php'); exit; }
$csrf = (string)($_SESSION['vayuma_csrf_token'] ?? '');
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
<link rel="stylesheet" href="assets/css/storefront.css?v=4">
</head>
<body class="mkt-page">
<header class="mkt-topbar">
  <a class="mkt-back" href="market_connect.php" aria-label="<?= $h($tr('Back to Soko', 'Rudi Sokoni')) ?>"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg></a>
  <h1 class="mkt-topbar__title"><?= $h($tr('My Orders', 'Maagizo Yangu')) ?></h1>
</header>
<main class="mkt-orders">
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
        <div class="mkt-order-row__meta"><?= $h($tr('Seller', 'Muuza')) ?>: <?= $h($o['seller_name'] ?? '—') ?> · <?= $h($statusLabels[(string)$o['status']] ?? ucfirst((string)$o['status'])) ?></div>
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
<script src="assets/js/market-orders.js" defer></script>
<script src="assets/js/vayuma-language.js" defer></script>
</body>
</html>
