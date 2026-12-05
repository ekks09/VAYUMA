<?php
/** VAYUMA Phase 7 — Farm plot mapping page.
 *
 * Plot-level GPS boundaries for precise advisories. Farmers can:
 *   - View their plots on a simple visual map (CSS-only, no JS map lib)
 *   - Add new plots with name, area, crop, boundary notes
 *   - Delete plots
 *
 * Plot boundaries are stored as GeoJSON in the farm_plots table.
 * No new tables needed — vayuma_plot_ensure_tables() creates farm_plots
 * idempotently on first use.
 */

session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/lib/farm_plots.php';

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
$sw = (string)($_SESSION['vayuma_language'] ?? 'en') === 'sw';
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$arrowSvg = '<svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';

// Handle POST: save or delete a plot
$flash = '';
$flashType = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fm_action']) && vayuma_csrf_valid()) {
    $farmId = (int)($_POST['farm_id'] ?? 0);
    $action = (string)($_POST['fm_action']);

    if ($action === 'save') {
        $out = vayuma_plot_save($conn, $farmId, $userId, [
            'name' => trim((string)($_POST['plot_name'] ?? '')),
            'geojson' => json_decode((string)($_POST['plot_geojson'] ?? '{}'), true),
            'area_hectares' => $_POST['plot_area'] !== '' ? (float)$_POST['plot_area'] : null,
            'crop_id' => $_POST['plot_crop'] !== '' ? (int)$_POST['plot_crop'] : null,
            'notes' => trim((string)($_POST['plot_notes'] ?? '')),
            'plot_id' => $_POST['plot_id'] ?? null,
        ]);
        if ($out['ok']) {
            $_SESSION['fm_success'] = $sw ? 'Ardi imehifadhiwa.' : 'Plot saved.';
        } else {
            $_SESSION['fm_error'] = $out['error'];
        }
        header('Location: farm_map.php?farm_id=' . $farmId);
        exit;
    } elseif ($action === 'delete') {
        $plotId = (int)($_POST['plot_id'] ?? 0);
        if ($plotId > 0 && vayuma_plot_delete($conn, $plotId, $userId)) {
            $_SESSION['fm_success'] = $sw ? 'Ardi imeyondolewa.' : 'Plot deleted.';
        } else {
            $_SESSION['fm_error'] = $sw ? 'Hawezi kondoolea ardhi hiyo.' : 'Could not delete the plot.';
        }
        $refFarmId = (int)($_POST['ref_farm_id'] ?? 0);
        header('Location: farm_map.php?farm_id=' . $refFarmId);
        exit;
    }
}
$flashMsg = (string)($_SESSION['fm_success'] ?? '');
$flashType = 'success';
if ((string)($_SESSION['fm_error'] ?? '') !== '') {
    $flashMsg = (string)$_SESSION['fm_error'];
    $flashType = 'error';
}
unset($_SESSION['fm_success'], $_SESSION['fm_error']);

// Load farms + selected farm's plots + crops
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
    error_log('VAYUMA farm map farm list unavailable: ' . $e->getMessage());
}

$selectedFarmId = (int)($_GET['farm_id'] ?? 0);
if ($selectedFarmId < 1 && count($farms) > 0) $selectedFarmId = (int)$farms[0]['id'];

$plots = [];
$farm = null;
$crops = [];
if ($selectedFarmId > 0) {
    $plots = vayuma_plot_list($conn, $selectedFarmId, $userId);
    try {
        $stmt = $conn->prepare('SELECT id, farm_name FROM farms WHERE id=? AND user_id=? AND status="active" LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('ii', $selectedFarmId, $userId);
            $stmt->execute();
            $farm = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
    } catch (Throwable $e) {
        error_log('VAYUMA farm map farm load unavailable: ' . $e->getMessage());
    }
    try {
        $stmt = $conn->prepare('SELECT id, crop_name, crop_category, production_type FROM farm_crops WHERE farm_id=? ORDER BY is_primary DESC, id ASC LIMIT 30');
        if ($stmt) {
            $stmt->bind_param('i', $selectedFarmId);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) $crops[] = $row;
            $stmt->close();
        }
    } catch (Throwable $e) {
        error_log('VAYUMA farm map crop list unavailable: ' . $e->getMessage());
    }
}

