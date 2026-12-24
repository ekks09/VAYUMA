<?php
/**
 * VAYUMA Community rebuild — shared core (spec §6/§8/§10).
 *
 * Plumbing follows this repo: mysqli prepared statements over $conn from
 * config/db.php (the spec asks for PDO; rule 3 says follow the repo plumbing —
 * prepared statements are used everywhere, never string interpolation).
 * Never touches `users`. Community identity lives in community_profiles.
 */

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/feed_safety.php';

/* 2026-12-13 (user: community "reports offline and shows no posts"): PHP 8's
 * default MYSQLI_REPORT_STRICT turns a single missing table (partial
 * migration) into a 500 HTML page — the client's res.json() then fails and the
 * feed reports a network error. Community APIs degrade gracefully instead:
 * queries return false and the envelopes answer with what exists. */
mysqli_report(MYSQLI_REPORT_OFF);

const VAYUMA_CM_PAGE_DEFAULT = 15;
const VAYUMA_CM_PAGE_MAX = 20;
const VAYUMA_CM_VC_HANDLE = 'vayuma_vc';

/** Whether a community table exists (information_schema; cached per request). */
function vayuma_cm_table_exists(mysqli $conn, string $name): bool
{
    static $cache = [];
    if (isset($cache[$name])) {
        return $cache[$name];
    }
    $stmt = $conn->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
    if (!$stmt) {
        return $cache[$name] = false;
    }
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    return $cache[$name] = (bool)$row;
}

/* ---------------------------------------------------------------- envelope */

/** Request correlation id shared by the safe response header and structured logs. */
function vayuma_cm_request_id(): string
{
    static $requestId = null;
    if (is_string($requestId)) return $requestId;
    $incoming = trim((string)($_SERVER['HTTP_X_REQUEST_ID'] ?? ''));
    $requestId = preg_match('/^[A-Za-z0-9._-]{8,80}$/D', $incoming) ? $incoming : bin2hex(random_bytes(16));
    if (!headers_sent()) header('X-Request-ID: ' . $requestId);
    return $requestId;
}

