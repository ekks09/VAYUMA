<?php
/** VAYUMA Phase 7 — Photo crop health check page.
 *
 * Farmer uploads a crop photo → multimodal AI assesses pests/diseases/
 * nutrient deficiencies → plain-language result + shareable PDF.
 * Reuses lib/crop_health.php and lib/ai/attachments.php patterns.
 */

session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/lib/farm_plots.php';
require_once __DIR__ . '/lib/crop_health.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}
if (($_SESSION['role'] ?? '') !== 'farmer') {
    header('Location: dashboard.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$fullName = (string)($_SESSION['full_name'] ?? 'Farmer');
$currentLanguage = (string)($_SESSION['vayuma_language'] ?? 'en');
$sw = $currentLanguage === 'sw';
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$arrowSvg = '<svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';

// Handle POST: upload photo + analyze
$flash = '';
$flashType = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ch_action']) && $_POST['ch_action'] === 'analyze') {
    if (!vayuma_csrf_valid()) {
        $_SESSION['ch_error'] = $sw ? 'Kipindi chako kimeisha. Onyesha upya ukurasa ujaribu tena.' : 'Your session expired. Refresh and try again.';
        header('Location: crop_health.php');
        exit;
    }
    $farmId = (int)($_POST['farm_id'] ?? 0);
    $cropId = (int)($_POST['crop_id'] ?? 0);
    if ($farmId < 1) {
        $_SESSION['ch_error'] = $sw ? 'Chagua shamba.' : 'Choose a farm.';
        header('Location: crop_health.php');
        exit;
    }
    require_once __DIR__ . '/includes/farm_workspace.php';
    if (!vayuma_owned_farm($conn, $farmId, $userId)) {
        $_SESSION['ch_error'] = $sw ? 'Shamba hili halipo.' : 'Farm not found.';
        header('Location: crop_health.php');
        exit;
    }
    require_once __DIR__ . '/lib/ai/attachments.php';
    $file = $_FILES['image'] ?? null;
    $uploadError = is_array($file) ? (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
    if ($uploadError !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
        $_SESSION['ch_error'] = $sw ? 'Pambanisha picha.' : 'Upload a photo.';
        header('Location: crop_health.php');
        exit;
    }
    $size = (int)$file['size'];
    if ($size < 1 || $size > VAYUMA_AI_MAX_IMAGE_BYTES) {
        $_SESSION['ch_error'] = $sw ? 'Picha ni kubwa mno. Kikomo ni MB 4.' : 'That photo is too large. Limit is 4 MB.';
        header('Location: crop_health.php');
        exit;
    }
    $clientName = vayuma_ai_clean_filename((string)($file['name'] ?? 'attachment'));
    $mime = vayuma_ai_detect_upload_type($file['tmp_name'], $clientName);
    if ($mime === null || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        $_SESSION['ch_error'] = $sw ? 'Aina hii ya picha haitumiki. Itumie JPEG, PNG au WEBP.' : 'Unsupported photo type. Use JPEG, PNG or WEBP.';
        header('Location: crop_health.php');
        exit;
    }

    // Temporarily store the upload so crop_health_analyze can read it.
    $attachmentId = bin2hex(random_bytes(16));
    $directory = __DIR__ . '/uploads/ai';
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        $_SESSION['ch_error'] = $sw ? 'Kupakia hakupatikani kwa sasa. Jaribu tena.' : 'Uploads temporarily unavailable.';
        header('Location: crop_health.php');
        exit;
    }
    $encoded = vayuma_ai_reencode_image($file['tmp_name'], $mime);
    if ($encoded === null) {
        $_SESSION['ch_error'] = $sw ? 'Picha hiyo haisomeki. Jaribu picha nyingine.' : 'That photo could not be read. Try another photo.';
        header('Location: crop_health.php');
        exit;
    }
    [$bytes, $mime, $width, $height] = $encoded;
    $extension = vayuma_ai_attachment_types()[$mime][1];
    $storedName = 'ch_' . $attachmentId . '.' . $extension;
    $target = $directory . '/' . $storedName;
    if (file_put_contents($target, $bytes) === false) {
        $_SESSION['ch_error'] = $sw ? 'Faili haikuhifadhiwa. Jaribu tena.' : 'The file could not be saved. Try again.';
        header('Location: crop_health.php');
        exit;
    }
    @chmod($target, 0640);
    $size = strlen($bytes);

    try {
        $stmt = $conn->prepare('INSERT INTO ai_chat_uploads (attachment_id, user_id, stored_name, mime_type, size_bytes, width_px, height_px) VALUES (?,?,?,?,?,?,?)');
        if (!$stmt) throw new RuntimeException('prepare failed');
        $stmt->bind_param('sissiii', $attachmentId, $userId, $storedName, $mime, $size, $width, $height);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('VAYUMA crop health upload storage unavailable: ' . $e->getMessage());
        @unlink($target);
        $_SESSION['ch_error'] = $sw ? 'Viambatisho havipatikani kwenye seva hii bado.' : 'Attachments are not available on this server yet.';
        header('Location: crop_health.php');
        exit;
    }

    $out = vayuma_crop_health_analyze($conn, $userId, $farmId, $cropId > 0 ? $cropId : null, $attachmentId);
    if (!$out['ok']) {
        $_SESSION['ch_error'] = $out['error'];
        header('Location: crop_health.php');
        exit;
    }
    $_SESSION['ch_result'] = [
        'assessment' => $out['assessment'],
        'recommendation_id' => $out['recommendation_id'],
        'farm_id' => $farmId,
    ];
    header('Location: crop_health.php?result=1');
    exit;
}

// Handle POST: scouting log (stored as a farm activity row)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ch_action']) && $_POST['ch_action'] === 'scout') {
    $scoutReturn = (string)($_POST['return_to'] ?? '');
    $scoutBack = preg_match('/^[a-zA-Z0-9._-]+\.php$/', $scoutReturn) ? $scoutReturn : 'crop_health.php#ch-scout';
    $scoutDash = $scoutBack !== 'crop_health.php#ch-scout';
    if (!vayuma_csrf_valid()) {
        $_SESSION[$scoutDash ? 'drawer_error' : 'ch_scout_error'] = $sw ? 'Kipindi chako kimeisha. Onyesha upya ukurasa ujaribu tena.' : 'Your session expired. Refresh and try again.';
        header('Location: ' . $scoutBack);
        exit;
    }
    $farmId = (int)($_POST['farm_id'] ?? 0);
    $plotId = (int)($_POST['plot_id'] ?? 0);
    $scoutDate = trim((string)($_POST['scout_date'] ?? ''));
    $stage = trim((string)($_POST['crop_stage'] ?? ''));
    $pressure = trim((string)($_POST['pressure'] ?? ''));
    $actionTaken = trim((string)($_POST['action_taken'] ?? ''));
    $followUp = trim((string)($_POST['followup_date'] ?? ''));
    $scoutNotes = trim((string)($_POST['notes'] ?? ''));
    $scoutFail = static function (string $en, string $swMsg) use ($sw, $scoutBack, $scoutDash): void {
        $_SESSION[$scoutDash ? 'drawer_error' : 'ch_scout_error'] = $sw ? $swMsg : $en;
        header('Location: ' . $scoutBack);
        exit;
    };
    if ($farmId < 1) $scoutFail('Choose a farm.', 'Chagua shamba.');
    require_once __DIR__ . '/includes/farm_workspace.php';
    if (!vayuma_owned_farm($conn, $farmId, $userId)) $scoutFail('Farm not found.', 'Shamba hili halipo.');
    $stages = ['emergence', 'vegetative', 'flowering', 'fruiting', 'maturity', 'harvest', 'na'];
    $pressures = ['none', 'low', 'moderate', 'severe'];
    if (!in_array($stage, $stages, true)) $scoutFail('Choose the crop stage.', 'Chagua hatua ya zao.');
    if (!in_array($pressure, $pressures, true)) $scoutFail('Choose the pest and disease pressure.', 'Chagua kiwango cha wadudu na magonjwa.');
    $validDay = static fn(string $d): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 && strtotime($d) !== false;
    $todayIso = date('Y-m-d');
    if (!$validDay($scoutDate) || $scoutDate > $todayIso) $scoutFail('Enter the scouting date (today or earlier).', 'Weka tarehe ya ukaguzi (leo au kabla).');
    if ($followUp !== '' && (!$validDay($followUp) || $followUp < $todayIso)) $scoutFail('The follow-up date must be today or later.', 'Tarehe ya ufuatiliaji iwe leo au baadaye.');
    if (mb_strlen($actionTaken) > 200 || mb_strlen($scoutNotes) > 200) $scoutFail('Keep action and notes under 200 characters each.', 'Weka hatua na maelezo chini ya herufi 200 kila moja.');
    $plotName = '';
    if ($plotId > 0) {
        $plotRow = vayuma_plot_get($conn, $plotId, $userId);
        if ($plotRow === null || (int)($plotRow['farm_id'] ?? 0) !== $farmId) $scoutFail('That field or plot was not found.', 'Kitalu hicho hakikupatikana.');
        $plotName = (string)($plotRow['name'] ?? '');
    }
    $parts = ['Field ' . ($plotName !== '' ? $plotName : 'whole farm'), 'stage ' . $stage, 'pressure ' . $pressure];
    if ($actionTaken !== '') $parts[] = 'did: ' . mb_substr($actionTaken, 0, 80);
    if ($followUp !== '') $parts[] = 'follow-up ' . $followUp;
    if ($scoutNotes !== '') $parts[] = mb_substr($scoutNotes, 0, 80);
    $desc = implode('; ', $parts);
    if ($scoutDate !== $todayIso) $desc = $scoutDate . ' ' . $desc;
    require_once __DIR__ . '/includes/farm_workspace.php';
    if (!vayuma_farm_activity_log($conn, $farmId, $userId, 'scouting', mb_substr($desc, 0, 255))) {
        $scoutFail('The scouting log could not be saved. Try again.', 'Kumbukumbu haikuhifadhiwa. Jaribu tena.');
    }
    $_SESSION[$scoutDash ? 'drawer_flash' : 'ch_scout_ok'] = $sw ? 'Umehifadhi kumbukumbu ya ukaguzi.' : 'Scouting log saved.';
    header('Location: ' . $scoutBack);
    exit;
}