$editingPlotId = (int)($_GET['edit'] ?? 0);
$editingPlot = null;
if ($editingPlotId > 0 && $selectedFarmId > 0) {
    $editingPlot = vayuma_plot_get($conn, $editingPlotId, $userId);
}

?>
<!DOCTYPE html>
<html lang="<?= $h(vayuma_html_lang() ?? 'en') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <title><?= $h(t('farm_map_title', 'Plot Map')) ?> | VAYUMA TRIX</title>
    <?php require __DIR__ . '/includes/pwa.php'; ?>
    <link rel="stylesheet" href="assets/css/components-empty.css?v=phase-1">
    <link rel="stylesheet" href="assets/css/components-map.css?v=phase-4">
    <style>
        .fm-page { max-width: 480px; margin: 0 auto; padding: 0 16px 96px; min-width: 0; }
        .fm-header { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin: 0 0 24px; }
        .fm-brand { display: inline-flex; align-items: center; gap: 8px; text-decoration: none; color: var(--text-primary); font-weight: 800; font-size: 1.125rem; }
        .fm-brand svg { width: 24px; height: 24px; flex: none; color: var(--accent-emerald); }
        .fm-exit { color: var(--text-secondary); text-decoration: none; font-size: 0.875rem; }
        .fm-exit:hover { color: var(--text-primary); text-decoration: underline; text-underline-offset: 3px; }
        .fm-card { display: grid; gap: 16px; min-width: 0; padding: 20px; background: var(--bg-surface); border: 1px solid var(--edge); border-top-color: var(--edge-top); border-left-color: var(--edge-left); border-radius: var(--radius-outer); color: var(--text-primary); }
        .fm-card h1 { margin: 0 0 8px; font-size: 1.25rem; font-weight: 800; letter-spacing: -0.01em; color: var(--text-primary); }
        .fm-lead { margin: 0; font-size: 0.875rem; line-height: 1.5; color: var(--text-secondary); }
        .fm-field { display: grid; gap: 8px; min-width: 0; }
        .fm-field label { font-size: 0.875rem; font-weight: 700; color: var(--text-primary); }
        .fm-field select, .fm-field input, .fm-field textarea { width: 100%; min-height: 44px; padding: 0 14px; border-radius: var(--radius-control); border: 1px solid var(--edge); background: var(--bg-surface-elevated); color: var(--text-primary); font-family: inherit; font-size: 0.9375rem; box-sizing: border-box; }
        .fm-field textarea { min-height: 80px; resize: vertical; }
        .fm-field select:focus, .fm-field input:focus, .fm-field textarea:focus { outline: 3px solid var(--accent-emerald); outline-offset: 2px; border-color: var(--accent-emerald); }
        .fm-error { margin: 0; font-size: 0.75rem; color: var(--accent-danger); }
        .fm-success { margin: 0; font-size: 0.875rem; color: var(--accent-emerald); padding: 10px 12px; border-radius: var(--radius-inner); background: rgba(16,185,129,0.14); border: 1px solid rgba(16,185,129,0.35); }
        .fm-actions { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 4px; }
        .fm-btn-back { flex: 1 1 0; min-height: 44px; padding: 0 16px; border-radius: var(--radius-control); border: 1px solid var(--edge-strong); background: var(--bg-surface-elevated); color: var(--text-primary); font-family: inherit; font-weight: 700; font-size: 0.875rem; text-decoration: none; text-align: center; cursor: pointer; }
        .fm-btn-back:hover { border-color: var(--accent-emerald); }
        .fm-btn-next { flex: 1 1 0; min-height: 44px; padding: 0 24px; border-radius: var(--radius-control); border: 1px solid transparent; background: var(--accent-emerald); color: var(--accent-emerald-ink); font-family: inherit; font-weight: 700; font-size: 0.875rem; text-decoration: none; text-align: center; cursor: pointer; box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.25); }
        .fm-btn-next:hover { background: #34D399; }
        .fm-btn-next:disabled { opacity: 0.55; cursor: not-allowed; }
        .fm-map-viewport { min-height: 260px; border-radius: var(--radius-outer); border: 1px solid var(--edge); border-top-color: var(--edge-top); border-left-color: var(--edge-left); background: var(--bg-surface); overflow: hidden; margin: 0 0 12px; position: relative; }
        .fm-map-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 2px; height: 100%; padding: 4px; background: var(--bg-surface-elevated); }
        .fm-map-cell { aspect-ratio: 1; background: var(--bg-surface-sunken); border: 1px solid var(--edge); }
        .fm-map-cell--farm { background: var(--accent-emerald-soft); border-color: var(--accent-emerald); }
        .fm-map-cell--plot { background: var(--accent-gold-soft); border-color: var(--accent-gold); position: relative; }
        .fm-map-cell--plot::after { content: ''; position: absolute; inset: 2px; border: 1px dashed var(--accent-gold); border-radius: 2px; }
        .fm-map-legend { display: flex; gap: 12px; margin: 0 0 12px; font-size: 0.75rem; color: var(--text-secondary); }
        .fm-map-legend-item { display: flex; align-items: center; gap: 4px; }
        .fm-map-legend-dot { width: 10px; height: 10px; border-radius: 2px; }
        .fm-plots { margin-top: 16px; min-width: 0; }
        .fm-plots h2 { font-size: 0.875rem; font-weight: 800; letter-spacing: 0.05em; text-transform: uppercase; color: var(--text-muted); margin: 0 0 10px; }
        .fm-plot-item { display: grid; gap: 8px; min-width: 0; padding: 12px 14px; border-radius: var(--radius-inner); background: var(--bg-surface-elevated); border: 1px solid var(--edge); margin: 0 0 8px; }
        .fm-plot-item__head { display: flex; justify-content: space-between; align-items: start; gap: 8px; min-width: 0; }
        .fm-plot-item__title { font-size: 0.875rem; font-weight: 700; color: var(--text-primary); margin: 0; overflow-wrap: anywhere; }
        .fm-plot-item__meta { font-size: 0.75rem; color: var(--text-secondary); }
        .fm-plot-item__actions { display: flex; gap: 6px; margin-top: 6px; }
        .fm-plot-item__btn { flex: 1; min-height: 36px; padding: 0 10px; border-radius: var(--radius-control); border: 1px solid var(--edge); background: var(--bg-surface); color: var(--text-primary); font-family: inherit; font-weight: 700; font-size: 0.75rem; text-decoration: none; text-align: center; cursor: pointer; }
        .fm-plot-item__btn:hover { border-color: var(--accent-emerald); }
        .fm-edit-mode { border: 2px solid var(--accent-gold); background: rgba(245, 158, 11, 0.06); }
        .fm-empty { text-align: center; padding: 24px 16px; color: var(--text-secondary); }
        .fm-empty__icon { font-size: 2.5rem; line-height: 1; opacity: 0.6; }
        .fm-empty__title { margin: 12px 0 6px; font-size: 1rem; font-weight: 800; color: var(--text-primary); }
        .fm-empty__body { margin: 0; font-size: 0.8125rem; color: var(--text-secondary); }
        @media (max-width: 420px) {
            .fm-page { padding: 0 12px 80px; }
            .fm-card { padding: 16px; }
            .fm-actions { flex-direction: column; }
            .fm-btn-back, .fm-btn-next { flex: none; width: 100%; }
            .fm-map-grid { grid-template-columns: repeat(3, 1fr); }
        }
    </style>
