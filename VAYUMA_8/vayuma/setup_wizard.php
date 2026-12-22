<?php
/**
 * VAYUMA — Persisted 3-step setup wizard (Phase 1 of the setup lifecycle).
 *
 * Step 1: Farm Basics → Step 2: Primary Enterprise & Experience →
 * Step 3: Cycle Anchor / Start Checklist. Progress is saved server-side per
 * step (farmer_intelligence_profiles.setup_current_step) and resumes after
 * logout/login; farmer_dashboard.php gates here while setup_completed_at is
 * NULL. Completing Step 3 (or "Set date later") stamps setup_completed_at,
 * runs syncFarmerDashboardState() in the same transaction, and lands on
 * farmer_dashboard.php?setup=complete.
 *
 * Writes reuse the canonical farm tables (farms, farm_locations,
 * farm_crops) so this wizard and farm_setup.php never fork the data.
 */
session_start();
header('Cache-Control: private, no-store, max-age=0');
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/farm_setup_catalogue.php';
require_once __DIR__ . '/includes/dashboard_sync.php';
require_once __DIR__ . '/includes/setup_lifecycle.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: login.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'farmer') { header('Location: dashboard.php'); exit; }

/* Explicit bypass (?skip_onboarding=1): remember for this session, then dashboard. */
if (($_GET['skip_onboarding'] ?? '') === '1' || ($_POST['skip_onboarding'] ?? '') === '1') {
    $_SESSION['setup_bypass'] = 1;
    header('Location: farmer_dashboard.php'); exit;
}

/* Pre-migration: the long-standing farm_setup.php flow keeps working instead. */
if (!vayuma_sync_tables_ready($conn)) { header('Location: farm_setup.php'); exit; }

$userId = (int)$_SESSION['user_id'];
$gate = vayuma_setup_gate_state($conn, $userId);
if ($gate && !empty($gate['setup_completed_at'])) { header('Location: farmer_dashboard.php'); exit; }

$step = (int)($_GET['step'] ?? 0);
if ($step < 1 || $step > 3) $step = (int)($gate['setup_current_step'] ?? 1);
if ($step < 1 || $step > 3) $step = 1;

$errors = $_SESSION['setup_wizard_errors'] ?? [];
$old = $_SESSION['setup_wizard_old'] ?? [];
unset($_SESSION['setup_wizard_errors'], $_SESSION['setup_wizard_old']);
if (!is_array($errors)) $errors = [];
if (!is_array($old)) $old = [];

$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$val = static function (string $key, $fallback = '') use ($old) {
    return array_key_exists($key, $old) && $old[$key] !== '' ? (string)$old[$key] : (string)$fallback;
};
$err = static fn(string $key): ?string => is_string($errors[$key] ?? null) ? $errors[$key] : null;
$fail = static function (int $step, array $errors, array $old): void {
    $_SESSION['setup_wizard_errors'] = $errors;
    $_SESSION['setup_wizard_old'] = $old;
    header('Location: setup_wizard.php?step=' . $step); exit;
};
$requestUuid = bin2hex(random_bytes(16));

/* ------------------------- shared context (owned rows only) ------------------------- */
$profile = null;
try {
    $stmt = $conn->prepare('SELECT * FROM farmer_intelligence_profiles WHERE user_id=? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $userId); $stmt->execute();
        $profile = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
    }
} catch (Throwable $e) { $profile = null; }
$setupProgress = null;
try {
    $stmt = $conn->prepare('SELECT agronomic_consent_at FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $userId); $stmt->execute();
        $setupProgress = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
    }
} catch (Throwable $e) { $setupProgress = null; }

/** First owned active farm (fresh accounts reach the wizard with none). */
$ownedFarm = null;
try {
    $stmt = $conn->prepare('SELECT * FROM farms WHERE user_id=? AND status="active" ORDER BY id ASC LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $userId); $stmt->execute();
        $ownedFarm = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
    }
} catch (Throwable $e) { $ownedFarm = null; }

$primaryFarmId = (int)($profile['primary_farm_id'] ?? 0);
$farm = null;
if ($primaryFarmId > 0 || $ownedFarm) {
    $wantId = $primaryFarmId > 0 ? $primaryFarmId : (int)$ownedFarm['id'];
    try {
        $stmt = $conn->prepare('SELECT * FROM farms WHERE id=? AND user_id=? AND status="active" LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('ii', $wantId, $userId); $stmt->execute();
            $farm = $stmt->get_result()->fetch_assoc() ?: null;
            $stmt->close();
        }
    } catch (Throwable $e) { $farm = null; }
    if (!$farm) $farm = $ownedFarm;
}
$farmId = $farm ? (int)$farm['id'] : 0;

$location = null;
if ($farmId > 0) {
    try {
        $stmt = $conn->prepare('SELECT * FROM farm_locations WHERE farm_id=? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('i', $farmId); $stmt->execute();
            $location = $stmt->get_result()->fetch_assoc() ?: null;
            $stmt->close();
        }
    } catch (Throwable $e) { $location = null; }
}

