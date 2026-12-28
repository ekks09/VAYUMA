<?php
/**
 * VAYUMA — List / Edit Produce (storefront design).
 * One form for creating AND editing produce listings:
 *   add_produce.php            → create
 *   add_produce.php?edit=<id>  → owner-only edit of an existing listing
 * Registered farmers list what they have in stock in four required fields
 * (name, category, quantity + unit, price). Location is pre-filled from the
 * farmer's own farm/profile and can be edited in one tap. Photos: one main
 * shot plus up to four gallery photos, validated client-side before upload.
 */
session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/offline_sync.php';

if (
    !isset($_SESSION["user_id"]) ||
    !isset($_SESSION["logged_in"]) ||
    $_SESSION["logged_in"] !== true
) {
    header("Location: login.php");
    exit;
}

require_once __DIR__ . '/lib/farmer_verification.php';
$farmerVerified = vayuma_farmer_is_verified($conn, (int)$_SESSION['user_id']);

$full_name = $_SESSION["full_name"] ?? "Farmer";
$listingSw = function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw();
$listingText = static fn(string $en, string $sw): string => $listingSw ? $sw : $en;
$listingCategoryLabel = static function (string $name) use ($listingSw): string {
    if (!$listingSw) return $name;
    return match (mb_strtolower(trim($name))) {
        'vegetables', 'vegetable' => 'Mboga', 'fruits', 'fruit' => 'Matunda',
        'grains', 'grain', 'cereals' => 'Nafaka', 'legumes', 'pulses' => 'Mikunde',
        'dairy' => 'Maziwa', 'poultry' => 'Kuku', 'livestock' => 'Mifugo',
        'other' => 'Nyingine', default => $name,
    };
};
$listingError = (string)($_SESSION['produce_listing_error'] ?? '');
unset($_SESSION['produce_listing_error']);
$listingOld = is_array($_SESSION['produce_listing_old'] ?? null) ? $_SESSION['produce_listing_old'] : [];
unset($_SESSION['produce_listing_old']);
$categories = [];
$categoryLoadError = false;

try {
    $catStmt = $conn->prepare('SELECT id, name FROM produce_categories WHERE is_active = 1 ORDER BY sort_order ASC, name ASC');
    if (!$catStmt) {
        throw new mysqli_sql_exception('Unable to prepare produce categories lookup.');
    }
    $catStmt->execute();
    $catResult = $catStmt->get_result();
    while ($catRow = $catResult->fetch_assoc()) {
        $categories[] = $catRow;
    }
    $catStmt->close();
} catch (mysqli_sql_exception $exception) {
    error_log('Produce category lookup failed: ' . $exception->getMessage());
    $categoryLoadError = true;
}

$apHasAvail = false;
try {
    $apRes = $conn->query("SHOW COLUMNS FROM produce_listings LIKE 'availability'");
    if ($apRes) { $apHasAvail = $apRes->num_rows > 0; $apRes->close(); }
} catch (Throwable $e) { $apHasAvail = false; }

/* ── Edit mode ────────────────────────────────────────────────────────────────
   ?edit=<id> loads one of THIS farmer's own listings. Non-owners (or unknown
   ids) are bounced back to My Produce — the id alone never grants access. */
$editListing = null;
$editPhotos = [];
$editListingId = isset($_GET['edit']) && is_string($_GET['edit']) && ctype_digit($_GET['edit']) ? (int)$_GET['edit'] : 0;
if ($editListingId > 0) {
    try {
        $editUserId = (int)$_SESSION['user_id'];
        $editSql = 'SELECT id, produce_name, category_id, quantity, unit, price_per_unit, location, ' . ($apHasAvail ? 'availability, ' : '') . 'harvest_date, description, image, status FROM produce_listings WHERE id = ? AND farmer_id = ? LIMIT 1';
        $editStmt = $conn->prepare($editSql);
        if ($editStmt) {
            $editStmt->bind_param('ii', $editListingId, $editUserId);
            $editStmt->execute();
            $editListing = $editStmt->get_result()->fetch_assoc() ?: null;
            $editStmt->close();
        }
        if ($editListing) {
            $phStmt = $conn->prepare('SELECT id, image_url FROM mp_listing_images WHERE listing_id = ? ORDER BY sort_order ASC, id ASC');
            if ($phStmt) {
                $phStmt->bind_param('i', $editListingId);
                $phStmt->execute();
                $phRes = $phStmt->get_result();
                while ($phRow = $phRes->fetch_assoc()) {
                    $editPhotos[] = $phRow;
                }
                $phStmt->close();
            }
        } else {
            $_SESSION['produce_listing_error'] = 'That listing was not found on your account.';
            header('Location: my_produce.php');
            exit;
        }
    } catch (Throwable $e) {
        error_log('Listing edit load failed: ' . $e->getMessage());
        $_SESSION['produce_listing_error'] = 'The listing could not be loaded right now. Please try again.';
        header('Location: my_produce.php');
        exit;
    }
}

/* ?crop=<id> (next step "List harvest"): prefill the produce name from one of
   this farmer's own crop records. Only a positive integer is accepted and the
   name comes from the database, never from the URL. */