// Load farmer's farms + crops for the picker
$farms = [];
try {
    $stmt = $conn->prepare(
        'SELECT f.id, f.farm_name FROM farms f WHERE f.user_id=? AND f.status="active" ORDER BY f.updated_at DESC LIMIT 20'
    );
    if ($stmt) {
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) $farms[] = $row;
        $stmt->close();
    }
} catch (Throwable $e) {
    error_log('VAYUMA crop health farm list unavailable: ' . $e->getMessage());
}

$selectedFarmId = (int)($_GET['farm_id'] ?? 0);
$selectedCropId = (int)($_GET['crop'] ?? 0);
if ($selectedCropId > 0) {
    try {
        $stmt = $conn->prepare('SELECT c.farm_id FROM farm_crops c JOIN farms f ON f.id = c.farm_id WHERE c.id=? AND f.user_id=? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('ii', $selectedCropId, $userId);
            $stmt->execute();
            $crow = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($crow) $selectedFarmId = (int)$crow['farm_id'];
            else $selectedCropId = 0;
        }
    } catch (Throwable $e) {
        error_log('VAYUMA crop health crop lookup unavailable: ' . $e->getMessage());
        $selectedCropId = 0;
    }
}
$crops = [];
if ($selectedFarmId > 0) {
    try {
        $stmt = $conn->prepare(
            'SELECT id, crop_name FROM farm_crops WHERE farm_id=? ORDER BY is_primary DESC, id ASC LIMIT 30'
        );
        if ($stmt) {
            $stmt->bind_param('i', $selectedFarmId);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) $crops[] = $row;
            $stmt->close();
        }
    } catch (Throwable $e) {
        error_log('VAYUMA crop health crop list unavailable: ' . $e->getMessage());
    }
}

