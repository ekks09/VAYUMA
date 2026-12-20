<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/includes/auth_session_guard.php';
session_start();
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
function trigger_json(int $status, array $data): never { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_SLASHES); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { header('Allow: POST'); trigger_json(405,['ok'=>false,'error'=>'method_not_allowed']); }
if (empty($_SESSION['user_id']) || (($_SESSION['logged_in'] ?? false) !== true)) trigger_json(403,['ok'=>false,'error'=>'admin_required']);
require_once dirname(__DIR__, 3) . '/config/admin.php';
if (!function_exists('vayuma_admin_panel_access') || !vayuma_admin_panel_access()) trigger_json(403,['ok'=>false,'error'=>'admin_required']);
require_once dirname(__DIR__, 3) . '/includes/csrf.php';
if (!function_exists('vayuma_csrf_valid') || !vayuma_csrf_valid()) trigger_json(403,['ok'=>false,'error'=>'csrf_invalid']);
$token=trim((string)(getenv('VAYUMA_COMMUNITY_INGEST_TOKEN') ?: ''));
if ($token==='') trigger_json(500,['ok'=>false,'error'=>'ingest_token_not_configured']);
$body=json_decode((string)file_get_contents('php://input'),true); if (!is_array($body)) $body=$_POST;
$dry=filter_var($body['dry_run'] ?? false,FILTER_VALIDATE_BOOLEAN);
$host=(string)($_SERVER['HTTP_HOST'] ?? '');
if (!preg_match('/^(?:[A-Za-z0-9.-]+|\[[0-9A-Fa-f:]+\])(?::[0-9]{1,5})?$/D',$host)) trigger_json(400,['ok'=>false,'error'=>'invalid_host']);
$url=((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off')?'https':'http').'://'.$host.'/cron/community_ingest.php';
if (!function_exists('curl_init')) trigger_json(502,['ok'=>false,'error'=>'forwarding_unavailable']);
$ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>900,CURLOPT_HTTPHEADER=>array_filter(['X-Ingest-Token: '.$token,$dry?'X-Staging-Dry-Run: true':null,'Content-Length: 0'])]);
$response=curl_exec($ch); $curlError=curl_errno($ch); $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
if ($response===false || $curlError) trigger_json(502,['ok'=>false,'error'=>'ingest_forward_failed','forward_http_status'=>$http ?: null]);
$data=json_decode((string)$response,true); if (!is_array($data)) trigger_json(502,['ok'=>false,'error'=>'invalid_ingest_response','forward_http_status'=>$http]);
$data['forward_http_status']=$http; trigger_json($http>=400?$http:200,$data);
