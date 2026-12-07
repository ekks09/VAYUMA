<?php
/** VAYUMA Phase 2 — Conversational farmer onboarding: one question per screen.
 *
 * Simpler than the existing farm_setup.php wizard:
 *   • No farm size / land tenure required up front (editable later on the farm page)
 *   • No GPS required up front (county + sub-county only; GPS deferred to Phase 7)
 *   • One crop minimum (primary); secondary crops optional
 *   • Immediate value on the last screen (weather / market price for your crop)
 *
 * Progress resumes server-side in farmer_onboarding_progress, same as the
 * existing wizard. Existing farm_setup.php is left untouched.
 *
 * Steps:
 *   welcome   → language select + get started
 *   identity  → farm / shamba name
 *   crops     → what do you grow? (primary + optional secondary, crop chips)
 *   location  → where is your farm? (county + sub-county)
 *   value     → immediate value (weather / price) → dashboard
 *
 * POST handler: onboarding/save_step.php (CSRF + authenticated farmer only)
 */

session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/farm_setup_catalogue.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: ../login.php');
    exit;
}
if (($_SESSION['role'] ?? '') !== 'farmer') {
    header('Location: ../dashboard.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$fullName = (string)($_SESSION['full_name'] ?? 'Farmer');
$currentLanguage = (string)($_SESSION['vayuma_language'] ?? 'en');

$step = (string)($_GET['step'] ?? '');
$validSteps = ['welcome', 'identity', 'crops', 'location', 'value'];
if (!in_array($step, $validSteps, true)) {
    $step = 'welcome';
}

/* ---------- existing onboarding progress (resume support) ---------- */
$progress = [
    'current_step' => 'welcome',
    'identity_done' => 0,
    'location_done' => 0,
    'baseline_done' => 0,
    'review_done' => 0,
    'active_farm_id' => 0,
    'agronomic_consent_at' => null,
];
try {
    $stmt = $conn->prepare(
        'SELECT current_step, identity_done, location_done, baseline_done, review_done, active_farm_id, agronomic_consent_at
         FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1'
    );
    if ($stmt) {
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            $progress = array_merge($progress, $row);
        }
    }
} catch (Throwable $e) {
    error_log('VAYUMA onboarding progress unavailable: ' . $e->getMessage());
}

/* ---------- active farm (if any) ---------- */
$farmId = (int)($progress['active_farm_id'] ?? 0);
$farm = null;
$location = null;
$crops = [];
if ($farmId > 0) {
    try {
        $stmt = $conn->prepare(
            'SELECT id, farm_name, farm_size, farm_size_unit, land_tenure
             FROM farms WHERE id=? AND user_id=? AND status="active" LIMIT 1'
        );
        if ($stmt) {
            $stmt->bind_param('ii', $farmId, $userId);
            $stmt->execute();
            $farm = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
        if ($farm) {
            $stmt = $conn->prepare(
                'SELECT county_id, sub_county_id, ward_id, county_name, sub_county_name, ward_name, village, latitude, longitude, location_source
                 FROM farm_locations WHERE farm_id=? LIMIT 1'
            );
            if ($stmt) {
                $stmt->bind_param('i', $farmId);
                $stmt->execute();
                $location = $stmt->get_result()->fetch_assoc();
                $stmt->close();
            }
            $stmt = $conn->prepare(
                'SELECT crop_name, crop_category, production_type, is_primary, planting_date, plantation_type, establishment_date
                 FROM farm_crops WHERE farm_id=? ORDER BY is_primary DESC, id ASC'
            );
            if ($stmt) {
                $stmt->bind_param('i', $farmId);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($row = $res->fetch_assoc()) {
                    $crops[] = $row;
                }
                $stmt->close();
            }
        } else {
            $farmId = 0;
        }
    } catch (Throwable $e) {
        error_log('VAYUMA onboarding farm prefill unavailable: ' . $e->getMessage());
        $farmId = 0;
    }
}

/* ---------- step index for stepper ---------- */
$stepIndex = ['welcome' => 0, 'identity' => 1, 'crops' => 2, 'location' => 3, 'value' => 4][$step] ?? 0;
$stepTotal = 5;

$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$arrowSvg = '<svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';

// Crop catalogue data for the crops step
$catalogue = vayuma_crop_catalogue();
$seasonalCrops = [];
$perennialCrops = [];
$livestock = [];
foreach ($catalogue as $name => [$category, $ptype]) {
    if ($category === 'livestock') {
        $livestock[] = $name;
    } elseif ($ptype === 'perennial') {
        $perennialCrops[] = $name;
    } else {
        $seasonalCrops[] = $name;
    }
}

// Already-selected crops (prefill)
$selectedCrops = [];
$primaryCropName = null;
foreach ($crops as $c) {
    $selectedCrops[] = $c['crop_name'];
    if ((int)$c['is_primary'] === 1) {
        $primaryCropName = $c['crop_name'];
    }
}

// County list (static fallback, matches existing farm_setup.php pattern)
$countiesStatic = vayuma_kenya_counties_static();

?>
<!DOCTYPE html>
<html lang="<?= $h(vayuma_html_lang()) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <title><?= $h(t('onboarding_title', 'VAYUMA TRIX')) ?> | VAYUMA TRIX</title>
    <?php require __DIR__ . '/../includes/pwa.php'; ?>
    <link rel="stylesheet" href="assets/css/components-steps.css?v=phase-1">
    <link rel="stylesheet" href="assets/css/components-crops.css?v=phase-1">
    <link rel="stylesheet" href="assets/css/components-empty.css?v=phase-1">
    <style>
        /* Onboarding shell — inherits vayuma-tokens + brand-system via pwa.php */
        .onb-page {
            max-width: 480px;
            margin: 0 auto;
            padding: 0 16px 96px;
            min-width: 0;
        }
        .onb-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin: 0 0 24px;
        }
        .onb-brand {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            text-decoration: none;
            color: var(--text-primary);
            font-weight: 800;
            font-size: 1.125rem;
        }
        .onb-brand svg { width: 24px; height: 24px; flex: none; color: var(--accent-emerald); }
        .onb-exit {
            color: var(--text-secondary);
            text-decoration: none;
            font-size: 0.875rem;
        }
        .onb-exit:hover { color: var(--text-primary); text-decoration: underline; text-underline-offset: 3px; }

        .onb-card {
            display: grid;
            gap: 16px;
            min-width: 0;
            padding: 20px;
            background: var(--bg-surface);
            border: 1px solid var(--edge);
            border-top-color: var(--edge-top);
            border-left-color: var(--edge-left);
            border-radius: var(--radius-outer);
            color: var(--text-primary);
        }
        .onb-card h1 {
            margin: 0 0 8px;
            font-size: 1.25rem;
            font-weight: 800;
            letter-spacing: -0.01em;
            color: var(--text-primary);
        }
        .onb-lead {
            margin: 0;
            font-size: 0.875rem;
            line-height: 1.5;
            color: var(--text-secondary);
        }

        .onb-field {
            display: grid;
            gap: 8px;
            min-width: 0;
        }
        .onb-field label {
            font-size: 0.875rem;
            font-weight: 700;
            color: var(--text-primary);
        }
        .onb-field label .onb-req {
            color: var(--accent-emerald);
            margin-left: 2px;
        }
        .onb-field input,
        .onb-field select {
            width: 100%;
            min-height: 44px;
            padding: 0 14px;
            border-radius: var(--radius-control);
            border: 1px solid var(--edge);
            background: var(--bg-surface-elevated);
            color: var(--text-primary);
            font-family: inherit;
            font-size: 0.9375rem;
            box-sizing: border-box;
        }
        .onb-field input:focus,
        .onb-field select:focus {
            outline: 3px solid var(--accent-emerald);
            outline-offset: 2px;
            border-color: var(--accent-emerald);
        }
        .onb-field input::placeholder { color: var(--text-muted); }
        .onb-error {
            margin: 0;
            font-size: 0.75rem;
            color: var(--accent-danger);
        }

        .onb-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 4px;
        }
        .onb-btn-back {
            flex: 1 1 0;
            min-height: 44px;
            padding: 0 16px;
            border-radius: var(--radius-control);
            border: 1px solid var(--edge-strong);
            background: var(--bg-surface-elevated);
            color: var(--text-primary);
            font-family: inherit;
            font-weight: 700;
            font-size: 0.875rem;
            text-decoration: none;
            text-align: center;
            cursor: pointer;
        }
        .onb-btn-back:hover { border-color: var(--accent-emerald); }
        .onb-btn-next {
            flex: 1 1 0;
            min-height: 44px;
            padding: 0 24px;
            border-radius: var(--radius-control);
            border: 1px solid transparent;
            background: var(--accent-emerald);
            color: var(--accent-emerald-ink);
            font-family: inherit;
            font-weight: 700;
            font-size: 0.875rem;
            text-decoration: none;
            text-align: center;
            cursor: pointer;
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.25);
        }
        .onb-btn-next:hover { background: #34D399; }
        .onb-btn-next:disabled {
            opacity: 0.55;
            cursor: not-allowed;
        }

        .onb-chip-label {
            font-size: 0.8125rem;
            color: var(--text-secondary);
            margin: 0 0 10px;
        }

        /* Crop group headers */
        .onb-group {
            margin: 0 0 10px;
            font-size: 0.75rem;
            font-weight: 800;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            color: var(--text-muted);
        }

        /* Value step */
        .onb-value-card {
            display: grid;
            gap: 14px;
            min-width: 0;
            padding: 20px;
            background: var(--bg-surface-elevated);
            border: 1px solid var(--edge);
            border-radius: var(--radius-outer);
            color: var(--text-primary);
        }
        .onb-value__icon { font-size: 3rem; line-height: 1; opacity: 0.6; }
        .onb-value__big {
            margin: 0;
            font-size: 2.25rem;
            font-weight: 800;
            color: var(--text-primary);
            letter-spacing: -0.02em;
        }
        .onb-value__sub {
            margin: 0;
            font-size: 0.875rem;
            color: var(--text-secondary);
        }

        @media (max-width: 420px) {
            .onb-page { padding: 0 12px 80px; }
            .onb-card { padding: 16px; }
            .onb-actions { flex-direction: column; }
            .onb-btn-back, .onb-btn-next { flex: none; width: 100%; }
        }
    </style>
</head>
<body class="va-page">
    <div class="onb-page">
        <header class="onb-header">
            <a class="onb-brand" href="farmer_dashboard.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/><path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/></svg>
                <span>VAYUMA TRIX</span>
            </a>
            <a class="onb-exit" href="farmer_dashboard.php">Exit setup</a>
        </header>

        <?php if (!empty($_SESSION['onb_flash'])): ?>
            <p class="onb-error" role="alert"><?= $h($_SESSION['onb_flash']) ?></p>
            <?php unset($_SESSION['onb_flash']); ?>
        <?php endif; ?>

        <!-- Stepper -->
        <div class="vy-stepper">
            <div class="vy-step <?= $stepIndex >= 1 ? 'vy-step--done' : 'vy-step--active' ?>">
                <span class="vy-step__dot"><?= $stepIndex >= 1 ? '✓' : '1' ?></span>
                <div class="vy-step__text">
                    <p class="vy-step__label">Language</p>
                </div>
            </div>
            <div class="vy-step <?= $stepIndex >= 2 ? 'vy-step--done' : ($stepIndex === 1 ? 'vy-step--active' : 'vy-step--todo') ?>">
                <span class="vy-step__dot"><?= $stepIndex >= 2 ? '✓' : '2' ?></span>
                <div class="vy-step__text">
                    <p class="vy-step__label">Farm name</p>
                </div>
            </div>
            <div class="vy-step <?= $stepIndex >= 3 ? 'vy-step--done' : ($stepIndex === 2 ? 'vy-step--active' : 'vy-step--todo') ?>">
                <span class="vy-step__dot"><?= $stepIndex >= 3 ? '✓' : '3' ?></span>
                <div class="vy-step__text">
                    <p class="vy-step__label">What you grow</p>
                </div>
            </div>
            <div class="vy-step <?= $stepIndex >= 4 ? 'vy-step--done' : ($stepIndex === 3 ? 'vy-step--active' : 'vy-step--todo') ?>">
                <span class="vy-step__dot"><?= $stepIndex >= 4 ? '✓' : '4' ?></span>
                <div class="vy-step__text">
                    <p class="vy-step__label">Farm location</p>
                </div>
            </div>
            <div class="vy-step <?= $stepIndex >= 5 ? 'vy-step--done' : ($stepIndex === 4 ? 'vy-step--active' : 'vy-step--todo') ?>">
                <span class="vy-step__dot"><?= $stepIndex >= 5 ? '✓' : '5' ?></span>
                <div class="vy-step__text">
                    <p class="vy-step__label">Your first insight</p>
                </div>
            </div>
        </div>

        <?php if ($step === 'welcome'): ?>
        <section class="onb-card">
            <h1><?= $h(t('onboarding_welcome_heading', 'Welcome back, ' . $fullName)) ?></h1>
            <p class="onb-lead"><?= $h(t('onboarding_welcome_lead', 'Choose your language, then we’ll set up your farm one step at a time.')) ?></p>

            <div class="onb-field">
                <label for="onb_language"><?= $h(t('onboarding_language', 'Language')) ?></label>
                <select id="onb_language" name="language">
                    <option value="en" <?= $currentLanguage === 'en' ? 'selected' : '' ?>><?= $h(t('lang_english', 'English')) ?></option>
                    <option value="sw" <?= $currentLanguage === 'sw' ? 'selected' : '' ?>><?= $h(t('lang_swahili', 'Kiswahili')) ?></option>
                </select>
            </div>

            <div class="onb-actions">
                <a class="onb-btn-back" href="farmer_dashboard.php">Maybe later</a>
                <form method="POST" action="save_step.php" style="margin:0;">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="step" value="welcome">
                    <input type="hidden" name="language" id="save_language">
                    <button type="submit" class="onb-btn-next"><?= $h(t('onboarding_get_started', 'Get started')) ?> <?= $arrowSvg ?></button>
                </form>
            </div>
        </section>

        <?php if ($progress['review_done'] || $farm): ?>
        <section class="onb-card">
            <h2><?= $h(t('onboarding_already_heading', 'You already have farms')) ?></h2>
            <p class="onb-lead"><?= $h(t('onboarding_already_lead', 'Your farm records are saved. You can manage them anytime from your dashboard.')) ?></p>
            <div class="onb-actions">
                <a class="onb-btn-next" href="farmer_dashboard.php"><?= $h(t('onboarding_go_dashboard', 'Go to dashboard')) ?> <?= $arrowSvg ?></a>
            </div>
        </section>
        <?php endif; ?>

        <script>
            // Persist language choice when the form submits
            document.querySelector('form[action="save_step.php"]').addEventListener('submit', function () {
                document.getElementById('save_language').value = document.getElementById('onb_language').value;
            });
        </script>
    <?php endif; ?>

    <?php if ($step === 'identity'): ?>
        <section class="onb-card">
            <h1><?= $h(t('onboarding_identity_heading', 'What is your farm called?')) ?></h1>
            <p class="onb-lead"><?= $h(t('onboarding_identity_lead', 'Give your farm or shamba a name. You can add more farms later.')) ?></p>

            <form method="POST" action="save_step.php" novalidate>
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="step" value="identity">
                <?php if ($farmId > 0): ?><input type="hidden" name="farm_id" value="<?= (int)$farmId ?>"><?php endif; ?>

                <div class="onb-field">
                    <label for="onb_farm_name"><?= $h(t('onboarding_farm_name', 'Farm / shamba name')) ?> <span class="onb-req">*</span></label>
                    <input id="onb_farm_name" name="farm_name" type="text" maxlength="150" required
                           value="<?= $h(isset($_SESSION['onb_old']['farm_name']) ? $_SESSION['onb_old']['farm_name'] : ($farm['farm_name'] ?? ($fullName !== '' ? $fullName . ' Farm' : ''))) ?>"
                           placeholder="e.g. Green Valley Shamba">
                    <?php if (isset($_SESSION['onb_errors']['identity']['farm_name'])): ?>
                        <p class="onb-error"><?= $h($_SESSION['onb_errors']['identity']['farm_name']) ?></p>
                    <?php endif; ?>
                </div>

                <div class="onb-actions">
                    <a class="onb-btn-back" href="step.php?step=welcome"><?= $h(t('onboarding_back', 'Back')) ?></a>
                    <button type="submit" class="onb-btn-next"><?= $h(t('onboarding_continue', 'Continue')) ?> <?= $arrowSvg ?></button>
                </div>
            </form>
        </section>
        <?php unset($_SESSION['onb_errors'], $_SESSION['onb_old']); ?>
    <?php endif; ?>

    <?php if ($step === 'crops'): ?>
        <section class="onb-card">
            <h1><?= $h(t('onboarding_crops_heading', 'What do you grow?')) ?></h1>
            <p class="onb-lead"><?= $h(t('onboarding_crops_lead', 'Pick your main crop first, then add any others you keep. This shapes your calendar and advice.')) ?></p>

            <?php if ($farmId < 1): ?>
            <div class="onb-empty vy-empty--compact" role="alert">
                <p class="onb-value__sub" style="margin:0;color:var(--accent-danger);"><?= $h(t('onboarding_need_farm_first', 'Please name your farm first.')) ?></p>
                <a class="onb-btn-next" href="step.php?step=identity"><?= $h(t('onboarding_go_farm_name', 'Go to farm name')) ?> <?= $arrowSvg ?></a>
            </div>
            </section>
            <?php else: ?>
            <form method="POST" action="save_step.php" novalidate>
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="step" value="crops">
                <input type="hidden" name="farm_id" value="<?= (int)$farmId ?>">

                <div class="onb-group"><?= $h(t('onboarding_crops_seasonal', 'Seasonal crops')) ?></div>
                <div class="vy-chips">
                    <?php foreach ($seasonalCrops as $name): ?>
                    <?php $isSelected = in_array($name, $selectedCrops, true); ?>
                    <?php $isPrimary = $primaryCropName === $name; ?>
                    <label class="vy-crop-chip <?= $isSelected ? 'vy-crop-chip--selected' : '' ?>"
                           style="<?= $isPrimary ? 'box-shadow:0 0 0 3px var(--accent-gold-soft);' : '' ?>"
                           for="crop_<?= $h(vayuma_county_key($name)) ?>">
                        <span class="vy-crop-chip__thumb" aria-hidden="true"></span>
                        <input type="checkbox" name="primary_crop[]" id="crop_<?= $h(vayuma_county_key($name)) ?>" value="<?= $h($name) ?>" <?= $isSelected ? 'checked' : '' ?> style="display:none;">
                        <span><?= $h($name) ?></span>
                        <?php if ($isPrimary): ?>
                        <span style="font-size:0.6875rem;font-weight:700;color:var(--accent-gold-ink);background:var(--accent-gold-soft);padding:1px 6px;border-radius:6px;">main</span>
                        <?php endif; ?>
                    </label>
                    <?php endforeach; ?>
                </div>

                <div class="onb-group"><?= $h(t('onboarding_crops_perennial', 'Perennial crops')) ?></div>
                <div class="vy-chips">
                    <?php foreach ($perennialCrops as $name): ?>
                    <?php $isSelected = in_array($name, $selectedCrops, true); ?>
                    <?php $isPrimary = $primaryCropName === $name; ?>
                    <label class="vy-crop-chip <?= $isSelected ? 'vy-crop-chip--selected' : '' ?>"
                           style="<?= $isPrimary ? 'box-shadow:0 0 0 3px var(--accent-gold-soft);' : '' ?>"
                           for="crop_<?= $h(vayuma_county_key($name)) ?>">
                        <span class="vy-crop-chip__thumb" aria-hidden="true"></span>
                        <input type="checkbox" name="primary_crop[]" id="crop_<?= $h(vayuma_county_key($name)) ?>" value="<?= $h($name) ?>" <?= $isSelected ? 'checked' : '' ?> style="display:none;">
                        <span><?= $h($name) ?></span>
                        <?php if ($isPrimary): ?>
                        <span style="font-size:0.6875rem;font-weight:700;color:var(--accent-gold-ink);background:var(--accent-gold-soft);padding:1px 6px;border-radius:6px;">main</span>
                        <?php endif; ?>
                    </label>
                    <?php endforeach; ?>
                </div>

                <div class="onb-group"><?= $h(t('onboarding_crops_livestock', 'Livestock')) ?></div>
                <div class="vy-chips">
                    <?php foreach ($livestock as $name): ?>
                    <?php $isSelected = in_array($name, $selectedCrops, true); ?>
                    <?php $isPrimary = $primaryCropName === $name; ?>
                    <label class="vy-crop-chip <?= $isSelected ? 'vy-crop-chip--selected' : '' ?>"
                           style="<?= $isPrimary ? 'box-shadow:0 0 0 3px var(--accent-gold-soft);' : '' ?>"
                           for="crop_<?= $h(vayuma_county_key($name)) ?>">
                        <span class="vy-crop-chip__thumb" aria-hidden="true"></span>
                        <input type="checkbox" name="primary_crop[]" id="crop_<?= $h(vayuma_county_key($name)) ?>" value="<?= $h($name) ?>" <?= $isSelected ? 'checked' : '' ?> style="display:none;">
                        <span><?= $h($name) ?></span>
                        <?php if ($isPrimary): ?>
                        <span style="font-size:0.6875rem;font-weight:700;color:var(--accent-gold-ink);background:var(--accent-gold-soft);padding:1px 6px;border-radius:6px;">main</span>
                        <?php endif; ?>
                    </label>
                    <?php endforeach; ?>
                </div>

                <p class="onb-chip-label"><?= $h(t('onboarding_crops_hint', 'Tap a crop to select it. Choose one as your main enterprise.')) ?></p>
                <?php if (isset($_SESSION['onb_errors']['crops']['primary_crop'])): ?>
                    <p class="onb-error"><?= $h($_SESSION['onb_errors']['crops']['primary_crop']) ?></p>
                <?php endif; ?>

                <div class="onb-actions">
                    <a class="onb-btn-back" href="step.php?step=identity"><?= $h(t('onboarding_back', 'Back')) ?></a>
                    <button type="submit" class="onb-btn-next"><?= $h(t('onboarding_continue', 'Continue')) ?> <?= $arrowSvg ?></button>
                </div>
            </form>
        </section>
        <?php unset($_SESSION['onb_errors'], $_SESSION['onb_old']); ?>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($step === 'location'): ?>
        <section class="onb-card">
            <h1><?= $h(t('onboarding_location_heading', 'Where is your farm?')) ?></h1>
            <p class="onb-lead"><?= $h(t('onboarding_location_lead', 'Choose your county and sub-county so we can show local weather and market prices.')) ?></p>

            <?php if ($farmId < 1): ?>
            <div class="onb-empty vy-empty--compact" role="alert">
                <p class="onb-value__sub" style="margin:0;color:var(--accent-danger);"><?= $h(t('onboarding_need_farm_first', 'Please name your farm first.')) ?></p>
                <a class="onb-btn-next" href="step.php?step=identity"><?= $h(t('onboarding_go_farm_name', 'Go to farm name')) ?> <?= $arrowSvg ?></a>
            </div>
            </section>
            <?php else: ?>
            <form method="POST" action="save_step.php" novalidate>
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="step" value="location">
                <input type="hidden" name="farm_id" value="<?= (int)$farmId ?>">

                <div class="onb-field">
                    <label for="onb_county"><?= $h(t('onboarding_county', 'County')) ?> <span class="onb-req">*</span></label>
                    <select id="onb_county" name="county_id" required>
                        <option value=""><?= $h(t('onboarding_select_county', 'Select your county')) ?></option>
                        <?php foreach ($countiesStatic as $c): ?>
                        <option value="<?= $h($c) ?>" data-key="<?= $h(vayuma_county_key($c)) ?>" <?= (isset($location['county_name']) && strcasecmp($location['county_name'], $c) === 0) ? 'selected' : '' ?>><?= $h($c) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (isset($_SESSION['onb_errors']['location']['county_id'])): ?>
                        <p class="onb-error"><?= $h($_SESSION['onb_errors']['location']['county_id']) ?></p>
                    <?php endif; ?>
                </div>

                <div class="onb-field">
                    <label for="onb_sub_county"><?= $h(t('onboarding_sub_county', 'Sub-county')) ?> <span class="onb-req">*</span></label>
                    <input id="onb_sub_county" name="sub_county_name" type="text" maxlength="120"
                           value="<?= $h(isset($_SESSION['onb_old']['sub_county_name']) ? $_SESSION['onb_old']['sub_county_name'] : ($location['sub_county_name'] ?? '')) ?>"
                           placeholder="e.g. Githunguri">
                    <?php if (isset($_SESSION['onb_errors']['location']['sub_county_name'])): ?>
                        <p class="onb-error"><?= $h($_SESSION['onb_errors']['location']['sub_county_name']) ?></p>
                    <?php endif; ?>
                </div>

                <div class="onb-field">
                    <label for="onb_ward"><?= $h(t('onboarding_ward', 'Ward')) ?> <small><?= $h(t('onboarding_ward_optional', '(optional)')) ?></small></label>
                    <input id="onb_ward" name="ward_name" type="text" maxlength="120"
                           value="<?= $h(isset($_SESSION['onb_old']['ward_name']) ? $_SESSION['onb_old']['ward_name'] : ($location['ward_name'] ?? '')) ?>"
                           placeholder="e.g. Ngewa">
                </div>

                <div class="onb-actions">
                    <a class="onb-btn-back" href="step.php?step=crops"><?= $h(t('onboarding_back', 'Back')) ?></a>
                    <button type="submit" class="onb-btn-next"><?= $h(t('onboarding_continue', 'Continue')) ?> <?= $arrowSvg ?></button>
                </div>
            </form>
        </section>
        <?php unset($_SESSION['onb_errors'], $_SESSION['onb_old']); ?>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($step === 'value'):
        $canComplete = $farm && (int)($progress['identity_done'] ?? 0) === 1
            && (int)($progress['baseline_done'] ?? 0) === 1
            && (int)($progress['location_done'] ?? 0) === 1 && count($crops) > 0;
        ?>
        <section class="onb-card">
            <h1><?= $h(t('onboarding_value_heading', 'Your farm is ready')) ?></h1>
            <p class="onb-lead"><?= $h(t('onboarding_value_lead', 'Here’s what VAYUMA knows about your farm so far.')) ?></p>

            <div class="onb-value-card">
                <span class="onb-value__icon" aria-hidden="true">🌾</span>
                <div>
                    <p class="onb-value__big"><?= $h($farm['farm_name'] ?? 'Your farm') ?></p>
                    <p class="onb-value__sub">
                        <?= $h(isset($location['county_name']) ? $location['county_name'] : t('onboarding_location_not_set', 'Location not set')) ?>
                        <?= isset($location['sub_county_name']) ? ' · ' . $h($location['sub_county_name']) : '' ?>
                    </p>
                    <p class="onb-value__sub">
                        <?= count($crops) > 0
                            ? $h(t('onboarding_crops_count', '{count} enterprise(s) recorded', ['count' => count($crops)]))
                            : $h(t('onboarding_no_crops', 'No crop recorded yet')) ?>
                    </p>
                </div>
            </div>

            <div class="onb-empty vy-empty--compact">
                <span class="onb-empty__icon" aria-hidden="true">🌤️</span>
                <h2 class="onb-empty__title"><?= $h(t('onboarding_weather_heading', 'Weather for your county')) ?></h2>
                <p class="onb-empty__body"><?= $h(t('onboarding_weather_body', 'Open the Weather card on your dashboard for today’s forecast and spray advisory.')) ?></p>
                <a class="onb-btn-next" href="weather.php"><?= $h(t('onboarding_view_weather', 'View weather')) ?> <?= $arrowSvg ?></a>
            </div>

            <div class="onb-actions">
                <a class="onb-btn-back" href="step.php?step=location"><?= $h(t('onboarding_back', 'Back')) ?></a>
                <?php if ($canComplete): ?>
                    <form method="POST" action="save_step.php" style="margin:0;">
                        <?= vayuma_csrf_field() ?>
                        <input type="hidden" name="step" value="complete">
                        <input type="hidden" name="farm_id" value="<?= (int)$farmId ?>">
                        <button type="submit" class="onb-btn-next"><?= $h(t('onboarding_go_dashboard', 'Go to dashboard')) ?> <?= $arrowSvg ?></button>
                    </form>
                <?php else: ?>
                    <a class="onb-btn-next" href="step.php?step=<?= $farm ? 'crops' : 'identity' ?>">Finish setup</a>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>

    </div>

    <script>
        // Crop chip: toggle checkbox + visual state; enforce exactly one "main"
        (function () {
            var chips = document.querySelectorAll('.vy-crop-chip');
            chips.forEach(function (chip) {
                var input = chip.querySelector('input[type="checkbox"]');
                var isMainBadge = chip.querySelector('[style*="accent-gold-soft"]');
                chip.addEventListener('click', function (e) {
                    if (e.target.tagName === 'INPUT') return;
                    var checked = !input.checked;
                    input.checked = checked;
                    chip.classList.toggle('vy-crop-chip--selected', checked);

                    // Only one "main" badge: move it to the newly selected chip
                    document.querySelectorAll('.vy-crop-chip').forEach(function (c) {
                        var badge = c.querySelector('[style*="accent-gold-soft"]');
                        if (badge) badge.remove();
                        var cInput = c.querySelector('input[type="checkbox"]');
                        if (cInput.checked && c !== chip && !isMainBadge) {
                            // keep chip selected but no main badge unless it's the one clicked
                        }
                    });

                    if (checked && !isMainBadge) {
                        var badge = document.createElement('span');
                        badge.style.fontSize = '0.6875rem';
                        badge.style.fontWeight = '700';
                        badge.style.color = 'var(--accent-gold-ink)';
                        badge.style.background = 'var(--accent-gold-soft)';
                        badge.style.padding = '1px 6px';
                        badge.style.borderRadius = '6px';
                        badge.textContent = 'main';
                        chip.appendChild(badge);
                    }
                });
            });
        })();
    </script>
</body>
</html>