$primaryCrop = null;
if ($farmId > 0) {
    try {
        $stmt = $conn->prepare('SELECT * FROM farm_crops WHERE farm_id=? ORDER BY is_primary DESC, id ASC LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('i', $farmId); $stmt->execute();
            $primaryCrop = $stmt->get_result()->fetch_assoc() ?: null;
            $stmt->close();
        }
    } catch (Throwable $e) { $primaryCrop = null; }
}

$stageRow = null;
if ($primaryCrop) {
    try {
        $stmt = $conn->prepare('SELECT * FROM enterprise_stage_states WHERE enterprise_id=? LIMIT 1');
        if ($stmt) {
            $cropId = (int)$primaryCrop['id'];
            $stmt->bind_param('i', $cropId); $stmt->execute();
            $stageRow = $stmt->get_result()->fetch_assoc() ?: null;
            $stmt->close();
        }
    } catch (Throwable $e) { $stageRow = null; }
}

/** Anchor dates are validated on the Africa/Nairobi calendar (dashboard_sync.php). */
$eatDateValid = static fn($raw): ?string => vayuma_sync_anchor_date_valid($raw);

/*
 * Progress, from the canonical model — not from which URL the farmer is on.
 * The step rail used to mark every step before $step as finished, so reloading
 * step 3 showed two green ticks even if Step 1's size or unit had never saved,
 * and a farmer who jumped straight to a step saw their real state wrongly.
 */
$requirements = null;
try {
    require_once __DIR__ . '/includes/setup_requirements.php';
    $requirements = vayuma_setup_requirements($conn, $userId, $farmId, $current_language ?? null);
    if ($requirements === null && $farmId > 0) {
        // Rows are already in hand: evaluate them with the shared predicate.
        $requirements = vayuma_setup_requirements_from_rows(
            ['id' => $farmId, 'user_id' => $userId] + (array)$farm,
            vayuma_setup_eval_flags([
                'farm_name' => $farm['farm_name'] ?? '', 'farm_size' => $farm['farm_size'] ?? null,
                'farm_size_unit' => $farm['farm_size_unit'] ?? '',
                'has_location' => !empty($location['county_name']) || !empty($location['county_id'])
                    || ($location['latitude'] ?? null) !== null ? 1 : 0,
                'has_gps' => ($location['latitude'] ?? null) !== null && ($location['longitude'] ?? null) !== null ? 1 : 0,
                'has_primary' => $primaryCrop ? 1 : 0,
                'consent_at' => $setupProgress['agronomic_consent_at'] ?? null,
            ]),
            $profile, $current_language ?? null
        );
    }
} catch (Throwable $e) {
    error_log('VAYUMA wizard progress skipped: ' . get_class($e));
    $requirements = null;
}
/** Which wizard steps are genuinely finished (all their required items saved). */
$stepDone = static function (int $n) use ($requirements): bool {
    if (!$requirements) return false;
    $covers = array_filter($requirements['required'], static fn(array $i): bool => (int)$i['step'] === $n);
    if (!$covers) return false;
    foreach ($covers as $i) if (empty($i['done'])) return false;
    return true;
};
$setupLang = static function () use ($profile): string {
    return (($profile['preferred_language'] ?? 'en') === 'sw') ? 'sw' : 'en';
};
$reminderPrefill = $val('daily_reminder_time', substr((string)($profile['daily_reminder_time'] ?? '06:30:00'), 0, 5));
$languagePrefill = $val('preferred_language', $setupLang());
/**
 * Glyph URL for the progress list. Resolved when the markup renders — includes
 * pwa.php (which loads the asset hasher) runs in <head>, after this block.
 * One sprite for web and PWA, content-hashed so a cached client still gets the
 * symbols it was promised (the nav-icons.svg convention from Phase C).
 */
$navUse = static function (string $key): string {
    $sprite = function_exists('vayuma_asset')
        ? vayuma_asset('frontend/images/nav-icons.svg')
        : 'frontend/images/nav-icons.svg';
    return $sprite . '#va-nav-' . preg_replace('/[^a-z-]/', '', $key);
};

