<?php
/**
 * VAYUMA — Farmer farm-setup onboarding wizard.
 * Welcome → Step 1 Farm identity → Step 2 Farm location → Step 3 Agricultural baseline → Step 4 Review.
 * Progress is saved server-side per step and resumes after logout/login.
 * A farmer can manage multiple farms; every operation is ownership-checked.
 */
session_start();
header('Cache-Control: private, no-store, max-age=0');
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/activation_checklist.php';
require_once __DIR__ . '/lib/trial_reminders.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/farm_setup_catalogue.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: login.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'farmer') { header('Location: dashboard.php'); exit; }

$userId = (int)$_SESSION['user_id'];
$fullName = (string)($_SESSION['full_name'] ?? 'Farmer');
$flash = (string)($_SESSION['farm_setup_flash'] ?? ''); unset($_SESSION['farm_setup_flash']);
$saved = isset($_GET['saved']);
$stepErrors = $_SESSION['farm_setup_errors'] ?? [];
$stepOld = $_SESSION['farm_setup_old'] ?? [];

/* ---------- progress ---------- */
$progress = ['current_step' => 'welcome', 'identity_done' => 0, 'location_done' => 0, 'baseline_done' => 0, 'review_done' => 0, 'active_farm_id' => 0];
try {
    $stmt = $conn->prepare('SELECT current_step, identity_done, location_done, baseline_done, review_done, active_farm_id FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $userId); $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($row) $progress = array_merge($progress, $row);
    }
} catch (Throwable $e) { error_log('VAYUMA farm setup progress unavailable.'); }

/* ---------- farms owned by this farmer ---------- */
$farms = [];
try {
    $stmt = $conn->prepare(
        'SELECT f.id, f.farm_name, f.farm_size, f.farm_size_unit, f.land_tenure,
                fl.county_name, fl.sub_county_name, fl.ward_name, fl.village, fl.location_source,
                (SELECT fc.crop_name FROM farm_crops fc WHERE fc.farm_id = f.id AND fc.is_primary = 1 LIMIT 1) AS primary_crop
         FROM farms f
         LEFT JOIN farm_locations fl ON fl.farm_id = f.id
         WHERE f.user_id = ? AND f.status = "active"
         ORDER BY f.id ASC'
    );
    if ($stmt) {
        $stmt->bind_param('i', $userId); $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) $farms[] = $row;
        $stmt->close();
    }
} catch (Throwable $e) { error_log('VAYUMA farm list unavailable.'); }

/* ---------- which step are we on? ---------- */
$validSteps = ['welcome', 'identity', 'location', 'baseline', 'review'];
$step = (string)($_GET['step'] ?? '');
if (!in_array($step, $validSteps, true)) {
    if ($progress['review_done']) $step = 'welcome';
    elseif ($progress['current_step'] !== 'welcome' && (int)$progress['active_farm_id'] > 0) $step = $progress['current_step'];
    elseif (isset($_GET['start'])) $step = 'identity';
    else $step = 'welcome';
}
$farmId = (int)($_GET['farm_id'] ?? 0);
if ($farmId < 1 && $step !== 'welcome') $farmId = (int)$progress['active_farm_id'];

