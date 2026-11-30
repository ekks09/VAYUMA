<?php
session_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(int $status, array $data): void
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['logged_in'] ?? false) !== true
) {
    respond(401, [
        'success' => false,
        'error' => 'Please log in to use VAYUMA TRIX AI.'
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');

    respond(405, [
        'success' => false,
        'error' => 'Only POST requests are allowed.'
    ]);
}

$token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if ($token === '' || empty($_SESSION['vayuma_csrf_token']) || !hash_equals($_SESSION['vayuma_csrf_token'], $token)) respond(403, ['success'=>false,'error'=>'Your session expired. Refresh and try again.']);
$raw = file_get_contents('php://input');
if (strlen($raw) > 128000) respond(413, ['success'=>false,'error'=>'Request is too large.']);
$data = json_decode($raw, true);
if (!is_array($data)) respond(400, ['success'=>false,'error'=>'Invalid request format.']);
// Session-only history and feedback: no conversation text is written to logs.
$action = $data['action'] ?? 'chat';
if (!is_string($action)) respond(400, ['success'=>false,'error'=>'Invalid request.']);
if ($action === 'history_list') {
    respond(200, ['success'=>true,'conversations'=>array_values($_SESSION['ai_saved_conversations'] ?? [])]);
}
if ($action === 'history_delete') {
    $id=$data['id'] ?? null;
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id)) respond(400,['success'=>false,'error'=>'Invalid conversation.']);
    unset($_SESSION['ai_saved_conversations'][$id]);
    respond(200,['success'=>true]);
}
if ($action === 'history_save') {
    $id=$data['id'] ?? null; $turns=$data['turns'] ?? null;
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id) || !is_array($turns) || !array_is_list($turns) || count($turns)>20) respond(400,['success'=>false,'error'=>'Unable to save this conversation.']);
    foreach ($turns as $turn) {
        if (!is_array($turn) || !in_array($turn['role'] ?? null,['user','assistant'],true) || !is_string($turn['content'] ?? null) || mb_strlen($turn['content'])>8000) respond(400,['success'=>false,'error'=>'Unable to save this conversation.']);
    }
    $saved = $_SESSION['ai_saved_conversations'] ?? []; if (!is_array($saved)) $saved=[];
    $saved[$id]=['id'=>$id,'turns'=>$turns];
    $_SESSION['ai_saved_conversations']=array_slice($saved,-8,null,true);
    respond(200,['success'=>true]);
}
if ($action === 'feedback') {
    $id=$data['message_id'] ?? null; $rating=$data['rating'] ?? null;
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id) || !in_array($rating,['up','down','clear'],true) || !isset($_SESSION['ai_feedback_ids'][$id])) respond(400,['success'=>false,'error'=>'Feedback could not be saved.']);
    $_SESSION['ai_feedback_ids'][$id]=$rating;
    error_log('VAYUMA AI feedback: ' . $rating . ' response=' . $id);
    /* Phase 7: persist the rating for the administrator quality dashboard.
       Still gated by the session registry above (no forged ids). A missing
       migration degrades to the session-only behaviour, never an error. */
    try {
        $fbStmt=$conn->prepare('INSERT INTO ai_answer_feedback (user_id, message_id, helpful) VALUES (?,?,?) ON DUPLICATE KEY UPDATE helpful=VALUES(helpful)');
        if ($fbStmt) {
            $fbUser=(int)$_SESSION['user_id'];
            $fbHelpful=$rating==='down'?0:1;
            $fbStmt->bind_param('isi',$fbUser,$id,$fbHelpful);
            $fbStmt->execute(); $fbStmt->close();
        }
    } catch (Throwable $fbError) { error_log('VAYUMA AI feedback storage unavailable.'); }
    respond(200,['success'=>true]);
}
if ($action !== 'chat') respond(400,['success'=>false,'error'=>'Invalid request.']);
$now = time();
$_SESSION['ai_requests'] = array_values(array_filter($_SESSION['ai_requests'] ?? [], static fn($t) => is_int($t) && $t > $now - 3600));
if (count($_SESSION['ai_requests']) >= 1000) respond(429, ['success'=>false,'error'=>'Session limit reached (1000 requests per hour). Please try again later.']);
$_SESSION['ai_requests'][] = $now;
// Newer clients may group the same opt-in fields under farm_context. Never
// accept arbitrary profile data or automatically attach private records.
if (array_key_exists('farm_context', $data)) {
    $farmContext = $data['farm_context'];
    if (is_string($farmContext)) $farmContext = json_decode($farmContext, true);
    if (!is_array($farmContext)) respond(400,['success'=>false,'error'=>'Invalid context format.']);
    foreach (['crop','stage','location','share_soil','share_weather'] as $field) {
        if (!array_key_exists($field, $data) && array_key_exists($field, $farmContext)) $data[$field]=$farmContext[$field];
    }
}
// Older clients may still explicitly decline external processing. Never send
// their message to a provider; the new disclosed chat omits this legacy field.
if (array_key_exists('external_consent', $data) && $data['external_consent'] !== true) {
    respond(400, ['success'=>false,'error'=>'Your message was not sent. Refresh to use the current AI chat.']);
}

