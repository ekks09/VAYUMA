<?php
/**
 * VAYUMA — smart store search suggestions (AJAX).
 *
 * GET ?q=text -> JSON { ok, categories, products } — matching store
 * categories (crops, fertilizers, seeds, ...) first, then product titles.
 * The search box shows these as the reader types before submitting the
 * normal GET search (no-JS search keeps working without this endpoint).
 */
session_start();
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../lib/market_store.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
    exit;
}

$q = trim((string)($_GET['q'] ?? ''));
echo json_encode(['ok' => true] + vayuma_ms_suggest($conn, $q), JSON_UNESCAPED_UNICODE);