/* ----------------------------------------------- POST: save one step --- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!vayuma_csrf_valid()) $fail($step, ['form' => t('su_err_session')], $_POST);
    $postedStep = (int)($_POST['wizard_step'] ?? 0);
    if ($postedStep >= 1 && $postedStep <= 3) $step = $postedStep;

    /* ---- Step 1: Farm Basics ---- */
    if ($step === 1) {
        $name = trim((string)($_POST['farm_name'] ?? ''));
        $county = trim((string)($_POST['county'] ?? ''));
        $area = trim((string)($_POST['area'] ?? ''));
        $size = vayuma_farm_size_valid($_POST['farm_size'] ?? '');
        $unit = strtolower(trim((string)($_POST['farm_size_unit'] ?? '')));
        $oldInput = ['farm_name' => $name, 'county' => $county, 'area' => $area,
            'farm_size' => (string)($_POST['farm_size'] ?? ''), 'farm_size_unit' => $unit];

        $errs = [];
        if ($name === '' || mb_strlen($name, 'UTF-8') > 150) $errs['farm_name'] = t('su_err_name');
        $canonicalCounty = null;
        foreach (vayuma_kenya_counties_static() as $c) {
            if (vayuma_county_key($c) === vayuma_county_key($county)) { $canonicalCounty = $c; break; }
        }
        if ($canonicalCounty === null) $errs['county'] = t('su_err_county');
        if ($area === '' || mb_strlen($area, 'UTF-8') > 120) $errs['area'] = t('su_err_area');
        if ($size === null) $errs['farm_size'] = t('su_err_size');
        if (!in_array($unit, ['acres', 'hectares'], true)) $errs['farm_size_unit'] = t('su_err_unit');
        if ($errs) { $errs['form'] = t('su_err_required'); $fail(1, $errs, $oldInput); }

        try {
            if (!$conn->begin_transaction()) throw new RuntimeException('save');
            $claim = vayuma_setup_claim_submission($conn, $userId, (string)($_POST['client_request_uuid'] ?? ''), 'setup_wizard_step_1');
            if ($claim === 'duplicate') {
                $conn->rollback();
                header('Location: setup_wizard.php?step=2'); exit;
            }
            if ($farmId > 0) {
                // land_tenure is deliberately NOT written here: it is no longer asked
                // during setup, and a farmer who recorded it in Profile must not lose it.
                $stmt = $conn->prepare('UPDATE farms SET farm_name=?, farm_size=?, farm_size_unit=? WHERE id=? AND user_id=? AND status="active"');
                if (!$stmt) throw new RuntimeException('save');
                $stmt->bind_param('sdsii', $name, $size, $unit, $farmId, $userId);
                if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('save'); }
                $stmt->close();
            } else {
                $stmt = $conn->prepare('INSERT INTO farms (user_id, farm_name, farm_size, farm_size_unit, status) VALUES (?,?,?,?,"active")');
                if (!$stmt) throw new RuntimeException('save');
                $stmt->bind_param('isds', $userId, $name, $size, $unit);
                if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('save'); }
                $farmId = (int)$conn->insert_id;
                $stmt->close();
                if ($farmId < 1) throw new RuntimeException('save');
            }
            $locStmt = $conn->prepare(
                'INSERT INTO farm_locations (farm_id, county_name, sub_county_name, location_source) VALUES (?,?,?,"manual") ' .
                'ON DUPLICATE KEY UPDATE county_name=VALUES(county_name), sub_county_name=VALUES(sub_county_name), location_source="manual"'
            );
            if (!$locStmt) throw new RuntimeException('save');
            $locStmt->bind_param('iss', $farmId, $canonicalCounty, $area);
            if (!$locStmt->execute()) { $locStmt->close(); throw new RuntimeException('save'); }
            $locStmt->close();
            $profStmt = $conn->prepare(
                'INSERT INTO farmer_intelligence_profiles (user_id, primary_farm_id, setup_current_step) VALUES (?,?,2) ' .
                'ON DUPLICATE KEY UPDATE primary_farm_id=VALUES(primary_farm_id), setup_current_step=GREATEST(setup_current_step, 2)'
            );
            if (!$profStmt) throw new RuntimeException('save');
            $profStmt->bind_param('ii', $userId, $farmId);
            if (!$profStmt->execute()) { $profStmt->close(); throw new RuntimeException('save'); }
            $profStmt->close();
            vayuma_setup_progress_sync($conn, $userId, $farmId, 'baseline', 1, 1, 0, 0);
            if (!$conn->commit()) throw new RuntimeException('save');
            $_SESSION['fw_farm_id'] = $farmId;
            header('Location: setup_wizard.php?step=2'); exit;
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('VAYUMA setup wizard step 1 failed.');
            $fail(1, ['form' => t('su_err_save')], $oldInput);
        }
    }

    /* ---- Step 2: Primary Enterprise & Experience ---- */
    if ($step === 2) {
        if ($farmId < 1) $fail(1, ['form' => t('su_err_required')], []);
        $enterprise = trim((string)($_POST['enterprise'] ?? ''));
        $experience = (string)($_POST['experience_level'] ?? '');
        $language = (string)($_POST['preferred_language'] ?? '');
        $reminder = trim((string)($_POST['daily_reminder_time'] ?? ''));
        $oldInput = ['enterprise' => $enterprise, 'experience_level' => $experience,
            'preferred_language' => $language, 'daily_reminder_time' => $reminder];
        $errs = [];
        $wizardEntry = $enterprise !== '' ? vayuma_sync_wizard_enterprise($enterprise) : null;
        $catalogueEntry = $wizardEntry === null && $enterprise !== '' ? vayuma_crop_catalogue_entry($enterprise) : null;
        if ($enterprise === '' || ($wizardEntry === null && $catalogueEntry === null)) {
            // Already-recorded custom enterprises stay selectable (keeps Step 2 honest).
            $known = false;
            if ($enterprise !== '') {
                $chk = $conn->prepare('SELECT id FROM farm_crops WHERE farm_id=? AND LOWER(TRIM(crop_name))=LOWER(?) LIMIT 1');
                if ($chk) {
                    $chk->bind_param('is', $farmId, $enterprise); $chk->execute();
                    $known = (bool)$chk->get_result()->fetch_assoc(); $chk->close();
                }
            }
            if (!$known) $errs['enterprise'] = t('su_err_enterprise');
        }
        if (!in_array($experience, ['beginner', 'intermediate', 'experienced'], true)) $errs['experience_level'] = t('su_err_experience');
        if (!in_array($language, ['en', 'sw'], true)) $errs['preferred_language'] = t('su_err_language');
        // A clock time, not free text: it is stored in a TIME column and later
        // drives the hour the Notification Centre is allowed to speak at.
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $reminder)) $errs['daily_reminder_time'] = t('su_err_time');
        if ($errs) { $errs['form'] = t('su_err_required'); $fail(2, $errs, $oldInput); }

        $cropName = $wizardEntry['value'] ?? $catalogueEntry['name'] ?? $enterprise;
        $kind = $wizardEntry['kind'] ?? ($catalogueEntry['crop_category'] ?? 'crop');
        $productionType = 'seasonal';
        if ($kind === 'livestock') {
            $productionType = 'perennial';
        } elseif ($catalogueEntry) {
            $productionType = $catalogueEntry['production_type'];
        } elseif ($wizardEntry && $wizardEntry['category'] === 'tree_perennial') {
            $productionType = 'perennial';
        }
        try {
            if (!$conn->begin_transaction()) throw new RuntimeException('save');
            $claim = vayuma_setup_claim_submission($conn, $userId, (string)($_POST['client_request_uuid'] ?? ''), 'setup_wizard_step_2');
            if ($claim === 'duplicate') {
                $conn->rollback();
                header('Location: setup_wizard.php?step=3'); exit;
            }
            $cropRow = vayuma_sync_set_primary_enterprise($conn, $farmId, $cropName, $kind, $productionType);
            if (!$cropRow) throw new RuntimeException('save');
            $nowStr = vayuma_sync_datetime_eat();
            $keepStage = ($stageRow && (int)($stageRow['enterprise_id'] ?? 0) === (int)$cropRow['id']) ? (string)$stageRow['stage_code'] : 'planned';
            if (!vayuma_sync_adopt_enterprise($conn, $userId, $farmId, $cropRow, $keepStage, null, $nowStr)) {
                throw new RuntimeException('save');
            }
            // experience_level, preferred_language and daily_reminder_time are the
            // three farmer-level signals the engine uses: which action column of
            // agronomy_checklist_rules to read, which language column to print,
            // and when the daily agenda may be pushed. Writing them here — in the
            // same transaction as the enterprise — is what makes the farmer's
            // first piece of advice already personal.
            $profStmt = $conn->prepare(
                'INSERT INTO farmer_intelligence_profiles
                    (user_id, primary_farm_id, experience_level, preferred_language, daily_reminder_time, timezone, setup_current_step)
                 VALUES (?,?,?,?,?,?,3)
                 ON DUPLICATE KEY UPDATE primary_farm_id=VALUES(primary_farm_id),
                    experience_level=VALUES(experience_level),
                    preferred_language=VALUES(preferred_language),
                    daily_reminder_time=VALUES(daily_reminder_time),
                    timezone=VALUES(timezone),
                    setup_current_step=GREATEST(setup_current_step, 3)'
            );
            if (!$profStmt) throw new RuntimeException('save');
            $profStmt->bind_param('iissss', $userId, $farmId, $experience, $language, $reminder, 'Africa/Nairobi');
            if (!$profStmt->execute()) { $profStmt->close(); throw new RuntimeException('save'); }
            $profStmt->close();
            vayuma_setup_progress_sync($conn, $userId, $farmId, 'review', 1, 1, 1, 0);
            if (!$conn->commit()) throw new RuntimeException('save');
            header('Location: setup_wizard.php?step=3'); exit;
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('VAYUMA setup wizard step 2 failed.');
            $fail(2, ['form' => t('su_err_save')], $oldInput);
        }
    }

    /* ---- Step 3: Stage & Anchor → complete (or set date later) ---- */
    if ($step === 3) {
        if ($farmId < 1 || !$primaryCrop) {
            $fail($farmId < 1 ? 1 : 2, ['form' => t('su_err_required')], []);
        }
        $setLater = ($_POST['finish'] ?? '') === 'later';
        $stage = trim((string)($_POST['stage_code'] ?? ''));
        $anchorRaw = trim((string)($_POST['anchor_date'] ?? ''));
        $consentChecked = (string)($_POST['agronomic_consent'] ?? '') === '1';
        $consentPreviouslyGranted = !empty($setupProgress['agronomic_consent_at']);
        $hasConsent = $consentChecked || $consentPreviouslyGranted;
        $kind = (($primaryCrop['crop_category'] ?? 'crop') === 'livestock') ? 'livestock' : 'crop';
        $oldInput = ['stage_code' => $stage, 'anchor_date' => $anchorRaw, 'agronomic_consent' => $consentChecked ? '1' : ''];
        $errs = [];
        $stageOptions = vayuma_sync_stage_options($kind);
        if (!isset($stageOptions[$stage])) $errs['stage_code'] = t('su_err_stage');
        if (!$hasConsent) $errs['agronomic_consent'] = t('su_err_consent');
        $anchorDate = null;
        if (!$setLater && $anchorRaw !== '') {
            $anchorDate = $eatDateValid($anchorRaw);
            if ($anchorDate === null) $errs['anchor_date'] = t('su_err_date');
        }
        if ($errs) { $errs['form'] = t('su_err_required'); $fail(3, $errs, $oldInput); }

        try {
            if (!$conn->begin_transaction()) throw new RuntimeException('save');
            $claim = vayuma_setup_claim_submission($conn, $userId, (string)($_POST['client_request_uuid'] ?? ''), 'setup_wizard_step_3');
            if ($claim === 'duplicate') {
                $conn->rollback();
                header('Location: farmer_dashboard.php?setup=complete'); exit;
            }
            $nowStr = vayuma_sync_datetime_eat();
            if (!vayuma_sync_adopt_enterprise($conn, $userId, $farmId, $primaryCrop, $stage, $setLater ? null : $anchorDate, $nowStr, $setLater && $anchorRaw === '')) {
                throw new RuntimeException('save');
            }
            $consentAt = $consentChecked ? $nowStr : (string)($setupProgress['agronomic_consent_at'] ?? '');
            vayuma_setup_progress_sync($conn, $userId, $farmId, 'done', 1, 1, 1, 1, $consentAt !== '' ? $consentAt : null);
            // The shared lifecycle writer validates persisted identity,
            // location, primary enterprise, and consent, then materializes the
            // checklist in this SAME transaction.
            $completion = vayuma_complete_farmer_setup($conn, $userId, $farmId);
            if (($completion['status'] ?? '') !== 'synced') throw new RuntimeException('completion');
            if (!$conn->commit()) throw new RuntimeException('save');
            $_SESSION['fw_farm_id'] = $farmId;
            unset($_SESSION['setup_bypass']);
            header('Location: farmer_dashboard.php?setup=complete'); exit;
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('VAYUMA setup wizard completion failed.');
            $fail(3, ['form' => t('su_err_save')], $oldInput);
        }
    }

    $fail($step, ['form' => t('su_err_required')], []);
}

