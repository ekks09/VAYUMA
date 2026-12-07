<?php
/**
 * VAYUMA — Media upload pipeline (avatars + community post photos).
 *
 * One validated path for every user-uploaded image:
 *   validate  $_FILES entry — size <= 5 MB, TRUE mime via finfo_file()
 *             (JPEG/PNG/WebP only; spoofed extensions and executables are
 *             rejected), sane pixel dimensions.
 *   resize    GD — avatars: square centre-crop 400x400 JPEG; feed photos:
 *             longest side capped at 1280px, JPEG. Output is always small
 *             enough for 2G/3G feeds.
 *   store     environment-driven adapter (STORAGE_DRIVER):
 *               local_disk  uploads/<kind>/<user>_<rand>.jpg under webroot
 *                           (dev / single-server; ephemeral on Render)
 *               s3          SigV4 PUT to S3/R2-compatible bucket
 *                           (S3_BUCKET, S3_REGION, S3_ACCESS_KEY_ID,
 *                            S3_SECRET_ACCESS_KEY, optional S3_PUBLIC_BASE_URL)
 *               supabase    Storage REST upload
 *                           (SUPABASE_URL, SUPABASE_SERVICE_ROLE_KEY,
 *                            SUPABASE_BUCKET default 'vayuma-media')
 *             A configured-but-incomplete driver throws instead of silently
 *             falling back, so production misconfiguration is loud.
 *
 * Avatar display: users.avatar_url holds either an adapter URL
 * (https://… or uploads/…) or the legacy TiDB key 'avatar_<id>.jpg'
 * (served by /avatar.php for the signed-in owner only). Helpers below turn
 * either form into a safe <img> or an initials fallback — never a broken
 * image tag.
 */
if (!defined('VAYUMA_MEDIA_MAX_BYTES')) define('VAYUMA_MEDIA_MAX_BYTES', 5242880); // 5 MB
if (!defined('VAYUMA_MEDIA_AVATAR_SIZE')) define('VAYUMA_MEDIA_AVATAR_SIZE', 400);
if (!defined('VAYUMA_MEDIA_FEED_MAX_WIDTH')) define('VAYUMA_MEDIA_FEED_MAX_WIDTH', 1280);

if (!function_exists('vayuma_media_driver')) {
    function vayuma_media_driver(): string
    {
        $d = strtolower(trim((string)(getenv('STORAGE_DRIVER') ?: 'local_disk')));
        return in_array($d, ['local_disk', 's3', 'supabase'], true) ? $d : 'local_disk';
    }
}

if (!function_exists('vayuma_media_validate_file')) {
    /**
     * Validate one $_FILES entry. Returns ['bytes','mime','width','height'].
     * Throws InvalidArgumentException with a user-safe message on any failure.
     */
    function vayuma_media_validate_file(array $file): array
    {
        $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) throw new InvalidArgumentException('Choose a photo first.');
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new InvalidArgumentException('That photo is larger than 5 MB.');
        }
        if ($error !== UPLOAD_ERR_OK) throw new InvalidArgumentException('The photo could not be uploaded. Please try again.');
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_file($tmp)) throw new InvalidArgumentException('The photo could not be read.');
        $size = (int)filesize($tmp);
        if ($size < 1) throw new InvalidArgumentException('The photo file is empty.');
        if ($size > VAYUMA_MEDIA_MAX_BYTES) throw new InvalidArgumentException('That photo is larger than 5 MB.');

        // True MIME from file bytes — the client-supplied name/type is never trusted.
        if (!class_exists('finfo')) throw new RuntimeException('Photo validation is unavailable on this server.');
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new InvalidArgumentException('Choose a JPEG, PNG or WebP photo.');
        }
        $info = @getimagesize($tmp);
        if (!$info || (int)$info[0] < 1 || (int)$info[1] < 1 || (int)$info[0] > 8000 || (int)$info[1] > 8000
            || (int)$info[0] * (int)$info[1] > 16000000) {
            throw new InvalidArgumentException('That image size is not supported.');
        }
        $bytes = file_get_contents($tmp);
        if ($bytes === false || $bytes === '') throw new InvalidArgumentException('The photo could not be read.');
        return ['bytes' => $bytes, 'mime' => $mime, 'width' => (int)$info[0], 'height' => (int)$info[1]];
    }
}

