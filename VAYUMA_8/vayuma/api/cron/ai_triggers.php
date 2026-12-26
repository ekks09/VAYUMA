<?php
declare(strict_types=1);
/**
 * VAYUMA — HTTP trigger for cron/ai_triggers_tick.php.
 *
 * Protected by X-CRON-SECRET header. Called by an external scheduler
 * (GitHub Actions, cron-job.org, etc.) so Render Blueprints — which have no
 * native cron daemon — can run the AI trigger tick.
 *
 * Output buffering captures the CLI script's stdout/stderr and returns it as
 * JSON so the scheduler can see the result.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$expected = trim((string)(getenv('VAYUMA_CRON_SECRET') ?: ''));
if ($expected === '') {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'cron_secret_not_configured']);
    exit;
}
$provided = (string)($_SERVER['HTTP_X_CRON_SECRET'] ?? '');
if ($provided === '' || !hash_equals($expected, $provided)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'unauthorized']);
    exit;
}

require_once __DIR__ . '/../cron/ai_triggers_tick.php';

// The wrapped script exits with its own summary. Buffer output so we can
// return it as JSON instead of raw text.
ob_start();
require __DIR__ . '/../cron/ai_triggers_tick.php';
$output = ob_get_clean();

echo json_encode([
    'ok' => true,
    'cron' => 'ai_triggers',
    'output' => trim($output),
], JSON_UNESCAPED_UNICODE);
exit;
