<?php

session_start();
require_once __DIR__ . '/includes/language.php';

require_once __DIR__ . "/config/db.php";
require_once __DIR__ . '/includes/csrf.php';


/* ==============================
   CHECK LOGIN
============================== */

if (
    !isset($_SESSION["user_id"]) ||
    !isset($_SESSION["logged_in"]) ||
    $_SESSION["logged_in"] !== true
) {
    header("Location: login.php");
    exit;
}


$farmer_id =
    $_SESSION["user_id"];

$full_name =
    $_SESSION["full_name"] ?? "Farmer";

/* Farmer verification status for trust badge on listings. */
$myVerifyStatus = null;
try {
    $vStmt = $conn->prepare('SELECT verification_status FROM stakeholder_profiles WHERE user_id=? LIMIT 1');
    if ($vStmt) {
        $vStmt->bind_param('i', $farmer_id);
        $vStmt->execute();
        $vRow = $vStmt->get_result()->fetch_assoc();
        $vStmt->close();
        $myVerifyStatus = $vRow['verification_status'] ?? null;
    }
} catch (Throwable $e) { $myVerifyStatus = null; }

$listingSuccess = !empty($_SESSION['produce_listing_success']);
$listingNotice = (string)($_SESSION['produce_listing_notice'] ?? '');
unset($_SESSION['produce_listing_success'], $_SESSION['produce_listing_notice']);
$listingSw = function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw();
$listingText = static fn(string $en, string $sw): string => $listingSw ? $sw : $en;
if ($listingSw) {
    $noticeTranslations = [
        'Your session expired. Refresh My Produce and try again.' => 'Kipindi chako kimeisha. Pakia upya Mazao Yangu ujaribu tena.',
        'Choose a valid listing management action.' => 'Chagua hatua sahihi ya kusimamia tangazo.',
        'Update the quantity first — a listing cannot return to the marketplace with zero quantity.' => 'Sasisha kiasi kwanza. Tangazo haliwezi kurudi sokoni bila bidhaa.',
        'Only available listings can be paused.' => 'Matangazo yanayopatikana pekee ndiyo yanaweza kusitishwa.',
        'Only paused listings can be reactivated.' => 'Matangazo yaliyositishwa pekee ndiyo yanaweza kuwashwa tena.',
        'The listing could not be paused. It may have changed — refresh and try again.' => 'Tangazo halikuweza kusitishwa. Huenda limebadilika; pakia upya ujaribu tena.',
        'The listing could not be reactivated. Refresh and try again.' => 'Tangazo halikuweza kuwashwa tena. Pakia upya ujaribu tena.',
        'The listing could not be updated. Refresh and try again.' => 'Tangazo halikuweza kusasishwa. Pakia upya ujaribu tena.',
        'The listing could not be updated right now. Please try again.' => 'Tangazo halikuweza kusasishwa sasa. Tafadhali jaribu tena.',
        'Your session expired. Refresh the page and try again.' => 'Kipindi chako kimeisha. Pakia upya ukurasa ujaribu tena.',
        'Select a valid listing to remove.' => 'Chagua tangazo sahihi la kuondoa.',
        'No available listing was found to remove. Refresh the page and try again.' => 'Hakuna tangazo linalopatikana la kuondoa. Pakia upya ukurasa ujaribu tena.',
        'The listing could not be removed right now. Please try again.' => 'Tangazo halikuweza kuondolewa sasa. Tafadhali jaribu tena.',
        'Listing paused. It is hidden from the marketplace until you reactivate it.' => 'Tangazo limesitishwa na limefichwa sokoni hadi uliwashe tena.',
        'Listing is live on the marketplace again.' => 'Tangazo lako linaonekana sokoni tena.',
        'Listing updated.' => 'Tangazo limesasishwa.',
        'Listing updated. Buyers see the new details immediately.' => 'Tangazo limesasishwa. Wanunuzi wanaona taarifa mpya sasa.',
        'The listing was removed from the marketplace.' => 'Tangazo limeondolewa sokoni.',
        'That listing was not found on your account.' => 'Tangazo hilo halikupatikana kwenye akaunti yako.',
        'Enter a new quantity, a new price, or both.' => 'Weka kiasi kipya, bei mpya au vyote viwili.',
        'Quantity must be a number with up to two decimal places.' => 'Kiasi lazima kiwe namba yenye hadi nafasi mbili za desimali.',
        'Price must be greater than zero with up to two decimal places.' => 'Bei lazima izidi sifuri na iwe na hadi nafasi mbili za desimali.'
    ];
    $listingNotice = $noticeTranslations[$listingNotice] ?? $listingNotice;
}
$listingCategoryLabel = static function (string $name) use ($listingSw): string {
    if (!$listingSw) return $name;
    return match (mb_strtolower(trim($name))) {
        'vegetables', 'vegetable' => 'Mboga', 'fruits', 'fruit' => 'Matunda',
        'grains', 'grain', 'cereals' => 'Nafaka', 'legumes', 'pulses' => 'Mikunde',
        'dairy' => 'Maziwa', 'poultry' => 'Kuku', 'livestock' => 'Mifugo',
        'other' => 'Nyingine', default => $name,
    };
};


