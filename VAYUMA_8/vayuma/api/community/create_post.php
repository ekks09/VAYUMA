<?php
/** VAYUMA Community rebuild — create_post (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('POST');
vayuma_cm_require_csrf();
$conn->set_charset('utf8mb4');
$uid = vayuma_cm_user_id();
$profile = vayuma_cm_profile($conn, true);
$pid = (int)$profile['id'];
if ((int)$profile['is_banned'] === 1) { vayuma_cm_fail('banned', 'This account is banned.', 403); }
vayuma_cm_rate_or_fail($conn, $pid, 'create_post', 8, 3600);
vayuma_cm_rate_or_fail($conn, $pid, 'create_post_day', 30, 86400);

$in = array_merge($_POST, vayuma_cm_body_json());
$circle = strtolower(vayuma_cm_str($in, 'circle', 32));
$flair = vayuma_cm_str($in, 'flair', 12);
$title = vayuma_cm_str($in, 'title', 180);
$body = vayuma_cm_str($in, 'body', 1500);
$county = vayuma_cm_str($in, 'county', 48);
$requestId = vayuma_cm_str($in, 'request_id', 26);

// 2026-12-13 composer strip-down: the UI no longer asks for a circle,
// category or flair. Unknown/missing circle falls back to 'general' and the
// caption keywords silently pick a feed tag — posting is never blocked by a
// picker the farmer did not want.
if (!preg_match('/^[a-z0-9_-]{2,32}$/', $circle)) { $circle = ''; }
if ($circle !== '') {
    $res = $conn->query("SELECT slug FROM community_circles WHERE slug = '" . $conn->real_escape_string($circle) . "' LIMIT 1");
    if (!$res || !$res->fetch_assoc()) { $circle = ''; }
}
if ($circle === '') {
    $tagText = ' ' . mb_strtolower($title . ' ' . $body) . ' ';
    $kwMap = [
        ['maize|mahindi|corn', 'maize'],
        ['beans?|legumes?|groundnuts?|pigeon peas?', 'legumes'],
        ['dairy|maziwa|milk|dairy cow', 'dairy'],
        ['poultry|kienyeji|layers?|broilers?|chickens?|hens?|kuku', 'poultry'],
        ['potatoes?|irish potato', 'potatoes'],
        ['tomatoes?|onions?|sukuma|vegetables?|kitchen garden', 'vegetables'],
        ['mangoes?|avocados?|bananas?|citrus|fruits?', 'fruits'],
        ['coffee|tea|pyrethrum|macadamia|cash crops?', 'cash-crops'],
        ['pests?|blight|diseases?|aphids?|worms?|locusts?|fungus|fungal|rust|rot', 'pests'],
        ['soil|manure|fertili[sz]|lime|compost|gypsum', 'soil'],
        ['irrigation|drip|furrow|water pans?', 'irrigation'],
        ['weather|rains?|forecast|drought|dry spell|season', 'weather'],
        ['market|prices?|selling|buying|customers?|buyers?', 'market'],
        ['fish|bees?|honey|hives?|ponds?', 'fish-bees'],
        ['goats?|sheep|pigs?|cattle|beef|livestock', 'livestock'],
    ];
    $circle = 'general';
    foreach ($kwMap as [$pattern, $slug]) {
        if (preg_match('/\b(?:' . $pattern . ')\b/', $tagText)) { $circle = $slug; break; }
    }
}
if (!in_array($flair, ['question','guide','alert','success','market','tip'], true)) {
    $tagText = ' ' . mb_strtolower($title . ' ' . $body) . ' ';
    if (preg_match('/\b(pests?|blight|diseases?|aphids?|worms?|locusts?|fungus|fungal|rust|rot)\b/', $tagText)) {
        $flair = 'alert';
    } elseif (preg_match('/\b(market|prices?|selling|buying|customers?|buyers?)\b/', $tagText)) {
        $flair = 'market';
    } elseif (mb_strpos($title, '?') !== false || mb_strpos($body, '?') !== false) {
        $flair = 'question';
    } else {
        $flair = 'tip';
    }
}
// Image + Tweet flow (2026-12-12): the title is optional — a single short
// text (or a photo with a caption) is enough. The title is derived from the
// text so posting stays one box + one tap.
$hasImage = !empty($_FILES['image']['tmp_name']) && is_uploaded_file($_FILES['image']['tmp_name']);
if (trim($title) === '' && !$hasImage && trim($body) === '') {
    vayuma_cm_fail('validation', 'Say something — text or a photo.', 422);
}
if (trim($title) === '') { $title = $hasImage ? 'Photo update' : 'Farm update'; }
// Never rewrite the farmer's description based on title text. These fields
// have separate meanings and are persisted/rendered independently.
$guard = vayuma_cm_link_guard($conn, $pid, $title . ' ' . $body);
if ($guard !== null) { vayuma_cm_fail('validation', $guard, 422); }

$imageUrl = null; $imageW = null; $imageH = null; $imageColor = null;
$imageBlob = null; $imageMime = null;
if ($hasImage) {
    vayuma_cm_rate_or_fail($conn, $pid, 'image_upload', 12, 86400);
    $upload = $_FILES['image'];
    if ((int)($upload['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK || (int)($upload['size'] ?? 0) < 1 || (int)$upload['size'] > 8 * 1024 * 1024) {
        vayuma_cm_fail('validation', 'Image must be no larger than 8 MB.', 422);
    }
    $sniff = new finfo(FILEINFO_MIME_TYPE);
    $detected = $sniff->file($upload['tmp_name']);
    if (!in_array($detected, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        vayuma_cm_fail('validation', 'Upload a valid JPEG, PNG, or WebP image.', 422);
    }
    $info = @getimagesize($upload['tmp_name']);
    if (!$info || ($info['mime'] ?? '') !== $detected) { vayuma_cm_fail('validation', 'Image signature is invalid.', 422); }
    $imageMime = $detected;
    if (!$info || $info[0] > 4000 || $info[1] > 4000) { vayuma_cm_fail('validation', 'Image unreadable or too large.', 422); }
    $src = @imagecreatefromstring((string)file_get_contents($_FILES['image']['tmp_name']));
    if ($src) {
        // Phone cameras store rotation in EXIF; apply it or every portrait
        // shot arrives sideways (2026-12-12 workflow fix). imagerotate() turns
        // counter-clockwise, so 90 CW = -90.
        $orientation = 1;
        if (function_exists('exif_read_data')) {
            $exif = @exif_read_data($_FILES['image']['tmp_name']);
            $orientation = (int)($exif['Orientation'] ?? 1);
        }
        if ($orientation === 2) {
            imageflip($src, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 3) {
            $src = imagerotate($src, 180, 0);
        } elseif ($orientation === 4) {
            imageflip($src, IMG_FLIP_VERTICAL);
        } elseif ($orientation === 5) {
            $src = imagerotate($src, -90, 0); imageflip($src, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 6) {
            $src = imagerotate($src, -90, 0);
        } elseif ($orientation === 7) {
            $src = imagerotate($src, 90, 0); imageflip($src, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 8) {
            $src = imagerotate($src, 90, 0);
        }
        $info = [imagesx($src), imagesy($src)];
        $long = max($info[0], $info[1]);
        $scale = $long > 1000 ? 1000 / $long : 1.0;
        $nw = max(1, (int)round($info[0] * $scale));
        $nh = max(1, (int)round($info[1] * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $info[0], $info[1]);
        // Dominant tone for the placeholder background while the photo loads.
        $thumb = imagecreatetruecolor(1, 1);
        imagecopyresampled($thumb, $dst, 0, 0, 0, 0, 1, 1, $nw, $nh);
        $rgb = @imagecolorat($thumb, 0, 0);
        if ($rgb !== false) {
            $imageColor = sprintf('#%02x%02x%02x', ($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF);
        }
        imagedestroy($thumb);
        $storedExt = 'webp';
        ob_start();
        $encoded = function_exists('imagewebp') && @imagewebp($dst, null, 78);
        if (!$encoded) {
            // Do not label JPEG bytes as WebP: some hosts lack GD's WebP
            // encoder even though they can decode the uploaded source.
            ob_end_clean();
            $storedExt = 'jpg';
            ob_start();
            $encoded = function_exists('imagejpeg') && @imagejpeg($dst, null, 82);
        }
        $blob = (string)ob_get_clean();
        imagedestroy($src); imagedestroy($dst);
        if ($encoded && $blob !== '' && strlen($blob) <= 2621440) {
            $imageBlob = $blob;
            $imageMime = $storedExt === 'webp' ? 'image/webp' : 'image/jpeg';
            $imageUrl = 'pending-db-media';
            $imageW = $nw; $imageH = $nh;
        }
    } elseif ($info) {
        // GD cannot decode this format here (e.g. WEBP builds without the
        // codec): keep the ORIGINAL bytes so the photo is never silently
        // lost — browsers render the original just fine.
        // For decodable, signature-verified uploads, re-encode and persist
        // bytes in TiDB; never fall back to non-database temporary storage.
        $imageBlob = null;
    }
}
// 2026-12-15 user: a photo that cannot be stored must fail loudly — never
// publish a ghost post whose image renders "Photo failed to load".
if ($hasImage && $imageUrl === null) {
    vayuma_cm_fail('validation', 'Photo could not be stored — please try again, or post without the photo.', 422);
}

// risk tier: doses/chemicals -> B (published with a label caution box),
// health/poison claims -> C (held for moderation). 2026-12-12: tier B no
// longer blocks posting — farmers talk about doses every day; the caution box
// on the card carries the safety message. Matches the seed-content policy.
$risk = 'A';
if (preg_match('/\b\d+(\.\d+)?\s*(ml|l|kg|g|mg|%)\b|dose|dilut|withdrawal|pesticid|herbicid|vaccin|antibiotic/i', $title . ' ' . $body)) { $risk = 'B'; }
if (preg_match('/poison|aflatox|illness|treatment|cure/i', $title . ' ' . $body)) { $risk = 'C'; }
$status = ($risk === 'C') ? 'pending_review' : 'published';

$normalized = mb_strtolower(preg_replace('/[^a-z0-9\s]/i', '', $title . ' ' . $body));
$contentHash = sha1($normalized);
$searchText = mb_strtolower($title . ' ' . mb_substr($body, 0, 900)) . ' ' . $flair . ' ' . $circle;

$conn->begin_transaction();
$stmt = $conn->prepare('INSERT INTO community_posts
  (author_id, post_type, circle_slug, flair, county_tag, title, body, search_text,
   image_url, image_w, image_h, image_color, content_hash, risk_tier, quality_score, shuffle_bucket,
   status, created_at)
  VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())');
if (!$stmt) {
    // Old/absent community_posts schema (e.g. the retired reddit-era shape).
    $conn->rollback();
    error_log('VAYUMA create_post prepare failed: ' . $conn->error);
    vayuma_cm_fail('migrate', 'Community database schema is out of date — run the community setup SQL.', 503);
}
$type = 'farmer_live';
$b = random_int(0, 63);
$qs = 0.6;
$stmt->bind_param('issssssssiisssdis', $pid, $type, $circle, $flair, $county, $title, $body, $searchText,
    $imageUrl, $imageW, $imageH, $imageColor, $contentHash, $risk, $qs, $b, $status);
if (!$stmt->execute()) {
    $stmt->close();
    $conn->rollback();
    vayuma_cm_fail('validation', 'Duplicate post (same content) — try adding a detail.', 422);
}
$newId = (int)$conn->insert_id;
$stmt->close();
if ($imageBlob !== null) {
    $media = $conn->prepare("INSERT INTO community_post_media (post_id,user_id,storage_driver,storage_key,url,mime,width,height,file_size,content_sha256,blob_bytes,created_at) VALUES (?,?,'tidb_blob',?,'',?,?,?,?,?,?,UTC_TIMESTAMP())");
    if (!$media) { $conn->rollback(); vayuma_cm_fail('server', 'Image persistence is unavailable.', 503); }
    $storageKey = bin2hex(random_bytes(24));
    $mime = (string)$imageMime; $width = (int)$imageW; $height = (int)$imageH; $bytes = strlen($imageBlob);
    $sha256 = hash('sha256', $imageBlob);
    $nullBlob = null;
    $media->bind_param('iissiiisb', $newId, $uid, $storageKey, $mime, $width, $height, $bytes, $sha256, $nullBlob);
    $media->send_long_data(8, $imageBlob);
    if (!$media->execute()) { $media->close(); $conn->rollback(); vayuma_cm_fail('server', 'Image could not be persisted.', 503); }
    $mediaId = (int)$conn->insert_id; $media->close();
    $imageUrl = 'community_image.php?id=' . $mediaId;
    $update = $conn->prepare('UPDATE community_posts SET image_url=? WHERE id=? AND author_id=?');
    if (!$update) { $conn->rollback(); vayuma_cm_fail('server', 'Image association failed.', 503); }
    $update->bind_param('sii', $imageUrl, $newId, $pid);
    if (!$update->execute()) { $update->close(); $conn->rollback(); vayuma_cm_fail('server', 'Image association failed.', 503); }
    $update->close();
}
if (!$conn->commit()) { $conn->rollback(); vayuma_cm_fail('server', 'Post could not be committed.', 503); }

try {
    $res = $conn->query('SELECT p.*, a.handle AS author_handle, a.display_name AS author_display, a.is_official,
  0 AS my_vote, 0 AS i_saved, 0 AS i_follow FROM community_posts p
  JOIN community_profiles a ON a.id = p.author_id WHERE p.id = ' . $newId . ' LIMIT 1');
} catch (Throwable $postReadError) {
    error_log('VAYUMA create_post read-back failed: ' . $postReadError->getMessage());
    vayuma_cm_fail('migrate', 'Community database schema is out of date — run the community setup SQL.', 503);
}
$row = $res ? $res->fetch_assoc() : [];
[$names, $accents] = vayuma_cm_circle_maps($conn);
vayuma_cm_json(true, ['post' => $row ? vayuma_cm_post_object($row, $names, $accents) : null,
    'notice' => $status === 'pending_review' ? 'Your post will appear after a quick safety check' : null], 201);