/** Structured logging deliberately excludes SQL text, credentials and user data. */
function vayuma_cm_log_failure(string $operation, Throwable $error, int $httpStatus, array $safeContext = []): void
{
    $context = [];
    foreach (['dependency', 'table', 'stage', 'db_code', 'sqlstate'] as $key) {
        if (isset($safeContext[$key]) && is_scalar($safeContext[$key])) $context[$key] = substr((string)$safeContext[$key], 0, 48);
    }
    if ($error instanceof mysqli_sql_exception) {
        $context['db_code'] = substr((string)$error->getCode(), 0, 16);
        if (method_exists($error, 'getSqlState')) $context['sqlstate'] = substr((string)$error->getSqlState(), 0, 5);
    }
    error_log('VAYUMA_API_ERROR ' . json_encode([
        'timestamp' => gmdate(DATE_ATOM),
        'request_id' => vayuma_cm_request_id(),
        'endpoint' => basename((string)($_SERVER['SCRIPT_NAME'] ?? 'community-api')),
        'operation' => substr($operation, 0, 64),
        'exception_class' => get_class($error),
        'http_status' => $httpStatus,
        'context' => $context,
    ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
}

/** @param array|string $dataOrError */
function vayuma_cm_json(bool $ok, $dataOrError, int $status = 200): void
{
    http_response_code($status);
    vayuma_cm_request_id();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    if (!$ok && is_string($dataOrError)) {
        $dataOrError = ['code' => 'server', 'message' => $dataOrError];
    }
    $dataOrError = vayuma_cm_sanitize_response_data($dataOrError);
    if (vayuma_cm_contains_prohibited_reference($dataOrError)) {
        error_log('VAYUMA community response zero-link violation detected');
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => ['code' => 'server', 'message' => 'Response failed safety check.']], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    if ($ok) {
        echo json_encode(['ok' => true, 'data' => $dataOrError], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } else {
        echo json_encode(['ok' => false, 'error' => $dataOrError], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

function vayuma_cm_fail(string $code, string $message, int $status, array $extra = []): void
{
    vayuma_cm_json(false, array_merge(['code' => $code, 'message' => $message], $extra), $status);
}

function vayuma_cm_method(string $method): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        header('Allow: ' . $method);
        vayuma_cm_fail('validation', 'Method not allowed.', 405);
    }
}

/** CSRF for POST: X-CSRF-Token header, or `csrf` body key (sendBeacon). */
function vayuma_cm_require_csrf(): void
{
    $token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($token !== '' && hash_equals((string)($_SESSION['vayuma_csrf'] ?? ''), $token)) {
        return;
    }
    if (!empty($_POST['csrf']) && is_string($_POST['csrf'])
        && hash_equals((string)($_SESSION['vayuma_csrf'] ?? ''), $_POST['csrf'])) {
        return;
    }
    // includes/csrf.php contract (session token via its own key)
    if (function_exists('vayuma_csrf_valid') && vayuma_csrf_valid()) {
        return;
    }
    // 2026-12-15 user fix ("the same photos every time"): navigator.sendBeacon
    // (mark_seen) cannot set headers or form fields — its JSON body carries the
    // token. Without this the view memory never recorded and the zero-repeat
    // shuffle (A3) was dead, replaying the identical feed every login.
    $jtok = vayuma_cm_body_json();
    if (!empty($jtok['csrf']) && is_string($jtok['csrf'])
        && hash_equals((string)($_SESSION['vayuma_csrf'] ?? ''), $jtok['csrf'])) {
        return;
    }
    vayuma_cm_fail('auth_required', 'Invalid CSRF token.', 401);
}

function vayuma_cm_csrf_token(): string
{
    if (empty($_SESSION['vayuma_csrf'])) {
        $_SESSION['vayuma_csrf'] = bin2hex(random_bytes(16));
    }
    return (string)$_SESSION['vayuma_csrf'];
}

/* ------------------------------------------------------------------- auth */

/** Logged-in Vayuma user id (0 when guest). */
function vayuma_cm_user_id(): int
{
    return (int)($_SESSION['user_id'] ?? 0);
}

function vayuma_cm_require_user(): int
{
    $uid = vayuma_cm_user_id();
    if ($uid < 1 || (($_SESSION['logged_in'] ?? false) !== true)) {
        vayuma_cm_fail('auth_required', 'Sign in first.', 401);
    }
    return $uid;
}

/**
 * The caller's community profile row (or null when no handle yet).
 * Server-side only: derived from the session, never from the request body.
 */
/**
 * Community tables present? (2026-12-13: a live DB without the community
 * migrations used to answer HTML 500s, which the app rendered as "You're
 * offline / Couldn't load posts"). Missing tables now answer a clean
 * {ok:false, error:{code:'migrate'}} envelope with setup instructions.
 */
function vayuma_cm_require_tables(mysqli $conn, array $tables = ['community_profiles', 'community_posts', 'community_circles']): void
{
    foreach ($tables as $table) {
        if (!vayuma_cm_table_exists($conn, (string)$table)) {
            vayuma_cm_fail('migrate', 'Community database setup is required (missing table: ' . $table . '). Run the community setup SQL.', 503);
        }
    }
}

function vayuma_cm_profile(mysqli $conn, bool $require = false): ?array
{
    static $cache = false;
    if ($cache !== false) {
        return $cache;
    }
    $uid = vayuma_cm_user_id();
    if ($uid < 1 || !vayuma_cm_table_exists($conn, 'community_profiles')) {
        $cache = null;
    } else {
        $stmt = $conn->prepare('SELECT * FROM community_profiles WHERE user_id = ? LIMIT 1');
        if (!$stmt) {
            $cache = null;
        } else {
            $stmt->bind_param('i', $uid);
            $stmt->execute();
            $res = $stmt->get_result();
            $cache = $res ? ($res->fetch_assoc() ?: null) : null;
            $stmt->close();
        }
    }
    if ($require && $cache === null) {
        vayuma_cm_fail('handle_required', 'Choose your community name first.', 403);
    }
    return $cache;
}

/** Official @Vayuma_VC profile id — looked up, never hard-coded (spec §6). */
function vayuma_cm_vc_profile_id(mysqli $conn): int
{
    static $vc = 0;
    if ($vc > 0) {
        return $vc;
    }
    $stmt = $conn->prepare("SELECT id FROM community_profiles WHERE handle_lc = 'vayuma_vc' LIMIT 1");
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    $vc = (int)($row['id'] ?? 0);
    return $vc;
}

/* ---------------------------------------------------------- rate limiting */

/** Spec §10.2 limits. Returns null when allowed, ['retry_after'=>s] when not. */
function vayuma_cm_rate(mysqli $conn, int $profileId, string $action, int $max, int $windowSeconds): ?array
{
    $windowStart = (int)(floor(time() / $windowSeconds) * $windowSeconds);
    $stmt = $conn->prepare(
        'SELECT n FROM community_rate WHERE profile_id = ? AND action = ? AND window_start = ? LIMIT 1'
    );
    $stmt->bind_param('isi', $profileId, $action, $windowStart);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    $n = (int)($row['n'] ?? 0);
    if ($n >= $max) {
        return ['retry_after' => max(1, ($windowStart + $windowSeconds) - time())];
    }
    $stmt = $conn->prepare(
        'INSERT INTO community_rate (profile_id, action, window_start, n) VALUES (?,?,?,1)
         ON DUPLICATE KEY UPDATE n = n + 1'
    );
    $stmt->bind_param('isi', $profileId, $action, $windowStart);
    $stmt->execute();
    $stmt->close();
    return null;
}

function vayuma_cm_rate_or_fail(mysqli $conn, int $profileId, string $action, int $max, int $windowSeconds): void
{
    $r = vayuma_cm_rate($conn, $profileId, $action, $max, $windowSeconds);
    if ($r !== null) {
        vayuma_cm_fail('rate_limited', 'Too many requests. Try again shortly.', 429, $r);
    }
}

/* ---------------------------------------------------------------- handles */

const VAYUMA_CM_RESERVED = [
    'admin', 'administrator', 'vayuma', 'vayuma_vc', 'official', 'support', 'help',
    'moderator', 'mod', 'staff', 'team', 'kalro', 'ilri', 'cimmyt', 'kephis',
    'pcpb', 'govt', 'government', 'ministry', 'null', 'undefined', 'root', 'system',
];

/** Spec §10.6: ^[a-z][a-z0-9_]{2,19}$, no __, not reserved. */
function vayuma_cm_handle_validate(string $h): ?string
{
    $h = strtolower(trim($h));
    if ($h === '') {
        return 'Enter a name.';
    }
    if (!preg_match('/^[a-z][a-z0-9_]{2,19}$/', $h)) {
        return 'Use 3-20 chars: a-z, 0-9, _ — start with a letter.';
    }
    if (strpos($h, '__') !== false) {
        return 'No double underscores.';
    }
    if (in_array($h, VAYUMA_CM_RESERVED, true)) {
        return 'That name is reserved.';
    }
    return null;
}

/* ------------------------------------------------------- canonical object */

/** Spec §8.1 Post object. $row = community_posts.* + hydration columns. */
/**
 * Media URL for a card (2026-12-22 live incident).
 *
 * Posts written before TiDB media storage saved a bare filesystem path
 * ('uploads/u/2026/12/<sha>.webp'). Render's free tier has an ephemeral disk, so those
 * files are gone and the card rendered a broken image forever — the "my post fails to
 * fetch the image" report. Routing the path through community_image.php means the server
 * decides: real file if it still exists, deterministic placeholder if it does not.
 * Blob-backed URLs ('community_image.php?id=N') and absolute URLs pass through untouched.
 */
function vayuma_cm_media_url(string $raw): string
{
    $path = ltrim(str_replace('\\', '/', trim($raw)), '/');
    if (preg_match('#^uploads(?:/u)?/\d{4}/\d{2}/[a-f0-9]{40}\.(webp|jpe?g|png)$#i', $path)) {
        return 'community_image.php?f=' . rawurlencode($path);
    }
    return $raw;
}

function vayuma_cm_post_object(array $row, array $circleNames, array $accents): array
{
    $handle = (string)($row['author_handle'] ?? '');
    $isOfficial = ((int)($row['is_official'] ?? 0)) === 1;
    $type = (string)($row['post_type'] ?? 'vc_guide');
    return [
        'id' => (int)$row['id'],
        // Deterministic key used by vote/bookmark/hide/report: the artifact
        // lane serves 64-hex sha2 keys, so farmer posts need their own
        // 16-hex key space with the same validation regex (16-64 hex).
        'post_key' => sprintf('%016x', (int)$row['id']),
        'type' => $type,
        'flair' => (string)$row['flair'],
        'circle' => [
            'slug' => (string)$row['circle_slug'],
            'name' => $circleNames[(string)$row['circle_slug']] ?? ucfirst((string)$row['circle_slug']),
            'accent' => $accents[(string)$row['circle_slug']] ?? '#34D399',
        ],
        'author' => [
            'id' => (int)$row['author_id'],
            'handle' => $handle,
            'display_name' => (string)($row['author_display'] ?? $handle),
            'is_official' => $isOfficial,
            'is_following' => ((int)($row['i_follow'] ?? 0)) === 1,
        ],
        'county' => ($row['county_tag'] ?? null) === 'All Kenya' ? null : ($row['county_tag'] ?? null),
        'title' => (string)$row['title'],
        'body' => (string)$row['body'],
        'image' => (($row['image_url'] ?? null) === null || ($row['image_url'] ?? '') === '') ? null : [
            'url' => vayuma_cm_media_url((string)$row['image_url']),
            'w' => $row['image_w'] !== null ? (int)$row['image_w'] : null,
            'h' => $row['image_h'] !== null ? (int)$row['image_h'] : null,
            'color' => $row['image_color'] ?? null,
            'kind' => $row['image_kind'] ?? null,
            'credit' => $row['image_credit'] ?? null,
        ],
        'source' => (($row['source_name'] ?? null) === null) ? null : [
            'name' => (string)$row['source_name'],
            'title' => $row['source_title'] ?? null,
            'url' => $row['source_url'] ?? null,
            'license' => $row['source_license'] ?? null,
            'year' => $row['source_year'] !== null ? (int)$row['source_year'] : null,
        ],
        'score' => (int)$row['score'],
        'my_vote' => (int)($row['my_vote'] ?? 0),
        'comment_count' => (int)$row['comment_count'],
        'saved' => ((int)($row['i_saved'] ?? 0)) === 1,
        'display_time' => vayuma_cm_display_time($type, (string)$row['created_at']),
        'created_at' => (string)$row['created_at'],
        'risk_tier' => (string)$row['risk_tier'],
        'badges' => array_values(array_filter([
            !empty($row['is_recap']) ? 'recap' : null,
            (string)($row['status'] ?? '') === 'pending_review' ? 'pending_review' : null,
        ])),
    ];
}

/**
 * Never fabricated social proof: seeded posts show 'Field Guide' instead of a
 * time (spec §0.6). Alerts/market cards show 'Alert'/'Prices'.
 */
function vayuma_cm_display_time(string $type, string $createdAt): string
{
    if ($type === 'vc_guide') {
        return 'Field Guide';
    }
    if ($type === 'vc_alert') {
        return 'Alert';
    }
    if ($type === 'vc_market') {
        return 'Prices';
    }
    // 2026-12-15 user ("wrong time counter"): created_at is stored in UTC
    // (NOW()/UTC_TIMESTAMP on TiDB) but strtotime() parsed it as the PHP
    // local timezone (Africa/Nairobi) — every "x ago" ran 3 hours ahead of
    // the truth. Parse the naive datetime explicitly as UTC.
    $ts = 0;
    if ($createdAt !== '') {
        try {
            $cmDt = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $createdAt, new \DateTimeZone('UTC'));
            if ($cmDt instanceof \DateTimeImmutable) {
                $ts = $cmDt->getTimestamp();
            }
        } catch (\Throwable $cmTimeErr) {
            $ts = 0;
        }
        if (!$ts) {
            $ts = strtotime($createdAt . ' UTC') ?: 0;
        }
    }
    $d = time() - $ts;
    if ($d < 60) {
        return 'just now';
    }
    if ($d < 3600) {
        return (int)floor($d / 60) . 'm';
    }
    if ($d < 86400) {
        return (int)floor($d / 3600) . 'h';
    }
    if ($d < 172800) {
        return '1d';
    }
    if ($d < 172800 * 2) {
        return '2d';
    }
    return gmdate('j M', $ts);
}

/** Hydrate circle lookup maps (1 query, cached per request). */
function vayuma_cm_circle_maps(mysqli $conn): array
{
    static $maps = null;
    if ($maps !== null) {
        return $maps;
    }
    $names = [];
    $accents = [];
    $res = $conn->query('SELECT slug, name, accent FROM community_circles');
    while ($res && ($r = $res->fetch_assoc())) {
        $names[(string)$r['slug']] = (string)$r['name'];
        $accents[(string)$r['slug']] = (string)$r['accent'];
    }
    $maps = [$names, $accents];
    return $maps;
}

/* ------------------------------------------------------- comment object */

/** Spec §8.2 comment shape (depth<=6 enforced on write). */
function vayuma_cm_comment_object(array $row): array
{
    return [
        'id' => (int)($row['id'] ?? 0),
        'author' => [
            'id' => (int)($row['author_id'] ?? 0),
            'handle' => (string)($row['author_handle'] ?? ''),
            'display_name' => (string)($row['author_display'] ?? ($row['author_handle'] ?? '')),
            'is_official' => ((int)($row['is_official'] ?? 0)) === 1,
        ],
        'body' => (string)($row['body'] ?? ''),
        'score' => (int)($row['score'] ?? 0),
        'my_vote' => (int)($row['my_vote'] ?? 0),
        'depth' => (int)($row['depth'] ?? 0),
        'reply_count' => (int)($row['reply_count'] ?? 0),
        'status' => (string)($row['status'] ?? 'published'),
        'post_title' => $row['post_title'] ?? null,
        'created_at' => (string)($row['created_at'] ?? ''),
        'display_time' => vayuma_cm_display_time('farmer_live', (string)($row['created_at'] ?? '')),
    ];
}

/* ---------------------------------------------------------------- helpers */

function vayuma_cm_body_json(): array
{
    $raw = file_get_contents('php://input') ?: '';
    $j = json_decode($raw, true);
    return is_array($j) ? $j : [];
}

function vayuma_cm_str(array $in, string $key, int $maxLen): string
{
    $v = (string)($in[$key] ?? '');
    $v = trim(str_replace("\0", '', $v));
    return mb_strlen($v) > $maxLen ? mb_substr($v, 0, $maxLen) : $v;
}

/** No links/phones for accounts younger than 3 days (spec §4.9/§10.4). */
function vayuma_cm_link_guard(mysqli $conn, int $profileId, string $text): ?string
{
    $stmt = $conn->prepare('SELECT created_at FROM community_profiles WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $profileId);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    $created = strtotime((string)($row['created_at'] ?? 'now')) ?: time();
    if ((time() - $created) < 3 * 86400) {
        if (preg_match('/https?:\/\/|www\.|\b\d{9,}\b/i', $text)) {
            return 'For safety, links and phone numbers unlock after 3 days.';
        }
    }
    return null;
}
