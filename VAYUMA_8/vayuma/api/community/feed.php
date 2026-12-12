<?php
/**
 * VAYUMA — community feed pagination (AJAX).
 *
 * GET ?sort=hot|new &topic=all|r/... &offset=N  ->  JSON
 *   { ok, html, hasMore } — one page of 15 rendered feed cards, used by the
 *   endless scroll (next 15 posts fetched near the bottom of the page).
 */
session_start();
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/svg_glyphs.php';
require_once __DIR__ . '/../../lib/community_reddit.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
    exit;
}

$sort = vayuma_cr_sort_key((string)($_GET['sort'] ?? ''));
$topic = vayuma_cr_topic_key((string)($_GET['topic'] ?? ''));
$offset = max(0, (int)($_GET['offset'] ?? 0));
$limit = VAYUMA_CR_PAGE_LIMIT;

$rows = vayuma_cr_fetch_posts($conn, $sort, $topic, $offset, $limit);
echo json_encode([
    'ok' => true,
    'html' => vayuma_cr_render_feed($rows, 'en'),
    'hasMore' => count($rows) === $limit,
], JSON_UNESCAPED_UNICODE);
