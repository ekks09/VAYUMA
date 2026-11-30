<?php
/**
 * VAYUMA — AI chat attachment upload.
 *
 * One file per request (the chat client uploads several in parallel).
 * Accepts photos (JPEG, PNG, WebP) for the multimodal chat model and
 * documents (PDF, Word .docx, TXT, CSV, Markdown) whose text is extracted
 * here. CSRF + session gated; types detected from content; random storage
 * names; rows are user-scoped. Photos are re-encoded to strip EXIF/GPS.
 * Documents with no readable text are rejected with an honest message
 * instead of being sent to the model as noise.
 */
session_start();
header('Cache-Control: no-store');
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/lib/ai/attachments.php';

function upload_respond(int $status, array $data): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$sw = in_array((string)($_POST['language'] ?? ''), ['sw', 'sheng'], true);
$msg = static fn(string $en, string $swText): string => $sw ? $swText : $en;

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    upload_respond(401, ['success' => false, 'error' => $msg('Please sign in first.', 'Tafadhali ingia kwanza.')]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    upload_respond(405, ['success' => false, 'error' => 'Only POST is allowed.']);
}
$token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
if ($token === '' || empty($_SESSION['vayuma_csrf_token']) || !hash_equals($_SESSION['vayuma_csrf_token'], $token)) {
    upload_respond(403, ['success' => false, 'error' => $msg('Your session expired. Refresh and try again.', 'Kipindi chako kimeisha. Onyesha upya ukurasa ujaribu tena.')]);
}

// Session upload budget: 60 files per hour is generous for real use and
// stops a stuck client from filling the disk.
$now = time();
$_SESSION['ai_uploads'] = array_values(array_filter($_SESSION['ai_uploads'] ?? [], static fn($t) => is_int($t) && $t > $now - 3600));
if (count($_SESSION['ai_uploads']) >= 60) {
    upload_respond(429, ['success' => false, 'error' => $msg('Upload limit reached for this hour. Please try again later.', 'Umefikia kikomo cha kupakia kwa saa hii. Jaribu tena baadaye.')]);
}

$file = $_FILES['file'] ?? ($_FILES['image'] ?? null); // 'image' kept for older clients
$uploadError = is_array($file) ? (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
    upload_respond(413, ['success' => false, 'error' => $msg('That file is too large. The limit is 8 MB.', 'Faili ni kubwa mno. Kikomo ni MB 8.')]);
}
if ($uploadError !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
    upload_respond(400, ['success' => false, 'error' => $msg('Choose a file to attach.', 'Chagua faili ya kuambatisha.')]);
}
$size = (int)$file['size'];
if ($size < 1 || $size > VAYUMA_AI_MAX_UPLOAD_BYTES) {
    upload_respond(413, ['success' => false, 'error' => $msg('That file is too large. The limit is 8 MB.', 'Faili ni kubwa mno. Kikomo ni MB 8.')]);
}

$clientName = vayuma_ai_clean_filename((string)($file['name'] ?? 'attachment'));
$mime = vayuma_ai_detect_upload_type($file['tmp_name'], $clientName);
if ($mime === null) {
    upload_respond(415, ['success' => false, 'error' => $msg(
        'Unsupported file. Attach a photo (JPEG, PNG, WebP) or a document (PDF, Word, TXT, CSV).',
        'Aina hii ya faili haitumiki. Ambatisha picha (JPEG, PNG, WebP) au hati (PDF, Word, TXT, CSV).'
    )]);
}
[$kind, $extension] = vayuma_ai_attachment_types()[$mime];
if ($kind === 'image' && $size > VAYUMA_AI_MAX_IMAGE_BYTES) {
    upload_respond(413, ['success' => false, 'error' => $msg('That photo is too large. The limit is 4 MB.', 'Picha ni kubwa mno. Kikomo ni MB 4.')]);
}

$userId = (int)$_SESSION['user_id'];
$attachmentId = bin2hex(random_bytes(16));
$directory = __DIR__ . '/uploads/ai';
if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
    error_log('AI upload directory unavailable: ' . $directory);
    upload_respond(503, ['success' => false, 'error' => $msg('Uploads are temporarily unavailable. Please try again.', 'Kupakia hakupatikani kwa sasa. Tafadhali jaribu tena.')]);
}

$width = null; $height = null; $textChars = null;
if ($kind === 'image') {
    $encoded = vayuma_ai_reencode_image($file['tmp_name'], $mime);
    if ($encoded === null) {
        upload_respond(415, ['success' => false, 'error' => $msg('That photo could not be read. Try another photo.', 'Picha hiyo haisomeki. Jaribu picha nyingine.')]);
    }
    [$bytes, $mime, $width, $height] = $encoded;
    $extension = vayuma_ai_attachment_types()[$mime][1];
    $storedName = 'ai_' . $attachmentId . '.' . $extension;
    $target = $directory . '/' . $storedName;
    if (file_put_contents($target, $bytes) === false) {
        error_log('AI upload write failed for user ' . $userId);
        upload_respond(503, ['success' => false, 'error' => $msg('The file could not be saved. Please try again.', 'Faili haikuhifadhiwa. Tafadhali jaribu tena.')]);
    }
    $size = strlen($bytes);
} else {
    $storedName = 'ai_' . $attachmentId . '.' . $extension;
    $target = $directory . '/' . $storedName;
    if (!move_uploaded_file($file['tmp_name'], $target)) {
        error_log('AI upload move failed for user ' . $userId);
        upload_respond(503, ['success' => false, 'error' => $msg('The file could not be saved. Please try again.', 'Faili haikuhifadhiwa. Tafadhali jaribu tena.')]);
    }
    $text = vayuma_ai_extract_text($target, $mime);
    if ($text === null) {
        @unlink($target);
        upload_respond(422, ['success' => false, 'error' => $msg(
            'No readable text was found in that document (it may be a scan). Attach photos of the pages instead.',
            'Hakuna maandishi yanayosomeka kwenye hati hiyo (huenda ni picha iliyochanganuliwa). Ambatisha picha za kurasa badala yake.'
        )]);
    }
    $text = mb_substr($text, 0, VAYUMA_AI_DOC_CHAR_LIMIT * 2);
    file_put_contents($target . '.txt', $text);
    @chmod($target . '.txt', 0640);
    $textChars = mb_strlen($text);
}
@chmod($target, 0640);

try {
    $stmt = $conn->prepare('INSERT INTO ai_chat_uploads (attachment_id, user_id, stored_name, mime_type, size_bytes, width_px, height_px) VALUES (?,?,?,?,?,?,?)');
    if (!$stmt) throw new RuntimeException('prepare failed');
    $stmt->bind_param('sissiii', $attachmentId, $userId, $storedName, $mime, $size, $width, $height);
    $stmt->execute();
    $stmt->close();
} catch (Throwable $e) {
    error_log('AI upload storage unavailable: ' . $e->getMessage());
    @unlink($target); @unlink($target . '.txt'); // never keep an untracked file
    upload_respond(503, ['success' => false, 'error' => $msg('Attachments are not available on this server yet.', 'Viambatisho havipatikani kwenye seva hii bado.')]);
}
$_SESSION['ai_uploads'][] = $now;
upload_respond(200, [
    'success' => true,
    'attachment_id' => $attachmentId,
    'kind' => $kind,
    'mime' => $mime,
    'name' => $clientName,
    'size' => $size,
    'width' => $width,
    'height' => $height,
    'text_chars' => $textChars,
]);
