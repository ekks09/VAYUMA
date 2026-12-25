<?php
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
$listingError = (string)($_SESSION['produce_listing_error'] ?? '');
unset($_SESSION['produce_listing_error']);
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

/* ?crop=<id> (next step "List harvest"): prefill the produce name from one of
   this farmer's own crop records. Only a positive integer is accepted and the
   name comes from the database, never from the URL. */
$prefillProduceName = '';
$prefillCropId = isset($_GET['crop']) && is_string($_GET['crop']) && ctype_digit($_GET['crop']) ? (int)$_GET['crop'] : 0;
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
if ($prefillProduceName === '' && isset($_GET['crop']) && is_string($_GET['crop'])) {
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
?>

<!DOCTYPE html>
<html lang="<?= vayuma_html_lang() ?>">

<head><?php require __DIR__ . '/includes/pwa.php'; ?>

<meta charset="UTF-8">

<meta name="viewport"
      content="width=device-width, initial-scale=1.0, interactive-widget=resizes-content">

<title>Add Produce | VAYUMA TRIX</title>

<link rel="stylesheet" href="assets/css/storefront.css?v=20261226-market-redesign">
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
.produce-photo-card { border: 2px dashed var(--va-border); border-radius: var(--va-radius-lg); padding: var(--va-space-5); text-align: center; background: var(--va-surface); }
.produce-photo-card__tap { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 8px; cursor: pointer; min-height: 120px; color: var(--va-primary); font-weight: var(--va-font-weight-bold); font-size: var(--va-font-size-base); }
.produce-photo-card__icon { color: var(--va-primary); }
.produce-photo-card__hint { color: var(--va-text-muted); font-weight: 400; font-size: var(--va-font-size-sm); line-height: var(--va-line-height-relaxed); }
.produce-photo-card__preview { display: block; width: 100%; max-height: 320px; object-fit: cover; border-radius: var(--va-radius-md); }
.produce-photo-card__remove { margin-top: 10px; min-height: 44px; padding: 8px 16px; border-radius: var(--va-radius); border: 1px solid var(--va-border); background: var(--va-surface); color: #b3261e; font-weight: 700; cursor: pointer; font-family: inherit; }
.produce-photo-card__error { margin-top: 10px; color: #a32121; font-weight: 700; }
.produce-chips { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
.produce-chip { min-height: 44px; padding: 8px 14px; border-radius: 999px; border: 1px solid var(--va-border); background: var(--va-primary-light); color: var(--va-primary); font-weight: 700; cursor: pointer; font-family: inherit; font-size: var(--va-font-size-sm); }
.produce-chip:active { transform: scale(.97); }
@media (max-width: 700px) {
  .va-profile-page { padding: var(--va-space-4); }
  .va-profile-card { padding: var(--va-space-4); }
  .va-profile-form-grid { grid-template-columns: 1fr; }
  .va-profile-full { grid-column: auto; }
}

/* 2026-12-15 user fixes (List Produce form):
   - Back pill: emerald on any page background so it never hides in the header
     (spec: color #34D399 + 1px solid rgba(52,211,153,0.35) border).
   - Floating Vayuma AI shield hidden while on this form.
   - ONE compact photo strip: camera + gallery side by side + small thumbs. */
.add-produce-page .vy-workspace-back a {
  display: inline-flex; align-items: center; gap: 6px;
  padding: 8px 14px; border-radius: 999px;
  color: #34D399 !important; border: 1px solid rgba(52, 211, 153, 0.35);
  background: rgba(52, 211, 153, 0.10); text-decoration: none; font-weight: 700;
}
.add-produce-page .vayuma-ai-fab,
.add-produce-page .vy-ai-fab,
body[data-no-ai-fab] .vayuma-ai-fab { display: none !important; }
.produce-photo-card--strip { min-height: 0; padding: 12px; }
.produce-photo-strip { display: flex; gap: 8px; }
.produce-photo-strip .produce-photo-card__tap {
  min-height: 64px; flex: 1 1 0; display: inline-flex; align-items: center;
  justify-content: center; gap: 8px; padding: 8px 10px; cursor: pointer;
}
.produce-photo-strip__thumbs { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 8px; }
.produce-photo-strip__thumbs img { width: 56px; height: 56px; object-fit: cover; border-radius: 10px; }

/* 2026-12-26: add-produce form under storefront dark theme — match
   marketplace aesthetic (dark inputs, emerald buttons, thumb-safe chips). */
.add-produce-page .header { display: none; }
.add-produce-page .page-title { margin: 12px 0 0; }
.add-produce-page .page-title h2 {
  display: flex; align-items: center; gap: 8px;
  font-size: 18px; font-weight: 800; color: #E8F3EE; margin: 0 0 4px;
}
.add-produce-page .page-title p { color: #BFD6CB; font-size: 13px; margin: 0; }
.add-produce-page .va-profile-card {
  background: #101B16; border: 1px solid #1C2A24; color: #E8F3EE;
  box-shadow: 0 10px 26px -18px rgba(15, 42, 28, .35);
}
.add-produce-page .va-profile-form-group { margin: 0 0 12px; }
.add-produce-page label {
  display: block; font-size: 12px; font-weight: 700; color: #BFD6CB;
  margin: 0 0 6px; text-transform: uppercase; letter-spacing: .04em;
}
.add-produce-page .va-profile-input,
.add-produce-page input,
.add-produce-page select,
.add-produce-page textarea {
  width: 100%; min-width: 0;
  height: 40px; border-radius: 10px; border: 1px solid #24352C;
  background: #0B1210; color: #E8F3EE; padding: 0 10px; font-size: 13px;
  box-sizing: border-box;
}
.add-produce-page input:focus,
.add-produce-page select:focus,
.add-produce-page textarea:focus {
  outline: none; border-color: #10B981;
  box-shadow: 0 0 0 3px rgba(16, 185, 129, .15);
}
.add-produce-page select { appearance: none; background-image: none; }
.add-produce-page textarea { height: 96px; resize: vertical; padding: 10px; }
.add-produce-page .two-columns { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.add-produce-page .produce-chips { margin: 6px 0 0; }
.add-produce-page .produce-chip {
  min-height: 40px; padding: 6px 12px; border-radius: 12px;
  border: 1px solid #24352C; background: #0B1210; color: #BFD6CB;
  font-size: 12px; font-weight: 600; cursor: pointer;
}
.add-produce-page .produce-chip:active { transform: scale(.97); background: #101B16; }
.add-produce-page button.submit-button {
  width: 100%; min-height: 48px; border: none;
  background: #10B981; color: #04120C; font-weight: 800; font-size: 15px;
  border-radius: 12px; cursor: pointer; text-decoration: none;
  display: inline-flex; align-items: center; justify-content: center;
  gap: 6px; margin-top: 4px;
}
.add-produce-page button.submit-button:disabled {
  opacity: .55; cursor: not-allowed; background: #1F2A24;
}
.add-produce-page button.submit-button:not(:disabled):active { transform: scale(.97); }
.add-produce-page .produce-more {
  margin: 12px 0; border: 1px solid #243524; border-radius: 14px;
  padding: 10px 14px; background: #0B1210;
}
.add-produce-page .produce-more summary {
  color: #6EE7B7; font-size: 14px; font-weight: 700;
  min-height: 44px; display: flex; align-items: center; cursor: pointer;
}
.add-produce-page .note {
  margin-top: 16px; padding: 12px 14px; border-radius: 14px;
  background: #06281E; border: 1px solid #1C2A24; color: #D1FAE5;
  font-size: 13px;
}
.add-produce-page .note strong { color: #FFFFFF; }
.add-produce-page .back-button {
  display: inline-flex; align-items: center; gap: 6px;
  margin-top: 14px; padding: 8px 14px; border-radius: 999px;
  color: #34D399 !important; border: 1px solid rgba(52, 211, 153, 0.35);
  background: rgba(52, 211, 153, 0.10); text-decoration: none; font-weight: 700;
  font-size: 13px;
}
.add-produce-page .back-button svg { width: 16px; height: 16px; }
@media (max-width: 700px) {
  .add-produce-page .two-columns { grid-template-columns: 1fr; }
  .add-produce-page .va-profile-page { padding: var(--va-space-4); }
  .add-produce-page .va-profile-card { padding: var(--va-space-4); }
}
</style>

</head>

<body class="add-produce-page vayuma-store" data-no-ai-fab>
<?php vayuma_language_selector(); ?>

<header class="header">

    <h1><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-crops"/></svg> VAYUMA TRIX</h1>

    <p>Smart Farming Ecosystem</p>

</header>


<main class="container vayuma-store"><?php require __DIR__ . '/includes/workspace_back.php'; ?>

    <div class="page-title">

        <h2><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261218#va-icon-crops"/></svg> List Your Produce</h2>

        <p>
            Hello
            <?php echo htmlspecialchars($full_name); ?>.

            Add produce that you currently have available
            for potential buyers.
        </p>

    </div>

    <?php if ($listingError !== ''): ?>
      <div class="va-profile-error" role="alert" aria-live="assertive"><?= htmlspecialchars($listingError, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($categoryLoadError): ?>
      <div class="va-profile-error" role="alert">Produce categories are temporarily unavailable. Please refresh the page before creating a listing.</div>
    <?php elseif (!$categories): ?>
      <div class="va-profile-error" role="status">No produce categories are available right now. Please try again later.</div>
    <?php endif; ?>

    <?php /* 2026-12-15 user order: the pre-listing advisory card is gone —
           the form opens straight on Produce Name + quick chips. The pinned
           rule from 2026-12-13 stands: verification must NEVER block listing —
           the form below always renders. */ ?>
    <div class="va-profile-card">
        <?php vayuma_offline_banner('add_produce', 'auth/save_produce_listing.php'); ?>

        <form
            action="auth/save_produce_listing.php"
            method="POST" enctype="multipart/form-data"
            data-vy-offline="1"
            data-vy-offline-title="Produce listing">
            <?= vayuma_csrf_field() ?>

            <div class="va-profile-form-group">

                <label for="produce_name">
                    Produce Name
                </label>

                <input
                    type="text"
                    id="produce_name"
                    name="produce_name"
                    value="<?= htmlspecialchars($prefillProduceName, ENT_QUOTES, 'UTF-8') ?>"
                    placeholder="e.g. Maize"
                    required
                    list="enterprise-options"
                    aria-describedby="enterprise-options-hint"
                >
                <div class="produce-chips" data-chip-group="crop" role="group" aria-label="<?= htmlspecialchars(t('produce_chips_crops'), ENT_QUOTES, 'UTF-8') ?>">
                    <?php foreach (['maize', 'beans', 'potatoes', 'tomatoes', 'kale', 'cabbage', 'avocado', 'milk', 'eggs'] as $chipKey): ?>
                    <button type="button" class="produce-chip" data-chip-value="<?= htmlspecialchars(t('produce_chip_' . $chipKey), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(t('produce_chip_' . $chipKey), ENT_QUOTES, 'UTF-8') ?></button>
                    <?php endforeach; ?>
                </div>
                <?php /* Step 5C: suggestions come from THIS farmer's real crop records only —
                         a listing stays a commercial record; no crop state is changed by it. */
                $enterpriseOptions = [];
                try {
                    $enterpriseStmt = $conn->prepare('SELECT DISTINCT fc.crop_name FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE f.user_id = ? ORDER BY fc.crop_name LIMIT 50');
                } catch (Throwable $e) {
                    // Suggestions are optional; the form works without the farm records.
                    $enterpriseStmt = false;
                }
                if ($enterpriseStmt) {
                    $enterpriseUserId = (int)($_SESSION['user_id'] ?? 0);
                    $enterpriseStmt->bind_param('i', $enterpriseUserId);
                    if ($enterpriseStmt->execute()) {
                        $enterpriseResult = $enterpriseStmt->get_result();
                        while ($enterpriseRow = $enterpriseResult->fetch_assoc()) {
                            $enterpriseOptions[] = (string)$enterpriseRow['crop_name'];
                        }
                    }
                    $enterpriseStmt->close();
                }
                if ($enterpriseOptions): ?>
                <datalist id="enterprise-options">
                    <?php foreach ($enterpriseOptions as $enterpriseName): ?>
                    <option value="<?= htmlspecialchars($enterpriseName, ENT_QUOTES, 'UTF-8') ?>"></option>
                    <?php endforeach; ?>
                </datalist>
                <small id="enterprise-options-hint" style="display:block;margin-top:4px;color:#69786E;font-size:12px;">Suggestions from your registered crops — you can list any produce.</small>
                <?php endif; ?>

            </div>

            <div class="va-profile-form-group">
                <span class="va-profile-label-field" id="producePhotoLabel"><?= htmlspecialchars(t('produce_photo_title'), ENT_QUOTES, 'UTF-8') ?></span>
                <!-- 2026-12-15 user order: ONE compact photo strip — camera +
                     gallery triggers + thumbnails (up to 4) in a single card. -->
                <div class="produce-photo-card produce-photo-card--strip" data-photo-card data-invalid-message="<?= htmlspecialchars(t('produce_photo_invalid'), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="file" id="image" name="image" accept="image/jpeg,image/png,image/webp" hidden>
                    <input type="file" id="extraPhotos" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple hidden>
                    <div class="produce-photo-strip">
                        <label for="image" class="produce-photo-card__tap produce-photo-strip__main" data-photo-trigger>
                            <svg class="produce-photo-card__icon" width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                            <span><?= htmlspecialchars(t('produce_photo_title'), ENT_QUOTES, 'UTF-8') ?></span>
                        </label>
                        <label for="extraPhotos" class="produce-photo-card__tap produce-photo-strip__more">
                            <svg class="produce-photo-card__icon" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="3"/><path d="M12 8v8M8 12h8"/></svg>
                            <span>Add more photos (up to 4)</span>
                        </label>
                    </div>
                    <small class="produce-photo-card__hint" style="margin-top:6px"><?= htmlspecialchars(t('produce_photo_hint'), ENT_QUOTES, 'UTF-8') ?></small>
                    <img class="produce-photo-card__preview" data-photo-preview alt="" hidden>
                    <button type="button" class="produce-photo-card__remove" data-photo-remove hidden><?= htmlspecialchars(t('produce_photo_remove'), ENT_QUOTES, 'UTF-8') ?></button>
                    <div id="extraPhotosPreview" class="produce-photo-strip__thumbs"></div>
                    <p class="produce-photo-card__error" data-photo-error role="alert" hidden></p>
                </div>
            </div>


            <div class="va-profile-form-group">

                <label for="category">
                    Category
                </label>

                <select
                    id="category"
                    name="category_id"
                    required
                >
                    <option value="">Select category</option>
                    <?php foreach ($categories as $ci => $catRow): ?>
                    <option value="<?= (int)$catRow['id'] ?>"<?= $ci === 0 ? ' selected' : '' ?>><?= htmlspecialchars($catRow['name']) ?></option>
                    <?php endforeach; ?>
                </select>

            </div>


            <div class="two-columns">

                <div class="va-profile-form-group">

                    <label for="quantity">
                        Quantity Available
                    </label>

                    <input
                        type="number"
                        id="quantity"
                        name="quantity"
                        min="0.01"
                        step="0.01"
                        placeholder="e.g. 500"
                        required
                    >

                </div>


                <div class="va-profile-form-group">

                    <label for="unit">
                        Unit
                    </label>

                    <select
                        id="unit"
                        name="unit"
                        required
                    >

                        <option value="kg">
                            Kilograms (kg)
                        </option>

                        <option value="bags">
                            Bags
                        </option>

                        <option value="crates">
                            Crates
                        </option>

                        <option value="pieces">
                            Pieces
                        </option>

                        <option value="litres">
                            Litres
                        </option>

                        <option value="animals">
                            Animals
                        </option>

                        <option value="trays">
                            Trays
                        </option>

                    </select>

                <div class="produce-chips" data-chip-group="unit" role="group" aria-label="<?= htmlspecialchars(t('produce_chips_units'), ENT_QUOTES, 'UTF-8') ?>">
                    <button type="button" class="produce-chip" data-chip-unit="bags" data-chip-qty="90"><?= htmlspecialchars(t('produce_unit_bag90'), ENT_QUOTES, 'UTF-8') ?></button>
                    <button type="button" class="produce-chip" data-chip-unit="bags" data-chip-qty="50"><?= htmlspecialchars(t('produce_unit_bag50'), ENT_QUOTES, 'UTF-8') ?></button>
                    <button type="button" class="produce-chip" data-chip-unit="crates"><?= htmlspecialchars(t('produce_unit_crate'), ENT_QUOTES, 'UTF-8') ?></button>
                    <button type="button" class="produce-chip" data-chip-unit="kg"><?= htmlspecialchars(t('produce_unit_kg'), ENT_QUOTES, 'UTF-8') ?></button>
                    <button type="button" class="produce-chip" data-chip-unit="litres"><?= htmlspecialchars(t('produce_unit_litres'), ENT_QUOTES, 'UTF-8') ?></button>
                    <button type="button" class="produce-chip" data-chip-unit="trays"><?= htmlspecialchars(t('produce_unit_trays'), ENT_QUOTES, 'UTF-8') ?></button>
                    <button type="button" class="produce-chip" data-chip-unit="bunch"><?= htmlspecialchars(t('produce_unit_bunch'), ENT_QUOTES, 'UTF-8') ?></button>
                </div>

                </div>

            </div>


            <div class="va-profile-form-group">

                <label for="price_per_unit">
                    Expected Price per Unit (KES)
                </label>

                <input
                    type="number"
                    id="price_per_unit"
                    name="price_per_unit"
                    min="0"
                    step="0.01"
                    placeholder="e.g. 80"
                    required
                >

            </div>


            <div class="va-profile-form-group">

                <label for="location">
                    Location
                </label>

                <input
                    type="text"
                    id="location"
                    name="location"
                    placeholder="e.g. Nakuru"
                    required
                >

            </div>


            <button
                type="submit"
                class="submit-button"
                data-busy-label="Creating listing…"
                <?= ($categoryLoadError || !$categories) ? 'disabled' : '' ?>
            >

                Publish Produce Listing

            </button>

            <!-- 2026-12-13 user order: listing must be quick — only the
                 essentials stay on screen; everything optional collapses. -->
            <details class="produce-more" style="margin:14px 0;border:1px solid #DCE8DD;border-radius:14px;padding:10px 14px;background:#F8FBF9">
              <summary style="cursor:pointer;font-weight:700;font-size:14px;color:#176b3a;min-height:44px;display:flex;align-items:center">More details (optional)</summary>
              <div style="padding-top:6px">
                <?php
              /* Availability (migration 2026_12_listing_availability.sql):
                 the select only renders once the column exists. */
              $apHasAvail = false;
              try {
                  $apRes = $conn->query("SHOW COLUMNS FROM produce_listings LIKE 'availability'");
                  if ($apRes) { $apHasAvail = $apRes->num_rows > 0; $apRes->close(); }
              } catch (Throwable $e) { $apHasAvail = false; }
              if ($apHasAvail):
              ?>
              <div class="va-profile-form-group">

                  <label for="availability">
                      <?= htmlspecialchars(t('produce_availability'), ENT_QUOTES, 'UTF-8') ?>
                  </label>

                  <select id="availability" name="availability" class="va-input">
                      <option value="ready"><?= htmlspecialchars(t('mkt_avail_ready'), ENT_QUOTES, 'UTF-8') ?></option>
                      <option value="preharvest"><?= htmlspecialchars(t('mkt_avail_preharvest'), ENT_QUOTES, 'UTF-8') ?></option>
                      <option value="bulk"><?= htmlspecialchars(t('mkt_avail_bulk'), ENT_QUOTES, 'UTF-8') ?></option>
                  </select>

              </div>
              <?php endif; ?>
            <div class="va-profile-form-group">

                  <label for="harvest_date">
                      Harvest Date
                  </label>

                  <input
                      type="date"
                      id="harvest_date"
                      name="harvest_date"
                  >

              </div>


              <div class="va-profile-form-group">

                  <label for="description">
                      Description
                  </label>

                  <textarea
                      id="description"
                      name="description"
                      placeholder="Describe the quality, variety, packaging, availability, etc."
                  ></textarea>

              </div>
              </div>
            </details>

        </form>


        <div class="note">

            💡 <strong>VAYUMA Tip:</strong>

            Provide accurate quantities and prices.             Listings marked available are published to the VAYUMA marketplace and can be found by buyers.

        </div>


        <a
            href="market_connect.php"
            class="back-button"
        >

            <?= vayuma_svg_glyph('arrow-left') ?>Back to Market Connect

        </a>

    </div>

</main>

<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<script src="assets/js/vayuma-language.js?v=language-5" defer></script>
<script src="assets/js/produce-form.js?v=2" defer></script>
<?php vayuma_offline_script('add_produce'); ?>
</body>

</html>