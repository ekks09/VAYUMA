<?php
/**
 * VAYUMA — Farm profile editor (farmer workspace, Step 2).
 * Edits ONE owned farm: identity (name/size/tenure) + location using the
 * official administrative-unit catalogue (api/location_options.php) with the
 * clearly labelled manual fallback. Ownership verified server-side; input is
 * preserved if validation fails.
 */
session_start();
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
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

$errors = $_SESSION['farm_edit_errors'] ?? []; unset($_SESSION['farm_edit_errors']);
$old = $_SESSION['farm_edit_old'] ?? []; unset($_SESSION['farm_edit_old']);
$flash = (string)($_SESSION['farm_edit_flash'] ?? ''); unset($_SESSION['farm_edit_flash']);
if (!is_array($old)) $old = [];

$val = static function (string $key, $fallback = '') use ($old) {
    return array_key_exists($key, $old) && $old[$key] !== '' ? (string)$old[$key] : (string)$fallback;
};
$err = static fn(string $k): ?string => is_string($errors[$k] ?? null) ? $errors[$k] : null;

$loc = $farm['location'] ?? null;
$units = vayuma_farm_units();
$tenures = vayuma_land_tenure_options();
$countiesStatic = vayuma_kenya_counties_static();
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($current_language, ENT_QUOTES, 'UTF-8') ?>">
<head>
    <?php require __DIR__ . '/includes/pwa.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, interactive-widget=resizes-content">
    <title>Edit Farm | VAYUMA TRIX</title>
    <link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
    <link rel="stylesheet" href="frontend/css/components.css">
    <link rel="stylesheet" href="frontend/css/farm-setup.css?v=1">
    <link rel="stylesheet" href="frontend/css/farm-workspace.css?v=1">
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

    <section class="fs-card">
        <h1 class="fs-title">Edit “<?= htmlspecialchars((string)$farm['farm_name'], ENT_QUOTES, 'UTF-8') ?>”</h1>
        <p class="fs-lead">Changes are saved to your account immediately after you press Save.</p>

        <form method="POST" action="auth/update_farm.php" novalidate>
            <?= vayuma_csrf_field() ?>
            <input type="hidden" name="farm_id" value="<?= (int)$farm['id'] ?>">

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
            <input type="hidden" name="location_mode" id="location_mode" value="<?= htmlspecialchars($val('location_mode', ($loc['location_source'] ?? 'catalogue') === 'manual' ? 'manual' : 'catalogue'), ENT_QUOTES, 'UTF-8') ?>">
            <script id="locPrefill" type="application/json"><?= json_encode(['c' => (int)($loc['county_id'] ?? 0), 's' => (int)($loc['sub_county_id'] ?? 0), 'w' => (int)($loc['ward_id'] ?? 0)], JSON_HEX_TAG | JSON_HEX_AMP) ?></script>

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

            <div class="fs-field">
                <label for="latitude">Farm coordinates (optional — improves weather accuracy)</label>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <input id="latitude" name="latitude" type="text" inputmode="decimal" maxlength="12" placeholder="Latitude e.g. -1.286" value="<?= htmlspecialchars($val('latitude', $loc['latitude'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" style="max-width:160px;">
                    <input id="longitude" name="longitude" type="text" inputmode="decimal" maxlength="12" placeholder="Longitude e.g. 36.817" value="<?= htmlspecialchars($val('longitude', $loc['longitude'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" style="max-width:160px;">
                </div>
                <p class="fs-hint">Exact coordinates give farm-level weather. Without them, weather uses the county centre and is labelled approximate. <button type="button" id="useMyLocation" class="fs-btn fs-btn--ghost" style="padding:2px 8px;">Use my location</button></p>
                <?php if ($e = $err('latitude')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            </div>

            <?php if (($loc['latitude'] ?? null) !== null): ?>
            <div class="fs-field">
                <label class="fs-confirm" style="display:flex;gap:8px;align-items:center;font-weight:normal;"><input type="checkbox" name="clear_coordinates" value="1"> Remove saved coordinates</label>
            </div>
            <?php endif; ?>

            <div class="fs-actions">
                <a class="fs-btn fs-btn--ghost" href="farm.php?id=<?= (int)$farm['id'] ?>">Cancel</a>
                <button type="submit" class="fs-btn fs-btn--primary">Save changes <span aria-hidden="true">✓</span></button>
            </div>
        </form>
    </section>
</main>

<script src="frontend/js/farm-setup.js?v=1" defer></script>
<script>
(function () {
  var btn = document.getElementById('useMyLocation');
  if (!btn) return;
  btn.addEventListener('click', function () {
    if (!navigator.geolocation) { btn.textContent = 'Location not supported'; return; }
    btn.textContent = 'Locating…';
    navigator.geolocation.getCurrentPosition(function (pos) {
      document.getElementById('latitude').value = pos.coords.latitude.toFixed(6);
      document.getElementById('longitude').value = pos.coords.longitude.toFixed(6);
      btn.textContent = 'Coordinates filled';
    }, function () { btn.textContent = 'Location unavailable'; }, { timeout: 10000, maximumAge: 600000 });
  });
})();
</script>
<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<script src="frontend/js/farm-workspace.js?v=1" defer></script>
</body>
</html>
