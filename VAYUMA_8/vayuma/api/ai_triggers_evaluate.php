<?php
/**
 * VAYUMA — Evaluate backend AI triggers for the signed-in farmer.
 *
 * POST csrf_token, surface=dashboard|prefs
 * Builds the BackendAiContext (registered farm location + free weather with
 * a ≤ 4 s live budget), records new threshold/crop-stage triggers
 * (deduplicated by context_hash within the 6–12 h cooldown) and, when the
 * farmer's cadence allows, generates one acknowledged suggestion and pushes a
 * deep-linked notification.
 * → JSON { ok, created, suppressed, dispatched, cooldown_hours, triggers[],
 *          suggestion?, message, html }
 *
 * Signed-in farmer only (401/403), accessible plan (402), CSRF (403).
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../lib/ai_preferences.php';

$userId = vayuma_aip_api_guard($conn);
require_once __DIR__ . '/../lib/ai_trigger_engine.php';
require_once __DIR__ . '/../includes/ai_dashboard_cards.php';

try {
    $run = vayuma_ate_run($conn, $userId, ['network' => true, 'manual' => false]);
    $_SESSION['vy_aic_last_check'] = time();
    vayuma_aip_json(200, [
        'ok' => true,
        'created' => $run['created'],
        'suppressed' => $run['suppressed'],
        'dispatched' => $run['dispatched'],
        'cooldown_hours' => $run['cooldown_hours'],
        'triggers' => $run['triggers'],
        'suggestion' => $run['suggestion'],
        'message' => $run['created'] > 0 ? vayuma_aip_tr('aip_checked', null, $run['created']) : vayuma_aip_tr($run['suppressed'] > 0 ? 'aip_no_change' : 'aip_no_new'),
        'html' => vayuma_aic_render(vayuma_aic_state_from_run($conn, $userId, $run, ($_POST['surface'] ?? '') === 'prefs')),
    ]);
} catch (Throwable $e) {
    error_log('VAYUMA AI trigger evaluation failed: ' . get_class($e));
    // Degrade to cached weather + rule-based advice instead of an error.
    try {
        $fallback = vayuma_aic_fallback_state($conn, $userId, ($_POST['surface'] ?? '') === 'prefs');
    } catch (Throwable $fallbackError) {
        error_log('VAYUMA AI rule-based fallback failed: ' . get_class($fallbackError));
        vayuma_aip_json(503, ['ok' => false, 'error' => vayuma_aip_tr('aip_err_generic')]);
    }
    vayuma_aip_json(200, [
        'ok' => true,
        'degraded' => true,
        'suggestion' => $fallback['latest'],
        'message' => vayuma_aip_tr('aip_fb_ai_failed'),
        'html' => vayuma_aic_render($fallback),
    ]);
}
