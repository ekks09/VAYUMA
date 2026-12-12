<?php
if (is_file(__DIR__ . '/env_loader.php')) require_once __DIR__ . '/env_loader.php';
if (!function_exists('vayuma_env')) {
    function vayuma_env(string $key) {
        $v = getenv($key);
        return ($v !== false && trim((string)$v) !== '') ? (string)$v : false;
    }
}
/**
 * Email password reset via Brevo (transactional template, default ID 2, which
 * uses {{ params.reset_url }}).
 *
 * - Reset links never use the request Host header. The base URL comes from
 *   VAYUMA_PUBLIC_URL or Render's RENDER_EXTERNAL_URL and must be https.
 * - Tokens: 32 random bytes, hex-encoded. Only sha256(token) is stored, in
 *   password_reset_tokens. Valid for VAYUMA_RESET_TTL_MINUTES, single use
 *   (used_at), and issuing a new link voids older unused ones.
 * - Deactivated accounts (Staff Access) get no link and cannot use one.
 *   Reset never clears deactivation.
 * - The Brevo API key and provider responses stay server-side. Only an HTTP
 *   status is logged.
 *
 * Env: BREVO_API_KEY (required), BREVO_RESET_TEMPLATE_ID (default 2),
 *      VAYUMA_PUBLIC_URL or RENDER_EXTERNAL_URL, optional BREVO_SENDER_EMAIL /
 *      BREVO_SENDER_NAME (for the "password changed" notice), and
 *      VAYUMA_PASSWORD_RESET_ENABLED=1 to switch the feature on.
 */

// 2026-12-12 security hardening (user: "strengthen link timeout"): reset
// links live 15 minutes (was 45). Env VAYUMA_RESET_TTL_MINUTES may TIGHTEN or
// set within 5-30 minutes only — long-lived reset links are refused.
const VAYUMA_RESET_TTL_MINUTES = 15;
const VAYUMA_RESET_TTL_MIN = 5;
const VAYUMA_RESET_TTL_MAX = 30;

function vayuma_reset_ttl_minutes(): int {
    $env = vayuma_env('VAYUMA_RESET_TTL_MINUTES');
    $ttl = ($env === false || trim((string)$env) === '') ? VAYUMA_RESET_TTL_MINUTES : (int)trim((string)$env);
    if ($ttl < VAYUMA_RESET_TTL_MIN) $ttl = VAYUMA_RESET_TTL_MIN;
    if ($ttl > VAYUMA_RESET_TTL_MAX) $ttl = VAYUMA_RESET_TTL_MAX;
    return $ttl;
}
const VAYUMA_RESET_DISABLED_PREFIX = '!vayuma-disabled:';

/** Server-side recovery settings, or null when reset is unavailable (fails closed). */
function vayuma_recovery_config(): ?array {
    // Recovery is active at all times once Brevo is configured (2026-12-10):
    // the legacy opt-in flag left fresh deployments with recovery silently
    // off. Setting it to exactly '0' remains an explicit emergency stop.
    if (vayuma_env('VAYUMA_PASSWORD_RESET_ENABLED') === '0' || !defined('VAYUMA_SESSION_GUARD_ACTIVE')) return null;
    $key = trim((string)vayuma_env('BREVO_API_KEY'));
    // 2026-12-12: Render dashboard keys arrive pasted with quotes,
    // "Bearer " prefixes or whitespace (config/ai.php lesson) — strip them
    // before the length gate so a set-but-messy key still enables recovery.
    $key = (string)preg_replace('/^(?:Authorization:\s*)?Bearer\s+/i', '', $key);
    $key = (string)preg_replace('/\s+/', '', $key);
    $sender = trim((string)(vayuma_env('BREVO_SENDER_EMAIL') ?: vayuma_env('BREVO_FROM_EMAIL')));
    $senderName = trim((string)(vayuma_env('BREVO_SENDER_NAME') ?: 'VAYUMA TRIX'));
    $templateRaw = vayuma_env('BREVO_RESET_TEMPLATE_ID');
    $templateId = ($templateRaw === false || trim((string)$templateRaw) === '') ? '2' : trim((string)$templateRaw);
    // 2026-12-12 T23: a non-empty but invalid VAYUMA_PUBLIC_URL (e.g. pasted
    // markdown "[https://x](https://x)") used to shadow the valid
    // RENDER_EXTERNAL_URL via `?:` and killed every mail link. First VALID
    // https URL wins; set-but-invalid with no valid fallback still fails closed.
    $url = '';
    foreach (array(vayuma_env('VAYUMA_PUBLIC_URL'), vayuma_env('RENDER_EXTERNAL_URL')) as $urlCandidate) {
        $urlCandidate = rtrim(trim((string)$urlCandidate), '/');
        if ($urlCandidate === '') continue;
        $urlParsed = parse_url($urlCandidate);
        if (is_array($urlParsed) && filter_var($urlCandidate, FILTER_VALIDATE_URL)
            && strtolower($urlParsed['scheme'] ?? '') === 'https' && !empty($urlParsed['host'])) {
            $url = $urlCandidate;
            break;
        }
        if ($url === '') $url = $urlCandidate;
    }

    $parsed = parse_url($url);
    if (strlen($key) < 10 || preg_match('/[\r\n]/', $key) || ($sender !== '' && (!filter_var($sender, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $sender))) || strlen($senderName) > 100 || preg_match('/[\r\n]/', $senderName) || !preg_match('/^[1-9][0-9]{0,8}$/D', $templateId)) return null;
    if (!is_array($parsed) || !filter_var($url, FILTER_VALIDATE_URL) || strtolower($parsed['scheme'] ?? '') !== 'https' || empty($parsed['host']) || isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['query']) || isset($parsed['fragment']) || (isset($parsed['port']) && $parsed['port'] !== 443) || !empty($parsed['path'])) return null;
    return ['key'=>$key, 'sender'=>$sender, 'sender_name'=>$senderName, 'template_id'=>(int)$templateId, 'url'=>$url];
}

