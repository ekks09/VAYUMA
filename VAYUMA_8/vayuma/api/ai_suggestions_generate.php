<?php
/**
 * VAYUMA — "Generate now": an acknowledged AI suggestion on demand.
 *
 * POST csrf_token, surface=dashboard|prefs
 * Bypasses the trigger cooldown and the advisory cadence for generation
 * (identical triggers are still never stored twice). Uses VAYUMA TRIX AI when
 * configured and consented; otherwise deterministic rule-based advice from the
 * same backend context. Either way the reply follows the contract:
 * → JSON { ok, suggestion:{ suggestion_id, source, prompt_mode,
 *          acknowledged_backend_data, suggestions[], notification_alert },
 *          backend_context, created, suppressed, dispatched, message, html }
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
    $run = vayuma_ate_run($conn, $userId, ['network' => true, 'manual' => true, 'mode' => 'on_demand']);
    $_SESSION['vy_aic_last_check'] = time();
    vayuma_aip_json(200, [
        'ok' => true,
        'suggestion' => $run['suggestion'],
        'backend_context' => vayuma_aic_public_context($run['context']),
        'created' => $run['created'],
        'suppressed' => $run['suppressed'],
        'dispatched' => $run['dispatched'],
        'triggers' => $run['triggers'],
        'message' => vayuma_aip_tr('aip_generated'),
        'html' => vayuma_aic_render(vayuma_aic_state_from_run($conn, $userId, $run, ($_POST['surface'] ?? '') === 'prefs')),
    ]);
} catch (Throwable $e) {
    error_log('VAYUMA AI suggestion generation failed: ' . get_class($e));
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