/* --------------------------------------------- render ------------------ */
$fullName = (string)($_SESSION['full_name'] ?? 'Farmer');
$counties = vayuma_kenya_counties_static();
$wizardEnterprises = vayuma_sync_wizard_enterprises();
$wizardGroups = ['cereals_staples' => 'su_group_cereals', 'horticulture' => 'su_group_horticulture', 'tree_perennial' => 'su_group_tree', 'livestock_poultry' => 'su_group_livestock'];
$primaryKind = (($primaryCrop['crop_category'] ?? 'crop') === 'livestock') ? 'livestock' : 'crop';
$step3Options = vayuma_sync_stage_options($primaryKind);
$prefillEnterprise = $val('enterprise', $primaryCrop['crop_name'] ?? '');
$prefillExperience = $val('experience_level', $profile['experience_level'] ?? 'intermediate');
$prefillStage = $val('stage_code', $stageRow['stage_code'] ?? 'planned');
$prefillAnchor = $val('anchor_date', $stageRow['reference_date'] ?? '');
$prefillConsent = $val('agronomic_consent', !empty($setupProgress['agronomic_consent_at']) ? '1' : '');
$stepTitles = [1 => t('su_s1_title'), 2 => t('su_s2_title'), 3 => t('su_s3_title')];
$stepLeads = [1 => t('su_s1_lead'), 2 => t('su_s2_lead'), 3 => t('su_s3_lead')];
?>
<!DOCTYPE html>
<html lang="<?= $h(vayuma_html_lang()) ?>">
<head>
    <?php require __DIR__ . '/includes/pwa.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <title><?= $h(t('su_wizard_title')) ?> | VAYUMA TRIX</title>
    <link rel="stylesheet" href="assets/css/vayuma-tokens.css?v=6">
    <link rel="stylesheet" href="assets/css/vayuma-emerald.css?v=2">
