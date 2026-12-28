<?php
/**
 * VAYUMA — Farm profile editor (farmer workspace, Step 2).
 * Edits ONE owned farm: identity (name/size/tenure) + location using the
 * official administrative-unit catalogue (api/location_options.php) with the
 * clearly labelled manual fallback. Ownership verified server-side; input is
 * preserved if validation fails.
 */
session_start();
header('Cache-Control: private, no-store, max-age=0');
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/setup_progress.php';
require_once __DIR__ . '/includes/farm_setup_catalogue.php';
require_once __DIR__ . '/includes/farm_workspace.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: login.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'farmer') { header('Location: dashboard.php'); exit; }

$userId = (int)$_SESSION['user_id'];
$farmId = (int)($_GET['id'] ?? 0);
$farm = vayuma_owned_farm($conn, $farmId, $userId);
if (!$farm) {
    $_SESSION['farm_edit_flash'] = 'That farm was not found on your account.';
    header('Location: my_farms.php'); exit;
}
$editTokens = $_SESSION['farm_edit_submission_tokens'] ?? [];
if (!is_array($editTokens)) $editTokens = [];
if (!is_string($editTokens[$farmId] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $editTokens[$farmId])) $editTokens[$farmId] = bin2hex(random_bytes(32));
$_SESSION['farm_edit_submission_tokens'] = $editTokens;
$farmEditSubmissionToken = $editTokens[$farmId];

$errors = $_SESSION['farm_edit_errors'] ?? []; unset($_SESSION['farm_edit_errors']);
$old = $_SESSION['farm_edit_old'] ?? []; unset($_SESSION['farm_edit_old']);
$flash = (string)($_SESSION['farm_edit_flash'] ?? ''); unset($_SESSION['farm_edit_flash']);
if (!is_array($old)) $old = [];

$val = static function (string $key, $fallback = '') use ($old) {
    return array_key_exists($key, $old) && $old[$key] !== '' ? (string)$old[$key] : (string)$fallback;
};
$err = static fn(string $k): ?string => is_string($errors[$k] ?? null) ? $errors[$k] : null;

$loc = $farm['location'] ?? null;
$farmLocationSignature = vayuma_farm_location_signature($farmId, $userId, is_array($loc) ? $loc : null, (string)($_SESSION['vayuma_csrf_token'] ?? ''));
$saved = isset($_GET['saved']);
$units = vayuma_farm_units();
$tenures = vayuma_land_tenure_options();
$countiesStatic = vayuma_kenya_counties_static();
?>
<!DOCTYPE<?php require_once __DIR__ . '/includes/svg_glyphs.php'; ?>
 html>
<html lang="<?= vayuma_html_lang() ?>">
<head>
    <?php require __DIR__ . '/includes/pwa.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <title>Edit Farm | VAYUMA TRIX</title>
    <link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
    <link rel="stylesheet" href="frontend/css/components.css">
    <link rel="stylesheet" href="frontend/css/farm-setup.css?v=3">
    <link rel="stylesheet" href="frontend/css/farm-workspace.css?v=4">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
