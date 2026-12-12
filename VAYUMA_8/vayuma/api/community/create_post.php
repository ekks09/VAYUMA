<?php
/** VAYUMA Community rebuild — create_post (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';

vayuma_cm_method('POST');
vayuma_cm_require_csrf();
$conn->set_charset('utf8mb4');
$uid = vayuma_cm_user_id();
$profile = vayuma_cm_profile($conn, true);
$pid = (int)$profile['id'];
if ((int)$profile['is_banned'] === 1) { vayuma_cm_fail('banned', 'This account is banned.', 403); }
vayuma_cm_rate_or_fail($conn, $pid, 'create_post', 3, 3600);
vayuma_cm_rate_or_fail($conn, $pid, 'create_post_day', 10, 86400);

$in = array_merge($_POST, vayuma_cm_body_json());
$circle = strtolower(vayuma_cm_str($in, 'circle', 32));
$flair = vayuma_cm_str($in, 'flair', 12);
$title = vayuma_cm_str($in, 'title', 180);
$body = vayuma_cm_str($in, 'body', 1500);
$county = vayuma_cm_str($in, 'county', 48);
$requestId = vayuma_cm_str($in, 'request_id', 26);

if (!in_array($flair, ['question','guide','alert','success','market','tip'], true)) { $flair = 'question'; }
$res = $conn->query("SELECT slug FROM community_circles WHERE slug = '" . $conn->real_escape_string($circle) . "' LIMIT 1");
if (!$res || !$res->fetch_assoc()) { vayuma_cm_fail('validation', 'Choose a circle.', 422); }
if (mb_strlen($title) < 10) { vayuma_cm_fail('validation', 'Title needs 10-180 characters.', 422); }
$guard = vayuma_cm_link_guard($conn, $pid, $title . ' ' . $body);
if ($guard !== null) { vayuma_cm_fail('validation', $guard, 422); }

$imageUrl = null; $imageW = null; $imageH = null; $imageColor = null;
if (!empty($_FILES['image']['tmp_name']) && is_uploaded_file($_FILES['image']['tmp_name'])) {
    vayuma_cm_rate_or_fail($conn, $pid, 'image_upload', 12, 86400);
    $info = @getimagesize($_FILES['image']['tmp_name']);
    if (!$info || $info[0] > 4000 || $info[1] > 4000) { vayuma_cm_fail('validation', 'Image unreadable or too large.', 422); }
    $src = @imagecreatefromstring((string)file_get_contents($_FILES['image']['tmp_name']));
    if ($src) {
        $long = max($info[0], $info[1]);
        $scale = $long > 1000 ? 1000 / $long : 1.0;
        $nw = max(1, (int)round($info[0] * $scale));
        $nh = max(1, (int)round($info[1] * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $info[0], $info[1]);
        ob_start();
        (function_exists('imagewebp')) ? imagewebp($dst, null, 78) : imagejpeg($dst, null, 75);
        $blob = (string)ob_get_clean();
        imagedestroy($src); imagedestroy($dst);
        $hash = sha1($blob);
        $dir = 'u/' . gmdate('Y/m');
        $abs = __DIR__ . '/../../uploads/' . $dir;
        if (!is_dir($abs)) { @mkdir($abs, 0775, true); }
        $rel = $dir . '/' . $hash . '.webp';
        if (@file_put_contents(__DIR__ . '/../../uploads/' . $rel, $blob) !== false) {
            $imageUrl = 'uploads/' . $rel;
            $imageW = $nw; $imageH = $nh;
            $rgb = @imagecolorat($dst, (int)($nw/2), (int)($nh/2));
        }
    }
}

// risk tier: doses/chemicals -> B (pending_review), health claims -> C
$risk = 'A';
if (preg_match('/\b\d+(\.\d+)?\s*(ml|l|kg|g|mg|%)\b|dose|dilut|withdrawal|pesticid|herbicid|vaccin|antibiotic/i', $title . ' ' . $body)) { $risk = 'B'; }
if (preg_match('/poison|aflatox|illness|treatment|cure/i', $title . ' ' . $body)) { $risk = 'C'; }
$status = ($risk === 'C') ? 'pending_review' : 'published';
if ($risk === 'B') { $status = 'pending_review'; }

$normalized = mb_strtolower(preg_replace('/[^a-z0-9\s]/i', '', $title . ' ' . $body));
$contentHash = sha1($normalized);
$searchText = mb_strtolower($title . ' ' . mb_substr($body, 0, 900)) . ' ' . $flair . ' ' . $circle;

$stmt = $conn->prepare('INSERT INTO community_posts
  (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text,
   image_url, image_w, image_h, content_hash, risk_tier, quality_score, shuffle_bucket,
   status, created_at)
  VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())');
$type = 'farmer_live';
$b = random_int(0, 63);
$qs = 0.6;
$stmt->bind_param('issssssssiissdis', $pid, $type, $circle, $flair, $county, $title, $body, $searchText,
    $imageUrl, $imageW, $imageH, $contentHash, $risk, $qs, $b, $status);
if (!$stmt->execute()) {
    $stmt->close();
    vayuma_cm_fail('validation', 'Duplicate post (same content) — try adding a detail.', 422);
}
$newId = (int)$conn->insert_id;
$stmt->close();

$res = $conn->query('SELECT p.*, a.handle AS author_handle, a.display_name AS author_display, a.is_official,
  0 AS my_vote, 0 AS i_saved, 0 AS i_follow FROM community_posts p
  JOIN community_profiles a ON a.id = p.author_id WHERE p.id = ' . $newId . ' LIMIT 1');
$row = $res ? $res->fetch_assoc() : [];
[$names, $accents] = vayuma_cm_circle_maps($conn);
vayuma_cm_json(true, ['post' => vayuma_cm_post_object($row ?: [], $names, $accents),
    'notice' => $status === 'pending_review' ? 'Your post will appear after a quick safety check' : null], 201);
