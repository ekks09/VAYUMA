<?php
declare(strict_types=1);

/**
 * GET api/version.php — the deployed build identity, for browsers and CI.
 *
 * Public and credential-free by design: it reports only which build this host is
 * serving. It is the string that assets/js/vayuma-version-watch.js compares
 * against <meta name="app-version">, and the string the service worker uses to
 * name its cache bucket (vayuma-static-<token>).
 *
 * Headers: never cached, on purpose. A cached version endpoint could not detect
 * a stale bundle, which is the entire point of the endpoint.
 */
require_once __DIR__ . '/../includes/app_version.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

$payload = vayuma_version_payload();
http_response_code(200);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0, must-revalidate');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Vayuma-Version: ' . $payload['version']);
echo json_encode(['ok' => true, 'data' => $payload], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