/**
 * Client address for rate limits and the token audit column.
 * On Render, Apache only sees the proxy, which is a private address, and the
 * proxy appends the real client as the LAST X-Forwarded-For entry.
 * Earlier entries can be forged by the client, so only the last is trusted,
 * and only when the direct peer is private.
 */
function vayuma_recovery_client_ip(): string {
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $isPrivatePeer = $remote !== '' && filter_var($remote, FILTER_VALIDATE_IP) && !filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    if ($isPrivatePeer) {
        $parts = array_map('trim', explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
        $last = (string)end($parts);
        if ($last !== '' && filter_var($last, FILTER_VALIDATE_IP)) return $last;
    }
    return $remote !== '' && filter_var($remote, FILTER_VALIDATE_IP) ? $remote : 'unknown';
}

/**
 * True when Staff Access has deactivated the account: the locked password
 * prefix, or a recorded deactivation reason in user_account_flags (the table
 * is optional).
 */
function vayuma_recovery_account_deactivated($conn, int $userId, $passwordHash): bool {
    if (is_string($passwordHash) && strncmp($passwordHash, VAYUMA_RESET_DISABLED_PREFIX, strlen(VAYUMA_RESET_DISABLED_PREFIX)) === 0) return true;
    try {
        $stmt = $conn->prepare('SELECT deactivated_reason FROM user_account_flags WHERE user_id=? LIMIT 1');
        if (!$stmt) return false;
        $stmt->bind_param('i', $userId);
        if (!$stmt->execute()) return false;
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $stmt->close();
        return is_array($row) && trim((string)($row['deactivated_reason'] ?? '')) !== '';
    } catch (Throwable $e) {
        return false;
    }
}

/** Shared atomic, database-backed limits; keys contain no raw identifiers. */
function vayuma_recovery_limit($conn, string $scope, string $value, string $key, int $maximum): bool {
    $digest = hash_hmac('sha256', $scope . ':' . $value, $key);
    $stmt = $conn->prepare("INSERT INTO password_reset_limits (scope,subject_hash,window_started_at,attempts) VALUES (?,?,UTC_TIMESTAMP(),1) ON DUPLICATE KEY UPDATE attempts=IF(window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR),1,attempts+1), window_started_at=IF(window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR),UTC_TIMESTAMP(),window_started_at)");
    if (!$stmt) throw new RuntimeException('Limit unavailable');
    $stmt->bind_param('ss',$scope,$digest); if (!$stmt->execute()) throw new RuntimeException('Limit unavailable'); $stmt->close();
    $stmt=$conn->prepare('SELECT attempts FROM password_reset_limits WHERE scope=? AND subject_hash=? LIMIT 1');
    if (!$stmt) throw new RuntimeException('Limit unavailable');
    $stmt->bind_param('ss',$scope,$digest); if (!$stmt->execute()) throw new RuntimeException('Limit unavailable');
    $result=$stmt->get_result(); if (!$result) throw new RuntimeException('Limit unavailable');
    $row=$result->fetch_assoc(); $stmt->close();
    if (!is_array($row) || !isset($row['attempts'])) throw new RuntimeException('Limit unavailable');
    return (int)$row['attempts'] <= $maximum;
}

/** Brevo is accessed over HTTPS; API key and provider responses stay server-side. */
function vayuma_recovery_send(array $config, string $email, string $token): bool {
    // The fragment avoids sending the token in HTTP requests or access logs.
    // Disable Brevo click tracking; link rewriting can still expose the token.
    $link=$config['url'].'/reset_password.php#token='.$token;
    $body=['to'=>[['email'=>$email]], 'templateId'=>$config['template_id'], 'params'=>['reset_url'=>$link]];
    // Explicit sender: template sends fail with a bare 400 when the Brevo
    // template has no sender of its own (fix pinned by auth_recovery_mail).
    if ($config['sender'] !== '') $body['sender']=['name'=>$config['sender_name'],'email'=>$config['sender']];
    return vayuma_recovery_brevo_send($config, $body);
}

function vayuma_recovery_notice(array $config, string $email): bool {
    if ($config['sender'] === '') return false;
    return vayuma_recovery_brevo_send($config, [
        'sender'=>['name'=>$config['sender_name'],'email'=>$config['sender']], 'to'=>[['email'=>$email]],
        'subject'=>'Your VAYUMA TRIX password was changed',
        'textContent'=>'Your VAYUMA TRIX password has been changed. If this was not you, contact VAYUMA TRIX support immediately.',
        'htmlContent'=>'<p>Your VAYUMA TRIX password has been changed.</p><p>If this was not you, contact VAYUMA TRIX support immediately.</p>'
    ]);
}

function vayuma_recovery_brevo_send(array $config, array $body): bool {
    $ch=curl_init('https://api.brevo.com/v3/smtp/email');
    if (!$ch) { error_log('VAYUMA Brevo send failed: client unavailable.'); return false; }
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER=>['accept: application/json','content-type: application/json','api-key: '.$config['key']],
        CURLOPT_POSTFIELDS=>json_encode($body,JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>3]);
    $response=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    $ok = is_string($response) && $status>=200 && $status<300;
    // Status only: never the key, the recipient or the provider's response body.
    if (!$ok) error_log('VAYUMA Brevo send failed: HTTP ' . $status . (isset($body['templateId']) ? ' (template ' . (int)$body['templateId'] . ')' : ''));
    return $ok;
}