if (!function_exists('vayuma_media_decode')) {
    /** GD decode with white flattening; returns [GdImage, w, h] or throws. */
    function vayuma_media_decode(string $bytes): array
    {
        if (!function_exists('imagecreatefromstring')) throw new RuntimeException('Photo processing is unavailable on this server.');
        $img = @imagecreatefromstring($bytes);
        if (!$img) throw new InvalidArgumentException('That image could not be processed.');
        return [$img, imagesx($img), imagesy($img)];
    }
}

if (!function_exists('vayuma_media_encode_jpeg')) {
    function vayuma_media_encode_jpeg($img, int $quality = 82): string
    {
        ob_start();
        $ok = imagejpeg($img, null, $quality);
        $bytes = ob_get_clean();
        if (!$ok || $bytes === false || $bytes === '') throw new RuntimeException('Photo processing failed.');
        return $bytes;
    }
}

if (!function_exists('vayuma_media_resize_avatar')) {
    /** Square centre-crop to 400x400 JPEG (the canonical avatar). */
    function vayuma_media_resize_avatar(string $bytes): string
    {
        [$img, $w, $h] = vayuma_media_decode($bytes);
        $size = VAYUMA_MEDIA_AVATAR_SIZE;
        $thumb = imagecreatetruecolor($size, $size);
        if (!$thumb) { unset($img); throw new RuntimeException('Photo processing failed.'); }
        $white = imagecolorallocate($thumb, 255, 255, 255);
        imagefill($thumb, 0, 0, $white);
        $side = min($w, $h);
        imagecopyresampled($thumb, $img, 0, 0, (int)(($w - $side) / 2), (int)(($h - $side) / 2), $size, $size, $side, $side);
        unset($img);
        try {
            foreach ([82, 72, 62] as $q) {
                $out = vayuma_media_encode_jpeg($thumb, $q);
                if (strlen($out) <= 204800 || $q === 62) return $out;
            }
            return $out;
        } finally {
            unset($thumb);
        }
    }
}

if (!function_exists('vayuma_media_resize_feed')) {
    /** Cap the longest side at 1280px (never upscale), JPEG out. */
    function vayuma_media_resize_feed(string $bytes): array
    {
        [$img, $w, $h] = vayuma_media_decode($bytes);
        $max = VAYUMA_MEDIA_FEED_MAX_WIDTH;
        if ($w <= $max && $h <= $max) {
            $out = vayuma_media_encode_jpeg($img, 82);
            unset($img);
            return ['bytes' => $out, 'width' => $w, 'height' => $h];
        }
        $scale = $max / max($w, $h);
        $nw = max(1, (int)round($w * $scale));
        $nh = max(1, (int)round($h * $scale));
        $thumb = imagecreatetruecolor($nw, $nh);
        if (!$thumb) { unset($img); throw new RuntimeException('Photo processing failed.'); }
        $white = imagecolorallocate($thumb, 255, 255, 255);
        imagefill($thumb, 0, 0, $white);
        imagecopyresampled($thumb, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        unset($img);
        try {
            $out = vayuma_media_encode_jpeg($thumb, 82);
        } finally {
            unset($thumb);
        }
        return ['bytes' => $out, 'width' => $nw, 'height' => $nh];
    }
}

if (!function_exists('vayuma_media_local_root')) {
    function vayuma_media_local_root(): string
    {
        $root = trim((string)(getenv('VAYUMA_UPLOAD_ROOT') ?: ''));
        if ($root !== '') return rtrim($root, '/');
        return rtrim(dirname(__DIR__), '/') . '/uploads';
    }
}

if (!function_exists('vayuma_media_ensure_local')) {
    function vayuma_media_ensure_local(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Photo storage directory is unavailable.');
        }
        // Uploaded files are data, never code: block script execution if
        // this directory is ever web-accessible on Apache.
        $root = vayuma_media_local_root();
        $ht = $root . '/.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, "<FilesMatch \"\\.(php\\d?|phtml|phar|cgi|pl|asp|aspx|shtml|shtm|htaccess)$\">\n  Require all denied\n</FilesMatch>\nOptions -ExecCGI\nphp_flag engine off\n");
        }
        $idx = $root . '/index.html';
        if (!is_file($idx)) @file_put_contents($idx, '');
    }
}

if (!function_exists('vayuma_media_env')) {
    function vayuma_media_env(array $names): string
    {
        foreach ($names as $n) {
            $v = trim((string)(getenv($n) ?: ''));
            if ($v !== '') return $v;
        }
        return '';
    }
}

