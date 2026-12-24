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


/* ==============================
   GET FARMER LISTINGS
============================== */

/*
| Requests against each listing, counted across whichever order tables this host has.
|--------------------------------------------------------------------------
| A store that migrated mid-life keeps its older requests in `orders` (keyed by
| produce_listing_id) and its new ones in mp_orders (keyed by listing_id). Counting only one of the
| two under-reports the farmer's pending requests, so each table is counted and the totals added.
| With no order table at all the expression is a literal 0, which is true, rather than a query that
| cannot run.
*/
require_once __DIR__ . '/lib/market_orders.php';
$pendingParts = [];
foreach (vayuma_mo_order_sources($conn) as $orderTable) {
    $listingColumn = $orderTable === 'mp_orders' ? 'listing_id' : 'produce_listing_id';
    $pendingParts[] = "(SELECT COUNT(*) FROM $orderTable o WHERE o.$listingColumn = pl.id AND o.status = 'pending')";
}
$pendingExpr = $pendingParts === [] ? '0' : implode(' + ', $pendingParts);

$sql = "
    SELECT pl.*,
           " . $pendingExpr . " AS pending_requests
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
<style>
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

<body>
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
                <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-crops"/></svg> My Produce
            </h2>

            <p>
                Manage your listings and see which produce is available in the VAYUMA marketplace.
            </p>

        </div>


        <a
            href="add_produce.php"
            class="add-button"
        >

            + List Produce

        </a>

    </div>


<?php if ($listingSuccess): ?>

    <div class="success" role="status">

        Your produce listing is now published and available to buyers.

    </div>

<?php endif; ?>
<?php if ($listingNotice !== ''): ?>
    <div class="success" role="status"><?= htmlspecialchars($listingNotice, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>
<?php if ($listingSuccess): ?>
    <div class="success" role="status">Listing saved to the marketplace.</div>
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
    <section class="va-profile-card" id="shop" style="margin-bottom:var(--va-space-6)">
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
    </section>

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

                <?php echo htmlspecialchars(
                    $row["category"]
                ); ?>

            </div>

            <p class="listing-status">
                Status: <strong><?= htmlspecialchars(ucfirst(str_replace('_', ' ', (string)($row['status'] ?? 'unknown'))), ENT_QUOTES, 'UTF-8') ?></strong>
                <?php if ((int)($row['pending_requests'] ?? 0) > 0): ?>
                    · <strong><?= (int)$row['pending_requests'] ?></strong> pending request<?= (int)$row['pending_requests'] === 1 ? '' : 's' ?> awaiting your response
                <?php endif; ?>
            </p>

            <div class="quantity">

                <small>
                    <?= ($row['status'] ?? '') === 'available' ? 'Available Quantity' : 'Quantity Recorded' ?>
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


            <div class="detail">

                <span>
                    <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-money"/></svg> Price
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
                    <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg> Location
                </span>

                <strong>

                    <?php echo htmlspecialchars(
                        $row["location"]
                    ); ?>

                </strong>

            </div>


            <?php if (!empty($row["harvest_date"])): ?>

            <div class="detail">

                <span>
                    <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg> Harvest
                </span>

                <strong>

                    <?php echo htmlspecialchars(
                        $row["harvest_date"]
                    ); ?>

                </strong>

            </div>

            <?php endif; ?>


            <?php if (!empty($row["description"])): ?>

            <p>

                <?php echo nl2br(
                    htmlspecialchars(
                        $row["description"]
                    )
                ); ?>

            </p>

            <?php endif; ?>


            <?php $mpStatus = (string)($row['status'] ?? ''); ?>
            <?php if (in_array($mpStatus, ['available', 'paused'], true)): ?>
            <div class="listing-manage">
                <?php /* Step 5C: owner management — quantity/price updates, pause, reactivate. Each action is a
                         separate guarded POST (auth/update_listing.php validates ownership, CSRF and values). */ ?>
                <form action="auth/update_listing.php" method="POST" class="listing-edit-form">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="listing_id" value="<?= (int)$row['id'] ?>">
                    <input type="hidden" name="action" value="update">
                    <label class="listing-edit-label">Update quantity <input class="listing-edit-input" type="text" inputmode="decimal" name="quantity" placeholder="<?= htmlspecialchars(number_format((float)$row['quantity'], 2, '.', ''), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string)$row['unit'], ENT_QUOTES, 'UTF-8') ?>" maxlength="12"></label>
                    <label class="listing-edit-label">Update price (KES) <input class="listing-edit-input" type="text" inputmode="decimal" name="price_per_unit" placeholder="<?= htmlspecialchars(number_format((float)$row['price_per_unit'], 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>" maxlength="12"></label>
                    <button type="submit" class="remove-button" data-busy-label="Saving listing…">Save changes</button>
                </form>
                <?php if ($mpStatus === 'available'): ?>
                <form action="auth/update_listing.php" method="POST">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="listing_id" value="<?= (int)$row['id'] ?>">
                    <input type="hidden" name="action" value="pause">
                    <button type="submit" class="remove-button" data-busy-label="Pausing…">Pause listing</button>
                </form>
                <form action="auth/remove_produce.php" method="POST" onsubmit="return confirm('Remove this produce listing from the marketplace?');">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="listing_id" value="<?= (int)$row['id'] ?>">
                    <button type="submit" class="remove-button">Remove Listing</button>
                </form>
                <?php else: ?>
                <form action="auth/update_listing.php" method="POST">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="listing_id" value="<?= (int)$row['id'] ?>">
                    <input type="hidden" name="action" value="activate">
                    <button type="submit" class="remove-button" data-busy-label="Publishing…">Reactivate on marketplace</button>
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
            <svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-crops"/></svg> No Produce Listed Yet
        </h3>

        <p>
            You haven't listed any produce yet.
            Add available produce and it will appear in the marketplace for buyers.
        </p>

        <a
            href="add_produce.php"
            class="add-button"
        >

            + List Your First Produce

        </a>

    </div>


<?php endif; ?>


    <a
        href="market_connect.php"
        class="back"
    >

        <svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>Back to Market Connect

    </a>


</main>

<script src="assets/js/vayuma-language.js?v=language-5" defer></script>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
</body>

</html>