if (!is_string($data['question'] ?? $data['message'] ?? null) || !is_string($data['language'] ?? $data['lang'] ?? 'en')) respond(400, ['success'=>false,'error'=>'Invalid request format.']);
$question = trim($data['question'] ?? $data['message']);
$language = (string)($data['language'] ?? $data['lang'] ?? 'en');
$mode = $data['mode'] ?? 'general';
if (!is_string($mode) || !in_array($mode, ['general','agri-pro'], true)) respond(400,['success'=>false,'error'=>'Invalid chat mode.']);

if (!in_array($language, ['en', 'sw'], true)) {
    $language = 'en';
}

if ($question === '' || mb_strlen($question) > 8000) {
    respond(400, [
        'success' => false,
        'error' => 'Enter a question of up to 8000 characters.'
    ]);
}

// Only a short, client-held conversation is forwarded; no system/tool roles.
$history = $data['history'] ?? [];
if (!is_array($history) || !array_is_list($history) || count($history) > 6) respond(400, ['success'=>false,'error'=>'Conversation is too long. Clear chat and try again.']);
foreach ($history as $turn) {
    if (!is_array($turn) || !in_array($turn['role'] ?? null, ['user','assistant'], true) || !is_string($turn['content'] ?? null) || trim($turn['content']) === '' || mb_strlen($turn['content']) > 2000) {
        respond(400, ['success'=>false,'error'=>'Invalid conversation. Clear chat and try again.']);
    }
}