/* ==============================
   GET FARMER LISTINGS
============================== */

$sql = "
    SELECT pl.*,
           (SELECT COUNT(*) FROM orders o
             WHERE o.produce_listing_id = pl.id AND o.status = 'pending') AS pending_requests
    FROM produce_listings pl
    WHERE pl.farmer_id = ?
    ORDER BY pl.created_at DESC
";


$stmt = $conn->prepare($sql);

$stmt->bind_param(
    "i",
    $farmer_id
);

$stmt->execute();

$result =
    $stmt->get_result();

?>

<!DOCTYPE html>
<html lang="<?= vayuma_html_lang() ?>">

<head><?php require __DIR__ . '/includes/pwa.php'; ?>

<meta charset="UTF-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1.0, interactive-widget=resizes-content"
>

<title>My Produce | VAYUMA TRIX</title>

<link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="frontend/css/components.css">
<link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
<link rel="stylesheet" href="frontend/css/layout.css">
<link rel="stylesheet" href="frontend/css/pages.css">
<link rel="stylesheet" href="assets/css/storefront.css?v=20261226-store3">
<style>
.mkt-listings-page { min-width: 0; overflow-x: hidden; background: #0B0F14; color: #E8F3EE; }
.mkt-listings-page .container { max-width: 980px; }
.mkt-listings-page .va-profile-card { background: #111827; color: #E8F3EE; border: 1px solid rgba(255,255,255,.08); box-shadow: 0 16px 40px rgba(0,0,0,.22); }
.mkt-listings-page #shop { padding: 14px 18px; }
.mkt-listings-page #shop > summary { min-height: 44px; display: flex; align-items: center; gap: 8px; color: #6EE7B7; font-weight: 800; cursor: pointer; }
.mkt-listings-page #shop[open] > summary { margin-bottom: 14px; }
.mkt-listings-page .va-profile-card h2, .mkt-listings-page .va-profile-card h3, .mkt-listings-page .va-profile-card strong { color: #F3F4F6; }
.mkt-listings-page .va-profile-card p, .mkt-listings-page .va-profile-card small, .mkt-listings-page .va-profile-card .category { color: #9CA3AF; }
.mkt-listings-page .va-profile-brand h1, .mkt-listings-page .va-profile-label { color: #6EE7B7; }
.mkt-listings-page .va-profile-input, .mkt-listings-page .listing-edit-input { background: #1F2937; color: #F3F4F6; border-color: rgba(255,255,255,.13); }
.mkt-listings-page .listing-manage { border-color: rgba(255,255,255,.1); }
.mkt-listings-page .listing-status { color: #6EE7B7; background: rgba(16,185,129,.12); }
.listing-photo { display: block; width: 100%; height: auto; max-height: 250px; aspect-ratio: 4/3; object-fit: cover; border-radius: 14px; margin-bottom: 12px; background: #17231e; }
.listing-photo--empty { display: grid; place-items: center; background: radial-gradient(ellipse at 50% 44%,rgba(16,185,129,.2),transparent 50%),#17231e; }
.listing-photo--empty svg { width: 48px; height: 48px; fill: none; stroke: #6EE7B7; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
.listing-stock-badge { display: inline-flex; align-items: center; min-height: 30px; padding: 5px 10px; border-radius: 999px; font-size: 12px; font-weight: 800; }
.listing-stock-badge.is-stock { background: rgba(16,185,129,.15); color: #6EE7B7; }
.listing-stock-badge.is-low { background: rgba(245,158,11,.15); color: #FCD34D; }
.listing-stock-badge.is-sold { background: rgba(248,113,113,.14); color: #FCA5A5; }
.listing-quick-stock { display: flex; align-items: center; gap: 7px; }
.listing-quick-stock button { min-width: 44px; min-height: 44px; border: 1px solid rgba(16,185,129,.4); border-radius: 12px; color: #6EE7B7; background: #13231c; font-size: 19px; font-weight: 800; }
.listing-quick-stock .listing-stock-zero { width: auto; padding: 0 10px; color: #FCA5A5; border-color: rgba(248,113,113,.35); font-size: 11px; }
.listing-delete-dialog { width: min(92vw,420px); border: 1px solid rgba(255,255,255,.12); border-radius: 18px; background: #111827; color: #E8F3EE; padding: 22px; }
.listing-delete-dialog::backdrop { background: rgba(3,8,6,.72); backdrop-filter: blur(3px); }
.listing-delete-dialog__actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 18px; }
.listing-delete-dialog__actions button { min-height: 44px; padding: 0 14px; border: 1px solid #374151; border-radius: 10px; background: #1F2937; color: #E8F3EE; font-weight: 700; }
.listing-delete-dialog__actions button[data-confirm-delete] { background: #B91C1C; color: white; border-color: #B91C1C; }
.listing-inline-error { color: #FDA4AF; font-size: 12px; }
.va-profile-page { max-width: 950px; margin: 0 auto; padding: var(--va-space-6); }
.va-profile-brand { text-align: center; margin-bottom: var(--va-space-6); }
.va-profile-brand h1 { color: var(--va-primary); font-size: var(--va-font-size-3xl); letter-spacing: 0.05em; margin: 0; }
.va-profile-brand p { color: var(--va-text-muted); font-size: var(--va-font-size-xs); letter-spacing: 0.05em; margin-top: var(--va-space-1); }
.va-profile-card { background: var(--va-surface); border-radius: var(--va-radius-lg); padding: var(--va-space-6); box-shadow: var(--va-shadow-sm); border: 1px solid var(--va-border); }
.va-profile-heading { margin-bottom: var(--va-space-5); }
.va-profile-label { color: var(--va-primary); font-size: var(--va-font-size-xs); font-weight: var(--va-font-weight-bold); text-transform: uppercase; letter-spacing: 0.1em; margin-bottom: var(--va-space-2); }
.va-profile-heading h2 { font-size: var(--va-font-size-2xl); margin-bottom: var(--va-space-2); color: var(--va-text-primary); }
.va-profile-heading p { color: var(--va-text-secondary); line-height: var(--va-line-height-relaxed); }
.va-profile-welcome { background: var(--va-primary-light); border-radius: var(--va-radius-md); padding: var(--va-space-4); margin: var(--va-space-6) 0; color: #17663a; line-height: var(--va-line-height-relaxed); }
.va-profile-form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: var(--va-space-4); }
.va-profile-form-group { display: flex; flex-direction: column; }
.va-profile-full { grid-column: 1 / -1; }
.va-profile-label-field { font-size: var(--va-font-size-sm); font-weight: var(--va-font-weight-bold); margin-bottom: var(--va-space-2); color: var(--va-text-secondary); }
.va-profile-input { width: 100%; padding: 0.75rem 1rem; font-size: var(--va-font-size-base); font-family: inherit; border: 1px solid var(--va-border); border-radius: var(--va-radius); background: var(--va-surface); color: var(--va-text-primary); }
.va-profile-input:focus { outline: none; border-color: var(--va-border-focus); box-shadow: 0 0 0 3px rgba(10, 138, 73, 0.1); }
.va-profile-hint { font-size: var(--va-font-size-xs); color: var(--va-text-muted); margin-top: var(--va-space-1); }
.va-profile-button-area { margin-top: var(--va-space-6); }
.va-profile-btn { width: 100%; border: none; padding: var(--va-space-4); background: var(--va-primary); color: #fff; border-radius: var(--va-radius); font-size: var(--va-font-size-base); font-weight: var(--va-font-weight-bold); cursor: pointer; }
.va-profile-btn:hover { background: var(--va-primary-hover); }
.va-profile-back { display: inline-block; margin-top: var(--va-space-4); color: var(--va-primary); text-decoration: none; font-weight: var(--va-font-weight-bold); }
.va-profile-error { background: #fde7e7; color: #a32121; padding: var(--va-space-3); border-radius: var(--va-radius-md); margin-bottom: var(--va-space-4); }
.listing-status { display: inline-block; margin: var(--va-space-2) 0; padding: var(--va-space-1) var(--va-space-3); border-radius: var(--va-radius-full); background: var(--va-primary-light); color: var(--va-primary); }
/* Step 5C: listing management row */
.listing-manage { display: grid; gap: var(--va-space-3); margin-top: var(--va-space-3); border-top: 1px solid var(--va-border); padding-top: var(--va-space-3); }
.listing-edit-full { display: flex; align-items: center; justify-content: center; min-height: 44px; padding: 10px 14px; border-radius: var(--va-radius); background: var(--va-primary); color: #fff; font-weight: var(--va-font-weight-bold); text-decoration: none; text-align: center; }
.listing-edit-full:hover { background: var(--va-primary-hover); }
.listing-edit-form { display: grid; gap: var(--va-space-2); }
.listing-edit-label { font-size: var(--va-font-size-xs); color: var(--va-text-secondary); display: grid; gap: 4px; }
.listing-edit-input { width: 100%; padding: 0.55rem 0.75rem; border: 1px solid var(--va-border); border-radius: var(--va-radius); font-family: inherit; font-size: var(--va-font-size-sm); background: var(--va-surface); color: var(--va-text-primary); }
.listing-manage .remove-button { width: 100%; }
@media (max-width: 700px) {
  .va-profile-page { padding: var(--va-space-4); }
  .va-profile-card { padding: var(--va-space-4); }
  .va-profile-form-grid { grid-template-columns: 1fr; }
  .va-profile-full { grid-column: auto; }
}
</style>

</head>

<body class="mkt-listings-page">
<?php vayuma_language_selector(); ?>


<header class="header">

    <h1><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-crops"/></svg> VAYUMA TRIX</h1>

    <p>
        Smart Farming Ecosystem
    </p>

</header>


<main class="container"><?php require __DIR__ . '/includes/workspace_back.php'; ?>


    <div class="top">

        <div>

            <h2>
                <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-crops"/></svg> <?= htmlspecialchars($listingText('My Listings', 'Matangazo Yangu'), ENT_QUOTES, 'UTF-8') ?>
            </h2>

            <p>
                <?= htmlspecialchars($listingText('Update stock and price, or edit what buyers see.', 'Sasisha bidhaa na bei, au hariri taarifa zinazoonekana kwa wanunuzi.'), ENT_QUOTES, 'UTF-8') ?>
            </p>

        </div>


        <a
            href="add_produce.php"
            class="add-button"
        ><?= htmlspecialchars($listingText('+ List Produce', '+ Orodhesha Mazao'), ENT_QUOTES, 'UTF-8') ?></a>

    </div>


<?php if ($listingSuccess): ?>

    <div class="success" role="status">

        <?= htmlspecialchars($listingText('Your listing is published and available to buyers.', 'Tangazo lako limechapishwa na linapatikana kwa wanunuzi.'), ENT_QUOTES, 'UTF-8') ?>

    </div>

<?php endif; ?>
<?php if ($listingNotice !== ''): ?>
    <div class="success" role="status"><?= htmlspecialchars($listingNotice, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>


<?php
$shopProfile = [];
try {
    $spSt = $conn->prepare('SELECT * FROM mp_seller_profiles WHERE user_id = ? LIMIT 1');
    if ($spSt) {
        $spSt->bind_param('i', $userId);
        $spSt->execute();
        $shopProfile = $spSt->get_result()->fetch_assoc() ?: [];
        $spSt->close();
    }
} catch (Throwable $e) { $shopProfile = []; }
$spH = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
    <details class="va-profile-card" id="shop" style="margin-bottom:var(--va-space-6)">
        <summary><?= htmlspecialchars($listingText('Shop profile · update contact details', 'Wasifu wa duka · sasisha mawasiliano'), ENT_QUOTES, 'UTF-8') ?></summary>
        <div class="shop-profile-content">
        <div class="va-profile-label">SHOP PROFILE</div>
        <h2>Your Soko shop</h2>
        <p class="muted">Buyers see this on your shop page and use it to call or WhatsApp you. Phone numbers are shown only to signed-in buyers.</p>
        <form action="auth/update_shop_profile.php" method="POST" class="va-profile-form-grid">
            <?= vayuma_csrf_field() ?>
            <label class="va-profile-form-group"><span class="va-profile-label-field">Shop name</span>
                <input class="va-profile-input" name="shop_name" maxlength="120" required value="<?= $spH($shopProfile['shop_name'] ?? '') ?>" placeholder="e.g. Njoro Fresh Produce"></label>
            <label class="va-profile-form-group"><span class="va-profile-label-field">Phone (Kenyan)</span>
                <input class="va-profile-input" name="phone" maxlength="20" required value="<?= $spH($shopProfile['phone'] ?? '') ?>" placeholder="07XX XXX XXX"></label>
            <label class="va-profile-form-group"><span class="va-profile-label-field">WhatsApp (optional)</span>
                <input class="va-profile-input" name="whatsapp" maxlength="20" value="<?= $spH($shopProfile['whatsapp'] ?? '') ?>" placeholder="Same as phone if blank"></label>
            <label class="va-profile-form-group"><span class="va-profile-label-field">County</span>
                <input class="va-profile-input" name="county" maxlength="60" required value="<?= $spH($shopProfile['county'] ?? '') ?>" placeholder="e.g. Nakuru"></label>
            <label class="va-profile-form-group"><span class="va-profile-label-field">Town (optional)</span>
                <input class="va-profile-input" name="town" maxlength="80" value="<?= $spH($shopProfile['town'] ?? '') ?>" placeholder="e.g. Njoro"></label>
            <label class="va-profile-form-group va-profile-full"><span class="va-profile-label-field">Bio (optional)</span>
                <textarea class="va-profile-input" name="bio" rows="2" maxlength="500" placeholder="What you sell, delivery options, opening hours..."><?= $spH($shopProfile['bio'] ?? '') ?></textarea></label>
            <div class="va-profile-full va-profile-button-area" style="margin-top:0">
                <button class="va-profile-btn" type="submit">Save shop profile</button>
            </div>
        </form>
        <p class="va-profile-hint">Manage incoming orders on the <a href="seller_orders.php">Produce Requests</a> page &mdash; buyer requests and store orders both appear there.</p>
        </div>
    </details>

<?php if ($result->num_rows > 0): ?>

    <div class="listings">


<?php while ($row = $result->fetch_assoc()): ?>


        <div class="va-profile-card">
            <?php
            $rowExtras = [];
            try {
                $reSt = $conn->prepare('SELECT id, image_url FROM mp_listing_images WHERE listing_id = ? ORDER BY sort_order, id LIMIT 8');
                if ($reSt) {
                    $reSt->bind_param('i', $row['id']);
                    $reSt->execute();
                    $reRes = $reSt->get_result();
                    while ($reRes && ($reRow = $reRes->fetch_assoc())) { $rowExtras[] = $reRow; }
                    $reSt->close();
                }
            } catch (Throwable $e) { /* gallery table optional until setup runs */ }
            ?>
            <?php if ($rowExtras): ?>
            <div class="va-profile-label" style="margin-bottom:6px">EXTRA PHOTOS (<?= count($rowExtras) ?>)</div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:12px">
                <?php foreach ($rowExtras as $reRow): ?>
                <div style="text-align:center">
                    <img src="<?= htmlspecialchars((string)$reRow['image_url'], ENT_QUOTES, 'UTF-8') ?>" alt="" style="width:72px;height:72px;object-fit:cover;border-radius:10px;border:1px solid var(--va-border)">
                    <form action="auth/remove_listing_photo.php" method="POST" style="margin:2px 0 0">
                        <?= vayuma_csrf_field() ?>
                        <input type="hidden" name="photo_id" value="<?= (int)$reRow['id'] ?>">
                        <button type="submit" style="font-size:11px;color:#b3261e;background:none;border:none;cursor:pointer;padding:2px 0">Remove</button>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php if (trim((string)($row['image'] ?? '')) !== ''): ?>
            <img class="listing-photo" src="<?= htmlspecialchars((string)$row['image'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars((string)$row['produce_name'], ENT_QUOTES, 'UTF-8') ?>" loading="lazy" data-listing-image>
            <?php else: ?>
            <div class="listing-photo listing-photo--empty" aria-hidden="true"><svg viewBox="0 0 48 48" focusable="false"><path d="M37 9C23 9 12 14 10 25c-1 7 4 12 11 11 11-2 16-13 16-27ZM11 37c5-8 11-14 19-20"/></svg></div>
            <?php endif; ?>
            <h3>

                <?php echo htmlspecialchars(
                    $row["produce_name"]
                ); ?>

            </h3>
            <?php
            $myTrustStatus = $myVerifyStatus ?? 'unverified';
            $myTrustLabel = $myVerifyStatus === 'verified' ? 'Verified' : ($myVerifyStatus === 'pending' ? 'Verification pending' : 'Verification not started');
            $trust_status = $myTrustStatus;
            $trust_label = $myTrustLabel;
            require __DIR__ . '/includes/trust_badge.php';
            ?>

            <div class="category">

                <?= htmlspecialchars($listingCategoryLabel((string)$row['category']), ENT_QUOTES, 'UTF-8') ?>

            </div>

            <p class="listing-status">
                <?= htmlspecialchars($listingText('Status:', 'Hali:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= htmlspecialchars(match ((string)($row['status'] ?? 'unknown')) { 'available' => $listingText('In stock', 'Ipo stoo'), 'paused' => $listingText('Paused', 'Imesitishwa'), 'removed' => $listingText('Removed', 'Imeondolewa'), default => ucfirst(str_replace('_', ' ', (string)($row['status'] ?? 'unknown'))) }, ENT_QUOTES, 'UTF-8') ?></strong>
                <?php if ((int)($row['pending_requests'] ?? 0) > 0): ?>
                    · <strong><?= (int)$row['pending_requests'] ?></strong> <?= htmlspecialchars($listingText('pending requests', 'maombi yanayosubiri'), ENT_QUOTES, 'UTF-8') ?>
                <?php endif; ?>
            </p>

            <div class="quantity">

                <small>
                    <?= htmlspecialchars(($row['status'] ?? '') === 'available' ? $listingText('Stock available', 'Kiasi kilichopo') : $listingText('Quantity recorded', 'Kiasi kilichorekodiwa'), ENT_QUOTES, 'UTF-8') ?>
                </small>

                <strong>

                    <?php echo number_format(
                        $row["quantity"],
                        2
                    ); ?>

                    <?php echo htmlspecialchars(
                        $row["unit"]
                    ); ?>

                </strong>

            </div>

            <?php
            $stockValue = (float)($row['quantity'] ?? 0);
            $stockClass = $stockValue <= 0 ? 'is-sold' : ($stockValue <= 3 ? 'is-low' : 'is-stock');
            $stockLabel = $stockValue <= 0
                ? $listingText('Sold out', 'Imeisha')
                : ($stockValue <= 3
                    ? $listingText('Low stock', 'Bidhaa imebaki kidogo')
                    : $listingText('In stock', 'Ipo stoo'));
            ?>
            <span class="listing-stock-badge <?= $stockClass ?>"><?= htmlspecialchars($stockLabel . ($stockValue > 0 ? ': ' . rtrim(rtrim(number_format($stockValue, 2, '.', ''), '0'), '.') . ' ' . (string)$row['unit'] : ''), ENT_QUOTES, 'UTF-8') ?></span>


            <div class="detail">

                <span>
                    <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-money"/></svg> <?= htmlspecialchars($listingText('Price', 'Bei'), ENT_QUOTES, 'UTF-8') ?>
                </span>

                <strong>

                    KES
                    <?php echo number_format(
                        $row["price_per_unit"],
                        2
                    ); ?>

                    /
                    <?php echo htmlspecialchars(
                        $row["unit"]
                    ); ?>

                </strong>

            </div>


            <div class="detail">

                <span>
                    <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg> <?= htmlspecialchars($listingText('Pickup location', 'Eneo la kuchukua'), ENT_QUOTES, 'UTF-8') ?>
                </span>

                <strong>

                    <?php echo htmlspecialchars(
                        $row["location"]
                    ); ?>

                </strong>

            </div>


            <?php
            $listingNote = (string)($row['description'] ?? '');
            $listingCanDeliver = preg_match('/^\[Delivery: can deliver\]\s*/i', $listingNote) === 1;
            if ($listingCanDeliver) $listingNote = preg_replace('/^\[Delivery: can deliver\]\s*/i', '', $listingNote) ?? $listingNote;
            ?>
            <?php if ($listingCanDeliver): ?><span class="listing-stock-badge is-stock"><?= htmlspecialchars($listingText('Can deliver', 'Anaweza kupeleka'), ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
            <?php if ($listingNote !== ''): ?>

            <p>

                <?= nl2br(htmlspecialchars($listingNote, ENT_QUOTES, 'UTF-8')) ?>

            </p>

            <?php endif; ?>


            <?php $mpStatus = (string)($row['status'] ?? ''); ?>
            <?php if (in_array($mpStatus, ['available', 'paused'], true)): ?>
            <div class="listing-manage">
                <a class="listing-edit-full" href="add_produce.php?edit=<?= (int)$row['id'] ?>" data-busy-label="<?= htmlspecialchars($listingText('Opening editor…', 'Inafungua hariri…'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($listingText('Edit listing', 'Hariri tangazo'), ENT_QUOTES, 'UTF-8') ?></a>
                <?php /* Step 5C: owner management — quantity/price updates, pause, reactivate. Each action is a
                         separate guarded POST (auth/update_listing.php validates ownership, CSRF and values). */ ?>
                <form action="auth/update_listing.php" method="POST" class="listing-edit-form" data-stock-form>
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="listing_id" value="<?= (int)$row['id'] ?>">
                    <input type="hidden" name="action" value="update">
                    <label class="listing-edit-label"><?= htmlspecialchars($listingText('Stock available', 'Kiasi kilichopo'), ENT_QUOTES, 'UTF-8') ?>
                      <div class="listing-quick-stock">
                        <button type="button" data-stock-step="-1" aria-label="<?= htmlspecialchars($listingText('Decrease stock by one', 'Punguza bidhaa moja'), ENT_QUOTES, 'UTF-8') ?>">−</button>
                        <input class="listing-edit-input" type="number" inputmode="decimal" name="quantity" value="<?= htmlspecialchars(number_format((float)$row['quantity'], 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>" min="0" step="0.01" data-stock-value>
                        <button type="button" data-stock-step="1" aria-label="<?= htmlspecialchars($listingText('Increase stock by one', 'Ongeza bidhaa moja'), ENT_QUOTES, 'UTF-8') ?>">+</button>
                        <button type="button" class="listing-stock-zero" data-stock-zero><?= htmlspecialchars($listingText('Sold out', 'Imeisha'), ENT_QUOTES, 'UTF-8') ?></button>
                      </div>
                    </label>
                    <label class="listing-edit-label"><?= htmlspecialchars($listingText('Price (KES)', 'Bei (KES)'), ENT_QUOTES, 'UTF-8') ?> <input class="listing-edit-input" type="text" inputmode="decimal" name="price_per_unit" placeholder="<?= htmlspecialchars(number_format((float)$row['price_per_unit'], 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>" maxlength="12"></label>
                    <button type="submit" class="remove-button" data-busy-label="<?= htmlspecialchars($listingText('Saving…', 'Inahifadhi…'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($listingText('Save stock and price', 'Hifadhi kiasi na bei'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
                <?php if ($mpStatus === 'available'): ?>
                <form action="auth/update_listing.php" method="POST">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="listing_id" value="<?= (int)$row['id'] ?>">
                    <input type="hidden" name="action" value="pause">
                    <button type="submit" class="remove-button" data-busy-label="<?= htmlspecialchars($listingText('Pausing…', 'Inasitisha…'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($listingText('Pause listing', 'Sitisha tangazo'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
                <form action="auth/remove_produce.php" method="POST" data-listing-delete>
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="listing_id" value="<?= (int)$row['id'] ?>">
                    <button type="submit" class="remove-button"><?= htmlspecialchars($listingText('Remove listing', 'Ondoa tangazo'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
                <?php else: ?>
                <form action="auth/update_listing.php" method="POST">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="listing_id" value="<?= (int)$row['id'] ?>">
                    <input type="hidden" name="action" value="activate">
                    <button type="submit" class="remove-button" data-busy-label="<?= htmlspecialchars($listingText('Publishing…', 'Inachapisha…'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($listingText('Reactivate listing', 'Washa tangazo tena'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
                <?php endif; ?>
            </div>
            <?php endif; ?>

        </div>


<?php endwhile; ?>


    </div>


<?php else: ?>


    <div class="empty">

        <h3>
            <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-crops"/></svg> <?= htmlspecialchars($listingText('No listings yet', 'Bado hakuna matangazo'), ENT_QUOTES, 'UTF-8') ?>
        </h3>

        <p>
            <?= htmlspecialchars($listingText("You haven't listed anything yet. Add stock and buyers can find it in the marketplace.", 'Bado hujaorodhesha bidhaa. Ongeza kiasi ili wanunuzi wakipate sokoni.'), ENT_QUOTES, 'UTF-8') ?>
        </p>

        <a
            href="add_produce.php"
            class="add-button"
        ><?= htmlspecialchars($listingText('+ List your first produce', '+ Orodhesha zao lako la kwanza'), ENT_QUOTES, 'UTF-8') ?></a>

    </div>


<?php endif; ?>


    <a
        href="market_connect.php"
        class="back"
    >

        <svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg><?= htmlspecialchars($listingText('Back to marketplace', 'Rudi sokoni'), ENT_QUOTES, 'UTF-8') ?>

    </a>


</main>

<dialog class="listing-delete-dialog" id="listingDeleteDialog" aria-labelledby="listingDeleteTitle">
  <h2 id="listingDeleteTitle" data-delete-title></h2>
  <p data-delete-body></p>
  <div class="listing-delete-dialog__actions">
    <button type="button" data-delete-cancel><?= htmlspecialchars($listingText('Keep listing', 'Acha tangazo'), ENT_QUOTES, 'UTF-8') ?></button>
    <button type="button" data-confirm-delete><?= htmlspecialchars($listingText('Remove listing', 'Ondoa tangazo'), ENT_QUOTES, 'UTF-8') ?></button>
  </div>
</dialog>

<script src="assets/js/vayuma-language.js?v=language-6" defer></script>
<script src="assets/js/produce-listings.js?v=1" defer></script>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
</body>

</html>
