<?php
/**
 * VAYUMA — AI chat attachments (images and documents).
 *
 * The chat model is multimodal: photos are sent to it directly as image
 * parts; documents are converted to plain text here and passed as clearly
 * labelled, untrusted context. Nothing in this file talks to the network.
 *
 * Types are decided by file CONTENT (finfo), never by the browser's
 * extension or MIME claim. Photos are re-encoded with GD when available,
 * which strips EXIF metadata such as phone GPS coordinates before any
 * pixel leaves the server.
 */

const VAYUMA_AI_MAX_UPLOAD_BYTES = 8 * 1024 * 1024;   // per file
const VAYUMA_AI_MAX_ATTACHMENTS = 3;                  // per message (the chat offers up to 3 photos)
const VAYUMA_AI_MAX_IMAGE_BYTES = 4 * 1024 * 1024;    // per photo; the browser compresses to ~1280px first
const VAYUMA_AI_ATTACHMENT_TTL = 86400;               // reusable for 24h (regenerate)
const VAYUMA_AI_IMAGE_MAX_EDGE = 2048;                // px, longest edge after re-encode
const VAYUMA_AI_DOC_CHAR_LIMIT = 12000;               // extracted chars kept per document

/**
 * Instruction used when a member sends photos without typing a question.
 * The model still answers in the member's chosen language.
 */
const VAYUMA_AI_DEFAULT_PHOTO_PROMPT = 'Inspect this crop/farm image, identify any pests, diseases, or nutrient deficiencies, and provide practical treatment steps for a Kenyan farmer.';
const VAYUMA_AI_DEFAULT_FILE_PROMPT = 'Please read the attached document(s), summarise what matters and tell me what I should do.';

/** Content-detected MIME => [kind, stored extension]. */
function vayuma_ai_attachment_types(): array
{
    return [
        'image/jpeg' => ['image', 'jpg'],
        'image/png' => ['image', 'png'],
        'image/webp' => ['image', 'webp'],
        'application/pdf' => ['document', 'pdf'],
        'text/plain' => ['document', 'txt'],
        'text/csv' => ['document', 'csv'],
        'application/csv' => ['document', 'csv'],
        'text/markdown' => ['document', 'md'],
        'text/x-markdown' => ['document', 'md'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['document', 'docx'],
    ];
}

/** MIME types the chat API accepts back from the uploads table. */
function vayuma_ai_attachment_kind(string $mime): ?string
{
    $types = vayuma_ai_attachment_types();
    return isset($types[$mime]) ? $types[$mime][0] : null;
}

/**
 * Canonical MIME for a stored upload. The extension of stored_name is chosen
 * by the server from the content-detected type (never from the member), so it
 * is a safe fallback when a database without the widened mime_type column
 * (pre-migration, non-strict SQL mode) truncated the 71-character Word type.
 */
function vayuma_ai_canonical_mime(string $storedMime, string $storedName): ?string
{
    $types = vayuma_ai_attachment_types();
    if (isset($types[$storedMime])) return $storedMime;
    $extension = strtolower(pathinfo($storedName, PATHINFO_EXTENSION));
    foreach ($types as $mime => $info) {
        if ($info[1] === $extension) return $mime;
    }
    return null;
}

/**
 * Detect the real type of an uploaded file. finfo reports DOCX as a zip and
 * CSV/Markdown as text/plain on many systems, so the declared name is used
 * only to refine an already-safe content type, never to widen it.
 */
function vayuma_ai_detect_upload_type(string $tmpPath, string $clientName): ?string
{
    $detected = (new finfo(FILEINFO_MIME_TYPE))->file($tmpPath);
    if (!is_string($detected)) return null;
    $ext = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
    if (in_array($detected, ['application/zip', 'application/octet-stream'], true) && $ext === 'docx') {
        return vayuma_ai_is_docx($tmpPath) ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' : null;
    }
    if ($detected === 'text/plain' || $detected === 'text/x-Algol68' || $detected === 'application/csv') {
        if ($ext === 'csv') return 'text/csv';
        if ($ext === 'md' || $ext === 'markdown') return 'text/markdown';
        return 'text/plain';
    }
    return isset(vayuma_ai_attachment_types()[$detected]) ? $detected : null;
}

function vayuma_ai_is_docx(string $path): bool
{
    if (!class_exists('ZipArchive')) return false;
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) return false;
    $ok = $zip->locateName('word/document.xml') !== false;
    $zip->close();
    return $ok;
}

/** Display-safe file name: no paths, no control characters, max 80 chars. */
function vayuma_ai_clean_filename(string $name): string
{
    $name = basename(str_replace('\\', '/', $name));
    $name = preg_replace('/[\x00-\x1F\x7F<>:"|?*]+/u', '', $name) ?? '';
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    if ($name === '') $name = 'attachment';
    return mb_substr($name, 0, 80);
}