</head>
<body class="va-page">
    <div class="fm-page">
        <header class="fm-header">
            <a class="fm-brand" href="farmer_dashboard.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/><path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/></svg>
                <span>VAYUMA TRIX</span>
            </a>
            <a class="fm-exit" href="farmer_dashboard.php"><?= $h(t('dashboard', 'Dashboard')) ?> <?= $arrowSvg ?></a>
        </header>

        <?php if ($flashMsg !== ''): ?>
        <p class="fm-success <?= $flashType === 'error' ? 'ch-error' : '' ?>" role="<?= $flashType === 'error' ? 'alert' : 'status' ?>" style="background: <?= $flashType === 'error' ? 'rgba(239,68,68,0.14)' : 'rgba(16,185,129,0.14)' ?>; border: 1px solid <?= $flashType === 'error' ? 'rgba(239,68,68,0.35)' : 'rgba(16,185,129,0.35)' ?>; color: <?= $flashType === 'error' ? '#ef4444' : '#10b981' ?>;">
            <?= $h($flashMsg) ?>
        </p>
        <?php endif; ?>

        <?php if ($selectedFarmId > 0 && $farm): ?>
        <section class="fm-card">
            <h1><?= $h(t('farm_map_heading', 'Plot Map')) ?></h1>
            <p class="fm-lead"><?= $h(t('farm_map_lead', 'Draw plot boundaries on your farm for precise weather and agronomic advice.')) ?></p>

            <div class="fm-map-viewport" role="region" aria-label="<?= $h(t('farm_map_map', 'Farm map')) ?>">
                <div class="fm-map-grid">
                    <?php
                    // Simple 4x4 visual map: mark the farm cell and plot cells
                    $plotCells = [];
                    foreach ($plots as $p) {
                        $gj = $p['geojson'] ?? [];
                        if (isset($gj['coordinates'][0][0][0])) {
                            $plotCells[] = (int)($gj['coordinates'][0][0][0] * 10) % 16;
                        }
                    }
                    for ($i = 0; $i < 16; $i++):
                        $isPlot = in_array($i, $plotCells);
                    ?>
                    <div class="fm-map-cell<?= $i === 6 ? ' fm-map-cell--farm' : '' ?><?= $isPlot ? ' fm-map-cell--plot' : '' ?>"<?= $isPlot ? ' title="' . $h(t('farm_map_plot_boundary', 'Plot boundary')) . '"' : '' ?>></div>
                    <?php endfor; ?>
                </div>
                <div class="fm-map-legend">
                    <div class="fm-map-legend-item"><span class="fm-map-legend-dot" style="background:var(--accent-emerald);"></span><span><?= $h(t('farm_map_farm', 'Farm')) ?></span></div>
                    <div class="fm-map-legend-item"><span class="fm-map-legend-dot" style="background:var(--accent-gold);"></span><span><?= $h(t('farm_map_plot', 'Plot')) ?></span></div>
                </div>
            </div>

            <!-- Plot form -->
            <form method="POST" action="farm_map.php" novalidate>
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="fm_action" value="save">
                <input type="hidden" name="farm_id" value="<?= (int)$selectedFarmId ?>">
                <input type="hidden" name="plot_id" value="<?= $editingPlot ? (int)$editingPlot['id'] : 0 ?>">
                <input type="hidden" name="plot_geojson" id="plotGeojson" value='{}'>

                <div class="fm-field">
                    <label for="plotName"><?= $h(t('farm_map_plot_name', 'Plot name')) ?> <span style="color:var(--accent-emerald);">*</span></label>
                    <input id="plotName" name="plot_name" type="text" maxlength="120" required
                           value="<?= $h($editingPlot['name'] ?? '') ?>" placeholder="<?= $h(t('farm_map_plot_name_placeholder', 'e.g. North maize plot')) ?>">
                </div>

                <div class="fm-field">
                    <label for="plotCrop"><?= $h(t('farm_map_crop', 'Main crop')) ?></label>
                    <select id="plotCrop" name="plot_crop">
                        <option value=""><?= $h(t('farm_map_no_crop', 'None selected')) ?></option>
                        <?php foreach ($crops as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= ($editingPlot && (int)$editingPlot['crop_id'] === (int)$c['id']) ? 'selected' : '' ?>><?= $h($c['crop_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="fm-field">
                    <label for="plotArea"><?= $h(t('farm_map_area', 'Area (hectares)')) ?></label>
                    <input id="plotArea" name="plot_area" type="number" step="0.01" min="0"
                           value="<?= $h($editingPlot['area_hectares'] ?? '') ?>" placeholder="e.g. 2.5">
                </div>

                <div class="fm-field">
                    <label for="plotNotes"><?= $h(t('farm_map_notes', 'Notes')) ?></label>
                    <textarea id="plotNotes" name="plot_notes" maxlength="500" placeholder="<?= $h(t('farm_map_notes_placeholder', 'Soil type, slope, irrigation…')) ?>"><?= $h($editingPlot['notes'] ?? '') ?></textarea>
                </div>

                <div class="fm-actions">
                    <a class="fm-btn-back" href="farm_map.php?farm_id=<?= (int)$selectedFarmId ?>"><?= $h(t('farm_map_cancel', 'Cancel')) ?></a>
                    <button type="submit" class="fm-btn-next"><?= $editingPlot ? $h(t('farm_map_update', 'Update plot')) : $h(t('farm_map_add', 'Add plot')) ?> <?= $arrowSvg ?></button>
                </div>
            </form>
        </section>

        <!-- Existing plots -->
        <?php if (count($plots) > 0): ?>
        <section class="fm-plots">
            <h2><?= $h(t('farm_map_your_plots', 'Your plots')) ?></h2>
            <?php foreach ($plots as $plot): ?>
            <div class="fm-plot-item">
                <div class="fm-plot-item__head">
                    <h3 class="fm-plot-item__title"><?= $h($plot['name']) ?></h3>
                    <?php if (!$editingPlot || (int)$plot['id'] !== $editingPlotId): ?>
                    <a class="fm-plot-item__btn" href="farm_map.php?farm_id=<?= (int)$selectedFarmId ?>&edit=<?= (int)$plot['id'] ?>"><?= $h(t('farm_map_edit', 'Edit')) ?></a>
                    <?php endif; ?>
                </div>
                <div class="fm-plot-item__meta">
                    <?php if ($plot['crop_name']): ?><span><?= $h($plot['crop_name']) ?></span> · <?php endif; ?>
                    <?= $plot['area_hectares'] !== null ? number_format((float)$plot['area_hectares'], 2) . ' ha' : '' ?>
                </div>
                <form method="POST" action="farm_map.php" style="margin:0;">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="fm_action" value="delete">
                    <input type="hidden" name="plot_id" value="<?= (int)$plot['id'] ?>">
                    <input type="hidden" name="ref_farm_id" value="<?= (int)$selectedFarmId ?>">
                    <button type="submit" class="fm-plot-item__btn" onclick="return confirm('<?= $h(t('farm_map_delete_confirm', 'Delete this plot?')) ?>');" style="color:#ef4444;border-color:rgba(239,68,68,0.35);"><?= $h(t('farm_map_delete', 'Delete')) ?></button>
                </form>
            </div>
            <?php endforeach; ?>
        </section>
        <?php elseif ($selectedFarmId > 0): ?>
        <div class="fm-empty" role="status">
            <span class="fm-empty__icon" aria-hidden="true">🗺️</span>
            <h2 class="fm-empty__title"><?= $h(t('farm_map_no_plots', 'No plots yet')) ?></h2>
            <p class="fm-empty__body"><?= $h(t('farm_map_no_plots_body', 'Add your first plot to get plot-specific advice.')) ?></p>
        </div>
        <?php endif; ?>
        <?php else: ?>
        <section class="fm-card">
            <h1><?= $h(t('farm_map_heading', 'Plot Map')) ?></h1>
            <p class="fm-lead"><?= $h(t('farm_map_select_farm', 'Select a farm to view and manage its plots.')) ?></p>
            <div class="fm-field">
                <label><?= $h(t('farm_map_select_farm_label', 'Select your farm')) ?></label>
                <select onchange="if(this.value)location.href='farm_map.php?farm_id='+this.value">
                    <option value=""><?= $h(t('farm_map_select_farm', 'Select your farm')) ?></option>
                    <?php foreach ($farms as $f): ?>
                    <option value="<?= (int)$f['id'] ?>"><?= $h($f['farm_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </section>
        <?php endif; ?>
    </div>
</body>
</html>