if (!function_exists('vayuma_media_s3_request')) {
    /** Minimal SigV4-signed S3/R2 request (PUT/DELETE) over PHP streams. */
    function vayuma_media_s3_request(string $method, string $key, ?string $bytes = null): void
    {
        $bucket = vayuma_media_env(['S3_BUCKET']);
        $region = vayuma_media_env(['S3_REGION', 'AWS_REGION']) ?: 'auto';
        $access = vayuma_media_env(['S3_ACCESS_KEY_ID', 'AWS_ACCESS_KEY_ID']);
        $secret = vayuma_media_env(['S3_SECRET_ACCESS_KEY', 'AWS_SECRET_ACCESS_KEY']);
        if ($bucket === '' || $access === '' || $secret === '') {
            throw new RuntimeException('S3 storage is not configured (missing S3_BUCKET / keys).');
        }
        $host = $bucket . '.s3.' . $region . '.amazonaws.com';
        $uri = '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $amzDate = $now->format('Ymd\THis\Z');
        $dateStamp = $now->format('Ymd');
        $payloadHash = hash('sha256', (string)$bytes);
        $headers = ['host' => $host, 'x-amz-content-sha256' => $payloadHash, 'x-amz-date' => $amzDate];
        if ($bytes !== null) $headers['content-type'] = 'image/jpeg';
        ksort($headers);
        $canonHeaders = '';
        foreach ($headers as $k => $v) $canonHeaders .= $k . ':' . trim($v) . "\n";
        $signedHeaders = implode(';', array_keys($headers));
        $canonical = $method . "\n" . $uri . "\n\n" . $canonHeaders . "\n" . $signedHeaders . "\n" . $payloadHash;
        $scope = $dateStamp . '/' . $region . '/s3/aws4_request';
        $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonical);
        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secret, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);
        $auth = 'AWS4-HMAC-SHA256 Credential=' . $access . '/' . $scope . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;
        $headerLines = ['Authorization: ' . $auth, 'x-amz-content-sha256: ' . $payloadHash, 'x-amz-date: ' . $amzDate];
        if ($bytes !== null) $headerLines[] = 'Content-Type: image/jpeg';
        $ctx = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headerLines),
            'content' => (string)$bytes,
            'ignore_errors' => true,
            'timeout' => 30,
        ]]);
        $result = @file_get_contents('https://' . $host . $uri, false, $ctx);
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) $status = (int)$m[1];
        }
        if ($result === false || $status < 200 || $status >= 300) {
            throw new RuntimeException('Photo storage upload failed (HTTP ' . $status . ').');
        }
    }
}

if (!function_exists('vayuma_media_store')) {
    /**
     * Persist resized JPEG bytes. $kind is 'avatars' or 'community'.
     * Returns ['driver','key','url'].
     */
    function vayuma_media_store(string $bytes, string $kind, int $userId): array
    {
        $driver = vayuma_media_driver();
        $kind = $kind === 'avatars' ? 'avatars' : 'community';
        $key = $kind . '/' . max(0, $userId) . '_' . bin2hex(random_bytes(8)) . '.jpg';

        if ($driver === 'local_disk') {
            $root = vayuma_media_local_root();
            vayuma_media_ensure_local($root . '/' . $kind);
            $path = $root . '/' . $key;
            if (@file_put_contents($path, $bytes, LOCK_EX) !== strlen($bytes)) {
                throw new RuntimeException('Photo storage is unavailable.');
            }
            return ['driver' => $driver, 'key' => $key, 'url' => 'uploads/' . $key];
        }

        if ($driver === 's3') {
            vayuma_media_s3_request('PUT', $key, $bytes);
            $base = rtrim(vayuma_media_env(['S3_PUBLIC_BASE_URL']), '/');
            if ($base !== '') return ['driver' => $driver, 'key' => $key, 'url' => $base . '/' . $key];
            $bucket = vayuma_media_env(['S3_BUCKET']);
            $region = vayuma_media_env(['S3_REGION', 'AWS_REGION']) ?: 'auto';
            return ['driver' => $driver, 'key' => $key, 'url' => 'https://' . $bucket . '.s3.' . $region . '.amazonaws.com/' . $key];
        }

        // supabase
        $url = rtrim(vayuma_media_env(['SUPABASE_URL']), '/');
        $serviceKey = vayuma_media_env(['SUPABASE_SERVICE_ROLE_KEY', 'SUPABASE_ANON_KEY']);
        $bucket = vayuma_media_env(['SUPABASE_BUCKET']) ?: 'vayuma-media';
        if ($url === '' || $serviceKey === '') {
            throw new RuntimeException('Supabase storage is not configured (missing SUPABASE_URL / service key).');
        }
        $endpoint = $url . '/storage/v1/object/' . rawurlencode($bucket) . '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", [
                'apikey: ' . $serviceKey,
                'Authorization: Bearer ' . $serviceKey,
                'Content-Type: image/jpeg',
                'x-upsert: true',
            ]),
            'content' => $bytes,
            'ignore_errors' => true,
            'timeout' => 30,
        ]]);
        $result = @file_get_contents($endpoint, false, $ctx);
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) $status = (int)$m[1];
        }
        if ($result === false || $status < 200 || $status >= 300) {
            throw new RuntimeException('Photo storage upload failed (HTTP ' . $status . ').');
        }
        return ['driver' => $driver, 'key' => $key, 'url' => $url . '/storage/v1/object/public/' . $bucket . '/' . $key];
    }
}