$prefillProduceName = $listingOld['produce_name'] ?? ($editListing['produce_name'] ?? '');
$prefillCropId = !$editListing && isset($_GET['crop']) && is_string($_GET['crop']) && ctype_digit($_GET['crop']) ? (int)$_GET['crop'] : 0;
if ($prefillCropId > 0) {
    try {
        $prefillStmt = $conn->prepare('SELECT fc.crop_name FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE fc.id = ? AND f.user_id = ? LIMIT 1');
        if ($prefillStmt) {
            $prefillUserId = (int)$_SESSION['user_id'];
            $prefillStmt->bind_param('ii', $prefillCropId, $prefillUserId);
            if ($prefillStmt->execute()) {
                $prefillProduceName = mb_substr((string)($prefillStmt->get_result()->fetch_assoc()['crop_name'] ?? ''), 0, 100);
            }
            $prefillStmt->close();
        }
    } catch (Throwable $e) {
        $prefillProduceName = '';
    }
}
/* ?crop=<name> (dashboard crop tile "Sell"): match the name against this
   farmer's own crop records. The name is a lookup key only — the value shown
   in the form still comes from the database, never straight from the URL. */
if ($prefillProduceName === '' && !$editListing && isset($_GET['crop']) && is_string($_GET['crop'])) {
    $prefillCropName = trim($_GET['crop']);
    if ($prefillCropName !== '' && mb_strlen($prefillCropName) <= 100) {
        try {
            $prefillStmt = $conn->prepare('SELECT fc.crop_name FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE f.user_id = ? AND fc.crop_name = ? LIMIT 1');
            if ($prefillStmt) {
                $prefillUserId = (int)$_SESSION['user_id'];
                $prefillStmt->bind_param('is', $prefillUserId, $prefillCropName);
                if ($prefillStmt->execute()) {
                    $prefillProduceName = mb_substr((string)($prefillStmt->get_result()->fetch_assoc()['crop_name'] ?? ''), 0, 100);
                }
                $prefillStmt->close();
            }
        } catch (Throwable $e) {
            $prefillProduceName = '';
        }
    }
}

/* ── Location pre-fill ────────────────────────────────────────────────────────
   One less question to answer: the county comes from the farmer's own farm
   location or stakeholder profile. The field stays editable — the server
   falls back to this same chain when the farmer clears it. */
$prefillLocation = trim((string)($editListing['location'] ?? ''));
if ($prefillLocation === '') {
    try {
        $locUserId = (int)$_SESSION['user_id'];
        $locStmt = $conn->prepare("SELECT fl.county_name FROM farms f INNER JOIN farm_locations fl ON fl.farm_id = f.id WHERE f.user_id = ? AND f.status = 'active' AND fl.county_name <> '' ORDER BY f.id ASC LIMIT 1");
        if ($locStmt) {
            $locStmt->bind_param('i', $locUserId);
            if ($locStmt->execute()) {
                $prefillLocation = trim((string)($locStmt->get_result()->fetch_assoc()['county_name'] ?? ''));
            }
            $locStmt->close();
        }
        if ($prefillLocation === '') {
            $profStmt = $conn->prepare("SELECT location FROM stakeholder_profiles WHERE user_id = ? AND location IS NOT NULL AND location <> '' LIMIT 1");
            if ($profStmt) {
                $profStmt->bind_param('i', $locUserId);
                if ($profStmt->execute()) {
                    $prefillLocation = mb_substr(trim((string)($profStmt->get_result()->fetch_assoc()['location'] ?? '')), 0, 100);
                }
                $profStmt->close();
            }
        }
    } catch (Throwable $e) {
        $prefillLocation = '';
    }
}
if (isset($listingOld['location']) && is_string($listingOld['location'])) $prefillLocation = $listingOld['location'];

$isEdit = $editListing !== null;
$editAvailability = (string)($editListing['availability'] ?? 'ready');
$editDescription = (string)($listingOld['description'] ?? ($editListing['description'] ?? ''));
$editDeliveryOption = (string)($listingOld['delivery_option'] ?? 'pickup');
if (preg_match('/^\[Delivery: can deliver\]\s*/i', $editDescription)) {
    $editDeliveryOption = 'delivery';
    $editDescription = preg_replace('/^\[Delivery: can deliver\]\s*/i', '', $editDescription) ?? $editDescription;
}
$editImage = trim((string)($editListing['image'] ?? ''));
$editStatus = (string)($editListing['status'] ?? 'available');
?>
<!DOCTYPE html>
<html lang="<?= vayuma_html_lang() ?>">

<head><?php require __DIR__ . '/includes/pwa.php'; ?>

<meta charset="UTF-8">

<meta name="viewport"
      content="width=device-width, initial-scale=1.0, interactive-widget=resizes-content">

<title><?= $isEdit ? 'Edit Listing' : 'List Produce' ?> | VAYUMA Agri Store</title>

<link rel="stylesheet" href="assets/css/storefront.css?v=20261228-listing-mobile-1">
<style>
/* Listing form on the storefront design system (same family as the browse
   page). Scoped under .mkt-form so nothing leaks into other pages. */