/**
 * Re-encode a photo with GD: strips EXIF/GPS, applies EXIF orientation,
 * and caps the longest edge. Returns [bytes, mime, width, height] or null
 * when GD cannot decode the image (caller then rejects the upload).
 */
function vayuma_ai_reencode_image(string $path, string $mime): ?array
{
    if (!function_exists('imagecreatefromstring')) {
        $size = @getimagesize($path);
        $data = @file_get_contents($path);
        return ($size && $data !== false) ? [$data, $mime, (int)$size[0], (int)$size[1]] : null;
    }
    $data = @file_get_contents($path);
    if ($data === false) return null;
    $img = @imagecreatefromstring($data);
    if (!$img) return null;

    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($path);
        $rotate = [3 => 180, 6 => -90, 8 => 90][(int)($exif['Orientation'] ?? 1)] ?? 0;
        if ($rotate !== 0) {
            $rotated = imagerotate($img, $rotate, 0);
            if ($rotated) { imagedestroy($img); $img = $rotated; }
        }
    }

    $w = imagesx($img); $h = imagesy($img);
    $scale = min(1, VAYUMA_AI_IMAGE_MAX_EDGE / max($w, $h));
    if ($scale < 1) {
        $nw = max(1, (int)round($w * $scale)); $nh = max(1, (int)round($h * $scale));
        $resized = imagecreatetruecolor($nw, $nh);
        if ($mime !== 'image/jpeg') { imagealphablending($resized, false); imagesavealpha($resized, true); }
        imagecopyresampled($resized, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($img); $img = $resized; $w = $nw; $h = $nh;
    }

    ob_start();
    if ($mime === 'image/png') { imagesavealpha($img, true); imagepng($img, null, 6); }
    elseif ($mime === 'image/webp' && function_exists('imagewebp')) { imagewebp($img, null, 82); }
    else { imagejpeg($img, null, 85); $mime = 'image/jpeg'; }
    $out = (string)ob_get_clean();
    imagedestroy($img);
    return $out !== '' ? [$out, $mime, $w, $h] : null;
}

/** Longest edge and JPEG quality of photos SENT to the model (smaller than storage). */
const VAYUMA_AI_SEND_MAX_EDGE = 1280;
const VAYUMA_AI_SEND_JPEG_QUALITY = 80;

/**
 * A stored chat photo as a compact data URL for messages[i].content:
 * GD-decoded, scaled to VAYUMA_AI_SEND_MAX_EDGE, flattened on white and
 * re-encoded as JPEG → "data:image/jpeg;base64,…". Without GD a stored JPEG is
 * sent as-is (other types keep their own MIME type). Returns null when the
 * file is missing or unreadable.
 */
function vayuma_ai_image_data_url(string $path, string $mime): ?string
{
    $bytes = is_file($path) ? @file_get_contents($path) : false;
    if ($bytes === false || $bytes === '' || strlen($bytes) > VAYUMA_AI_MAX_UPLOAD_BYTES) return null;
    if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
        $img = @imagecreatefromstring($bytes);
        if ($img) {
            $w = imagesx($img); $h = imagesy($img);
            $scale = min(1, VAYUMA_AI_SEND_MAX_EDGE / max(1, $w, $h));
            $nw = max(1, (int)round($w * $scale)); $nh = max(1, (int)round($h * $scale));
            $canvas = imagecreatetruecolor($nw, $nh);
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255)); // PNG/WebP transparency → white
            imagecopyresampled($canvas, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagedestroy($img);
            ob_start();
            $ok = imagejpeg($canvas, null, VAYUMA_AI_SEND_JPEG_QUALITY);
            $jpeg = (string)ob_get_clean();
            imagedestroy($canvas);
            if ($ok && $jpeg !== '') return 'data:image/jpeg;base64,' . base64_encode($jpeg);
        }
    }
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) return null;
    return 'data:' . $mime . ';base64,' . base64_encode($bytes);
}

