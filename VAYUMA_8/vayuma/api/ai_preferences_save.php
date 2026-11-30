<?php
/**
 * VAYUMA — Save farmer AI preferences.
 *
 * POST csrf_token, preferred_lang, focus_areas[], rain_alert_threshold_pct,
 *      wind_spray_limit_kmh, max_temp_alert_c, min_temp_alert_c,
 *      advisory_cadence, notifications_enabled, farm_id, county_override,
 *      run_now=1 (optional: run the preference check and generate an
 *      acknowledged suggestion right away), surface=prefs|dashboard,
 *      return=page (no-JS form fallback: 303 back to ai_preferences.php).
 * → JSON { ok, message, preferences, suggestion?, html? }
 *   or   { ok:false, error, errors:{field:message} } (422)
 *
 * Signed-in farmer only (401/403), accessible plan (402), CSRF (403).
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../lib/ai_preferences.php';

$userId = vayuma_aip_api_guard($conn);
$wantsPage = ($_POST['return'] ?? '') === 'page';

[$prefs, $errors] = vayuma_aip_validate($_POST, vayuma_aip_farm_ids($conn, $userId), $userId);
if ($errors) {
    $messages = array_map(static fn($key) => vayuma_aip_tr($key), $errors);
    if ($wantsPage) {
        $_SESSION['vy_aip_flash'] = ['type' => 'error', 'message' => vayuma_aip_tr('aip_err_fix'), 'errors' => $messages, 'old' => $_POST];
        header('Location: ../ai_preferences.php', true, 303);
        exit;
    }
    vayuma_aip_json(422, ['ok' => false, 'error' => vayuma_aip_tr('aip_err_fix'), 'errors' => $messages]);
}

try {
    $saved = vayuma_aip_save($conn, $userId, $prefs);
} catch (Throwable $e) {
    error_log('VAYUMA AI preferences save failed: ' . get_class($e));
    $saved = false;
}
if (!$saved) {
    if ($wantsPage) {
        $_SESSION['vy_aip_flash'] = ['type' => 'error', 'message' => vayuma_aip_tr('aip_err_generic'), 'errors' => [], 'old' => $_POST];
        header('Location: ../ai_preferences.php', true, 303);
        exit;
    }
    vayuma_aip_json(503, ['ok' => false, 'error' => vayuma_aip_tr('aip_err_generic')]);
}

$response = ['ok' => true, 'message' => vayuma_aip_tr('aip_saved'), 'preferences' => vayuma_aip_public(vayuma_aip_load($conn, $userId))];

if (($_POST['run_now'] ?? '') === '1') {
    require_once __DIR__ . '/../lib/ai_trigger_engine.php';
    require_once __DIR__ . '/../includes/ai_dashboard_cards.php';
    try {
        $run = vayuma_ate_run($conn, $userId, ['network' => true, 'manual' => true, 'mode' => 'preference_sync']);
        $response['message'] = vayuma_aip_tr('aip_saved') . ' ' . vayuma_aip_tr('aip_generated');
        $response['created'] = $run['created'];
        $response['suppressed'] = $run['suppressed'];
        $response['dispatched'] = $run['dispatched'];
        $response['triggers'] = $run['triggers'];
        $response['suggestion'] = $run['suggestion'];
        $response['html'] = vayuma_aic_render(vayuma_aic_state_from_run($conn, $userId, $run, ($_POST['surface'] ?? 'prefs') === 'prefs'));
        if ($wantsPage && !empty($run['suggestion']['suggestion_id'])) {
            $_SESSION['vy_aip_flash'] = ['type' => 'ok', 'message' => $response['message'], 'errors' => [], 'old' => []];
            header('Location: ../ai_preferences.php?suggestion=' . (int)$run['suggestion']['suggestion_id'] . '#ai-suggestion', true, 303);
            exit;
        }
    } catch (Throwable $e) {
        error_log('VAYUMA preference check failed: ' . get_class($e));
        $response['message'] = vayuma_aip_tr('aip_saved');
        $response['warning'] = vayuma_aip_tr('aip_err_generic');
    }
}

if ($wantsPage) {
    $_SESSION['vy_aip_flash'] = ['type' => 'ok', 'message' => $response['message'], 'errors' => [], 'old' => []];
    header('Location: ../ai_preferences.php', true, 303);
    exit;
}
vayuma_aip_json(200, $response);
