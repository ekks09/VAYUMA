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
    require_once __DIR__ . '/lib/farm_workspace.php';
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

$result = null;
if (isset($_GET['result']) && $_GET['result'] === '1' && isset($_SESSION['ch_result'])) {
    $result = $_SESSION['ch_result'];
    unset($_SESSION['ch_result']);
}
$error = (string)($_SESSION['ch_error'] ?? '');
unset($_SESSION['ch_error']);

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
                        <option value="<?= (int)$c['id'] ?>"><?= $h($c['crop_name']) ?></option>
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
    </div>
</body>
</html>
