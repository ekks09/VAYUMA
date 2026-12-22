<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/includes/auth_session_guard.php';
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function review_json(int $status, array $body): never { http_response_code($status); echo json_encode($body, JSON_UNESCAPED_SLASHES); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { header('Allow: POST'); review_json(405, ['ok'=>false,'error'=>'method_not_allowed']); }
if (empty($_SESSION['user_id']) || (($_SESSION['logged_in'] ?? false) !== true)) review_json(403, ['ok'=>false,'error'=>'admin_required']);
// Same defect as trigger_ingest.php (2026-12-22): the admin gate function lives in
// includes/account_admin.php, so without that require the endpoint denied everyone.
require_once dirname(__DIR__, 3) . '/config/admin.php';
require_once dirname(__DIR__, 3) . '/includes/account_admin.php';
if (!function_exists('vayuma_admin_panel_access')) {
    review_json(500, ['ok' => false, 'error' => 'admin_gate_unavailable']);
}
if (!vayuma_admin_panel_access()) review_json(403, ['ok'=>false,'error'=>'admin_required']);
require_once dirname(__DIR__, 3) . '/includes/csrf.php';
if (!function_exists('vayuma_csrf_valid') || !vayuma_csrf_valid()) review_json(403, ['ok'=>false,'error'=>'csrf_invalid']);
$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) $input = $_POST;
$id = (string)($input['external_id'] ?? ''); $editorial = (string)($input['editorial_status'] ?? '');
$terms = (string)($input['source_terms_status'] ?? ''); $rights = (string)($input['image_rights_status'] ?? '');
$eligible = filter_var($input['public_feed_eligible'] ?? false, FILTER_VALIDATE_BOOLEAN);
$note = (string)($input['review_note'] ?? '');
if (!preg_match('/^[a-f0-9]{64}$/D', $id) || !in_array($editorial,['approved','rejected'],true) || !in_array($terms,['reviewed_allowed','not_allowed'],true) || !in_array($rights,['verified_reusable','not_provided','not_reusable'],true)) review_json(400,['ok'=>false,'error'=>'invalid_review_fields']);
$can = $editorial === 'approved' && $terms === 'reviewed_allowed' && in_array($rights,['verified_reusable','not_provided'],true);
if ($eligible && !$can) review_json(400,['ok'=>false,'error'=>'eligibility_gates_not_satisfied']);
require_once dirname(__DIR__, 3) . '/config/db.php';
require_once dirname(__DIR__, 3) . '/lib/community/research_staging.php';
try {
    $check=$conn->prepare('SELECT editorial_status,source_terms_status,image_rights_status,public_feed_eligible FROM community_research_sources WHERE external_id=? LIMIT 1');
    if (!$check) throw new RuntimeException('db_prepare_failed'); $check->bind_param('s',$id); $check->execute(); $row=$check->get_result()->fetch_assoc(); $check->close();
    if (!$row) review_json(404,['ok'=>false,'error'=>'source_not_found']);
    if ((int)$row['public_feed_eligible'] === 1 && (!$eligible || !$can)) review_json(409,['ok'=>false,'error'=>'conflicting_transition']);
    $ok=vayuma_community_review_research_source($conn,$id,(int)$_SESSION['user_id'],$editorial,$terms,$rights,$eligible,$note);
    if (!$ok) throw new RuntimeException('review_update_failed');
    review_json(200,['ok'=>true,'external_id'=>$id,'editorial_status'=>$editorial,'source_terms_status'=>$terms,'image_rights_status'=>$rights,'public_feed_eligible'=>$eligible,'reviewed_by'=>(int)$_SESSION['user_id'],'reviewed_at'=>'UTC_TIMESTAMP']);
} catch (Throwable $e) { review_json(500,['ok'=>false,'error'=>'review_service_failed']); }
