<?php
declare(strict_types=1);
/**
 * Editorial review of external research records (community_research_sources).
 *
 *   GET  ?status=needs_review|approved|rejected|all&limit=N  reviewer queue (read-only)
 *   POST JSON or form body: one decision per record (see lib/community/research_review.php)
 *
 * Both methods require a logged-in administrator (vayuma_admin_panel_access) and POST requires
 * a valid CSRF token. Every applied POST writes a before/after row to
 * community_research_policy_audit in the same transaction. Nothing here publishes an item
 * without an explicit editorial decision.
 */
require_once dirname(__DIR__, 3) . '/includes/auth_session_guard.php';
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function review_json(int $status, array $body): never { http_response_code($status); echo json_encode($body, JSON_UNESCAPED_SLASHES); exit; }
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'POST') { header('Allow: GET, POST'); review_json(405, ['ok' => false, 'error' => 'method_not_allowed']); }
if (empty($_SESSION['user_id']) || (($_SESSION['logged_in'] ?? false) !== true)) review_json(403, ['ok' => false, 'error' => 'admin_required']);
// Same defect as trigger_ingest.php (2026-12-22): the admin gate function lives in
// includes/account_admin.php, so without that require the endpoint denied everyone.
require_once dirname(__DIR__, 3) . '/config/admin.php';
require_once dirname(__DIR__, 3) . '/includes/account_admin.php';
if (!function_exists('vayuma_admin_panel_access')) {
    review_json(500, ['ok' => false, 'error' => 'admin_gate_unavailable']);
}
if (!vayuma_admin_panel_access()) review_json(403, ['ok' => false, 'error' => 'admin_required']);
require_once dirname(__DIR__, 3) . '/config/db.php';
require_once dirname(__DIR__, 3) . '/lib/community/research_staging.php';
require_once dirname(__DIR__, 3) . '/lib/community/research_review.php';

if ($method === 'GET') {
    $status = strtolower(trim((string)($_GET['status'] ?? 'needs_review')));
    $limit = (int)($_GET['limit'] ?? 50);
    if (!in_array($status, ['needs_review', 'approved', 'rejected', 'all'], true)) review_json(400, ['ok' => false, 'error' => 'invalid_status']);
    try {
        $rows = vayuma_research_review_list($conn, $status, $limit);
    } catch (Throwable $e) {
        review_json(500, ['ok' => false, 'error' => 'review_service_failed']);
    }
    review_json(200, ['ok' => true, 'status' => $status, 'count' => count($rows), 'items' => $rows]);
}

require_once dirname(__DIR__, 3) . '/includes/csrf.php';
if (!function_exists('vayuma_csrf_valid') || !vayuma_csrf_valid()) review_json(403, ['ok' => false, 'error' => 'csrf_invalid']);
$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) $input = $_POST;
$decisionInput = [
    'external_id' => (string)($input['external_id'] ?? ''),
    'editorial_status' => (string)($input['editorial_status'] ?? ''),
    'source_terms_status' => (string)($input['source_terms_status'] ?? ''),
    'image_rights_status' => (string)($input['image_rights_status'] ?? ''),
    'public_feed_eligible' => $input['public_feed_eligible'] ?? false,
    'review_note' => (string)($input['review_note'] ?? ''),
];
if (array_key_exists('geo_verification', $input)) {
    $decisionInput['geo_verification'] = (string)$input['geo_verification'];
    $decisionInput['geo_country_code'] = (string)($input['geo_country_code'] ?? '');
    $decisionInput['geo_county'] = (string)($input['geo_county'] ?? '');
    $decisionInput['geo_basis'] = (string)($input['geo_basis'] ?? '');
}
$decision = vayuma_research_review_normalize($decisionInput);
if (is_string($decision)) {
    // Fixed validation codes from research_review.php; never echoes submitted values.
    review_json(400, ['ok' => false, 'error' => $decision]);
}
$reviewerId = (int)$_SESSION['user_id'];
try {
    $result = vayuma_research_review_apply($conn, $decision, $reviewerId, gmdate('Y-m-d H:i:s'));
} catch (Throwable $e) {
    review_json(500, ['ok' => false, 'error' => 'review_service_failed']);
}
if (!$result['ok']) {
    $error = (string)$result['error'];
    if ($error === 'source_not_found') review_json(404, ['ok' => false, 'error' => $error]);
    if ($error === 'conflicting_update') review_json(409, ['ok' => false, 'error' => $error]);
    if ($error === 'image_grant_missing' || $error === 'reviewer_required') review_json(409, ['ok' => false, 'error' => $error]);
    review_json(500, ['ok' => false, 'error' => 'review_service_failed']);
}
review_json(200, [
    'ok' => true,
    'external_id' => $decision['external_id'],
    'before' => $result['before'],
    'after' => $result['after'],
    'policy_version' => VAYUMA_RESEARCH_REVIEW_POLICY_VERSION,
    'reviewed_by' => $reviewerId,
]);