</head>
<body class="fs-body">
<main class="fs-page">
    <header class="fs-topbar">
        <a class="fs-brand" href="farm.php?id=<?= (int)$farm['id'] ?>">
            <img src="assets/images/brand/shield-source.png" alt="">
            <span>VAYUMA TRIX<small>AGRITECH INNOVATIONS KENYA</small></span>
        </a>
        <a class="fs-exit" href="farm.php?id=<?= (int)$farm['id'] ?>">Back to farm</a>
    </header>

    <?php if ($flash !== ''): ?><div class="fs-flash" role="alert"><?= htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if ($saved): ?><div class="fs-saved" role="status">Farm details and location saved successfully. <a href="weather.php?farm_id=<?= (int)$farm['id'] ?>&amp;refresh=1">Check fresh farm weather</a></div><?php endif; ?>

    <section class="fs-card">
        <h1 class="fs-title">Edit “<?= htmlspecialchars((string)$farm['farm_name'], ENT_QUOTES, 'UTF-8') ?>”</h1>
        <p class="fs-lead">Update your farm details and location, then save everything once. If crop setup or consent is still missing, we’ll take you to that step; otherwise you’ll return to your dashboard.</p>

        <?= vayuma_setup_strip_for_page($conn, $userId, (int)($farmId ?? 0), null) ?>
        <form method="POST" action="auth/update_farm.php" novalidate data-offline-queue="update_farm">
            <?= vayuma_csrf_field() ?>
            <input type="hidden" name="farm_id" value="<?= (int)$farm['id'] ?>">
            <input type="hidden" name="submission_token" value="<?= htmlspecialchars($farmEditSubmissionToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="location_updated_at" value="<?= htmlspecialchars((string)($loc['updated_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="location_signature" value="<?= htmlspecialchars($farmLocationSignature, ENT_QUOTES, 'UTF-8') ?>">

            <div class="fs-field">
                <label for="farm_name">Farm / shamba name <span class="fs-req">*</span></label>
                <input id="farm_name" name="farm_name" type="text" maxlength="150" required
                       value="<?= htmlspecialchars($val('farm_name', $farm['farm_name']), ENT_QUOTES, 'UTF-8') ?>">
                <?php if ($e = $err('farm_name')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            </div>

            <div class="fs-row">
                <div class="fs-field fs-grow">
                    <label for="farm_size">Farm size <span class="fs-req">*</span></label>
                    <input id="farm_size" name="farm_size" type="text" inputmode="decimal" required
                           value="<?= htmlspecialchars($val('farm_size', $farm['farm_size'] !== null ? rtrim(rtrim((string)$farm['farm_size'], '0'), '.') : ''), ENT_QUOTES, 'UTF-8') ?>"
                           placeholder="e.g. 2.5">
                    <?php if ($e = $err('farm_size')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                </div>
                <div class="fs-field">
                    <label for="farm_size_unit">Unit <span class="fs-req">*</span></label>
                    <select id="farm_size_unit" name="farm_size_unit">
                        <?php foreach ($units as $u): ?>
                        <option value="<?= htmlspecialchars($u, ENT_QUOTES, 'UTF-8') ?>" <?= ($val('farm_size_unit', $farm['farm_size_unit'])) === $u ? 'selected' : '' ?>><?= ucfirst($u) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($e = $err('farm_size_unit')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                </div>
            </div>

            <div class="fs-field">
                <label for="land_tenure">Land tenure <span class="fs-req">*</span></label>
                <select id="land_tenure" name="land_tenure" required>
                    <option value="">Select…</option>
                    <?php foreach ($tenures as $t): ?>
                    <option value="<?= htmlspecialchars($t, ENT_QUOTES, 'UTF-8') ?>" <?= ($val('land_tenure', $farm['land_tenure'])) === $t ? 'selected' : '' ?>><?= htmlspecialchars($t, ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($e = $err('land_tenure')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            </div>

            <h2 id="location" class="fs-section-title" style="margin-top:22px;">Location</h2>
            <p class="fs-note">Farm setup is complete when you pin the farm GPS and choose county, sub-county and ward from the official list, or when a ward extension officer verifies your title, lease or co-operative ID and confirms your farm details. A saved GPS pin can provide local weather while setup is pending.</p>
            <input type="hidden" name="location_mode" id="location_mode" value="<?= htmlspecialchars($val('location_mode', ($loc['location_source'] ?? 'catalogue') === 'manual' ? 'manual' : 'catalogue'), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="location_method" id="location_method" value="<?= htmlspecialchars($val('location_method', 'gps'), ENT_QUOTES, 'UTF-8') ?>">
            <script id="locPrefill" type="application/json"><?= json_encode(['c' => (int)($loc['county_id'] ?? 0), 's' => (int)($loc['sub_county_id'] ?? 0), 'w' => (int)($loc['ward_id'] ?? 0)], JSON_HEX_TAG | JSON_HEX_AMP) ?></script>

            <div class="fs-location-choices" role="group" aria-label="Choose how to set your farm location">
                <button type="button" class="fs-location-choice" data-location-choice="gps" aria-pressed="true"><strong>Pin precise farm GPS</strong><span>Use your location and map pin for local weather.</span></button>
                <button type="button" class="fs-location-choice" data-location-choice="area" aria-pressed="false"><strong>Choose my area</strong><span>Select a county and area instead.</span></button>
            </div>

            <div class="fs-location-primary" id="gpsCardSection" data-location-option="gps">
                <h3 class="fs-section-title">Pin your precise farm location</h3>
                <p class="fs-note">Use your device location or adjust the pin on the map. This gives your farm more accurate local weather.</p>
            <?php
            $editLat = $val('latitude', isset($loc['latitude']) && $loc['latitude'] !== null ? rtrim(rtrim(number_format((float)$loc['latitude'], 6, '.', ''), '0'), '.') : '');
            $editLon = $val('longitude', isset($loc['longitude']) && $loc['longitude'] !== null ? rtrim(rtrim(number_format((float)$loc['longitude'], 6, '.', ''), '0'), '.') : '');
            $editHasGps = $editLat !== '' && $editLon !== '' && vayuma_kenya_coordinates_valid($editLat, $editLon);
            $hh = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
            $editCentroids = [];
            foreach ($countiesStatic as $staticCounty) {
                $cc = vayuma_county_centroid($staticCounty);
                if ($cc) $editCentroids[] = ['n' => $staticCounty, 'k' => vayuma_county_key($staticCounty), 'a' => $cc['lat'], 'o' => $cc['lon']];
            }
            ?>
            <script id="countyCentroids" type="application/json"><?= json_encode($editCentroids, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
            <script id="gpsStrings" type="application/json"><?= json_encode([
                'locating' => t('fs_gps_locating'), 'ok' => t('fs_gps_ok'), 'saved' => t('fs_gps_saved'), 'accuracy' => t('fs_gps_accuracy'),
                'near' => t('fs_gps_near'), 'low' => t('fs_gps_low'), 'denied' => t('fs_gps_denied'), 'unavailable' => t('fs_gps_unavailable'),
                'timeout' => t('fs_gps_timeout'), 'unsupported' => t('fs_gps_unsupported'), 'insecure' => t('fs_gps_insecure'),
                'again' => t('fs_gps_btn_again'), 'capture' => t('fs_gps_btn'), 'hint' => t('fs_gps_hint'),
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
            <div class="fs-gps" id="gpsCard" data-state="<?= $editHasGps ? 'ok' : 'idle' ?>">
                <div class="fs-gps__row">
                    <span class="fs-gps__icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.6"/></svg>
                    </span>
                    <div class="fs-gps__body">
                        <strong class="fs-gps__title"><?= $hh(t('fs_gps_title')) ?></strong>
                        <p class="fs-gps__status" id="gpsStatus" role="status" aria-live="polite"><?= $editHasGps ? $hh(t('fs_gps_saved') . ' · ' . $editLat . ', ' . $editLon) : $hh(t('fs_gps_hint')) ?></p>
                    </div>
                </div>
                <div class="fs-gps__actions">
                    <button type="button" class="fs-btn fs-btn--primary fs-gps__btn" id="gpsBtn">
                        <svg class="fs-gps__spin" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M12 3a9 9 0 1 0 9 9"/></svg>
                        <span id="gpsBtnLabel"><?= $hh($editHasGps ? t('fs_gps_btn_again') : t('fs_gps_btn')) ?></span>
                    </button>
                    <button type="button" class="fs-gps__clear" id="gpsClear" <?= $editHasGps ? '' : 'hidden' ?>><?= $hh(t('fs_gps_remove')) ?></button>
                </div>
                <div id="farmMapPin" class="fs-gps__map" style="height:220px;border-radius:12px;overflow:hidden;border:1px solid var(--border-subtle);margin-top:10px;" aria-label="Farm map: tap or drag the pin to set the farm GPS"></div>
                <p class="fs-gps__privacy">Capture your farm’s GPS or move the map pin. VAYUMA will fill the closest county, sub-county and ward for you to review. Save all details once at the bottom of this page.</p>
                <input type="hidden" name="latitude" id="latitude" value="<?= $hh($editHasGps ? $editLat : '') ?>">
                <input type="hidden" name="longitude" id="longitude" value="<?= $hh($editHasGps ? $editLon : '') ?>">
                <input type="hidden" name="clear_coordinates" id="gpsClearFlag" value="1" disabled>
                <?php if ($e = $err('latitude')): ?><p class="fs-error"><?= $hh($e) ?></p><?php endif; ?>
                <p class="fs-gps__privacy"><?= $hh(t('fs_gps_privacy')) ?></p>
            </div>
            </div>

            <div id="areaLocationOption" data-location-option="area" hidden>
            <h3 class="fs-section-title" style="margin-top:22px;">Other location details</h3>
            <p class="fs-note">Choose the official county and area below, or enter them manually if they are not listed.</p>

            <div class="fs-mode-switch" role="group" aria-label="Location entry mode">
                <button type="button" class="fs-mode" data-mode="catalogue">Official list</button>
                <button type="button" class="fs-mode" data-mode="manual">Manual entry</button>
            </div>

            <div id="loc-catalogue" class="fs-loc-mode">
                <div class="fs-field">
                    <label for="county_id">County <span class="fs-req">*</span></label>
                    <select id="county_id" name="county_id" data-catalogue><option value="">Loading counties…</option></select>
                    <?php if ($e = $err('county_id')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                </div>
                <div class="fs-field">
                    <label for="sub_county_id">Sub-county <span class="fs-req">*</span></label>
                    <select id="sub_county_id" name="sub_county_id" data-catalogue disabled><option value="">Select county first</option></select>
                    <?php if ($e = $err('sub_county_id')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                </div>
                <div class="fs-field">
                    <label for="ward_id">Ward <span class="fs-req">*</span></label>
                    <select id="ward_id" name="ward_id" data-catalogue disabled><option value="">Select sub-county first</option></select>
                    <?php if ($e = $err('ward_id')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                </div>
            </div>

            <div id="loc-manual" class="fs-loc-mode" hidden>
                <p class="fs-note">Manual entry — your sub-county and ward are typed, not verified against the official list.</p>
                <div class="fs-field">
                    <label for="county_name">County <span class="fs-req">*</span></label>
                    <select id="county_name" name="county_name">
                        <option value="">Select county</option>
                        <?php foreach ($countiesStatic as $c): ?>
                        <option value="<?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?>" <?= strcasecmp($val('county_name', $loc['county_name'] ?? ''), $c) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($e = $err('county_name')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                </div>
                <div class="fs-row">
                    <div class="fs-field fs-grow">
                        <label for="sub_county_name">Sub-county (optional)</label>
                        <input id="sub_county_name" name="sub_county_name" type="text" maxlength="120" value="<?= htmlspecialchars($val('sub_county_name', $loc['sub_county_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="fs-field fs-grow">
                        <label for="ward_name">Ward (optional)</label>
                        <input id="ward_name" name="ward_name" type="text" maxlength="120" value="<?= htmlspecialchars($val('ward_name', $loc['ward_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>
            </div>

            <div class="fs-field">
                <label for="village">Village / estate (optional)</label>
                <input id="village" name="village" type="text" maxlength="150" value="<?= htmlspecialchars($val('village', $loc['village'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                <?php if ($e = $err('village')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            </div>
            </div>

            <div class="fs-actions">
                <a class="fs-btn fs-btn--ghost" href="farm.php?id=<?= (int)$farm['id'] ?>">Cancel</a>
                <button type="submit" class="fs-btn fs-btn--primary" data-busy-label="Saving farm details…">Save farm details <span aria-hidden="true"><?= vayuma_svg_glyph('checkmark') ?></span></button>
            </div>
            <p class="fs-note fs-save-progress" data-save-status role="status" aria-live="polite" hidden></p>
        </form>
    </section>
</main>

<script src="frontend/js/farm-setup.js?v=5" defer></script>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" defer></script>
<script src="frontend/js/farm-map-pin.js?v=5" defer></script>
<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<script src="frontend/js/farm-workspace.js?v=1" defer></script>
</body>
</html>