if (!function_exists('vayuma_media_delete')) {
    /** Best-effort removal (local unlink / signed DELETE). Never throws. */
    function vayuma_media_delete(string $driver, string $key): bool
    {
        try {
            if ($driver === 'local_disk') {
                $path = vayuma_media_local_root() . '/' . $key;
                return !is_file($path) || @unlink($path);
            }
            if ($driver === 's3') {
                vayuma_media_s3_request('DELETE', $key);
                return true;
            }
            $url = rtrim(vayuma_media_env(['SUPABASE_URL']), '/');
            $serviceKey = vayuma_media_env(['SUPABASE_SERVICE_ROLE_KEY', 'SUPABASE_ANON_KEY']);
            $bucket = vayuma_media_env(['SUPABASE_BUCKET']) ?: 'vayuma-media';
            if ($url === '' || $serviceKey === '') return false;
            $endpoint = $url . '/storage/v1/object/' . rawurlencode($bucket) . '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
            $ctx = stream_context_create(['http' => [
                'method' => 'DELETE',
                'header' => "apikey: {$serviceKey}\r\nAuthorization: Bearer {$serviceKey}",
                'ignore_errors' => true,
                'timeout' => 30,
            ]]);
            @file_get_contents($endpoint, false, $ctx);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('vayuma_media_avatar_src')) {
    /**
     * Resolve a stored avatar_url to a browser-safe src, or null when only
     * the initials fallback can be shown. Handles adapter URLs (https://…,
     * uploads/…) and the legacy TiDB key convention (owner-only /avatar.php).
     */
    function vayuma_media_avatar_src($avatarUrl, int $userId, int $viewerId): ?string
    {
        $url = trim((string)$avatarUrl);
        if ($url === '') return null;
        if (preg_match('#^https?://#i', $url)) return $url;
        if (strpos($url, 'uploads/') === 0) return $url;
        if ($url === 'avatar_' . $userId . '.jpg') {
            return $userId === $viewerId ? 'avatar.php' : null;
        }
        return null;
    }
}

if (!function_exists('vayuma_media_initials')) {
    function vayuma_media_initials(string $name): string
    {
        if (function_exists('vayuma_user_initials')) return vayuma_user_initials($name);
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $letters = '';
        foreach (array_slice($parts, 0, 2) as $part) {
            if ($part !== '') $letters .= mb_strtoupper(mb_substr($part, 0, 1));
        }
        return $letters !== '' ? $letters : 'V';
    }
}

if (!function_exists('vayuma_media_avatar_html')) {
    /**
     * Avatar <img> when a photo exists, initials <span> otherwise — never a
     * broken <img>. data-avatar-for lets avatar-uploader.js swap every
     * surface live after an upload.
     */
    function vayuma_media_avatar_html(int $userId, $avatarUrl, string $name, int $viewerId, string $cls = 'vc-avatar'): string
    {
        $h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $src = vayuma_media_avatar_src($avatarUrl, $userId, $viewerId);
        if ($src !== null) {
            return '<img class="' . $h($cls) . '" src="' . $h($src) . '" alt="" loading="lazy" data-avatar-for="' . $userId . '">';
        }
        return '<span class="' . $h($cls) . ' vc-avatar--initials" aria-hidden="true" data-avatar-for="' . $userId . '">'
            . $h(vayuma_media_initials($name)) . '</span>';
    }
}