.mkt-form-page { padding-bottom: calc(24px + env(safe-area-inset-bottom)); }
.mkt-form-wrap { max-width: 760px; margin: 0 auto; }
.mkt-form-card {
  background: linear-gradient(180deg, rgba(255,255,255,0.055), rgba(255,255,255,0.02));
  border: 1px solid rgba(255,255,255,0.09);
  border-radius: 20px; padding: 20px 18px; margin-top: 14px;
}
@media (min-width: 720px) { .mkt-form-card { padding: 26px 26px; } }
.mkt-form-card__lede { color: rgba(234,247,239,0.72); font-size: 14px; line-height: 1.55; margin: 4px 0 0; }
.mkt-form-grid { display: flex; flex-direction: column; gap: 16px; margin-top: 16px; }
.mkt-photo-field { order: -1; }
.mkt-stock-fields { display: grid; grid-template-columns: minmax(0,1fr) minmax(0,1fr); gap: 10px; }
.mkt-stock-fields > .mkt-field { min-width: 0; }
.mkt-field__error { color: #FDA4AF; font-size: 12px; font-weight: 650; line-height: 1.4; }
.mkt-input[aria-invalid="true"] { border-color: #F87171; box-shadow: 0 0 0 3px rgba(248,113,113,.12); }
.mkt-delivery-choice { display: flex; flex-wrap: wrap; gap: 8px; margin: 0; padding: 0; border: 0; }
.mkt-delivery-choice legend { width: 100%; margin-bottom: 2px; color: rgba(234,247,239,.85); font-size: 12.5px; font-weight: 700; }
.mkt-delivery-choice label { min-height: 44px; display: inline-flex; align-items: center; gap: 7px; padding: 7px 12px; border: 1px solid rgba(52,211,153,.3); border-radius: 999px; color: #D1FAE5; background: rgba(52,211,153,.08); font-size: 13px; }
.mkt-delivery-choice input { accent-color: #10B981; }
.mkt-field { display: flex; flex-direction: column; gap: 6px; }
.mkt-field > label { font-size: 12.5px; font-weight: 700; letter-spacing: 0.02em; color: rgba(234,247,239,0.85); }
.mkt-field > label .mkt-field__opt { color: rgba(234,247,239,0.45); font-weight: 600; }
.mkt-input {
  width: 100%; min-height: 48px; padding: 12px 14px; font: inherit; color: #EAf7ef;
  background: rgba(4, 22, 14, 0.55); border: 1px solid rgba(255,255,255,0.14); border-radius: 12px;
}
.mkt-input::placeholder { color: rgba(234,247,239,0.35); }
.mkt-input:focus { outline: none; border-color: #34D399; box-shadow: 0 0 0 3px rgba(52, 211, 153, 0.16); }
select.mkt-input { appearance: none; -webkit-appearance: none; background-image: linear-gradient(45deg, transparent 50%, rgba(234,247,239,0.6) 50%), linear-gradient(135deg, rgba(234,247,239,0.6) 50%, transparent 50%); background-position: calc(100% - 20px) 55%, calc(100% - 14px) 55%; background-size: 6px 6px, 6px 6px; background-repeat: no-repeat; }
.mkt-field__hint { font-size: 12px; color: rgba(234,247,239,0.45); line-height: 1.45; }
.mkt-price-wrap { position: relative; }
.mkt-price-wrap .mkt-input { padding-left: 52px; }
.mkt-price-wrap::before { content: 'KES'; position: absolute; left: 14px; top: 50%; transform: translateY(-50%); font-size: 13px; font-weight: 800; color: #34D399; letter-spacing: 0.04em; pointer-events: none; }
.mkt-chips { display: flex; flex-wrap: wrap; gap: 8px; }
.mkt-chip {
  min-height: 38px; padding: 7px 14px; border-radius: 999px; font: inherit; font-size: 13px; font-weight: 700;
  color: #34D399; background: rgba(52, 211, 153, 0.10); border: 1px solid rgba(52, 211, 153, 0.30); cursor: pointer;
}
.mkt-chip:active { transform: scale(0.97); }
.mkt-chip[aria-pressed="true"] { background: #34D399; color: #052e1c; }
/* Photo screens: one honest strip — main shot + gallery, live previews. */
.mkt-photos { border: 1.5px dashed rgba(52, 211, 153, 0.35); border-radius: 16px; padding: 14px; background: rgba(52, 211, 153, 0.05); }
.mkt-photos__row { display: flex; gap: 10px; flex-wrap: wrap; }
.mkt-photos__tap {
  flex: 1 1 150px; min-height: 124px; display: inline-flex; flex-direction: column; align-items: center; justify-content: center; gap: 6px;
  border-radius: 12px; border: 1px solid rgba(255,255,255,0.12); background: rgba(4, 22, 14, 0.45);
  color: #34D399; font-weight: 700; font-size: 13px; cursor: pointer; text-align: center; padding: 10px;
}
.mkt-photos__tap svg { width: 22px; height: 22px; }
.mkt-photos__tap small { color: rgba(234,247,239,0.45); font-weight: 500; }
.mkt-photos__thumbs { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 10px; }
.mkt-photo-thumb { position: relative; width: 72px; height: 72px; border-radius: 12px; overflow: visible; }
.mkt-photo-thumb img { width: 100%; height: 100%; object-fit: cover; border-radius: 12px; border: 1px solid rgba(255,255,255,0.14); display: block; }
.mkt-photo-thumb__remove {
  position: absolute; top: -7px; right: -7px; width: 24px; height: 24px; border-radius: 50%;
  border: none; background: #E11D48; color: #fff; font-size: 14px; line-height: 1; cursor: pointer;
  display: inline-flex; align-items: center; justify-content: center; font-weight: 800;
}
.mkt-photo-thumb__tag { position: absolute; left: 4px; bottom: 4px; font-size: 9.5px; font-weight: 800; letter-spacing: 0.05em; padding: 2px 6px; border-radius: 999px; background: rgba(4,22,14,0.85); color: #34D399; }
.mkt-photos__error { margin-top: 10px; color: #FDA4AF; font-size: 12.5px; font-weight: 600; }
.mkt-photos__count { margin-top: 8px; font-size: 12px; color: rgba(234,247,239,0.5); }
/* Existing photos in edit mode, each removable server-side. */
.mkt-photo-thumb form { position: absolute; inset: 0; }
.mkt-submit {
  width: 100%; min-height: 52px; margin-top: 20px; border: none; border-radius: 14px; cursor: pointer;
  background: linear-gradient(135deg, #10B981, #059669); color: #052e1c; font: inherit; font-size: 16px; font-weight: 800; letter-spacing: 0.01em;
  box-shadow: 0 12px 28px -12px rgba(16, 185, 129, 0.55);
}
.mkt-submit:disabled { opacity: 0.55; cursor: not-allowed; }
.mkt-form-note { margin-top: 14px; font-size: 12.5px; color: rgba(234,247,239,0.55); line-height: 1.6; }
.mkt-form-note strong { color: #34D399; }
.mkt-form-error { background: rgba(225, 29, 72, 0.14); border: 1px solid rgba(225, 29, 72, 0.4); color: #FDA4AF; padding: 12px 14px; border-radius: 12px; font-size: 13.5px; font-weight: 600; margin-top: 12px; }
.mkt-more { margin-top: 16px; border: 1px solid rgba(255,255,255,0.10); border-radius: 14px; background: rgba(255,255,255,0.03); }
.mkt-more > summary { cursor: pointer; min-height: 48px; display: flex; align-items: center; padding: 0 14px; font-size: 13.5px; font-weight: 700; color: #34D399; }
.mkt-more__body { padding: 4px 14px 14px; display: grid; gap: 14px; }
.mkt-form-head { display: flex; align-items: center; gap: 10px; }
.mkt-form-head svg { width: 22px; height: 22px; color: #34D399; }
.mkt-status-pill { display: inline-flex; align-items: center; gap: 6px; margin-left: auto; font-size: 11.5px; font-weight: 800; letter-spacing: 0.05em; padding: 5px 10px; border-radius: 999px; }
.mkt-status-pill--live { background: rgba(52, 211, 153, 0.14); color: #34D399; border: 1px solid rgba(52, 211, 153, 0.35); }
.mkt-status-pill--paused { background: rgba(245, 158, 11, 0.14); color: #FCD34D; border: 1px solid rgba(245, 158, 11, 0.35); }
.add-produce-page .vayuma-ai-fab, .add-produce-page .vy-ai-fab, body[data-no-ai-fab] .vayuma-ai-fab { display: none !important; }
/* Mobile form fit: prevent intrinsic input width from escaping the card. */
html:has(body.add-produce-page), body.add-produce-page { width: 100%; max-width: 100%; overflow-x: clip; }
body.add-produce-page .mkt-form-page {
  box-sizing: border-box; width: 100%; max-width: 100%; padding: 0 0 calc(160px + env(safe-area-inset-bottom)) !important;
}
body.add-produce-page .mkt-form-wrap { width: 100%; min-width: 0; padding-inline: 12px; box-sizing: border-box; }
body.add-produce-page .mkt-form-card,
body.add-produce-page #produceForm,
body.add-produce-page .mkt-form-grid,
body.add-produce-page .mkt-stock-fields,
body.add-produce-page .mkt-field,
body.add-produce-page .mkt-price-wrap,
body.add-produce-page .mkt-photos { min-width: 0; max-width: 100%; box-sizing: border-box; }
body.add-produce-page .mkt-form-card { width: 100%; padding: 16px 14px; }
body.add-produce-page #produceForm :is(.mkt-input, textarea) {
  width: 100%; max-width: 100%; min-width: 0; box-sizing: border-box;
}
body.add-produce-page .mkt-stock-fields {
  display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; align-items: end; width: 100%;
}
body.add-produce-page .mkt-stock-fields .mkt-input { height: 48px; min-height: 48px; }
body.add-produce-page #unit { padding-right: 34px; }
body.add-produce-page .mkt-price-wrap { width: 100%; }
body.add-produce-page .mkt-price-wrap .mkt-input { padding-left: 52px; }
body.add-produce-page .mkt-photos { width: 100%; }
body.add-produce-page .mkt-photos input[type="file"][hidden] { display: none !important; }
body.add-produce-page .mkt-photos__row { min-width: 0; width: 100%; }
body.add-produce-page .mkt-photos__tap { width: 100%; max-width: 100%; min-width: 0; flex: 1 1 100%; box-sizing: border-box; }
body.add-produce-page .vy-offline-badge,
body.add-produce-page .vy-offline-badge--synced {
  color: #E2F1E8; background: #173D2A; border: 1px solid #3A7252;
}
body.add-produce-page .m-nav {
  left: 0 !important; right: 0 !important; bottom: 0 !important; width: 100% !important;
  border-radius: 16px 16px 0 0 !important; padding-bottom: env(safe-area-inset-bottom) !important;
  background: #0D1712 !important; border-color: rgba(207,232,214,.16) !important;
}
body.add-produce-page .m-nav .m-nav__label { display: block !important; }
body.add-produce-page .mkt-store-head {
  display: grid; grid-template-columns: 36px minmax(0,1fr) 40px auto;
  align-items: center; gap: 8px; min-width: 0;
}
body.add-produce-page .mkt-store-head__back { grid-column: 1; grid-row: 1; }
body.add-produce-page .mkt-store-head .mkt-cart-title {
  grid-column: 2; grid-row: 1; min-width: 0; margin: 0; overflow: hidden;
  font-size: 15px; text-overflow: ellipsis; white-space: nowrap;
}
body.add-produce-page .mkt-store-head__sell {
  grid-column: 3; grid-row: 1; display: inline-flex; width: 38px; height: 38px;
  align-items: center; justify-content: center; padding: 0; border-radius: 12px;
}
body.add-produce-page .mkt-store-head__lang { grid-column: 4; grid-row: 1; }
@media (max-width: 390px) {
  body.add-produce-page .mkt-form-card { padding-inline: 12px; }
  body.add-produce-page .mkt-stock-fields { gap: 8px; }
  body.add-produce-page .mkt-stock-fields .mkt-input { padding-inline: 10px; }
  body.add-produce-page #unit { padding-right: 30px; }
  body.add-produce-page .mkt-store-head { grid-template-columns: 34px minmax(0,1fr) 36px auto; gap: 6px; }
}
</style>

</head>

<body class="add-produce-page mkt-store" data-no-ai-fab>

<main class="va-page-main mkt-form-page" id="va-main-content">
  <div class="va-container mkt-form-wrap">

    <header class="mkt-store-head">
      <a class="mkt-store-head__back" href="<?= $isEdit ? 'my_produce.php' : 'market_connect.php' ?>" aria-label="Back">
        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>
      </a>
      <h1 class="mkt-cart-title"><?= htmlspecialchars($isEdit ? $listingText('Edit listing', 'Hariri tangazo') : $listingText('List your produce', 'Orodhesha mazao yako'), ENT_QUOTES, 'UTF-8') ?></h1>
      <a class="mkt-store-head__sell" href="cart.php" aria-label="My cart">
        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="21" r="1.6"/><circle cx="18" cy="21" r="1.6"/><path d="M2 3h3l2.6 12.4a1.5 1.5 0 0 0 1.5 1.2h8.4a1.5 1.5 0 0 0 1.5-1.2L21 7H6"/></svg>
      </a>
      <div class="mkt-store-head__lang"><?php vayuma_language_selector(true); ?></div>
    </header>

    <?php if ($listingError !== ''): ?>
      <div class="mkt-form-error" role="alert" aria-live="assertive"><?= htmlspecialchars($listingError, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($categoryLoadError): ?>
      <div class="mkt-form-error" role="alert"><?= htmlspecialchars($listingText('Produce categories are unavailable right now. Please refresh and try again.', 'Aina za mazao hazipatikani sasa. Pakia upya ujaribu tena.'), ENT_QUOTES, 'UTF-8') ?></div>
    <?php elseif (!$categories): ?>
      <div class="mkt-form-error" role="status"><?= htmlspecialchars($listingText('No produce categories are available right now. Please try again later.', 'Hakuna aina za mazao zinazopatikana sasa. Jaribu tena baadaye.'), ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <div class="mkt-form-card">
      <div class="mkt-form-head">
        <svg aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261218#va-icon-crops"/></svg>
        <h2 style="margin:0;font-size:18px;"><?= htmlspecialchars($isEdit ? $listingText('Update your listing', 'Sasisha tangazo lako') : $listingText('New listing', 'Tangazo jipya'), ENT_QUOTES, 'UTF-8') ?></h2>
        <?php if ($isEdit): ?>
          <span class="mkt-status-pill <?= $editStatus === 'paused' ? 'mkt-status-pill--paused' : 'mkt-status-pill--live' ?>"><?= htmlspecialchars(strtoupper($editStatus), ENT_QUOTES, 'UTF-8') ?></span>
        <?php endif; ?>
      </div>
      <p class="mkt-form-card__lede"><?= htmlspecialchars($isEdit
        ? $listingText('Update the essentials buyers see. Your current photo stays unless you replace it.', 'Sasisha taarifa muhimu zinazoonekana kwa wanunuzi. Picha ya sasa itabaki isipokuwa uibadilishe.')
        : $listingText('Add a photo, your available stock and price. You can change these details later.', 'Weka picha, bidhaa iliyopo na bei. Unaweza kubadilisha taarifa hizi baadaye.'), ENT_QUOTES, 'UTF-8') ?></p>

      <?php vayuma_offline_banner('add_produce', 'auth/save_produce_listing.php'); ?>

      <form
        action="auth/save_produce_listing.php"
        method="POST" enctype="multipart/form-data"
        <?= $isEdit ? '' : 'data-vy-offline="1" data-vy-offline-title="Produce listing"' ?>
        id="produceForm" novalidate>
        <?= vayuma_csrf_field() ?>
        <?php if ($isEdit): ?><input type="hidden" name="listing_id" value="<?= (int)$editListing['id'] ?>"><?php endif; ?>

        <div class="mkt-form-grid">

          <div class="mkt-field mkt-form__full">
            <label for="produce_name"><?= htmlspecialchars($listingText('Produce name', 'Jina la zao'), ENT_QUOTES, 'UTF-8') ?></label>
            <input
                type="text"
                id="produce_name"
                class="mkt-input"
                name="produce_name"
                value="<?= htmlspecialchars($prefillProduceName, ENT_QUOTES, 'UTF-8') ?>"
                placeholder="<?= htmlspecialchars($listingText('e.g. Fresh tomatoes', 'mf. Nyanya freshi'), ENT_QUOTES, 'UTF-8') ?>"
                required
                maxlength="100"
                aria-describedby="produce-name-error"
            >
            <div class="mkt-chips" data-chip-group="crop" role="group" aria-label="<?= htmlspecialchars(t('produce_chips_crops'), ENT_QUOTES, 'UTF-8') ?>">
                <?php foreach (['maize', 'beans', 'potatoes', 'tomatoes', 'kale', 'cabbage', 'avocado', 'milk', 'eggs'] as $chipKey): ?>
                <button type="button" class="mkt-chip" data-chip-value="<?= htmlspecialchars(t('produce_chip_' . $chipKey), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(t('produce_chip_' . $chipKey), ENT_QUOTES, 'UTF-8') ?></button>
                <?php endforeach; ?>
            </div>
            <?php /* Step 5C: suggestions come from THIS farmer's real crop records only —
                   never a global list, and never from URL parameters. */ ?>
            <datalist id="enterprise-options"></datalist>
            <span class="mkt-field__error" id="produce-name-error" data-error-for="produce_name" hidden></span>
          </div>

          <div class="mkt-field">
            <label for="category"><?= htmlspecialchars($listingText('Category', 'Aina ya zao'), ENT_QUOTES, 'UTF-8') ?></label>
            <select
                id="category"
                class="mkt-input"
                name="category_id"
                required
                aria-describedby="category-error"
            >
                <option value=""<?= !$isEdit && empty($listingOld['category_id']) ? ' selected' : '' ?>><?= htmlspecialchars($listingText('Choose a category', 'Chagua aina ya zao'), ENT_QUOTES, 'UTF-8') ?></option>
                <?php $apCatIndex = 0; foreach ($categories as $catRow): $apCatIndex++; ?>
                <option value="<?= (int)$catRow['id'] ?>"<?= (int)($listingOld['category_id'] ?? ($isEdit ? $editListing['category_id'] : 0)) === (int)$catRow['id'] ? ' selected' : '' ?>><?= htmlspecialchars($listingCategoryLabel((string)$catRow['name']), ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
            <span class="mkt-field__error" id="category-error" data-error-for="category_id" hidden></span>
          </div>

          <div class="mkt-stock-fields mkt-form__full">
            <label class="mkt-field" for="quantity">
              <span><?= htmlspecialchars($listingText('Stock available', 'Kiasi kilichopo'), ENT_QUOTES, 'UTF-8') ?></span>
              <input type="number" id="quantity" class="mkt-input" name="quantity" min="0.01" step="0.01" inputmode="decimal"
                placeholder="<?= htmlspecialchars($listingText('e.g. 25', 'mf. 25'), ENT_QUOTES, 'UTF-8') ?>"
                value="<?= htmlspecialchars((string)($listingOld['quantity'] ?? ($isEdit ? $editListing['quantity'] : '')), ENT_QUOTES, 'UTF-8') ?>" required aria-describedby="quantity-error">
              <span class="mkt-field__error" id="quantity-error" data-error-for="quantity" hidden></span>
            </label>
            <label class="mkt-field" for="unit">
              <span><?= htmlspecialchars($listingText('Unit', 'Kipimo'), ENT_QUOTES, 'UTF-8') ?></span>
              <select id="unit" class="mkt-input" name="unit" required aria-describedby="unit-error">
                <option value=""<?= !$isEdit && empty($listingOld['unit']) ? ' selected' : '' ?>><?= htmlspecialchars($listingText('Choose unit', 'Chagua kipimo'), ENT_QUOTES, 'UTF-8') ?></option>
                <?php
                $apUnits = ['kg' => 'kg', '50kg bag' => '50 kg bag', '90kg bag' => '90 kg bag', 'crate' => 'crate', 'bunch' => 'bunch', 'litre' => 'litre', 'piece' => 'piece'];
                $apCurrentUnit = (string)($listingOld['unit'] ?? ($isEdit ? $editListing['unit'] : ''));
                if ($apCurrentUnit !== '' && !isset($apUnits[$apCurrentUnit])) $apUnits[$apCurrentUnit] = $apCurrentUnit;
                foreach ($apUnits as $apUk => $apUl): ?>
                <option value="<?= htmlspecialchars($apUk, ENT_QUOTES, 'UTF-8') ?>"<?= $apCurrentUnit === $apUk ? ' selected' : '' ?>><?= htmlspecialchars($listingText($apUl, match ($apUk) { 'kg' => 'kg', '50kg bag' => 'mfuko wa kilo 50', '90kg bag' => 'mfuko wa kilo 90', 'crate' => 'kreti', 'bunch' => 'fungu', 'litre' => 'lita', 'piece' => 'kipande', default => $apUl }), ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
              </select>
              <span class="mkt-field__error" id="unit-error" data-error-for="unit" hidden></span>
            </label>
          </div>

          <div class="mkt-field">
            <label for="price_per_unit"><?= htmlspecialchars($listingText('Price per unit', 'Bei kwa kipimo'), ENT_QUOTES, 'UTF-8') ?></label>
            <div class="mkt-price-wrap">
                <input
                    type="number"
                    id="price_per_unit"
                    class="mkt-input"
                    name="price_per_unit"
                    min="0.01"
                    step="0.01"
                    placeholder="<?= htmlspecialchars($listingText('e.g. 80', 'mf. 80'), ENT_QUOTES, 'UTF-8') ?>"
                    value="<?= htmlspecialchars((string)($listingOld['price_per_unit'] ?? ($isEdit ? $editListing['price_per_unit'] : '')), ENT_QUOTES, 'UTF-8') ?>"
                    required
                    inputmode="decimal"
                    aria-describedby="price-error price-preview"
                >
            </div>
            <span class="mkt-field__hint" id="price-preview" data-price-preview><?= htmlspecialchars($listingText('Buyers pay the price you set for each unit.', 'Wanunuzi hulipa bei uliyoweka kwa kila kipimo.'), ENT_QUOTES, 'UTF-8') ?></span>
            <span class="mkt-field__error" id="price-error" data-error-for="price_per_unit" hidden></span>
          </div>

          <div class="mkt-field">
            <label for="location"><?= htmlspecialchars($listingText('Pickup location', 'Eneo la kuchukua'), ENT_QUOTES, 'UTF-8') ?> <span class="mkt-field__opt"><?= htmlspecialchars($listingText('auto-filled', 'limejazwa kiotomatiki'), ENT_QUOTES, 'UTF-8') ?></span></label>
            <input
                type="text"
                id="location"
                class="mkt-input"
                name="location"
                placeholder="<?= htmlspecialchars($listingText('e.g. Nakuru', 'mf. Nakuru'), ENT_QUOTES, 'UTF-8') ?>"
                value="<?= htmlspecialchars($prefillLocation, ENT_QUOTES, 'UTF-8') ?>"
                maxlength="100"
                required
                aria-describedby="location-error"
            >
            <span class="mkt-field__hint"><?= htmlspecialchars($listingText('Filled from your farm profile. Change it if pickup is elsewhere.', 'Imejazwa kutoka wasifu wa shamba lako. Badilisha ikiwa eneo la kuchukulia ni tofauti.'), ENT_QUOTES, 'UTF-8') ?></span>
            <span class="mkt-field__error" id="location-error" data-error-for="location" hidden></span>
          </div>

          <div class="mkt-field mkt-form__full mkt-photo-field">
            <label><?= htmlspecialchars($listingText('Product photo', 'Picha ya bidhaa'), ENT_QUOTES, 'UTF-8') ?></label>
            <div class="mkt-photos" data-photo-strip>
              <input type="file" id="image" name="image" accept="image/*" capture="environment" hidden>
              <div class="mkt-photos__row">
                <label for="image" class="mkt-photos__tap" data-photo-trigger>
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                  <?= htmlspecialchars(t('produce_photo_title'), ENT_QUOTES, 'UTF-8') ?>
                  <small><?= htmlspecialchars(t('produce_photo_hint'), ENT_QUOTES, 'UTF-8') ?></small>
                </label>
                <?php $apIsSw = function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw(); ?>
              </div>
              <?php if ($isEdit && ($editImage !== '' || $editPhotos)): ?>
              <div class="mkt-photos__thumbs" data-existing-thumbs>
                <?php if ($editImage !== ''): ?>
                <figure class="mkt-photo-thumb" data-existing-main>
                  <img src="<?= htmlspecialchars($editImage, ENT_QUOTES, 'UTF-8') ?>" alt="Current main photo">
                  <span class="mkt-photo-thumb__tag">MAIN</span>
                </figure>
                <?php endif; ?>
                <?php foreach ($editPhotos as $phRow): ?>
                <figure class="mkt-photo-thumb">
                  <img src="<?= htmlspecialchars((string)$phRow['image_url'], ENT_QUOTES, 'UTF-8') ?>" alt="Listing photo">
                  <form action="auth/remove_listing_photo.php" method="POST">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="photo_id" value="<?= (int)$phRow['id'] ?>">
                    <button type="submit" class="mkt-photo-thumb__remove" aria-label="Remove this photo">&times;</button>
                  </form>
                </figure>
                <?php endforeach; ?>
              </div>
              <p class="mkt-photos__count"><?= ($editImage !== '' ? 1 : 0) + count($editPhotos) ?> photo(s) on this listing — removing a gallery photo is instant; upload a new main photo above to replace the current one.</p>
              <?php endif; ?>
              <div class="mkt-photos__thumbs" data-new-thumbs></div>
              <p class="mkt-photos__error" data-photo-error hidden></p>
              <p class="mkt-photos__count" data-photo-count><?= htmlspecialchars($listingText($isEdit ? 'Take a new photo to replace the current one, or keep it as is.' : 'Take a photo now or choose one from your gallery. A photo is optional.', $isEdit ? 'Piga picha mpya kubadilisha ya sasa, au uiache kama ilivyo.' : 'Piga picha sasa au chagua kutoka kwenye simu. Picha si lazima.'), ENT_QUOTES, 'UTF-8') ?></p>
            </div>
          </div>

          <!-- Everything optional lives here; the essentials above never move. -->
          <details class="mkt-more mkt-form__full">
            <summary><?= htmlspecialchars($listingText('+ Add a short note (optional)', '+ Ongeza maelezo mafupi (si lazima)'), ENT_QUOTES, 'UTF-8') ?></summary>
            <div class="mkt-more__body">
              <fieldset class="mkt-delivery-choice">
                <legend><?= htmlspecialchars($listingText('Pickup or delivery?', 'Kuchukua au kupeleka?'), ENT_QUOTES, 'UTF-8') ?></legend>
                <label><input type="radio" name="delivery_option" value="pickup"<?= $editDeliveryOption === 'pickup' ? ' checked' : '' ?>> <?= htmlspecialchars($listingText('Farm pickup', 'Kuchukua shambani'), ENT_QUOTES, 'UTF-8') ?></label>
                <label><input type="radio" name="delivery_option" value="delivery"<?= $editDeliveryOption === 'delivery' ? ' checked' : '' ?>> <?= htmlspecialchars($listingText('I can deliver', 'Naweza kupeleka'), ENT_QUOTES, 'UTF-8') ?></label>
              </fieldset>
              <div class="mkt-field">
                  <label for="description"><?= htmlspecialchars($listingText('Short note', 'Maelezo mafupi'), ENT_QUOTES, 'UTF-8') ?></label>
                  <textarea
                      id="description"
                      class="mkt-input"
                      name="description"
                      rows="3"
                      placeholder="<?= htmlspecialchars($listingText('e.g. Freshly sorted, available near town', 'mf. Yamechaguliwa vizuri, karibu na mji'), ENT_QUOTES, 'UTF-8') ?>"
                  ><?= htmlspecialchars($editDescription, ENT_QUOTES, 'UTF-8') ?></textarea>
              </div>
            </div>
          </details>

          <div class="mkt-form__full">
            <button
                type="submit"
                class="mkt-submit"
                data-busy-label="<?= htmlspecialchars($isEdit ? $listingText('Saving changes…', 'Inahifadhi mabadiliko…') : $listingText('Publishing…', 'Inachapisha…'), ENT_QUOTES, 'UTF-8') ?>"
                <?= ($categoryLoadError || !$categories) ? 'disabled' : '' ?>
            >
                <?= htmlspecialchars($isEdit ? $listingText('Save changes', 'Hifadhi mabadiliko') : $listingText('Publish listing', 'Chapisha tangazo'), ENT_QUOTES, 'UTF-8') ?>
            </button>
          </div>

        </div>
      </form>

      <p class="mkt-form-note"><strong><?= htmlspecialchars($listingText('Tip:', 'Dokezo:'), ENT_QUOTES, 'UTF-8') ?></strong> <?= htmlspecialchars($listingText('Clear stock and price help buyers decide. You can update your listing from My Produce.', 'Kiasi na bei vilivyo wazi huwasaidia wanunuzi. Unaweza kusasisha tangazo lako kwenye Mazao Yangu.'), ENT_QUOTES, 'UTF-8') ?></p>

    </div>

  </div>
</main>

<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<script src="assets/js/vayuma-language.js?v=language-6" defer></script>
<script src="assets/js/produce-form.js?v=3" defer></script>
<?php vayuma_offline_script('add_produce'); ?>
</body>

</html>
