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
require_once __DIR__ . '/includes/schema_guard.php';
require_once __DIR__ . '/lib/trial_reminders.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/farm_setup_catalogue.php';
require_once __DIR__ . '/includes/farm_workspace.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: login.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'farmer') { header('Location: dashboard.php'); exit; }

$userId = (int)$_SESSION['user_id'];
$fullName = (string)($_SESSION['full_name'] ?? 'Farmer');
$flash = (string)($_SESSION['farm_setup_flash'] ?? ''); unset($_SESSION['farm_setup_flash']);
$saved = isset($_GET['saved']);
$stepErrors = $_SESSION['farm_setup_errors'] ?? [];
$stepOld = $_SESSION['farm_setup_old'] ?? [];
if (!is_string($_SESSION['farm_setup_location_token'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $_SESSION['farm_setup_location_token'])) {
    $_SESSION['farm_setup_location_token'] = bin2hex(random_bytes(32));
}
$locationSubmissionToken = $_SESSION['farm_setup_location_token'];

/* ---------- progress ---------- */
$progress = ['current_step' => 'welcome', 'identity_done' => 0, 'location_done' => 0, 'baseline_done' => 0, 'review_done' => 0, 'active_farm_id' => 0, 'agronomic_consent_at' => null];
try {
    $stmt = $conn->prepare('SELECT current_step, identity_done, location_done, baseline_done, review_done, active_farm_id, agronomic_consent_at FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1');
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
if ($step === 'crop') $step = 'baseline'; // next-step deep link: the crop question lives on the baseline step (#add-crop)
if (!in_array($step, $validSteps, true)) {
    if ($progress['review_done']) $step = 'welcome';
    elseif ($progress['current_step'] !== 'welcome' && (int)$progress['active_farm_id'] > 0) $step = $progress['current_step'];
    elseif (isset($_GET['start'])) $step = 'identity';
    else $step = 'welcome';
}
$farmId = (int)($_GET['farm_id'] ?? 0);
if ($farmId < 1 && $step !== 'welcome') $farmId = (int)$progress['active_farm_id'];

/*
 * ONE setup journey (decided 2026-12-22).
 *
 * setup_wizard.php is the canonical flow: it is the only page that collects all
 * six things the completion gate demands (farm name, size, unit, location,
 * primary enterprise, agronomic consent), and the only one that records
 * the three farmer signals the Intelligence Engine and the Notification Centre
 * read — experience level, advice language, daily reminder time. This page's
 * five-step flow asked for a subset, wrote a different progress ledger
 * (farmer_onboarding_progress.current_step) and could therefore be finished while
 * the dashboard still refused entry.
 *
 * Guardrails, in order:
 *   - POSTs are never moved (auth/save_farm_step.php still serves queued offline
 *     saves and the "add another farm" path below).
 *   - ?intent=new stays here: the wizard edits the farmer's PRIMARY farm, so
 *     sending an "add another farm" click into it would overwrite farm #1.
 *   - If the intelligence tables are not migrated, stay here. setup_wizard.php
 *     redirects to this page in exactly that case; obeying both would loop.
 *   - A farmer who has already completed setup is EDITING, so they get the real
 *     editor for that data instead of being bounced back out of the dashboard.
 */
require_once __DIR__ . '/includes/dashboard_sync.php';
require_once __DIR__ . '/includes/setup_requirements.php';
$setupRedirect = vayuma_setup_legacy_route(
    $_GET,
    (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    vayuma_setup_gate_state($conn, $userId),
    vayuma_sync_tables_ready($conn),
    $farmId
);
if ($setupRedirect !== null) {
    header('Location: ' . $setupRedirect['href'], true, 302);
    exit;
}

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
            $stmt = $conn->prepare('SELECT county_id, sub_county_id, ward_id, county_name, sub_county_name, ward_name, village, latitude, longitude, location_source, updated_at FROM farm_locations WHERE farm_id=? LIMIT 1');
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
$locationSnapshotSignature = vayuma_farm_location_signature($farmId, $userId, is_array($location) ? $location : null, (string)($_SESSION['vayuma_csrf_token'] ?? ''));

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
    $farmerIdSelect = vayuma_schema_select($conn, 'farmer_profiles', '', 'farmer_id', 'NULL', 'farmer_id');
    $legacyFarmerIdSelect = vayuma_schema_select($conn, 'farmer_profiles', '', 'farmer_id_ciphertext', 'NULL', 'farmer_id_ciphertext');
    $stmt = $conn->prepare('SELECT ' . $farmerIdSelect . ',' . $legacyFarmerIdSelect . ' FROM farmer_profiles WHERE user_id=? ORDER BY id LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $userId); $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
        $idRecorded = !empty($row['farmer_id']) || !empty($row['farmer_id_ciphertext']);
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
$secondarySelected = $old['secondary_crops'] ?? array_values(array_map(static fn($c) => $c['crop_name'], array_filter($crops, static fn($c) => (int)$c['is_primary'] !== 1)));
$progressConsent = !empty($progress['agronomic_consent_at']);
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$arrowSvg = '<svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';

/* Location step: saved coordinates + county centroids for client-side "near X county". */
$gpsLat = $val('latitude', isset($location['latitude']) && $location['latitude'] !== null ? rtrim(rtrim(number_format((float)$location['latitude'], 6, '.', ''), '0'), '.') : '');
$gpsLon = $val('longitude', isset($location['longitude']) && $location['longitude'] !== null ? rtrim(rtrim(number_format((float)$location['longitude'], 6, '.', ''), '0'), '.') : '');
$hasSavedGps = $gpsLat !== '' && $gpsLon !== '' && vayuma_kenya_coordinates_valid($gpsLat, $gpsLon);
$centroidsJs = '{}';
if ($step === 'location') {
    $centroidPayload = [];
    foreach (vayuma_kenya_counties_static() as $staticCounty) {
        $c = vayuma_county_centroid($staticCounty);
        if ($c) $centroidPayload[] = ['n' => $staticCounty, 'k' => vayuma_county_key($staticCounty), 'a' => $c['lat'], 'o' => $c['lon']];
    }
    $centroidsJs = json_encode($centroidPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}
$gpsStrings = json_encode([
    'locating' => t('fs_gps_locating'), 'ok' => t('fs_gps_ok'), 'saved' => t('fs_gps_saved'), 'accuracy' => t('fs_gps_accuracy'),
    'near' => t('fs_gps_near'), 'low' => t('fs_gps_low'), 'denied' => t('fs_gps_denied'), 'unavailable' => t('fs_gps_unavailable'),
    'timeout' => t('fs_gps_timeout'), 'unsupported' => t('fs_gps_unsupported'), 'insecure' => t('fs_gps_insecure'),
    'again' => t('fs_gps_btn_again'), 'capture' => t('fs_gps_btn'), 'hint' => t('fs_gps_hint'),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);

/* Baseline step: crop picker data. */
$secondaryDates = is_array($old['secondary_dates'] ?? null) ? $old['secondary_dates'] : [];
foreach ($crops as $c) {
    if ((int)$c['is_primary'] !== 1 && !isset($secondaryDates[$c['crop_name']]) && !empty($c['planting_date'])) $secondaryDates[$c['crop_name']] = (string)$c['planting_date'];
}
$pickerStrings = json_encode([
    'count' => t('fs_selected_count'), 'none' => t('fs_selected_none'), 'limit' => t('fs_limit_reached'),
    'planted' => t('fs_planted_on'), 'remove' => t('fs_remove_item'), 'main' => t('fs_is_main'),
    'seasonal' => t('fs_group_seasonal'), 'perennial' => t('fs_group_perennial'), 'livestock' => t('fs_group_livestock'),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
$plantMax = date('Y-m-d', strtotime('+120 days'));
$plantMin = date('Y-m-d', strtotime('-5 years'));
$todayIso = date('Y-m-d');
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
    <link rel="stylesheet" href="frontend/css/farm-setup.css?v=3">
    <?php if ($step === 'location'): ?><link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"><?php endif; ?>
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
    <?php if ($step !== 'review' && ($farmErr = $err('farm'))): ?><div class="fs-flash" role="alert"><?= $h($farmErr) ?></div><?php endif; ?>
    <?php if ($saved): ?><div class="fs-saved" role="status">Farm location saved. <a href="weather.php?farm=<?= (int)$farmId ?>&amp;refresh=1">Check fresh farm weather</a> <a href="farm_setup.php?step=baseline&amp;farm_id=<?= (int)$farmId ?>#add-crop">Continue to crop setup</a></div><?php endif; ?>

    <?php
    /* One-line next step. Inside the wizard only urgent work (waiting buyers,
       weather clashes, overdue tasks) may interrupt; setup steps stay quiet. */
    require_once __DIR__ . '/lib/next_steps.php';
    echo vayuma_ns_render(vayuma_ns_steps($conn, $userId, 'farmer', [
        'current_page' => 'farm_setup.php',
        'skip' => $step === 'welcome' ? [] : vayuma_ns_snoozable_keys(),
    ]), ['compact' => true]);
    ?>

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
            <li><strong><?= $h(t('fs_why_location_t')) ?></strong> — <?= $h(t('fs_why_location')) ?></li>
            <li><strong>What you grow</strong> — your main crop or livestock and what else you keep.</li>
        </ul>

        <div class="fs-checklist" aria-label="Your setup checklist">
            <div class="fs-chip fs-chip--done"><span aria-hidden="true"><svg class="va-icon" width="12" height="12"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg></span> Account created</div>
            <?php if ($idRecorded === true): ?>
                <div class="fs-chip fs-chip--done"><span aria-hidden="true"><svg class="va-icon" width="12" height="12"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg></span> National ID recorded</div>
            <?php elseif ($idRecorded === false): ?>
                <a class="fs-chip fs-chip--todo" href="profile_setup.php">Add your National ID <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
            <?php endif; ?>
            <?php if ($progress['review_done']): ?>
                <div class="fs-chip fs-chip--done"><span aria-hidden="true"><svg class="va-icon" width="12" height="12"><use href="frontend/images/icons.svg?v=20261218#va-icon-checkmark"/></svg></span> Farm details complete</div>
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

        <!-- Conversational onboarding: one question per screen. Alternative to the field-by-field wizard above. -->
        <a class="fs-btn fs-btn--outline fs-btn--full" href="onboarding/step.php" style="margin-top:10px;">
            Set up your farm step by step <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
        </a>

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
        <form method="POST" action="auth/save_farm_step.php" data-offline-queue="save_farm_step" data-queue-account="<?= (int)$userId ?>" novalidate>
            <?= vayuma_csrf_field() ?>
            <input type="hidden" name="client_request_uuid" value="<?= $h(bin2hex(random_bytes(16))) ?>">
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
                <label for="land_tenure">Land tenure — how is this land held? (optional) <span class="fs-req">*</span></label>
                <select id="land_tenure" name="land_tenure">
                    <option value="">Select…</option>
                    <?php foreach ($tenures as $t): ?>
                    <option value="<?= htmlspecialchars($t, ENT_QUOTES, 'UTF-8') ?>" <?= ($val('land_tenure', $farm['land_tenure'] ?? '')) === $t ? 'selected' : '' ?>><?= htmlspecialchars($t, ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($e = $err('land_tenure')): ?><p class="fs-error"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            </div>

            <div class="fs-actions">
                <a class="fs-btn fs-btn--ghost" href="farm_setup.php">Back</a>
                <button type="submit" class="fs-btn fs-btn--primary" data-busy-label="Saving…">Save and continue <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
            </div>
        </form>
    </section>

    <?php /* ============================ STEP 2: LOCATION ============================ */ elseif ($step === 'location'): ?>
    <section class="fs-card">
        <h1 class="fs-title"><?= $h(t('fs_loc_title')) ?></h1>
        <p class="fs-lead"><?= $h(t('fs_loc_lead')) ?></p>
        <form method="POST" action="auth/save_farm_step.php" data-offline-queue="save_farm_step" data-queue-account="<?= (int)$userId ?>" id="locationForm" class="<?= $hasSavedGps ? 'is-gps' : '' ?>" novalidate>
            <?= vayuma_csrf_field() ?>
            <input type="hidden" name="client_request_uuid" value="<?= $h(bin2hex(random_bytes(16))) ?>">
            <input type="hidden" name="step" value="location">
            <input type="hidden" name="submission_token" value="<?= $h($locationSubmissionToken) ?>">
            <input type="hidden" name="location_updated_at" value="<?= $h($location['updated_at'] ?? '') ?>">
            <input type="hidden" name="location_signature" value="<?= $h($locationSnapshotSignature) ?>">
            <?php if ($farmId > 0): ?><input type="hidden" name="farm_id" value="<?= (int)$farmId ?>"><?php endif; ?>
            <input type="hidden" name="location_mode" id="location_mode" value="<?= $h($val('location_mode', ($location['location_source'] ?? 'catalogue') === 'manual' ? 'manual' : 'catalogue')) ?>">
            <input type="hidden" name="location_method" id="location_method" value="<?= $h($val('location_method', 'gps')) ?>">
            <script id="locPrefill" type="application/json"><?= json_encode(['c' => (int)($location['county_id'] ?? 0), 's' => (int)($location['sub_county_id'] ?? 0), 'w' => (int)($location['ward_id'] ?? 0)], JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
            <script id="countyCentroids" type="application/json"><?= $centroidsJs ?></script>
            <script id="gpsStrings" type="application/json"><?= $gpsStrings ?></script>

            <div class="fs-location-choices" role="group" aria-label="Choose how to set your farm location">
                <button type="button" class="fs-location-choice" data-location-choice="gps" aria-pressed="true"><strong>Pin precise farm GPS</strong><span>Use your location and map pin for local weather.</span></button>
                <button type="button" class="fs-location-choice" data-location-choice="area" aria-pressed="false"><strong>Choose my area</strong><span>Select a county and area instead.</span></button>
            </div>

            <div id="gpsLocationOption" data-location-option="gps">
            <div class="fs-gps" id="gpsCard" data-state="<?= $hasSavedGps ? 'ok' : 'idle' ?>">
                <div class="fs-gps__row">
                    <span class="fs-gps__icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.6"/></svg>
                    </span>
                    <div class="fs-gps__body">
                        <strong class="fs-gps__title"><?= $h(t('fs_gps_title')) ?></strong>
                        <p class="fs-gps__status" id="gpsStatus" role="status" aria-live="polite"><?= $hasSavedGps ? $h(t('fs_gps_saved') . ' · ' . $gpsLat . ', ' . $gpsLon) : $h(t('fs_gps_hint')) ?></p>
                    </div>
                </div>
                <div class="fs-gps__actions">
                    <button type="button" class="fs-btn fs-btn--primary fs-gps__btn" id="gpsBtn">
                        <svg class="fs-gps__spin" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M12 3a9 9 0 1 0 9 9"/></svg>
                        <span id="gpsBtnLabel"><?= $h($hasSavedGps ? t('fs_gps_btn_again') : t('fs_gps_btn')) ?></span>
                    </button>
                    <button type="button" class="fs-gps__clear" id="gpsClear" <?= $hasSavedGps ? '' : 'hidden' ?>><?= $h(t('fs_gps_remove')) ?></button>
                </div>
                <input type="hidden" name="latitude" id="latitude" value="<?= $h($hasSavedGps ? $gpsLat : '') ?>">
                <input type="hidden" name="longitude" id="longitude" value="<?= $h($hasSavedGps ? $gpsLon : '') ?>">
                <?php if ($e = $err('gps')): ?><p class="fs-error"><?= $h($e) ?></p><?php endif; ?>
                <div id="farmMapPin" class="fs-gps__map" style="height:220px;border-radius:12px;overflow:hidden;border:1px solid var(--va-border-light);margin-top:10px;" aria-label="Farm map: tap or drag the pin to set the farm GPS"></div>
                <p class="fs-gps__privacy">Tap the map or drag the pin to place your farm location, then save it below.</p>
                <p class="fs-gps__privacy"><?= $h(t('fs_gps_privacy')) ?></p>
            </div>

            </div>
            <div id="areaLocationOption" data-location-option="area" hidden>
            <h2 class="fs-subhead"><?= $h(t('fs_area_title')) ?></h2>
            <p class="fs-hint fs-area-note" id="areaNote" data-gps="<?= $h(t('fs_area_optional_gps')) ?>" data-nogps="<?= $h(t('fs_area_required')) ?>"><?= $h($hasSavedGps ? t('fs_area_optional_gps') : t('fs_area_required')) ?></p>

            <div class="fs-mode-switch" role="group" aria-label="<?= $h(t('fs_area_title')) ?>">
                <button type="button" class="fs-mode" data-mode="catalogue"><?= $h(t('fs_mode_official')) ?></button>
                <button type="button" class="fs-mode" data-mode="manual"><?= $h(t('fs_mode_manual')) ?></button>
            </div>

            <div id="loc-catalogue" class="fs-loc-mode">
                <div class="fs-field">
                    <label for="county_id"><?= $h(t('fs_county')) ?> <span class="fs-req fs-req--gps">*</span></label>
                    <select id="county_id" name="county_id" data-catalogue><option value="">Loading counties…</option></select>
                    <?php if ($e = $err('county_id')): ?><p class="fs-error"><?= $h($e) ?></p><?php endif; ?>
                </div>
                <div class="fs-field">
                    <label for="sub_county_id"><?= $h(t('fs_sub_county')) ?> <span class="fs-req fs-req--gps">*</span></label>
                    <select id="sub_county_id" name="sub_county_id" data-catalogue disabled><option value="">Select county first</option></select>
                    <?php if ($e = $err('sub_county_id')): ?><p class="fs-error"><?= $h($e) ?></p><?php endif; ?>
                </div>
                <div class="fs-field">
                    <label for="ward_id"><?= $h(t('fs_ward')) ?> <span class="fs-req fs-req--gps">*</span></label>
                    <select id="ward_id" name="ward_id" data-catalogue disabled><option value="">Select sub-county first</option></select>
                    <?php if ($e = $err('ward_id')): ?><p class="fs-error"><?= $h($e) ?></p><?php endif; ?>
                </div>
            </div>

            <div id="loc-manual" class="fs-loc-mode" hidden>
                <p class="fs-note">Manual entry — your sub-county and ward are typed, not verified against the official list.</p>
                <div class="fs-field">
                    <label for="county_name"><?= $h(t('fs_county')) ?> <span class="fs-req fs-req--gps">*</span></label>
                    <select id="county_name" name="county_name">
                        <option value=""><?= $h(t('fs_select_county')) ?></option>
                        <?php foreach ($countiesStatic as $c): ?>
                        <option value="<?= $h($c) ?>" data-key="<?= $h(vayuma_county_key($c)) ?>" <?= strcasecmp($val('county_name', $location['county_name'] ?? ''), $c) === 0 ? 'selected' : '' ?>><?= $h($c) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($e = $err('county_name')): ?><p class="fs-error"><?= $h($e) ?></p><?php endif; ?>
                </div>
                <div class="fs-row">
                    <div class="fs-field fs-grow">
                        <label for="sub_county_name"><?= $h(t('fs_sub_county')) ?> <small>(<?= $h(t('fs_optional')) ?>)</small></label>
                        <input id="sub_county_name" name="sub_county_name" type="text" maxlength="120" value="<?= $h($val('sub_county_name', $location['sub_county_name'] ?? '')) ?>" placeholder="e.g. Githunguri">
                        <?php if ($e = $err('sub_county_name')): ?><p class="fs-error"><?= $h($e) ?></p><?php endif; ?>
                    </div>
                    <div class="fs-field fs-grow">
                        <label for="ward_name"><?= $h(t('fs_ward')) ?> <small>(<?= $h(t('fs_optional')) ?>)</small></label>
                        <input id="ward_name" name="ward_name" type="text" maxlength="120" value="<?= $h($val('ward_name', $location['ward_name'] ?? '')) ?>" placeholder="e.g. Gikambura">
                        <?php if ($e = $err('ward_name')): ?><p class="fs-error"><?= $h($e) ?></p><?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="fs-field">
                <label for="village"><?= $h(t('fs_village')) ?> <small>(<?= $h(t('fs_optional')) ?>)</small></label>
                <input id="village" name="village" type="text" maxlength="150" value="<?= $h($val('village', $location['village'] ?? '')) ?>" placeholder="e.g. Kwa Ndeiya">
                <?php if ($e = $err('village')): ?><p class="fs-error"><?= $h($e) ?></p><?php endif; ?>
            </div>
            </div>

            <div class="fs-actions">
                <a class="fs-btn fs-btn--ghost" href="farm_setup.php?step=identity&farm_id=<?= (int)$farmId ?>"><?= $h(t('fs_back')) ?></a>
                <button type="submit" class="fs-btn fs-btn--primary fs-save-location" data-busy-label="Saving location…" name="save_location" value="1">Save location</button>
            </div>
        </form>
    </section>

    <?php /* ============================ STEP 3: BASELINE ============================ */ elseif ($step === 'baseline'):
        $primaryValue = $val('primary_crop', $primaryCrop !== null ? (vayuma_crop_catalogue_entry((string)$primaryCrop['crop_name']) ? (string)$primaryCrop['crop_name'] : '__other__') : '');
        $primaryOtherValue = $val('primary_crop_other', $primaryCrop !== null && !vayuma_crop_catalogue_entry((string)$primaryCrop['crop_name']) ? (string)$primaryCrop['crop_name'] : '');
        $primaryTypeValue = $val('primary_crop_type', $primaryCrop !== null && !vayuma_crop_catalogue_entry((string)$primaryCrop['crop_name'])
            ? (($primaryCrop['crop_category'] ?? '') === 'livestock' ? 'livestock' : (string)$primaryCrop['production_type']) : '');
        $isOtherPrimary = $primaryValue === '__other__';
        $consentValue = $val('agronomic_consent', $progressConsent ? '1' : '');
        $selLower = is_array($secondarySelected) ? array_map(static fn($n) => mb_strtolower((string)$n, 'UTF-8'), $secondarySelected) : [];
        $groupsForPicker = ['seasonal' => $seasonalCrops, 'perennial' => $perennialCrops, 'livestock' => $livestock];
    ?>
    <section class="fs-card">
        <h1 class="fs-title"><?= $h(t('fs_base_title')) ?></h1>
        <p class="fs-lead"><?= $h(t('fs_base_lead')) ?></p>
        <form method="POST" action="auth/save_farm_step.php" data-offline-queue="save_farm_step" data-queue-account="<?= (int)$userId ?>" id="baselineForm" novalidate>
            <?= vayuma_csrf_field() ?>
            <input type="hidden" name="client_request_uuid" value="<?= $h(bin2hex(random_bytes(16))) ?>">
            <input type="hidden" name="step" value="baseline">
            <?php if ($farmId > 0): ?><input type="hidden" name="farm_id" value="<?= (int)$farmId ?>"><?php endif; ?>
            <script id="cropMap" type="application/json"><?= $cropMapJs ?></script>
            <script id="pickerStrings" type="application/json"><?= $pickerStrings ?></script>

            <div class="fs-field" id="add-crop" style="scroll-margin-top: 90px;">
                <label for="primary_crop"><?= $h(t('fs_main_label')) ?> <span class="fs-req">*</span></label>
                <select id="primary_crop" name="primary_crop">
                    <option value=""><?= $h(t('fs_select')) ?></option>
                    <?php foreach ($groupsForPicker as $groupKey => $groupItems): ?>
                    <optgroup label="<?= $h(t('fs_group_' . $groupKey)) ?>">
                        <?php foreach ($groupItems as $c): ?><option value="<?= $h($c) ?>" <?= strcasecmp($primaryValue, $c) === 0 ? 'selected' : '' ?>><?= $h($c) ?></option><?php endforeach; ?>
                    </optgroup>
                    <?php endforeach; ?>
                    <option value="__other__" <?= $isOtherPrimary ? 'selected' : '' ?>><?= $h(t('fs_other_option')) ?></option>
                </select>
                <?php if ($e = $err('primary_crop')): ?><p class="fs-error"><?= $h($e) ?></p><?php endif; ?>
            </div>

            <div class="fs-field" id="primary-other-wrap" <?= $isOtherPrimary ? '' : 'hidden' ?>>
                <label for="primary_crop_other"><?= $h(t('fs_other_label')) ?></label>
                <input id="primary_crop_other" name="primary_crop_other" type="text" maxlength="120" value="<?= $h($primaryOtherValue) ?>" placeholder="e.g. Pyrethrum">
            </div>

            <div class="fs-field" id="custom-type-wrap" <?= $isOtherPrimary ? '' : 'hidden' ?>>
                <span class="fs-label-text"><?= $h(t('fs_type_question')) ?></span>
                <div class="fs-radio-row">
                    <?php foreach (['seasonal', 'perennial', 'livestock'] as $typeKey): ?>
                    <label><input type="radio" name="primary_crop_type" value="<?= $typeKey ?>" <?= $primaryTypeValue === $typeKey ? 'checked' : '' ?>> <?= $h(t('fs_type_' . $typeKey)) ?></label>
                    <?php endforeach; ?>
                </div>
                <?php if ($e = $err('primary_crop_type')): ?><p class="fs-error"><?= $h($e) ?></p><?php endif; ?>
            </div>

            <div id="perennial-fields" hidden>
                <div class="fs-row">
                    <div class="fs-field fs-grow">
                        <label for="plantation_type"><?= $h(t('fs_plantation_type')) ?> <span class="fs-req">*</span></label>
                        <select id="plantation_type" name="plantation_type">
                            <option value=""><?= $h(t('fs_select')) ?></option>
                            <?php foreach ($plantations as $p): ?><option value="<?= $h($p) ?>" <?= strcasecmp($val('plantation_type', $primaryCrop['plantation_type'] ?? ''), $p) === 0 ? 'selected' : '' ?>><?= $h($p) ?></option><?php endforeach; ?>
                        </select>
                        <?php if ($e = $err('plantation_type')): ?><p class="fs-error"><?= $h($e) ?></p><?php endif; ?>
                    </div>
                    <div class="fs-field fs-grow">
                        <label for="establishment_date"><?= $h(t('fs_established')) ?> <span class="fs-req">*</span></label>
                        <input id="establishment_date" name="establishment_date" type="date" max="<?= $h($todayIso) ?>" value="<?= $h($val('establishment_date', $primaryCrop['establishment_date'] ?? '')) ?>">
                        <?php if ($e = $err('establishment_date')): ?><p class="fs-error"><?= $h($e) ?></p><?php endif; ?>
                    </div>
                </div>
                <small class="fs-hint fs-hint--block"><?= $h(t('fs_established_hint')) ?></small>
            </div>

            <div class="fs-field" id="seasonal-date-field">
                <label for="planting_date"><?= $h(t('fs_planting_label')) ?> <small>(<?= $h(t('fs_optional')) ?>)</small></label>
                <input id="planting_date" name="planting_date" type="date" min="<?= $h($plantMin) ?>" max="<?= $h($plantMax) ?>" value="<?= $h($val('planting_date', $primaryCrop['planting_date'] ?? '')) ?>">
                <small class="fs-hint"><?= $h(t('fs_planting_hint')) ?></small>
                <?php if ($e = $err('planting_date')): ?><p class="fs-error"><?= $h($e) ?></p><?php endif; ?>
            </div>

            <fieldset class="fs-field fs-picker" id="cropPicker" data-max="10" data-plant-min="<?= $h($plantMin) ?>" data-plant-max="<?= $h($plantMax) ?>">
                <legend><?= $h(t('fs_others_title')) ?> <small>(<?= $h(t('fs_optional')) ?>)</small></legend>
                <p class="fs-hint fs-picker__hint"><?= $h(t('fs_others_hint')) ?></p>

                <ul class="fs-picker__selected" id="pickerSelected" aria-live="polite">
                    <?php $selectedShown = 0; foreach ($secondarySelected as $selName):
                        $selEntry = vayuma_crop_catalogue_entry((string)$selName);
                        if (!$selEntry) continue; $selectedShown++;
                        $selSeasonal = $selEntry['crop_category'] === 'crop' && $selEntry['production_type'] === 'seasonal'; ?>
                    <li class="fs-picker__pill" data-name="<?= $h($selEntry['name']) ?>">
                        <span class="fs-picker__pill-name"><?= $h($selEntry['name']) ?></span>
                        <?php if ($selSeasonal): ?>
                        <label class="fs-picker__date"><span><?= $h(t('fs_planted_on')) ?></span>
                            <input type="date" name="secondary_dates[<?= $h($selEntry['name']) ?>]" min="<?= $h($plantMin) ?>" max="<?= $h($plantMax) ?>" value="<?= $h($secondaryDates[$selEntry['name']] ?? '') ?>">
                        </label>
                        <?php endif; ?>
                        <button type="button" class="fs-picker__remove" data-remove="<?= $h($selEntry['name']) ?>" aria-label="<?= $h(sprintf(t('fs_remove_item'), $selEntry['name'])) ?>">
                            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18"/></svg>
                        </button>
                    </li>
                    <?php endforeach; ?>
                    <li class="fs-picker__none" id="pickerNone" <?= $selectedShown ? 'hidden' : '' ?>><?= $h(t('fs_selected_none')) ?></li>
                </ul>

                <div class="fs-picker__tools">
                    <label class="fs-picker__search">
                        <span class="fs-sr"><?= $h(t('fs_search_label')) ?></span>
                        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="6.5"/><path d="M16 16l4.5 4.5"/></svg>
                        <input type="search" id="cropSearch" autocomplete="off" enterkeyhint="search" placeholder="<?= $h(t('fs_search_placeholder')) ?>">
                    </label>
                    <div class="fs-picker__filters" role="group" aria-label="<?= $h(t('fs_filter_label')) ?>">
                        <button type="button" class="fs-picker__filter is-active" data-filter="all" aria-pressed="true"><?= $h(t('fs_filter_all')) ?></button>
                        <?php foreach (['seasonal', 'perennial', 'livestock'] as $groupKey): ?>
                        <button type="button" class="fs-picker__filter" data-filter="<?= $groupKey ?>" aria-pressed="false"><?= $h(t('fs_group_' . $groupKey)) ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="fs-picker__list" id="secondaryGrid" tabindex="-1">
                    <?php foreach ($groupsForPicker as $groupKey => $groupItems): ?>
                    <div class="fs-picker__group" data-group="<?= $groupKey ?>">
                        <p class="fs-picker__group-title"><?= $h(t('fs_group_' . $groupKey)) ?></p>
                        <?php foreach ($groupItems as $c): ?>
                        <label class="fs-picker__opt" data-group="<?= $groupKey ?>" data-search="<?= $h(mb_strtolower($c, 'UTF-8')) ?>">
                            <input type="checkbox" name="secondary_crops[]" value="<?= $h($c) ?>" <?= in_array(mb_strtolower($c, 'UTF-8'), $selLower, true) ? 'checked' : '' ?>>
                            <span class="fs-picker__opt-name"><?= $h($c) ?></span>
                            <span class="fs-picker__opt-main" hidden><?= $h(t('fs_is_main')) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <?php endforeach; ?>
                    <p class="fs-picker__empty" id="pickerEmpty" hidden><?= $h(t('fs_no_match')) ?></p>
                </div>
                <p class="fs-hint fs-picker__count"><span id="secCount" data-template="<?= $h(t('fs_selected_count')) ?>"><?= $h(sprintf(t('fs_selected_count'), $selectedShown)) ?></span> <span class="fs-picker__limit" id="pickerLimit" hidden><?= $h(t('fs_limit_reached')) ?></span></p>
            </fieldset>

            <div class="fs-field fs-consent">
                <label class="fs-check">
                    <input type="checkbox" name="agronomic_consent" value="1" <?= $consentValue === '1' ? 'checked' : '' ?>>
                    <span><?= $h(t('fs_consent')) ?></span>
                </label>
                <?php if ($e = $err('agronomic_consent')): ?><p class="fs-error"><?= $h($e) ?></p><?php endif; ?>
            </div>

            <div class="fs-actions">
                <a class="fs-btn fs-btn--ghost" href="farm_setup.php?step=location&farm_id=<?= (int)$farmId ?>"><?= $h(t('fs_back')) ?></a>
                <button type="submit" class="fs-btn fs-btn--primary" data-busy-label="Saving…"><?= $h(t('fs_save_review')) ?> <?= $arrowSvg ?></button>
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
                    <div><dt>GPS</dt><dd><?php if (isset($location['latitude'], $location['longitude']) && $location['latitude'] !== null): ?><?= $h(rtrim(rtrim(number_format((float)$location['latitude'], 5, '.', ''), '0'), '.') . ', ' . rtrim(rtrim(number_format((float)$location['longitude'], 5, '.', ''), '0'), '.')) ?> <em class="fs-verified"><?= $h(t('fs_gps_ok')) ?></em><?php else: ?>— <a href="farm_setup.php?step=location&farm_id=<?= (int)$farmId ?>"><?= $h(t('fs_gps_btn')) ?></a><?php endif; ?></dd></div>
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

        <form method="POST" action="auth/save_farm_step.php" data-offline-queue="save_farm_step" data-queue-account="<?= (int)$userId ?>">
            <?= vayuma_csrf_field() ?>
            <input type="hidden" name="client_request_uuid" value="<?= $h(bin2hex(random_bytes(16))) ?>">
            <input type="hidden" name="step" value="review">
            <?php if ($farmId > 0): ?><input type="hidden" name="farm_id" value="<?= (int)$farmId ?>"><?php endif; ?>
            <div class="fs-actions">
                <a class="fs-btn fs-btn--ghost" href="farm_setup.php">Back to overview</a>
                <button type="submit" class="fs-btn fs-btn--primary" data-busy-label="Saving…">Save and complete setup</button>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <footer class="fs-footer">
        <p>VAYUMA TRIX AGRITECH INNOVATIONS KENYA — your farm information stays on your account.</p>
    </footer>
</main>

<script src="frontend/js/farm-setup.js?v=4" defer></script>
<?php if ($step === 'location'): ?><script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" defer></script><script src="frontend/js/farm-map-pin.js?v=5" defer></script><?php endif; ?>
<script src="assets/js/vayuma-language.js?v=language-5" defer></script>
</body>
</html>