// Plots across the farmer's farms for the scouting picker (farm name prefixed).
$scoutPlots = [];
foreach ($farms as $f) {
    try {
        foreach (vayuma_plot_list($conn, (int)$f['id'], $userId) as $pl) {
            $pl['farm_id'] = (int)$f['id'];
            $pl['farm_name'] = (string)$f['farm_name'];
            $scoutPlots[] = $pl;
        }
    } catch (Throwable $e) {
        error_log('VAYUMA crop health plot list unavailable: ' . $e->getMessage());
    }
}
$scoutStages = $sw
    ? ['emergence' => 'Kuchipua', 'vegetative' => 'Majani', 'flowering' => 'Kutoa maua', 'fruiting' => 'Kutoa matunda / Kujaza makaka', 'maturity' => 'Kukomaa', 'harvest' => 'Wakati wa mavuno', 'na' => 'Haitumiki']
    : ['emergence' => 'Emergence', 'vegetative' => 'Vegetative', 'flowering' => 'Flowering', 'fruiting' => 'Fruiting / Pod fill', 'maturity' => 'Maturity', 'harvest' => 'Harvest window', 'na' => 'Not applicable'];
$scoutPressures = $sw
    ? ['none' => 'Hakuna', 'low' => 'Chini', 'moderate' => 'Wastani', 'severe' => 'Kali']
    : ['none' => 'None', 'low' => 'Low', 'moderate' => 'Moderate', 'severe' => 'Severe'];