/** Normalise extracted text to valid UTF-8 with tidy whitespace. */
function vayuma_ai_tidy_text(string $text): string
{
    if (!mb_check_encoding($text, 'UTF-8')) {
        $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = preg_replace('/[^\P{C}\n\t]+/u', '', $text) ?? '';
    $text = preg_replace("/[ \t]+/u", ' ', $text) ?? '';
    $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? '';
    return trim($text);
}

/** True when text looks like readable language rather than binary noise. */
function vayuma_ai_text_is_readable(string $text): bool
{
    $len = mb_strlen($text);
    if ($len < 20) return false;
    $letters = preg_match_all('/[\p{L}\p{N}]/u', $text);
    return $letters / $len >= 0.45;
}

/**
 * Extract plain text from a stored document. Returns null when nothing
 * readable can be recovered (e.g. a scanned PDF with no text layer).
 */
function vayuma_ai_extract_text(string $path, string $mime): ?string
{
    $text = null;
    if ($mime === 'application/pdf') {
        $raw = @file_get_contents($path);
        $text = $raw === false ? null : vayuma_ai_pdf_text($raw);
    } elseif ($mime === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document') {
        $text = vayuma_ai_docx_text($path);
    } elseif (in_array($mime, ['text/plain', 'text/csv', 'application/csv', 'text/markdown', 'text/x-markdown'], true)) {
        $raw = @file_get_contents($path, false, null, 0, 2 * 1024 * 1024);
        $text = $raw === false ? null : $raw;
    }
    if ($text === null) return null;
    $text = vayuma_ai_tidy_text($text);
    return vayuma_ai_text_is_readable($text) ? $text : null;
}

function vayuma_ai_docx_text(string $path): ?string
{
    if (!class_exists('ZipArchive')) return null;
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) return null;
    $xml = $zip->getFromName('word/document.xml');
    $zip->close();
    if (!is_string($xml) || $xml === '') return null;
    $xml = preg_replace('#</w:p>#', "\n", $xml) ?? $xml;
    $xml = preg_replace('#<w:tab/>#', "\t", $xml) ?? $xml;
    $xml = preg_replace('#<w:br[^>]*/>#', "\n", $xml) ?? $xml;
    return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/**
 * Minimal, dependency-free PDF text extraction: inflates FlateDecode
 * content streams, applies ToUnicode CMaps for CID fonts, and reads the
 * Tj / TJ / ' / " text operators. Scanned (image-only) PDFs yield nothing,
 * which the caller reports honestly instead of guessing.
 */
function vayuma_ai_pdf_text(string $pdf): ?string
{
    if (strncmp($pdf, '%PDF', 4) !== 0) return null;
    if (preg_match('#/Encrypt\s#', $pdf)) return null;
    if (!preg_match_all('#<<(.{0,2000}?)>>\s*stream\r?\n#s', $pdf, $heads, PREG_OFFSET_CAPTURE)) return null;

    $streams = [];
    foreach ($heads[0] as $i => $head) {
        $dict = $heads[1][$i][0];
        if (preg_match('#/Subtype\s*/Image|/Type\s*/XObject#', $dict)) continue;
        $start = $head[1] + strlen($head[0]);
        $end = strpos($pdf, 'endstream', $start);
        if ($end === false) continue;
        $data = substr($pdf, $start, $end - $start);
        if (str_contains($dict, '/FlateDecode')) {
            $inflated = @gzuncompress(rtrim($data, "\r\n"));
            if ($inflated === false) $inflated = @gzinflate(substr($data, 2));
            if ($inflated === false) continue;
            $data = $inflated;
        } elseif (preg_match('#/Filter#', $dict)) {
            continue; // other filters (DCT, LZW, …) never carry readable text we can decode
        }
        $streams[] = $data;
        if (count($streams) > 400) break;
    }

    $cmap = [];
    foreach ($streams as $s) {
        if (!str_contains($s, 'begincmap')) continue;
        if (preg_match_all('#beginbfchar(.*?)endbfchar#s', $s, $blocks)) {
            foreach ($blocks[1] as $b) {
                preg_match_all('#<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>#', $b, $pairs, PREG_SET_ORDER);
                foreach ($pairs as $p) $cmap[strtoupper($p[1])] = vayuma_ai_utf16_hex($p[2]);
            }
        }
        if (preg_match_all('#beginbfrange(.*?)endbfrange#s', $s, $blocks)) {
            foreach ($blocks[1] as $b) {
                preg_match_all('#<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>#', $b, $ranges, PREG_SET_ORDER);
                foreach ($ranges as $r) {
                    $lo = hexdec($r[1]); $hi = hexdec($r[2]); $dst = hexdec($r[3]);
                    if ($hi - $lo > 2000) continue;
                    $width = strlen($r[1]);
                    for ($c = $lo; $c <= $hi; $c++) {
                        $cmap[strtoupper(str_pad(dechex($c), $width, '0', STR_PAD_LEFT))] = mb_chr($dst + ($c - $lo), 'UTF-8') ?: '';
                    }
                }
            }
        }
    }
    $codeWidth = 2;
    foreach (array_keys($cmap) as $k) { $codeWidth = strlen((string)$k) >= 4 ? 4 : 2; break; }

    $out = '';
    foreach ($streams as $s) {
        if (!str_contains($s, 'BT')) continue;
        if (!preg_match_all('#BT(.*?)ET#s', $s, $blocks)) continue;
        foreach ($blocks[1] as $block) {
            $out .= vayuma_ai_pdf_block_text($block, $cmap, $codeWidth) . "\n";
            if (strlen($out) > VAYUMA_AI_DOC_CHAR_LIMIT * 4) break 2;
        }
    }
    return $out;
}

function vayuma_ai_utf16_hex(string $hex): string
{
    $bin = @hex2bin(strlen($hex) % 2 ? '0' . $hex : $hex);
    if ($bin === false || $bin === '') return '';
    $s = @mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');
    return is_string($s) ? $s : '';
}

/** Decode the text-showing operators of one BT…ET block. */
function vayuma_ai_pdf_block_text(string $block, array $cmap, int $codeWidth): string
{
    $text = '';
    $len = strlen($block);
    $i = 0;
    $pending = '';
    while ($i < $len) {
        $ch = $block[$i];
        if ($ch === '(') {
            [$str, $i] = vayuma_ai_pdf_literal($block, $i);
            $pending .= $cmap ? vayuma_ai_pdf_map_bytes($str, $cmap, $codeWidth) : $str;
            continue;
        }
        if ($ch === '<' && ($block[$i + 1] ?? '') !== '<') {
            $close = strpos($block, '>', $i);
            if ($close === false) break;
            $hex = preg_replace('/\s+/', '', substr($block, $i + 1, $close - $i - 1)) ?? '';
            $pending .= vayuma_ai_pdf_map_hex($hex, $cmap, $codeWidth);
            $i = $close + 1;
            continue;
        }
        if ($ch === '-' || ctype_digit($ch)) {
            if (preg_match('/\G-?\d+(?:\.\d+)?/', $block, $m, 0, $i)) {
                if ((float)$m[0] < -200 && $pending !== '' && !str_ends_with($pending, ' ')) $pending .= ' ';
                $i += strlen($m[0]);
                continue;
            }
        }
        if (preg_match('/\G(TJ|Tj|\'|"|T\*|Td|TD|Tm)\b/', $block, $m, 0, $i) || ($ch === "'" || $ch === '"')) {
            $op = $m[1] ?? $ch;
            if (in_array($op, ['T*', 'Td', 'TD', 'Tm', "'", '"'], true) && $text !== '' && !str_ends_with($text, "\n")) $text .= "\n";
            $text .= $pending;
            $pending = '';
            $i += strlen($op);
            continue;
        }
        $i++;
    }
    return $text . $pending;
}

/** Read a PDF literal string starting at '(' with nesting and escapes. */
function vayuma_ai_pdf_literal(string $s, int $i): array
{
    $depth = 0; $out = ''; $len = strlen($s);
    for ($i++; $i < $len; $i++) {
        $c = $s[$i];
        if ($c === '\\') {
            $n = $s[$i + 1] ?? '';
            $map = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => '', 'f' => '', '(' => '(', ')' => ')', '\\' => '\\'];
            if (isset($map[$n])) { $out .= $map[$n]; $i++; continue; }
            if (preg_match('/\G[0-7]{1,3}/', $s, $m, 0, $i + 1)) { $out .= chr(octdec($m[0]) & 0xFF); $i += strlen($m[0]); continue; }
            continue;
        }
        if ($c === '(') { $depth++; $out .= $c; continue; }
        if ($c === ')') { if ($depth === 0) return [$out, $i + 1]; $depth--; $out .= $c; continue; }
        $out .= $c;
    }
    return [$out, $len];
}

function vayuma_ai_pdf_map_hex(string $hex, array $cmap, int $codeWidth): string
{
    if ($hex === '') return '';
    if ($cmap) {
        $out = '';
        foreach (str_split(strtoupper($hex), $codeWidth) as $code) $out .= $cmap[$code] ?? '';
        return $out;
    }
    $bin = @hex2bin(strlen($hex) % 2 ? $hex . '0' : $hex);
    return $bin === false ? '' : $bin;
}

function vayuma_ai_pdf_map_bytes(string $bytes, array $cmap, int $codeWidth): string
{
    $hex = strtoupper(bin2hex($bytes));
    $mapped = vayuma_ai_pdf_map_hex($hex, $cmap, $codeWidth);
    return $mapped !== '' ? $mapped : $bytes;
}

/** Cut text to a byte budget on a UTF-8 boundary, marking the truncation. */
function vayuma_ai_fit_text(string $text, int $bytes): string
{
    if ($bytes <= 0) return '';
    if (strlen($text) <= $bytes) return $text;
    return rtrim(mb_strcut($text, 0, max(0, $bytes - 40), 'UTF-8')) . "\n[… document truncated]";
}