/* ---------- prefill for the active step (ownership-checked) ---------- */
$farm = null; $location = null; $crops = []; $primaryCrop = null;
if ($farmId > 0 && $step !== 'welcome') {
    try {
        $stmt = $conn->prepare('SELECT id, farm_name, farm_size, farm_size_unit, land_tenure FROM farms WHERE id=? AND user_id=? AND status="active" LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('ii', $farmId, $userId); $stmt->execute();
            $farm = $stmt->get_result()->fetch_assoc(); $stmt->close();
        }
        if ($farm) {
            $stmt = $conn->prepare('SELECT county_id, sub_county_id, ward_id, county_name, sub_county_name, ward_name, village, location_source FROM farm_locations WHERE farm_id=? LIMIT 1');
            if ($stmt) {
                $stmt->bind_param('i', $farmId); $stmt->execute();
                $location = $stmt->get_result()->fetch_assoc(); $stmt->close();
            }
            $stmt = $conn->prepare('SELECT crop_name, crop_category, production_type, is_primary, planting_date, plantation_type, establishment_date FROM farm_crops WHERE farm_id=? ORDER BY is_primary DESC, id ASC');
            if ($stmt) {
                $stmt->bind_param('i', $farmId); $stmt->execute();
                $res = $stmt->get_result();
                while ($row = $res->fetch_assoc()) { $crops[] = $row; if ((int)$row['is_primary'] === 1) $primaryCrop = $row; }
                $stmt->close();
            }
        } else {
            $farmId = 0;
        }
    } catch (Throwable $e) { error_log('VAYUMA farm prefill unavailable.'); $farmId = 0; }
}
if ($farmId > 0 && $step !== 'welcome' && !$farm) { header('Location: farm_setup.php'); exit; }

/* ---------- old input overrides prefill ---------- */
$old = $stepOld[$step] ?? [];
unset($_SESSION['farm_setup_errors'], $_SESSION['farm_setup_old']);
$val = static function (string $key, $fallback = '') use ($old) {
    return array_key_exists($key, $old) && $old[$key] !== '' ? (string)$old[$key] : (string)$fallback;
};
$err = static fn(string $key): ?string => $stepErrors[$step][$key] ?? null;

/* ---------- National ID status (account identity chip) ---------- */
$idRecorded = null; // null = unknown, true/false = recorded/not
try {
    $stmt = $conn->prepare('SELECT farmer_id_ciphertext FROM farmer_profiles WHERE user_id=? ORDER BY id LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $userId); $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
        $idRecorded = !empty($row['farmer_id_ciphertext']);
    }
} catch (Throwable $e) { $idRecorded = null; }

