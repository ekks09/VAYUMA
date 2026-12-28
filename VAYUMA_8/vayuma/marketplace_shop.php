<?php
/**
 * VAYUMA Marketplace — seller shop page (spec §7.6).
 * Banner/identity, verified badge, county + bio, contact buttons and the
 * grid of the seller's active listings. Reuses the shared store card.
 */
session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/lib/market_store.php';

$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$sw = function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw();
$tr = static fn($en, $kiswahili) => $sw ? $kiswahili : $en;
$userId = (int)($_SESSION['user_id'] ?? 0);
$shopUserId = (int)($_GET['id'] ?? 0);
if ($shopUserId < 1) { header('Location: market_connect.php'); exit; }

$shop = null;
$stmt = $conn->prepare('SELECT * FROM mp_seller_profiles WHERE user_id = ? LIMIT 1');
$stmt->bind_param('i', $shopUserId);
$stmt->execute();
$shop = $stmt->get_result()->fetch_assoc();
$stmt->close();
$displayName = '';
$ust = $conn->prepare('SELECT full_name FROM users WHERE id = ? LIMIT 1');
$ust->bind_param('i', $shopUserId);
$ust->execute();
$urow = $ust->get_result()->fetch_assoc();
$ust->close();
$displayName = (string)($urow['full_name'] ?? '');
$shopName = (string)($shop['shop_name'] ?? ($displayName !== '' ? $displayName : 'VAYUMA seller'));
$county = (string)($shop['county'] ?? '');
$town = (string)($shop['town'] ?? '');
$bio = (string)($shop['bio'] ?? '');
$verified = $shop !== null && (int)$shop['is_verified'] === 1;
$rating = $shop !== null ? (float)$shop['rating_avg'] : 0.0;
$ratingCount = $shop !== null ? (int)$shop['rating_count'] : 0;
$phone = $shop !== null ? (string)$shop['phone'] : '';
$whatsapp = $shop !== null && (string)$shop['whatsapp'] !== '' ? (string)$shop['whatsapp'] : $phone;

$listings = [];
$sql = "SELECT pl.*, u.full_name AS farmer_name, sp.verification_status AS farmer_verification
    FROM produce_listings pl
    LEFT JOIN users u ON pl.farmer_id = u.id
    LEFT JOIN stakeholder_profiles sp ON sp.user_id = pl.farmer_id
    WHERE pl.farmer_id = ? AND pl.status = 'available'
    ORDER BY pl.created_at DESC LIMIT 24";
$lst = $conn->prepare($sql);
if ($lst) {
    $lst->bind_param('i', $shopUserId);
    $lst->execute();
    $res = $lst->get_result();
    while ($res && ($r = $res->fetch_assoc())) $listings[] = $r;
    $lst->close();
}
?><!doctype html>
<html lang="<?= $h($current_language ?? 'en') ?>">
<head>
<?php require __DIR__ . '/includes/pwa.php'; ?>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
<title><?= $h($shopName) ?> | <?= $h($tr('Soko', 'Soko')) ?> · VAYUMA</title>
<link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="assets/css/storefront.css?v=20261228-market-premium">
</head>
<body class="mkt-page">
<header class="mkt-topbar">
  <a class="mkt-back" href="market_connect.php" aria-label="<?= $h($tr('Back to Soko', 'Rudi Sokoni')) ?>"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg></a>
  <h1 class="mkt-topbar__title"><?= $h($shopName) ?></h1>
  <div class="mkt-topbar__lang"><?php vayuma_language_selector(true); ?></div>
</header>

<main class="mkt-shop">
  <section class="mkt-shop__head">
    <div class="mkt-shop__avatar" aria-hidden="true"><?= $h(mb_strtoupper(mb_substr($shopName, 0, 1))) ?></div>
    <div class="mkt-shop__id">
      <div class="mkt-shop__name"><?= $h($shopName) ?><?= $verified ? ' <span class="mkt-badge mkt-badge--verified">Verified</span>' : '' ?></div>
      <div class="mkt-shop__meta"><?= $h(trim($town !== '' ? $town . ', ' . $county : $county, ', ')) ?></div>
      <?php if ($ratingCount > 0): ?><div class="mkt-shop__meta"><?= number_format($rating, 1) ?> / 5 (<?= (int)$ratingCount ?>)</div><?php endif; ?>
      <?php if ($bio !== ''): ?><p class="mkt-shop__bio"><?= $h($bio) ?></p><?php endif; ?>
    </div>
    <?php if ($userId > 0 && ($phone !== '' || $whatsapp !== '') && $userId !== $shopUserId): ?>
    <div class="mkt-shop__actions">
      <?php if ($phone !== ''): ?><a class="mkt-btn mkt-btn--ghost" href="tel:<?= $h($phone) ?>"><?= $h($tr('Call', 'Piga')) ?></a><?php endif; ?>
      <?php if ($whatsapp !== ''): ?><a class="mkt-btn mkt-btn--wa" target="_blank" rel="noopener" href="https://wa.me/<?= $h(preg_replace('/[^0-9]/', '', $whatsapp)) ?>"><?= $h($tr('WhatsApp', 'WhatsApp')) ?></a><?php endif; ?>
    </div>
    <?php elseif ($userId === 0): ?>
    <div class="mkt-shop__actions"><a class="mkt-btn mkt-btn--ghost" href="login.php"><?= $h($tr('Sign in to contact', 'Ingia kuwasiliana')) ?></a></div>
    <?php endif; ?>
  </section>

  <h2 class="mkt-shop__section"><?= $h($tr('Active produce', 'Mazao yanayopatikana')) ?> (<?= count($listings) ?>)</h2>
  <?php if ($listings): ?>
  <div class="mkt-feed">
    <?php foreach ($listings as $p) { echo vayuma_ms_render_card($p, $sw ? 'sw' : 'en', $userId); } ?>
  </div>
  <?php else: ?>
  <div class="mkt-empty">
    <h3><?= $h($tr('Nothing listed right now', 'Hakuna kilichoorodheshwa sasa')) ?></h3>
    <p><?= $h($tr('This shop has no active produce. Check back soon.', 'Duka hili halina mazao hai. Karibu tena baadaye.')) ?></p>
    <a class="mkt-btn mkt-btn--primary" href="market_connect.php"><?= $h($tr('Browse Soko', 'Vinjari Sokoni')) ?></a>
  </div>
  <?php endif; ?>
</main>
<script src="assets/js/vayuma-language.js?v=language-5" defer></script>
</body>
</html>