$scoutOk = (string)($_SESSION['ch_scout_ok'] ?? '');
$scoutError = (string)($_SESSION['ch_scout_error'] ?? '');
unset($_SESSION['ch_scout_ok'], $_SESSION['ch_scout_error']);

$result = null;
if (isset($_GET['result']) && $_GET['result'] === '1' && isset($_SESSION['ch_result'])) {
    $result = $_SESSION['ch_result'];
    unset($_SESSION['ch_result']);
}
$error = (string)($_SESSION['ch_error'] ?? '');
unset($_SESSION['ch_error']);

require_once __DIR__ . '/includes/schema_guard.php';
$schemaMissing = [];
foreach (['farm_plots', 'farm_crops', 'soil_test_records'] as $t) {
    if (!vayuma_schema_has_table($conn, $t)) {
        $schemaMissing[] = $t;
    }
}

?>
<!DOCTYPE html>
<html lang="<?= $h(vayuma_html_lang() ?? $currentLanguage) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <title><?= $h(t('crop_health_title', 'Crop Health Check')) ?> | VAYUMA TRIX</title>
    <?php require __DIR__ . '/includes/pwa.php'; ?>
    <link rel="stylesheet" href="assets/css/components-empty.css?v=phase-1">
    <link rel="stylesheet" href="assets/css/components-ratings.css?v=phase-4">
    <style>
        .ch-page { max-width: 480px; margin: 0 auto; padding: 0 16px 96px; min-width: 0; }
        .ch-header { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin: 0 0 24px; }
        .ch-brand { display: inline-flex; align-items: center; gap: 8px; text-decoration: none; color: var(--text-primary); font-weight: 800; font-size: 1.125rem; }
        .ch-brand svg { width: 24px; height: 24px; flex: none; color: var(--accent-emerald); }
        .ch-exit { color: var(--text-secondary); text-decoration: none; font-size: 0.875rem; }
        .ch-exit:hover { color: var(--text-primary); text-decoration: underline; text-underline-offset: 3px; }
        .ch-card { display: grid; gap: 16px; min-width: 0; padding: 20px; background: var(--bg-surface); border: 1px solid var(--edge); border-top-color: var(--edge-top); border-left-color: var(--edge-left); border-radius: var(--radius-outer); color: var(--text-primary); }
        .ch-card h1 { margin: 0 0 8px; font-size: 1.25rem; font-weight: 800; letter-spacing: -0.01em; color: var(--text-primary); }
        .ch-lead { margin: 0; font-size: 0.875rem; line-height: 1.5; color: var(--text-secondary); }
        .ch-field { display: grid; gap: 8px; min-width: 0; }
        .ch-field label { font-size: 0.875rem; font-weight: 700; color: var(--text-primary); }
        .ch-field select, .ch-field input { width: 100%; min-height: 44px; padding: 0 14px; border-radius: var(--radius-control); border: 1px solid var(--edge); background: var(--bg-surface-elevated); color: var(--text-primary); font-family: inherit; font-size: 0.9375rem; box-sizing: border-box; }
        .ch-card form { display: grid; gap: 16px; min-width: 0; }
        .ch-field textarea { width: 100%; min-height: 88px; padding: 10px 14px; border-radius: var(--radius-control); border: 1px solid var(--edge); background: var(--bg-surface-elevated); color: var(--text-primary); font-family: inherit; font-size: 0.9375rem; box-sizing: border-box; resize: vertical; }
        .ch-field textarea:focus { outline: 3px solid var(--accent-emerald); outline-offset: 2px; border-color: var(--accent-emerald); }
        .ch-field input[type="file"] { padding: 8px 14px; background: var(--bg-surface); }
        .ch-field select:focus, .ch-field input:focus { outline: 3px solid var(--accent-emerald); outline-offset: 2px; border-color: var(--accent-emerald); }
        .ch-error { margin: 0; font-size: 0.75rem; color: var(--accent-danger); }
        .ch-success { margin: 0; font-size: 0.875rem; color: var(--accent-emerald); padding: 10px 12px; border-radius: var(--radius-inner); background: rgba(16,185,129,0.14); border: 1px solid rgba(16,185,129,0.35); }
        .ch-actions { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 4px; }
        .ch-btn-back { flex: 1 1 0; min-height: 44px; padding: 0 16px; border-radius: var(--radius-control); border: 1px solid var(--edge-strong); background: var(--bg-surface-elevated); color: var(--text-primary); font-family: inherit; font-weight: 700; font-size: 0.875rem; text-decoration: none; text-align: center; cursor: pointer; }
        .ch-btn-back:hover { border-color: var(--accent-emerald); }
        .ch-btn-next { flex: 1 1 0; min-height: 44px; padding: 0 24px; border-radius: var(--radius-control); border: 1px solid transparent; background: var(--accent-emerald); color: var(--accent-emerald-ink); font-family: inherit; font-weight: 700; font-size: 0.875rem; text-decoration: none; text-align: center; cursor: pointer; box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.25); }
        .ch-btn-next:hover { background: #34D399; }
        .ch-btn-next:disabled { opacity: 0.55; cursor: not-allowed; }
        .ch-preview { margin: 0 0 12px; }
        .ch-preview img { width: 100%; height: 200px; object-fit: cover; border-radius: var(--radius-inner); background: var(--bg-surface-elevated); border: 1px solid var(--edge); }
        .ch-assessment { display: grid; gap: 10px; min-width: 0; padding: 16px; border-radius: var(--radius-inner); background: var(--bg-surface-elevated); border: 1px solid var(--edge); color: var(--text-primary); }
        .ch-assessment h2 { margin: 0 0 8px; font-size: 1rem; font-weight: 800; color: var(--text-primary); }
        .ch-assessment p { margin: 0; font-size: 0.875rem; line-height: 1.6; color: var(--text-secondary); overflow-wrap: anywhere; }
        .ch-actions-result { display: flex; gap: 8px; margin-top: 10px; }
        .ch-history { margin-top: 20px; min-width: 0; }
        .ch-history h2 { font-size: 0.875rem; font-weight: 800; letter-spacing: 0.05em; text-transform: uppercase; color: var(--text-muted); margin: 0 0 10px; }
        .ch-history-item { display: grid; gap: 8px; min-width: 0; padding: 12px 14px; border-radius: var(--radius-inner); background: var(--bg-surface-elevated); border: 1px solid var(--edge); margin: 0 0 8px; }
        .ch-history-item__head { display: flex; justify-content: space-between; align-items: start; gap: 8px; }
        .ch-history-item__title { font-size: 0.875rem; font-weight: 700; color: var(--text-primary); margin: 0; overflow-wrap: anywhere; }
        .ch-history-item__date { font-size: 0.75rem; color: var(--text-muted); white-space: nowrap; }
        .ch-history-item__body { margin: 0; font-size: 0.8125rem; line-height: 1.5; color: var(--text-secondary); overflow-wrap: anywhere; }
        .ch-history-item__actions { display: flex; gap: 6px; margin-top: 6px; }
        @media (max-width: 420px) {
            .ch-page { padding: 0 12px 80px; }
            .ch-card { padding: 16px; }
            .ch-actions { flex-direction: column; }
            .ch-btn-back, .ch-btn-next { flex: none; width: 100%; }
        }
    </style>
</head>
<body class="va-page">
    <div class="ch-page">
        <?php if ($schemaMissing): ?><div class="va-toast va-toast--warn" role="status" aria-live="polite"><strong>Database schema incomplete.</strong> Run <a href="admin_setup.php">Admin &rarr; Database Setup</a>: <?= h(implode(', ', $schemaMissing)) ?>.</div><?php endif; ?>
        <header class="ch-header">
            <a class="ch-brand" href="farmer_dashboard.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/><path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/></svg>
                <span>VAYUMA TRIX</span>
            </a>
            <a class="ch-exit" href="farmer_dashboard.php"><?= $h(t('dashboard', 'Dashboard')) ?> <?= $arrowSvg ?></a>
        </header>

        <?php if ($result !== null): ?>
        <p class="ch-success" role="status"><?= $h(t('crop_health_done', 'Health check complete.')) ?></p>
        <section class="ch-card">
            <h1><?= $h(t('crop_health_result_heading', 'Photo Health Check Result')) ?></h1>
            <div class="ch-assessment">
                <h2><?= $h(t('crop_health_assessment', 'Assessment')) ?></h2>
                <p><?= $h($result['assessment']) ?></p>
            </div>
            <div class="ch-actions-result">
                <a class="ch-btn-next" href="crop_health_pdf.php?id=<?= (int)$result['recommendation_id'] ?>"><?= $h(t('crop_health_pdf', 'Download PDF')) ?> <?= $arrowSvg ?></a>
                <a class="ch-btn-back" href="farmer_dashboard.php"><?= $h(t('crop_health_dashboard', 'Go to dashboard')) ?></a>
            </div>
        </section>
        <?php elseif ($error !== ''): ?>
        <p class="ch-error" role="alert"><?= $h($error) ?></p>
        <?php endif; ?>

        <?php if ($result === null): ?>
        <section class="ch-card">
            <h1><?= $h(t('crop_health_heading', 'Check Your Crop Health')) ?></h1>
            <p class="ch-lead"><?= $h(t('crop_health_lead', 'Upload a photo of your crop. VAYUMA will check for pests, diseases, or nutrient deficiencies and suggest treatment steps.')) ?></p>

            <form method="POST" action="crop_health.php" enctype="multipart/form-data" id="chForm" novalidate>
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="ch_action" value="analyze">

                <div class="ch-field">
                    <label for="chFarm"><?= $h(t('crop_health_farm', 'Farm')) ?> <span style="color:var(--accent-emerald);">*</span></label>
                    <select id="chFarm" name="farm_id" required>
                        <option value=""><?= $h(t('crop_health_select_farm', 'Select your farm')) ?></option>
                        <?php foreach ($farms as $f): ?>
                        <option value="<?= (int)$f['id'] ?>" <?= $selectedFarmId === (int)$f['id'] ? 'selected' : '' ?>><?= $h($f['farm_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($error !== ''): ?><p class="ch-error"><?= $h($error) ?></p><?php endif; ?>
                </div>

                <div class="ch-field">
                    <label for="chCrop"><?= $h(t('crop_health_crop', 'Crop')) ?> <span style="color:var(--accent-emerald);">*</span></label>
                    <select id="chCrop" name="crop_id" required>
                        <option value=""><?= $h(t('crop_health_select_crop', 'Select the crop')) ?></option>
                        <?php foreach ($crops as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= $selectedCropId === (int)$c['id'] ? 'selected' : '' ?>><?= $h($c['crop_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="ch-field">
                    <label for="chImage"><?= $h(t('crop_health_photo', 'Crop photo')) ?> <span style="color:var(--accent-emerald);">*</span></label>
                    <input id="chImage" name="image" type="file" accept="image/jpeg,image/png,image/webp" required>
                    <small style="color:var(--text-muted);font-size:0.75rem;"><?= $h(t('crop_health_photo_hint', 'JPEG, PNG or WEBP. Max 4 MB. Stand close to the affected leaves or fruit.')) ?></small>
                </div>

                <div class="ch-actions">
                    <a class="ch-btn-back" href="farmer_dashboard.php"><?= $h(t('crop_health_back', 'Back')) ?></a>
                    <button type="submit" class="ch-btn-next" id="chSubmit"><?= $h(t('crop_health_check', 'Check health')) ?> <?= $arrowSvg ?></button>
                </div>
            </form>
        </section>

        <?php
        $history = vayuma_crop_health_history($conn, $userId, $selectedFarmId > 0 ? $selectedFarmId : 0);
        if ($history): ?>
        <section class="ch-history">
            <h2><?= $h(t('crop_health_history', 'Past checks')) ?></h2>
            <?php foreach ($history as $item): ?>
            <div class="ch-history-item">
                <div class="ch-history-item__head">
                    <h3 class="ch-history-item__title"><?= $h($item['title']) ?></h3>
                    <span class="ch-history-item__date"><?= $h(date('d M Y', strtotime((string)$item['created_at']))) ?></span>
                </div>
                <p class="ch-history-item__body"><?= $h(mb_substr((string)$item['body'], 0, 160)) ?><?= mb_strlen((string)$item['body']) > 160 ? '…' : '' ?></p>
                <div class="ch-history-item__actions">
                    <a class="ch-btn-back" href="crop_health_pdf.php?id=<?= (int)$item['id'] ?>" style="font-size:0.75rem;padding:4px 10px;"><?= $h(t('crop_health_pdf', 'Download PDF')) ?></a>
                </div>
            </div>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>
        <?php endif; ?>

        <section class="ch-card" id="ch-scout" aria-labelledby="chScoutTitle" style="margin-top:20px;">
            <h1 id="chScoutTitle"><?= $h($sw ? 'Rekodi Ukaguzi wa Shamba' : 'Log Field Scouting') ?></h1>
            <p class="ch-lead"><?= $h($sw ? 'Andika ulichokiona shambani: hatua ya zao, wadudu au magonjwa, na hatua uliyochukua.' : 'Record what you saw in the field: crop stage, pests or disease, and what you did about it.') ?></p>
            <?php if ($scoutOk !== ''): ?><p class="ch-success" role="status"><?= $h($scoutOk) ?></p><?php endif; ?>
            <?php if ($scoutError !== ''): ?><p class="ch-error" role="alert"><?= $h($scoutError) ?></p><?php endif; ?>

            <form method="POST" action="crop_health.php#ch-scout" novalidate>
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="ch_action" value="scout">

                <div class="ch-field">
                    <label for="chScoutDate"><?= $h($sw ? 'Tarehe ya ukaguzi' : 'Scouting date') ?> <span style="color:var(--accent-emerald);">*</span></label>
                    <input id="chScoutDate" name="scout_date" type="date" value="<?= $h(date('Y-m-d')) ?>" max="<?= $h(date('Y-m-d')) ?>" required>
                </div>

                <div class="ch-field">
                    <label for="chScoutFarm"><?= $h($sw ? 'Shamba' : 'Farm') ?> <span style="color:var(--accent-emerald);">*</span></label>
                    <select id="chScoutFarm" name="farm_id" required>
                        <option value=""><?= $h($sw ? 'Chagua shamba lako' : 'Select your farm') ?></option>
                        <?php foreach ($farms as $f): ?>
                        <option value="<?= (int)$f['id'] ?>" <?= $selectedFarmId === (int)$f['id'] ? 'selected' : '' ?>><?= $h($f['farm_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="ch-field">
                    <label for="chScoutPlot"><?= $h($sw ? 'Kitalu (hiari)' : 'Field / Plot (optional)') ?></label>
                    <select id="chScoutPlot" name="plot_id">
                        <option value=""><?= $h($sw ? 'Shamba zima' : 'Whole farm') ?></option>
                        <?php foreach ($scoutPlots as $pl): ?>
                        <option value="<?= (int)$pl['id'] ?>"><?= $h((string)$pl['farm_name'] . ' — ' . (string)$pl['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="ch-field">
                    <label for="chScoutStage"><?= $h($sw ? 'Hatua ya zao' : 'Crop stage') ?> <span style="color:var(--accent-emerald);">*</span></label>
                    <select id="chScoutStage" name="crop_stage" required>
                        <option value=""><?= $h($sw ? 'Chagua hatua' : 'Select the stage') ?></option>
                        <?php foreach ($scoutStages as $val => $label): ?>
                        <option value="<?= $h($val) ?>"><?= $h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="ch-field">
                    <label for="chScoutPressure"><?= $h($sw ? 'Kiwango cha wadudu / magonjwa' : 'Pest / disease pressure') ?> <span style="color:var(--accent-emerald);">*</span></label>
                    <select id="chScoutPressure" name="pressure" required>
                        <option value=""><?= $h($sw ? 'Chagua kiwango' : 'Select the level') ?></option>
                        <?php foreach ($scoutPressures as $val => $label): ?>
                        <option value="<?= $h($val) ?>"><?= $h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="ch-field">
                    <label for="chScoutAction"><?= $h($sw ? 'Hatua iliyochukuliwa' : 'Action taken') ?></label>
                    <input id="chScoutAction" name="action_taken" type="text" maxlength="200" placeholder="<?= $h($sw ? 'Kwa mfano: kunyunyizia sehemu iliyoathirika' : 'For example: spot-sprayed the affected rows') ?>">
                </div>

                <div class="ch-field">
                    <label for="chScoutFollow"><?= $h($sw ? 'Tarehe ya ufuatiliaji' : 'Follow-up date') ?></label>
                    <input id="chScoutFollow" name="followup_date" type="date" min="<?= $h(date('Y-m-d')) ?>">
                </div>

                <div class="ch-field">
                    <label for="chScoutNotes"><?= $h($sw ? 'Maelezo' : 'Notes') ?></label>
                    <textarea id="chScoutNotes" name="notes" rows="3" maxlength="200"></textarea>
                </div>

                <div class="ch-actions">
                    <button type="submit" class="ch-btn-next"><?= $h($sw ? 'Hifadhi kumbukumbu' : 'Save scouting log') ?> <?= $arrowSvg ?></button>
                </div>
            </form>
        </section>
    </div>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
</body>
</html>