/* ---------- catalogues ---------- */
$catalogue = vayuma_crop_catalogue();
$seasonalCrops = []; $perennialCrops = []; $livestock = [];
foreach ($catalogue as $name => [$category, $ptype]) {
    if ($category === 'livestock') $livestock[] = $name;
    elseif ($ptype === 'perennial') $perennialCrops[] = $name;
    else $seasonalCrops[] = $name;
}
$units = vayuma_farm_units();
$tenures = vayuma_land_tenure_options();
$plantations = vayuma_plantation_type_options();
$countiesStatic = vayuma_kenya_counties_static();
$cropMapJs = json_encode(array_map(static fn($m) => ['c' => $m[0], 'p' => $m[1]], $catalogue), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

$stepIndex = ['identity' => 1, 'location' => 2, 'baseline' => 3, 'review' => 4][$step] ?? 0;
$secondarySelected = $old['secondary_crops'] ?? array_map(static fn($c) => $c['crop_name'], array_filter($crops, static fn($c) => (int)$c['is_primary'] !== 1));
?>
<!DOCTYPE html>
<html lang="<?= vayuma_html_lang() ?>">
<head>
    <?php require __DIR__ . '/includes/pwa.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <title>Farm Setup | VAYUMA TRIX</title>
    <link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
    <link rel="stylesheet" href="frontend/css/components.css">
    <link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
    <link rel="stylesheet" href="frontend/css/layout.css">
    <link rel="stylesheet" href="frontend/css/farm-setup.css?v=1">
    <link rel="stylesheet" href="frontend/css/elevate.css?v=3">
    <style>
        .fs-hero-media { border-radius: var(--va-radius-lg); overflow: hidden; margin-bottom: var(--va-space-5); }
        .fs-hero-media img { display: block; width: 100%; height: 200px; object-fit: cover; }
    </style>
</head>
<body class="fs-body">
<main class="fs-page">
    <header class="fs-topbar">
        <a class="fs-brand" href="farmer_dashboard.php">
            <img src="assets/images/brand/shield-source.png" alt="">
            <span>VAYUMA TRIX<small>AGRITECH INNOVATIONS KENYA</small></span>
        </a>
        <a class="fs-exit" href="farmer_dashboard.php">Exit setup</a>
    </header>

    <?php if ($flash !== ''): ?><div class="fs-flash" role="alert"><?= htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if ($saved): ?><div class="fs-saved" role="status">Saved <svg class="va-icon" width="12" height="12" aria-hidden="true"><use href="frontend/images/icons.svg#va-icon-checkmark"/></svg></div><?php endif; ?>

    <?php if ($step !== 'welcome'): ?>
    <nav class="fs-steps" aria-label="Setup progress">
        <ol>
            <li class="<?= $stepIndex >= 1 ? ($stepIndex === 1 ? 'is-current' : 'is-done') : '' ?>"><span class="fs-step-dot">1</span> Farm details</li>
            <li class="<?= $stepIndex >= 2 ? ($stepIndex === 2 ? 'is-current' : 'is-done') : '' ?>"><span class="fs-step-dot">2</span> Location</li>
            <li class="<?= $stepIndex >= 3 ? ($stepIndex === 3 ? 'is-current' : 'is-done') : '' ?>"><span class="fs-step-dot">3</span> What you grow</li>
            <li class="<?= $stepIndex >= 4 ? ($stepIndex === 4 ? 'is-current' : 'is-done') : '' ?>"><span class="fs-step-dot">4</span> Review</li>
        </ol>
        <p class="fs-resume-note">Your answers are saved at every step. You can leave and come back anytime.</p>
    </nav>
    <?php endif; ?>

    <?php /* ============================ WELCOME ============================ */ if ($step === 'welcome'): ?>
    <section class="fs-welcome">
        <div class="fs-hero-media">
            <picture>
                <source srcset="assets/images/pwa/slide-2-aerial-crop-rows.webp" type="image/webp">
                <img src="assets/images/pwa/slide-2-aerial-crop-rows.jpg" alt="Aerial view of tidy green maize crop rows on productive farmland" loading="eager" width="1280" height="698">
            </picture>
        </div>
        <span class="fs-badge">FARM SETUP</span>
        <h1>Welcome, <?= htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') ?> — let's set up your farm.</h1>
        <p class="fs-lead">This takes about three minutes. VAYUMA uses your farm details to give you accurate guidance, connect you to nearby markets and prepare your farm records for the TRIX workspace.</p>
        <ul class="fs-why">
            <li><strong>Farm details</strong> — your farm's name, size and how the land is held.</li>
            <li><strong>Location</strong> — county, sub-county and ward so guidance and logistics fit your area.</li>
            <li><strong>What you grow</strong> — your main crop or livestock and what else you keep.</li>
        </ul>

        <div class="fs-checklist" aria-label="Your setup checklist">
            <div class="fs-chip fs-chip--done"><span aria-hidden="true"><svg class="va-icon" width="12" height="12"><use href="frontend/images/icons.svg#va-icon-checkmark"/></svg></span> Account created</div>
            <?php if ($idRecorded === true): ?>
                <div class="fs-chip fs-chip--done"><span aria-hidden="true"><svg class="va-icon" width="12" height="12"><use href="frontend/images/icons.svg#va-icon-checkmark"/></svg></span> National ID recorded</div>
            <?php elseif ($idRecorded === false): ?>
                <a class="fs-chip fs-chip--todo" href="profile_setup.php">Add your National ID <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
            <?php endif; ?>
            <?php if ($progress['review_done']): ?>
                <div class="fs-chip fs-chip--done"><span aria-hidden="true"><svg class="va-icon" width="12" height="12"><use href="frontend/images/icons.svg#va-icon-checkmark"/></svg></span> Farm details complete</div>
            <?php elseif ($progress['identity_done']): ?>
                <div class="fs-chip fs-chip--todo">Farm details in progress</div>
            <?php else: ?>
                <div class="fs-chip">Farm details not started</div>
            <?php endif; ?>
        </div>

        <?php
        /* Activation checklist: real completion states only; hides itself when done. */
        $vayumaActivation = vayuma_activation_steps($conn, (int)$_SESSION['user_id'], 'farmer');
        if ($vayumaActivation && !$vayumaActivation['all_done']) {
            echo vayuma_activation_checklist_render($vayumaActivation['steps']);
        }
        vayuma_trial_reminders_sync($conn, (int)$_SESSION['user_id']); ?>

        <?php if ($progress['review_done'] || $farms): ?>
            <a class="fs-btn fs-btn--primary fs-btn--full" href="farm_setup.php?step=<?= $progress['review_done'] ? 'welcome' : ($progress['current_step'] !== 'welcome' ? htmlspecialchars($progress['current_step']) : 'identity') ?>&start=1">
                <?= $progress['review_done'] ? 'Manage your farms below' : 'Continue setup' ?> <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
            </a>
        <?php else: ?>
            <a class="fs-btn fs-btn--primary fs-btn--full" href="farm_setup.php?step=identity&start=1">Start setup <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
        <?php endif; ?>

        <?php if ($farms): ?>
        <h2 class="fs-section-title">Your farms</h2>
        <ul class="fs-farm-list">
            <?php foreach ($farms as $f): ?>
            <li>
                <div class="fs-farm-card">
                    <div class="fs-farm-card--head">
                        <strong><?= htmlspecialchars((string)$f['farm_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <span class="fs-tag"><?= htmlspecialchars(ucfirst((string)$f['farm_size_unit']), ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <p>
                        <?= $f['farm_size'] !== null ? htmlspecialchars(rtrim(rtrim((string)$f['farm_size'], '0'), '.') . ' ' . (string)$f['farm_size_unit'], ENT_QUOTES, 'UTF-8') . ' · ' : '' ?>
                        <?= htmlspecialchars((string)($f['county_name'] ?? ($f['village'] ?? 'Location not set')), ENT_QUOTES, 'UTF-8') ?>
                        <?= $f['primary_crop'] ? ' · ' . htmlspecialchars((string)$f['primary_crop'], ENT_QUOTES, 'UTF-8') : ' · No crop recorded' ?>
                    </p>
                    <div class="fs-farm-card--actions">
                        <a href="farm_setup.php?step=review&farm_id=<?= (int)$f['id'] ?>">View &amp; edit</a>
                    </div>
                </div>
            </li>
            <?php endforeach; ?>
        </ul>
        <a class="fs-btn fs-btn--ghost fs-btn--full" href="farm_setup.php?step=identity&intent=new">+ Add another farm</a>
        <?php endif; ?>
    </section>

    <?php /* ============================ STEP 1: IDENTITY ============================ */ elseif ($step === 'identity'): ?>
    <section class="fs-card">
        <h1 class="fs-title">Farm details</h1>
        <p class="fs-lead">Tell VAYUMA about this farm. You can register more farms later.</p>
        <form method="POST" action="auth/save_farm_step.php" novalidate>
            <?= vayuma_csrf_field() ?>
            <input type="hidden" name="step" value="identity">
            <?php if (isset($_GET['intent']) && $_GET['intent'] === 'new'): ?><input type="hidden" name="intent" value="new_farm"><?php endif; ?>
            <?php if ($farmId > 0): ?><input type="hidden" name="farm_id" value="<?= (int)$farmId ?>"><?php endif; ?>

            <div class="fs-field">
                <label for="farm_name">Farm / shamba name <span class="fs-req">*</span></label>
                <input id="farm_name" name="farm_name" type="text" maxlength="150" required
                       value="<?= htmlspecialchars($val('farm_name', $farm['farm_name'] ?? ($fullName !== '' ? $fullName . ' Farm' : '')), ENT_QUOTES, 'UTF-8') ?>"
                       placeholder="e.g. Green Valley Shamba" aria-describedby="farm_name_error">
                <?php if ($e = $err('farm_name')): ?><p class="fs-error" id="farm_name_error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            </div>

            <div class="fs-row">
                <div class="fs-field fs-grow">
                    <label for="farm_size">Farm size <span class="fs-req">*</span></label>
                    <input id="farm_size" name="farm_size" type="text" inputmode="decimal" required
                           value="<?= htmlspecialchars($val('farm_size', $farm['farm_size'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                           placeholder="e.g. 2.5" aria-describedby="farm_size_error">
                    <?php if ($e = $err('farm_size')): ?><p class="fs-error" id="farm_size_error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                </div>
                <div class="fs-field">
                    <label for="farm_size_unit">Unit <span class="fs-req">*</span></label>
                    <select id="farm_size_unit" name="farm_size_unit">
                        <?php foreach ($units as $u): ?>
                        <option value="<?= htmlspecialchars($u, ENT_QUOTES, 'UTF-8') ?>" <?= ($val('farm_size_unit', $farm['farm_size_unit'] ?? 'acres')) === $u ? 'selected' : '' ?>><?= ucfirst($u) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($e = $err('farm_size_unit')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                </div>
            </div>

            <div class="fs-field">
                <label for="land_tenure">Land tenure — how is this land held? <span class="fs-req">*</span></label>
                <select id="land_tenure" name="land_tenure" required>
                    <option value="">Select…</option>
                    <?php foreach ($tenures as $t): ?>
                    <option value="<?= htmlspecialchars($t, ENT_QUOTES, 'UTF-8') ?>" <?= ($val('land_tenure', $farm['land_tenure'] ?? '')) === $t ? 'selected' : '' ?>><?= htmlspecialchars($t, ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($e = $err('land_tenure')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            </div>

            <div class="fs-actions">
                <a class="fs-btn fs-btn--ghost" href="farm_setup.php">Back</a>
                <button type="submit" class="fs-btn fs-btn--primary">Save and continue <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
            </div>
        </form>
    </section>

    <?php /* ============================ STEP 2: LOCATION ============================ */ elseif ($step === 'location'): ?>
    <section class="fs-card">
        <h1 class="fs-title">Where is this farm?</h1>
        <p class="fs-lead">Choose from the official county list. If your area is missing, switch to manual entry — it will be marked as unverified.</p>
        <form method="POST" action="auth/save_farm_step.php" id="locationForm" novalidate>
            <?= vayuma_csrf_field() ?>
            <input type="hidden" name="step" value="location">
            <?php if ($farmId > 0): ?><input type="hidden" name="farm_id" value="<?= (int)$farmId ?>"><?php endif; ?>
            <input type="hidden" name="location_mode" id="location_mode" value="<?= htmlspecialchars($val('location_mode', ($location['location_source'] ?? 'catalogue') === 'manual' ? 'manual' : 'catalogue'), ENT_QUOTES, 'UTF-8') ?>">
            <script id="locPrefill" type="application/json"><?= json_encode(['c' => (int)($location['county_id'] ?? 0), 's' => (int)($location['sub_county_id'] ?? 0), 'w' => (int)($location['ward_id'] ?? 0)], JSON_HEX_TAG | JSON_HEX_AMP) ?></script>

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
                        <option value="<?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?>" <?= strcasecmp($val('county_name', $location['county_name'] ?? ''), $c) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($e = $err('county_name')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                </div>
                <div class="fs-row">
                    <div class="fs-field fs-grow">
                        <label for="sub_county_name">Sub-county (optional)</label>
                        <input id="sub_county_name" name="sub_county_name" type="text" maxlength="120" value="<?= htmlspecialchars($val('sub_county_name', $location['sub_county_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="e.g. Githunguri">
                    </div>
                    <div class="fs-field fs-grow">
                        <label for="ward_name">Ward (optional)</label>
                        <input id="ward_name" name="ward_name" type="text" maxlength="120" value="<?= htmlspecialchars($val('ward_name', $location['ward_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="e.g. Gikambura">
                    </div>
                </div>
            </div>

            <div class="fs-field">
                <label for="village">Village / estate (optional)</label>
                <input id="village" name="village" type="text" maxlength="150" value="<?= htmlspecialchars($val('village', $location['village'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="e.g. Kwa Ndeiya">
                <?php if ($e = $err('village')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            </div>

            <div class="fs-actions">
                <a class="fs-btn fs-btn--ghost" href="farm_setup.php?step=identity&farm_id=<?= (int)$farmId ?>">Back</a>
                <button type="submit" class="fs-btn fs-btn--primary">Save and continue <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
            </div>
        </form>
    </section>

    <?php /* ============================ STEP 3: BASELINE ============================ */ elseif ($step === 'baseline'): ?>
    <section class="fs-card">
        <h1 class="fs-title">What do you grow or keep?</h1>
        <p class="fs-lead">Pick your main enterprise, and anything else on this farm.</p>
        <form method="POST" action="auth/save_farm_step.php" id="baselineForm" novalidate>
            <?= vayuma_csrf_field() ?>
            <input type="hidden" name="step" value="baseline">
            <?php if ($farmId > 0): ?><input type="hidden" name="farm_id" value="<?= (int)$farmId ?>"><?php endif; ?>
            <script id="cropMap" type="application/json"><?= $cropMapJs ?></script>

            <div class="fs-field">
                <label for="primary_crop">Main crop / livestock <span class="fs-req">*</span></label>
                <select id="primary_crop" name="primary_crop">
                    <option value="">Select…</option>
                    <optgroup label="Seasonal crops">
                        <?php foreach ($seasonalCrops as $c): ?><option value="<?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?>" <?= strcasecmp($val('primary_crop', $primaryCrop['crop_name'] ?? ''), $c) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                    </optgroup>
                    <optgroup label="Perennial crops">
                        <?php foreach ($perennialCrops as $c): ?><option value="<?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?>" <?= strcasecmp($val('primary_crop', $primaryCrop['crop_name'] ?? ''), $c) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                    </optgroup>
                    <optgroup label="Livestock">
                        <?php foreach ($livestock as $c): ?><option value="<?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?>" <?= strcasecmp($val('primary_crop', $primaryCrop['crop_name'] ?? ''), $c) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                    </optgroup>
                    <option value="__other__" <?= strcasecmp($val('primary_crop', $primaryCrop['crop_name'] ?? ''), '__other__') === 0 || ($primaryCrop === null && ($val('primary_crop_other')) !== '') ? 'selected' : '' ?>>Other (type it below)</option>
                </select>
                <?php if ($e = $err('primary_crop')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            </div>

            <div class="fs-field" id="primary-other-wrap" <?= strcasecmp($val('primary_crop', ($primaryCrop !== null && !vayuma_crop_catalogue_entry((string)$primaryCrop['crop_name']) ? '' : '')), '__other__') === 0 || ($primaryCrop !== null && !vayuma_crop_catalogue_entry((string)$primaryCrop['crop_name'])) ? '' : 'hidden' ?>>
                <label for="primary_crop_other">Other — what do you grow or keep?</label>
                <input id="primary_crop_other" name="primary_crop_other" type="text" maxlength="120" value="<?= htmlspecialchars($val('primary_crop_other', $primaryCrop !== null && !vayuma_crop_catalogue_entry((string)$primaryCrop['crop_name']) ? (string)$primaryCrop['crop_name'] : ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="e.g. Pyrethrum">
            </div>

            <div class="fs-field" id="custom-type-wrap" hidden>
                <span class="fs-label-text">Is it a seasonal crop, perennial crop or livestock?</span>
                <div class="fs-radio-row">
                    <label><input type="radio" name="primary_crop_type" value="seasonal" <?= $val('primary_crop_type') === 'seasonal' ? 'checked' : '' ?>> Seasonal crop</label>
                    <label><input type="radio" name="primary_crop_type" value="perennial" <?= $val('primary_crop_type') === 'perennial' ? 'checked' : '' ?>> Perennial crop</label>
                    <label><input type="radio" name="primary_crop_type" value="livestock" <?= $val('primary_crop_type') === 'livestock' ? 'checked' : '' ?>> Livestock</label>
                </div>
            </div>

            <div id="perennial-fields" hidden>
                <div class="fs-field">
                    <label for="plantation_type">Plantation type</label>
                    <select id="plantation_type" name="plantation_type">
                        <option value="">Select…</option>
                        <?php foreach ($plantations as $p): ?><option value="<?= htmlspecialchars($p, ENT_QUOTES, 'UTF-8') ?>" <?= strcasecmp($val('plantation_type', $primaryCrop['plantation_type'] ?? ''), $p) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($p, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                    </select>
                    <?php if ($e = $err('plantation_type')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                </div>
                <div class="fs-field">
                    <label for="establishment_date">Established (date or year) <span class="fs-req">*</span></label>
                    <input id="establishment_date" name="establishment_date" type="date" value="<?= htmlspecialchars($val('establishment_date', $primaryCrop['establishment_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <small class="fs-hint">When the trees/bushes were planted. Leave blank only if unknown — then use the planting date field instead.</small>
                    <?php if ($e = $err('establishment_date')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                </div>
            </div>

            <div class="fs-field" id="seasonal-date-field">
                <label for="planting_date">Current season planting date (optional)</label>
                <input id="planting_date" name="planting_date" type="date" value="<?= htmlspecialchars($val('planting_date', $primaryCrop['planting_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                <small class="fs-hint">Skip if nothing is planted right now.</small>
            </div>

            <fieldset class="fs-field">
                <legend>Other crops / livestock on this farm <small>(choose up to 6)</small></legend>
                <div class="fs-chipgrid" id="secondaryGrid">
                    <?php $sel = is_array($secondarySelected) ? array_map('strtolower', $secondarySelected) : []; ?>
                    <?php foreach (array_merge($seasonalCrops, $perennialCrops, $livestock) as $c): ?>
                    <label class="fs-check"><input type="checkbox" name="secondary_crops[]" value="<?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?>" <?= in_array(strtolower($c), $sel, true) ? 'checked' : '' ?>> <?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?></label>
                    <?php endforeach; ?>
                </div>
                <small class="fs-hint"><span id="secCount"><?= count(array_filter($sel)) ?></span>/6 selected</small>
            </fieldset>

            <div class="fs-field fs-consent">
                <label class="fs-check">
                    <input type="checkbox" name="agronomic_consent" value="1" <?= $val('agronomic_consent') === '1' ? 'checked' : '' ?>>
                    <span>I agree that VAYUMA may use these farm details to provide agricultural recommendations, market matching and advisory content for this farm.</span>
                </label>
                <?php if ($e = $err('agronomic_consent')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            </div>

            <div class="fs-actions">
                <a class="fs-btn fs-btn--ghost" href="farm_setup.php?step=location&farm_id=<?= (int)$farmId ?>">Back</a>
                <button type="submit" class="fs-btn fs-btn--primary">Save and review <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
            </div>
        </form>
    </section>

    <?php /* ============================ STEP 4: REVIEW ============================ */ elseif ($step === 'review'): ?>
    <section class="fs-card">
        <h1 class="fs-title">Review your farm</h1>
        <p class="fs-lead">Check everything below. Use Edit to change a section — your answers stay saved.</p>
        <?php if ($e = $err('farm')): ?><p class="fs-error fs-error--block"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>

        <div class="fs-review">
            <div class="fs-review--row">
                <h2>Farm details <a href="farm_setup.php?step=identity&farm_id=<?= (int)$farmId ?>">Edit</a></h2>
                <dl>
                    <div><dt>Name</dt><dd><?= htmlspecialchars((string)($farm['farm_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Size</dt><dd><?= $farm['farm_size'] !== null ? htmlspecialchars(rtrim(rtrim((string)$farm['farm_size'], '0'), '.') . ' ' . (string)$farm['farm_size_unit'], ENT_QUOTES, 'UTF-8') : '—' ?></dd></div>
                    <div><dt>Tenure</dt><dd><?= htmlspecialchars((string)($farm['land_tenure'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></dd></div>
                </dl>
            </div>
            <div class="fs-review--row">
                <h2>Location <a href="farm_setup.php?step=location&farm_id=<?= (int)$farmId ?>">Edit</a></h2>
                <dl>
                    <div><dt>County</dt><dd><?= htmlspecialchars((string)($location['county_name'] ?? 'Not set'), ENT_QUOTES, 'UTF-8') ?><?= ($location['location_source'] ?? '') === 'manual' ? ' <em class="fs-unverified">(manual entry)</em>' : '' ?></dd></div>
                    <div><dt>Sub-county</dt><dd><?= htmlspecialchars((string)($location['sub_county_name'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Ward</dt><dd><?= htmlspecialchars((string)($location['ward_name'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <div><dt>Village</dt><dd><?= htmlspecialchars((string)($location['village'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></dd></div>
                </dl>
            </div>
            <div class="fs-review--row">
                <h2>What you grow <a href="farm_setup.php?step=baseline&farm_id=<?= (int)$farmId ?>">Edit</a></h2>
                <?php if ($primaryCrop): ?>
                <dl>
                    <div><dt>Main</dt><dd><?= htmlspecialchars((string)$primaryCrop['crop_name'], ENT_QUOTES, 'UTF-8') ?><?= $primaryCrop['production_type'] === 'perennial' && $primaryCrop['plantation_type'] ? ' · ' . htmlspecialchars((string)$primaryCrop['plantation_type'], ENT_QUOTES, 'UTF-8') : '' ?></dd></div>
                    <?php if ($primaryCrop['production_type'] === 'perennial' && $primaryCrop['establishment_date']): ?>
                    <div><dt>Established</dt><dd><?= htmlspecialchars((string)$primaryCrop['establishment_date'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <?php elseif ($primaryCrop['planting_date']): ?>
                    <div><dt>Planted</dt><dd><?= htmlspecialchars((string)$primaryCrop['planting_date'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                    <?php endif; ?>
                    <div><dt>Also on the farm</dt><dd><?= $crops && count($crops) > 1 ? htmlspecialchars(implode(', ', array_map(static fn($c) => (string)$c['crop_name'], array_filter($crops, static fn($c) => (int)$c['is_primary'] !== 1))), ENT_QUOTES, 'UTF-8') : '—' ?></dd></div>
                    <div><dt>Data consent</dt><dd>Granted for this farm's advisory and market matching</dd></div>
                </dl>
                <?php else: ?>
                <p class="fs-note">No crop recorded yet — <a href="farm_setup.php?step=baseline&farm_id=<?= (int)$farmId ?>">add what you grow</a>.</p>
                <?php endif; ?>
            </div>
        </div>

        <form method="POST" action="auth/save_farm_step.php">
            <?= vayuma_csrf_field() ?>
            <input type="hidden" name="step" value="review">
            <?php if ($farmId > 0): ?><input type="hidden" name="farm_id" value="<?= (int)$farmId ?>"><?php endif; ?>
            <div class="fs-actions">
                <a class="fs-btn fs-btn--ghost" href="farm_setup.php">Back to overview</a>
                <button type="submit" class="fs-btn fs-btn--primary">Save and complete setup</button>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <footer class="fs-footer">
        <p>VAYUMA TRIX AGRITECH INNOVATIONS KENYA — your farm information stays on your account.</p>
    </footer>
</main>

<script src="frontend/js/farm-setup.js?v=1" defer></script>
<script src="assets/js/vayuma-language.js" defer></script>
</body>
</html>