$context = []; $contextUsed = [];
foreach (['crop'=>'Crop','stage'=>'Growth stage','location'=>'Location'] as $key=>$label) {
    if (!is_string($data[$key] ?? '')) respond(400,['success'=>false,'error'=>'Invalid context format.']);
    $value = trim($data[$key] ?? '');
    if (mb_strlen($value)>100) respond(400,['success'=>false,'error'=>'Context fields must be at most 100 characters.']);
    if ($value !== '') { $context[$label] = $value; $contextUsed[] = $label . ': ' . $value . ' (user supplied)'; }
}
if (($data['share_weather'] ?? false) === true) {
    $weather=$_SESSION['climate_ai_context'] ?? null;
    if (is_array($weather) && ($weather['saved_at'] ?? 0) >= time()-43200 && is_array($weather['data'] ?? null)) {
        $context['Weather forecast'] = $weather['data'];
        $contextUsed[] = 'Open-Meteo model forecast (estimate, not field measurement): ' . json_encode($weather['data'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } else $contextUsed[] = 'No recent saved weather forecast available';
}
if (($data['share_soil'] ?? false) === true) {
    try {
        $vayumaDbReadinessProbe = true;
        require_once __DIR__ . '/config/db.php';
        if (!isset($conn) || !$conn) throw new RuntimeException();
        $id=(int)$_SESSION['user_id']; $stmt=$conn->prepare('SELECT sample_date,location,depth_cm,laboratory,method,results_json FROM soil_test_records WHERE user_id=? ORDER BY sample_date DESC,id DESC LIMIT 1');
        $stmt->bind_param('i',$id); $stmt->execute(); $soil=$stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($soil) { $soil['results']=json_decode($soil['results_json'],true); unset($soil['results_json']); $context['User-entered laboratory report (not independently verified)']=$soil; $contextUsed[]='User-entered laboratory report (not independently verified): '.json_encode($soil, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); }
        else $contextUsed[]='No saved soil report available';
    } catch (Throwable $ignored) { $contextUsed[]='Soil history unavailable'; }
}
$config = require __DIR__ . '/config/ai.php';
$apiKey = trim((string)($config['api_key'] ?? ''));
$model = trim((string)($config['model'] ?? ''));
if (getenv('VAYUMA_AI_EXTERNAL_ENABLED') !== '1' || $apiKey === '' || $model === '') respond(503,['success'=>false,'error'=>'VAYUMA TRIX AI is not available right now. Please try again later.']);
if (!preg_match('/^[a-zA-Z0-9_.\/-]{1,150}$/D', $model) || preg_match('/[\r\n]/', $apiKey)) respond(503,['success'=>false,'error'=>'VAYUMA TRIX AI is not available right now. Please try again later.']);
require_once __DIR__.'/includes/nvidia_advisor.php';
try { $vayumaDbReadinessProbe = true; require_once __DIR__.'/config/db.php'; if (!isset($conn) || !$conn) throw new RuntimeException(); } catch (Throwable $ignored) { respond(503,['success'=>false,'error'=>'VAYUMA TRIX AI is temporarily unavailable. Please try again later.']); }
if (!vayuma_reserve_ai_request($conn, (int)$_SESSION['user_id'])) respond(503,['success'=>false,'error'=>'AI daily limit reached or usage control is unavailable. Please try again later.']);
// Use only the signed-in session role; never trust a role supplied by the client.
$sessionRole = is_string($_SESSION['role'] ?? null) ? $_SESSION['role'] : '';
require_once __DIR__ . '/includes/ai_navigation.php';
$navigationLinks = vayuma_ai_navigation_links($question, $sessionRole, $language);
/* Phase 7 Milestone 7.2: role-aware server context for general questions.
   Farmers who shared farm details stay on the established farm-question path
   (unchanged); every other question gets the member's own permission-aware,
   contact-free account summary so answers are grounded without any
   cross-tenant data. All database reads happen before the session closes. */
$farmDetailsShared = ($context['Crop'] ?? '') !== '' || ($context['Growth stage'] ?? '') !== ''
    || ($context['Location'] ?? '') !== ''
    || isset($context['User-entered laboratory report (not independently verified)'])
    || isset($context['Weather forecast']);
$vayumaRoleContext = '';
if (!($sessionRole === 'farmer' && $farmDetailsShared)) {
    require_once __DIR__ . '/lib/ai/context.php';
    $roleContextPack = vayuma_ai_context_for($conn, (int)$_SESSION['user_id'], $sessionRole);
    if ($roleContextPack['ok'] && is_string($roleContextPack['text']) && $roleContextPack['text'] !== '') {
        $vayumaRoleContext = $roleContextPack['text'];
        $contextUsed[] = 'Your VAYUMA account summary (role-aware; contact details excluded): included';
    } else {
        $contextUsed[] = 'Your VAYUMA account summary: unavailable';
    }
}
/* Milestone 7.6+: optional crop-photo attachment. Verified here (session
   open): 32-hex id, owned by this member, unused (single-use). The actual
   image read and vision call happen after the session closes. */
$vayumaVisionStatus = 'none';
$vayumaVisionFile = null;
$vayumaVisionMime = null;
$vayumaAttachmentRaw = trim((string)($data['attachment_id'] ?? ''));
if ($vayumaAttachmentRaw !== '') {
    if (!preg_match('/^[a-f0-9]{32}$/', $vayumaAttachmentRaw)) respond(400, ['success' => false, 'error' => 'Invalid attachment reference.']);
    try {
        $attStmt = $conn->prepare('SELECT stored_name, mime_type FROM ai_chat_uploads WHERE attachment_id = ? AND user_id = ? AND used_at IS NULL LIMIT 1');
        $attRow = null;
        if ($attStmt) {
            $attStmt->bind_param('si', $vayumaAttachmentRaw, $chatUserIdParam = (int)$_SESSION['user_id']);
            $attStmt->execute();
            $attRow = $attStmt->get_result()->fetch_assoc();
            $attStmt->close();
        }
        if (!$attRow) respond(400, ['success' => false, 'error' => 'That attachment is no longer valid. Attach the photo again.']);
        if (!in_array($attRow['mime_type'], ['image/jpeg', 'image/png', 'image/webp'], true)) respond(400, ['success' => false, 'error' => 'Unsupported image type.']);
        $markStmt = $conn->prepare('UPDATE ai_chat_uploads SET used_at = NOW() WHERE attachment_id = ? AND user_id = ? AND used_at IS NULL');
        if ($markStmt) {
            $markStmt->bind_param('si', $vayumaAttachmentRaw, $chatUserIdParam);
            $markStmt->execute();
            $markStmt->close();
        }
        $vayumaVisionFile = (string)$attRow['stored_name'];
        $vayumaVisionMime = (string)$attRow['mime_type'];
    } catch (Throwable $attError) {
        error_log('AI attachment check unavailable: ' . $attError->getMessage());
        respond(503, ['success' => false, 'error' => 'Attachments are not available yet — the AI uploads migration has not been applied on this server.']);
    }
    $vayumaVisionStatus = 'pending';
}

// Reserve a random response identifier for authenticated feedback; it carries no user data.
$messageId = bin2hex(random_bytes(16));
$ids = $_SESSION['ai_feedback_ids'] ?? []; if (!is_array($ids)) $ids=[];
$ids[$messageId]=''; $_SESSION['ai_feedback_ids']=array_slice($ids,-100,null,true);
// Close the session before network I/O; all context has already been selected and copied.
$chatUserId = (int)$_SESSION['user_id'];
session_write_close();
/* Phase 7 Milestone 7.2: the model call goes through the provider abstraction
   (metadata-only logging, circuit breaker, one retry). Prompt assembly stays
   exactly as before; the session is closed so nothing session-dependent runs
   during network I/O. */
require_once __DIR__ . '/lib/ai/provider.php';
$providerEvidence = vayuma_nvidia_minimized_evidence($context, $language);
/* Vision path: analyse the attached crop photo first (its own explicit
   vision model, configured via NVIDIA_VISION_MODEL) and pass the factual
   observation to the chat model as ESTIMATE-labelled evidence. The chat
   model never sees raw pixels unless the vision task is configured. */
if ($vayumaVisionStatus === 'pending') {
    $imagePath = __DIR__ . '/uploads/ai/' . $vayumaVisionFile;
    $visionCfgModel = trim((string)(vayuma_ai_task_config('vision_interpret')['model'] ?? ''));
    if ($visionCfgModel === '') {
        $vayumaVisionStatus = 'unavailable_config';
    } elseif (!is_file($imagePath)) {
        $vayumaVisionStatus = 'file_missing';
    } else {
        $extraReserve = vayuma_reserve_ai_request($conn, $chatUserId);
        if (!$extraReserve) {
            $vayumaVisionStatus = 'unavailable_quota';
        } else {
            $imageData = @file_get_contents($imagePath);
            if ($imageData === false || strlen($imageData) > 5 * 1024 * 1024) {
                $vayumaVisionStatus = 'file_missing';
            } else {
                $dataUrl = 'data:' . $vayumaVisionMime . ';base64,' . base64_encode($imageData);
                $visionPrompt = $language === 'sw'
                    ? 'Eleza kwa ukweli unachoona katika picha hii ya mazao kwa mshauri wa kilimo: mmea/unaoonekana, dalili zinazoonekana (madoa, kunakau, mabadiliko ya rangi, wadudu), hali ya ukuaji. USITOEE utambuzi wa uhakika. Eleza kwa urefu wa aya 1-2.'
                    : 'Describe factually what is visible in this crop photo for an agricultural advisor: the plant/crop visible, visible symptoms (spots, wilting, discolouration, pests), apparent growth stage, and image-quality limits. Do NOT give a definitive diagnosis. Answer in 1-2 short paragraphs.';
                $visionResult = vayuma_ai_complete($conn, 'vision_interpret', [
                    'messages' => [['role' => 'user', 'content' => [
                        ['type' => 'text', 'text' => $visionPrompt],
                        ['type' => 'image_url', 'image_url' => ['url' => $dataUrl]],
                    ]]],
                    'temperature' => 0.2,
                    'max_tokens' => 600,
                    'user_id' => $chatUserId,
                ]);
                if ($visionResult['ok'] && is_string($visionResult['text']) && trim($visionResult['text']) !== '') {
                    $vayumaVisionStatus = 'analyzed';
                    $providerEvidence = rtrim($providerEvidence) . "\nAttached crop photo — vision model observation (an estimate, not a diagnosis): " . mb_substr(trim($visionResult['text']), 0, 1500);
                    $contextUsed[] = 'Attached crop photo: analysed by vision model (estimate, not a diagnosis)';
                } else {
                    error_log('AI vision unavailable. Status: ' . $visionResult['status']);
                    $vayumaVisionStatus = 'unavailable_provider';
                }
            }
        }
    }
}
if ($vayumaRoleContext !== '') {
    $providerEvidence = rtrim($providerEvidence) . "\n" . $vayumaRoleContext;
}
$payload = vayuma_nvidia_payload($model, $question, $language, $providerEvidence, $history, $sessionRole, $mode);
$chatResult = vayuma_ai_complete($conn, 'chat', [
    'messages' => is_array($payload['messages'] ?? null) ? $payload['messages'] : [],
    'temperature' => isset($payload['temperature']) ? (float)$payload['temperature'] : null,
    'max_tokens' => isset($payload['max_tokens']) ? (int)$payload['max_tokens'] : null,
    'user_id' => $chatUserId,
]);
if (!$chatResult['ok'] || !is_string($chatResult['text']) || $chatResult['text'] === '') {
    error_log('VAYUMA AI chat unavailable. Status: ' . $chatResult['status']);
    respond(503,['success'=>false,'error'=>'VAYUMA TRIX AI is temporarily unavailable. Please try again later.']);
}
$answer = $chatResult['text'];
respond(200,['success'=>true,'answer'=>$answer,'language'=>$language,'mode'=>'ai_support','context_used'=>$contextUsed,'navigation_links'=>$navigationLinks,'status'=>'ok','reply'=>$answer,'message_id'=>$messageId,'vision_status'=>$vayumaVisionStatus]);