</head>
<body class="sw-body">
<main class="sw-page">
    <header class="sw-topbar">
        <a class="sw-brand" href="setup_wizard.php?step=1" aria-label="VAYUMA TRIX">
            <img src="assets/images/brand/shield-source.png" alt="">
            <span>VAYUMA TRIX</span>
        </a>
        <nav class="sw-topbar__right" aria-label="Setup header">
            <span class="sw-lang" role="group" aria-label="Language / Lugha">
                <a href="<?= $h(vayuma_language_url('en')) ?>" lang="en" hreflang="en" class="<?= vayuma_lang_is_sw() ? '' : 'is-active' ?>"<?= vayuma_lang_is_sw() ? '' : ' aria-current="true"' ?>>EN</a>
                <span aria-hidden="true">|</span>
                <a href="<?= $h(vayuma_language_url('sw')) ?>" lang="sw" hreflang="sw" class="<?= vayuma_lang_is_sw() ? 'is-active' : '' ?>"<?= vayuma_lang_is_sw() ? ' aria-current="true"' : '' ?>>SW</a>
            </span>
            <a class="sw-exit" href="farmer_dashboard.php?skip_onboarding=1"><?= $h(t('su_exit')) ?></a>
        </nav>
    </header>

    <nav class="sw-steps" aria-label="<?= $h(sprintf(t('su_step_of'), $step)) ?>">
        <p class="sw-steps__label"><?= $h(sprintf(t('su_step_of'), $step)) ?></p>
        <ol>
            <?php for ($i = 1; $i <= 3; $i++): ?>
            <?php /* Done means saved, not "the farmer once visited it". */ ?>
            <li class="<?= $stepDone($i) ? ($i === $step ? 'is-current is-done' : 'is-done') : ($i === $step ? 'is-current' : '') ?>" <?= $i === $step ? 'aria-current="step"' : '' ?>>
                <span class="sw-steps__dot" aria-hidden="true"><?= $i ?></span>
                <span class="sw-steps__name"><?= $h($stepTitles[$i]) ?></span>
                <?php if ($stepDone($i)): ?><span class="sw-steps__tick" role="img" aria-label="<?= $h(t('su_step_saved')) ?>"></span><?php endif; ?>
            </li>
            <?php endfor; ?>
        </ol>
    </nav>

    <?php if ($requirements && $requirements['available']): ?>
    <?php $srPct = (int)$requirements['pct']; ?>
    <section class="sw-progress" aria-labelledby="swProgressTitle">
        <div class="sw-progress__head">
            <h2 id="swProgressTitle" class="sw-progress__title"><?= $h(t('sr_checklist_title')) ?></h2>
            <p class="sw-progress__count tnum"><?= $h(sprintf(t('sr_required_count'), (int)$requirements['done'], (int)$requirements['total'])) ?>
                · <?= $srPct ?>%</p>
        </div>
        <div class="sw-progress__bar" role="progressbar" aria-valuemin="0" aria-valuemax="<?= (int)$requirements['total'] ?>"
             aria-valuenow="<?= (int)$requirements['done'] ?>" aria-labelledby="swProgressTitle">
            <?php foreach ($requirements['required'] as $srItem): ?>
            <span class="sw-progress__seg<?= $srItem['done'] ? ' is-done' : '' ?>" title="<?= $h($srItem['label']) ?>"></span>
            <?php endforeach; ?>
        </div>
        <ul class="sw-progress__list">
            <?php foreach ($requirements['required'] as $srItem): ?>
            <li class="sw-progress__item<?= $srItem['done'] ? ' is-done' : '' ?>">
                <?php if ($srItem['done']): ?>
                    <svg class="sw-progress__mark sw-progress__mark--done" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><use href="<?= $h($navUse('verify')) ?>"></use></svg>
                    <span class="sw-progress__text"><?= $h($srItem['label']) ?></span>
                    <span class="sw-progress__saved"><?= $h(t('su_step_saved')) ?></span>
                <?php else: ?>
                    <svg class="sw-progress__mark" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><use href="<?= $h($navUse($srItem['icon'])) ?>"></use></svg>
                    <a class="sw-progress__text sw-progress__link" href="<?= $h($srItem['href']) ?>"><?= $h($srItem['label']) ?></a>
                <?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ul>
        <p class="sw-progress__aside">
            <?= $h(t('sr_checklist_note')) ?>
            <a class="sw-progress__more" href="farmer_dashboard.php?skip_onboarding=1"><?= $h(t('su_exit')) ?> →</a>
        </p>
    </section>
    <?php endif; ?>

    <section class="sw-card" aria-labelledby="swTitle">
        <h1 class="sw-title" id="swTitle"><?= $h($stepTitles[$step]) ?></h1>
        <p class="sw-lead"><?= $h($stepLeads[$step]) ?></p>
        <p class="sw-legend"><?= $h(t('su_required_legend')) ?></p>
        <?php if ($formErr = $err('form')): ?><div class="sw-alert" role="alert"><?= $h($formErr) ?></div><?php endif; ?>

        <?php if ($step === 1): ?>
        <form method="POST" action="setup_wizard.php?step=1" data-offline-queue="setup_wizard_step_1" data-queue-account="<?= (int)$userId ?>" novalidate>
            <?= vayuma_csrf_field() ?>
            <input type="hidden" name="client_request_uuid" value="<?= $h($requestUuid) ?>">
            <input type="hidden" name="wizard_step" value="1">
            <div class="sw-field">
                <label for="farm_name"><?= $h(t('su_farm_name')) ?> <span class="sw-req" aria-hidden="true">*</span></label>
                <input id="farm_name" name="farm_name" type="text" maxlength="150" required autocomplete="organization"
                       placeholder="<?= $h(t('su_farm_name_ph')) ?>"
                       value="<?= $h($val('farm_name', $farm['farm_name'] ?? ($fullName !== '' && $fullName !== 'Farmer' ? $fullName . ' Farm' : ''))) ?>">
                <?php if ($e = $err('farm_name')): ?><p class="sw-error"><?= $h($e) ?></p><?php endif; ?>
            </div>
            <div class="sw-field">
                <label for="county"><?= $h(t('su_county')) ?> <span class="sw-req" aria-hidden="true">*</span></label>
                <select id="county" name="county" required>
                    <option value=""><?= $h(t('su_select_county')) ?></option>
                    <?php $selCounty = $val('county', $location['county_name'] ?? ''); ?>
                    <?php foreach ($counties as $c): ?>
                    <option value="<?= $h($c) ?>" <?= strcasecmp($selCounty, $c) === 0 ? 'selected' : '' ?>><?= $h($c) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($e = $err('county')): ?><p class="sw-error"><?= $h($e) ?></p><?php endif; ?>
            </div>
            <div class="sw-field">
                <label for="area"><?= $h(t('su_area')) ?> <span class="sw-req" aria-hidden="true">*</span></label>
                <input id="area" name="area" type="text" maxlength="120" required
                       placeholder="<?= $h(t('su_area_ph')) ?>"
                       value="<?= $h($val('area', $location['sub_county_name'] ?? ($location['ward_name'] ?? ($location['village'] ?? '')))) ?>">
                <p class="sw-hint"><?= $h(t('su_area_hint')) ?></p>
                <?php if ($e = $err('area')): ?><p class="sw-error"><?= $h($e) ?></p><?php endif; ?>
            </div>
            <div class="sw-row">
                <div class="sw-field sw-grow">
                    <label for="farm_size"><?= $h(t('su_farm_size')) ?> <span class="sw-req" aria-hidden="true">*</span></label>
                    <input id="farm_size" name="farm_size" type="number" step="0.1" min="0.1" max="1000000" required placeholder="2.5"
                           value="<?= $h($val('farm_size', $farm['farm_size'] !== null && isset($farm['farm_size']) ? rtrim(rtrim((string)$farm['farm_size'], '0'), '.') : '')) ?>">
                    <?php if ($e = $err('farm_size')): ?><p class="sw-error"><?= $h($e) ?></p><?php endif; ?>
                </div>
                <div class="sw-field">
                    <label for="farm_size_unit"><?= $h(t('su_unit')) ?> <span class="sw-req" aria-hidden="true">*</span></label>
                    <?php $selUnit = strtolower($val('farm_size_unit', $farm['farm_size_unit'] ?? 'acres')); ?>
                    <select id="farm_size_unit" name="farm_size_unit" required>
                        <option value="acres" <?= $selUnit === 'acres' ? 'selected' : '' ?>><?= $h(t('su_unit_acres')) ?></option>
                        <option value="hectares" <?= $selUnit === 'hectares' ? 'selected' : '' ?>><?= $h(t('su_unit_hectares')) ?></option>
                    </select>
                    <?php if ($e = $err('farm_size_unit')): ?><p class="sw-error"><?= $h($e) ?></p><?php endif; ?>
                </div>
            </div>
            <div class="sw-field">

            </div>
            <div class="sw-actions">
                <span></span>
                <button type="submit" class="sw-btn sw-btn--primary"><?= $h(t('su_save_continue')) ?> <span aria-hidden="true">→</span></button>
            </div>
        </form>

        <?php elseif ($step === 2): ?>
        <form method="POST" action="setup_wizard.php?step=2" data-offline-queue="setup_wizard_step_2" data-queue-account="<?= (int)$userId ?>" novalidate>
            <?= vayuma_csrf_field() ?>
            <input type="hidden" name="client_request_uuid" value="<?= $h($requestUuid) ?>">
            <input type="hidden" name="wizard_step" value="2">
            <div class="sw-field">
                <label for="enterprise"><?= $h(t('su_enterprise')) ?> <span class="sw-req" aria-hidden="true">*</span></label>
                <select id="enterprise" name="enterprise" required>
                    <option value=""><?= $h(t('su_select')) ?></option>
                    <?php
                    $knownValues = [];
                    foreach ($wizardEnterprises as $we) $knownValues[] = strtolower($we['value']);
                    $stillCustom = $prefillEnterprise !== '' && !in_array(strtolower($prefillEnterprise), $knownValues, true);
                    if ($stillCustom): ?>
                    <option value="<?= $h($prefillEnterprise) ?>" selected><?= $h($prefillEnterprise) ?></option>
                    <?php endif; ?>
                    <?php foreach ($wizardGroups as $groupCode => $groupKey): ?>
                    <optgroup label="<?= $h(t($groupKey)) ?>">
                        <?php foreach ($wizardEnterprises as $we): if ($we['category'] !== $groupCode) continue; ?>
                        <option value="<?= $h($we['value']) ?>" <?= strcasecmp($prefillEnterprise, $we['value']) === 0 ? 'selected' : '' ?>><?= $h($we['label']) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endforeach; ?>
                </select>
                <?php if ($e = $err('enterprise')): ?><p class="sw-error"><?= $h($e) ?></p><?php endif; ?>
            </div>
            <fieldset class="sw-field sw-radios">
                <legend><?= $h(t('su_experience')) ?> <span class="sw-req" aria-hidden="true">*</span></legend>
                <?php foreach (['beginner' => 'su_exp_beginner', 'intermediate' => 'su_exp_intermediate', 'experienced' => 'su_exp_experienced'] as $level => $labelKey): ?>
                <label class="sw-radio-card<?= $prefillExperience === $level ? ' is-checked' : '' ?>">
                    <input type="radio" name="experience_level" value="<?= $level ?>" <?= $prefillExperience === $level ? 'checked' : '' ?> required>
                    <span class="sw-radio-card__title"><?= $h(t($labelKey)) ?></span>
                    <span class="sw-radio-card__desc"><?= $h(t($labelKey . '_d')) ?></span>
                </label>
                <?php endforeach; ?>
                <?php if ($e = $err('experience_level')): ?><p class="sw-error"><?= $h($e) ?></p><?php endif; ?>
            </fieldset>

            <?php /* Personalisation the Intelligence Engine reads to choose its
                     words, and the Notification Centre reads to choose its hour.
                     Collected here (not only in profile.php) so a farmer's very
                     first advice is already in their language and arrives when
                     they are actually awake. */ ?>
            <fieldset class="sw-field sw-radios">
                <legend><?= $h(t('su_language')) ?></legend>
                <?php foreach (['en' => 'su_lang_en', 'sw' => 'su_lang_sw'] as $lc => $lk): ?>
                <label class="sw-radio-card<?= $languagePrefill === $lc ? ' is-checked' : '' ?>">
                    <input type="radio" name="preferred_language" value="<?= $lc ?>" <?= $languagePrefill === $lc ? 'checked' : '' ?>>
                    <span class="sw-radio-card__title"><?= $h(t($lk)) ?></span>
                </label>
                <?php endforeach; ?>
            </fieldset>
            <div class="sw-field">
                <label for="daily_reminder_time"><?= $h(t('su_reminder')) ?> <span class="sw-req" aria-hidden="true">*</span></label>
                <input id="daily_reminder_time" name="daily_reminder_time" type="time" value="<?= $h($reminderPrefill) ?>"
                       min="04:00" max="21:59" required aria-describedby="swReminderHelp">
                <p class="sw-help" id="swReminderHelp"><?= $h(t('su_reminder_help')) ?></p>
                <?php if ($e = $err('daily_reminder_time')): ?><p class="sw-error"><?= $h($e) ?></p><?php endif; ?>
            </div>

            <div class="sw-actions">
                <a class="sw-btn sw-btn--ghost" href="setup_wizard.php?step=1"><span aria-hidden="true">←</span> <?= $h(t('su_back')) ?></a>
                <button type="submit" class="sw-btn sw-btn--primary"><?= $h(t('su_save_continue')) ?> <span aria-hidden="true">→</span></button>
            </div>
        </form>

        <?php else: ?>
        <form method="POST" action="setup_wizard.php?step=3" data-offline-queue="setup_wizard_step_3" data-queue-account="<?= (int)$userId ?>" novalidate>
            <?= vayuma_csrf_field() ?>
            <input type="hidden" name="client_request_uuid" value="<?= $h($requestUuid) ?>">
            <input type="hidden" name="wizard_step" value="3">
            <?php if ($primaryCrop): ?>
            <p class="sw-context"><?= $h($primaryCrop['crop_name']) ?> · <?= $h($primaryKind === 'livestock' ? t('su_group_livestock') : t('su_group_cereals')) ?></p>
            <?php endif; ?>
            <div class="sw-field">
                <label for="stage_code"><?= $h(t('su_stage')) ?> <span class="sw-req" aria-hidden="true">*</span></label>
                <select id="stage_code" name="stage_code" required>
                    <option value=""><?= $h(t('su_select')) ?></option>
                    <?php foreach ($step3Options as $code => $labelKey): ?>
                    <option value="<?= $h($code) ?>" <?= $prefillStage === $code ? 'selected' : '' ?>><?= $h(t($labelKey)) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($e = $err('stage_code')): ?><p class="sw-error"><?= $h($e) ?></p><?php endif; ?>
            </div>
            <div class="sw-field">
                <label for="anchor_date"><?= $h(t('su_anchor')) ?></label>
                <input id="anchor_date" name="anchor_date" type="date" value="<?= $h($prefillAnchor) ?>">
                <p class="sw-hint"><?= $h(t('su_anchor_hint')) ?></p>
                <?php if ($e = $err('anchor_date')): ?><p class="sw-error"><?= $h($e) ?></p><?php endif; ?>
            </div>
            <div class="sw-field sw-consent">
                <label for="agronomic_consent">
                    <input id="agronomic_consent" name="agronomic_consent" type="checkbox" value="1" required <?= $prefillConsent === '1' ? 'checked' : '' ?>>
                    <?= $h(t('su_agronomic_consent')) ?>
                </label>
                <?php if ($e = $err('agronomic_consent')): ?><p class="sw-error" role="alert"><?= $h($e) ?></p><?php endif; ?>
            </div>
            <div class="sw-actions">
                <a class="sw-btn sw-btn--ghost" href="setup_wizard.php?step=2"><span aria-hidden="true">←</span> <?= $h(t('su_back')) ?></a>
                <button type="submit" name="finish" value="complete" class="sw-btn sw-btn--primary"><?= $h(t('su_complete')) ?> <span aria-hidden="true">→</span></button>
            </div>
            <p class="sw-secondary">
                <button type="submit" name="finish" value="later" class="sw-linkbtn"><?= $h(t('su_set_later')) ?></button>
            </p>
        </form>
        <?php endif; ?>
    </section>

    <footer class="sw-footer">
        <p>VAYUMA TRIX · Agritech Innovations Kenya</p>
    </footer>
</main>
</body>
</html>
