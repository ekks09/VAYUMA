<?php
declare(strict_types=1);
/**
 * VAYUMA — HTTP trigger for cron/refresh_community_feed.php.
 *
 * Protected by X-CRON-SECRET header. Called by an external scheduler so
 * Render Blueprints can run the community feed ingestion worker.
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

require_once __DIR__ . '/../cron/refresh_community_feed.php';

ob_start();
require __DIR__ . '/../cron/refresh_community_feed.php';
$output = ob_get_clean();

echo json_encode([
    'ok' => true,
    'cron' => 'community_feed',
    'output' => trim($output),
], JSON_UNESCAPED_UNICODE);
exit;
