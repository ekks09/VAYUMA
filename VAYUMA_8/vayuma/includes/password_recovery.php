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
    // Render values are sometimes pasted with matching outer quotes or an
    // Authorization/Bearer prefix. Normalize formatting only; never log it.
    if (strlen($key) >= 2 && (($key[0] === '"' && substr($key, -1) === '"') || ($key[0] === "'" && substr($key, -1) === "'"))) {
        $key = substr($key, 1, -1);
    }
    $key = (string)preg_replace('/^(?:Authorization:\s*)?Bearer\s+/i', '', trim($key));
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
    if (vayuma_recovery_brevo_post($config, $body)) return true;
    // 2026-12-13 (user report: "none of them work"): template sends fail when
    // the account's template id is wrong, inactive, or its variables changed.
    // Fall back to an inline HTML mail carrying the same params so the farmer
    // still receives the link/code whenever Brevo itself is reachable.
    if (!isset($body['templateId']) || !isset($body['params']) || !is_array($body['params'])) return false;
    return vayuma_recovery_brevo_post($config, vayuma_recovery_inline_mail($config, $body));
}

/** Inline HTML fallback for a broken/missing Brevo template. Same params. */
function vayuma_recovery_inline_mail(array $config, array $body): array {
    $p = $body['params'];
    $site = 'VAYUMA TRIX';
    // 2026-12-13 (user: "Brevo never sends"): when BREVO_SENDER_EMAIL is unset
    // the inline fallback used to post an EMPTY sender and Brevo rejected it.
    // Derive a deterministic no-reply sender from the public host instead.
    $senderEmail = (string)($config['sender'] ?? '');
    if ($senderEmail === '') {
        $host = (string)(parse_url((string)($config['url'] ?? ''), PHP_URL_HOST) ?: 'vayuma.app');
        $senderEmail = 'no-reply@' . $host;
    }
    $out = [
        'to' => $body['to'],
        'sender' => $body['sender'] ?? ['name' => $config['sender_name'], 'email' => $senderEmail],
    ];
    $wrap = static function (string $title, string $inner) use ($site): string {
        return '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f3f6f4;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f6f4;padding:28px 14px;"><tr><td align="center">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border:1px solid #e2e8e4;border-radius:10px;overflow:hidden;">'
            . '<tr><td style="background:#14532d;padding:20px 24px;font-size:20px;font-weight:700;color:#ffffff;">' . $site . '</td></tr>'
            . '<tr><td style="padding:26px 24px;font-size:15px;line-height:1.6;"><h1 style="margin:0 0 12px;font-size:20px;line-height:1.3;color:#111827;">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>' . $inner . '</td></tr>'
            . '<tr><td style="background:#f9fafb;padding:14px 24px;border-top:1px solid #e5e7eb;font-size:12px;color:#6b7280;">Sent by <strong>' . $site . '</strong> &bull; Automated security notification</td></tr>'
            . '</table></td></tr></table></body></html>';
    };
    if (isset($p['reset_url'])) {
        $url = htmlspecialchars((string)$p['reset_url'], ENT_QUOTES, 'UTF-8');
        $out['subject'] = 'Reset your ' . $site . ' password';
        $out['textContent'] = 'Reset your password: ' . $p['reset_url'];
        $out['htmlContent'] = $wrap('Reset your password', '<p>We received a request to reset the password for your account.</p>'
            . '<p style="margin:18px 0;"><a href="' . $url . '" style="display:inline-block;padding:12px 22px;background:#15803d;color:#ffffff;font-weight:700;text-decoration:none;border-radius:6px;">Reset Password</a></p>'
            . '<p style="font-size:13px;color:#4b5563;word-break:break-all;">Button not working? Copy this link into your browser:<br><a href="' . $url . '" style="color:#15803d;">' . $url . '</a></p>'
            . '<p style="font-size:13px;color:#6b7280;">If you did not request a password reset, you can safely ignore this email.</p>');
        return $out;
    }
    if (isset($p['otp'])) {
        $code = htmlspecialchars((string)$p['otp'], ENT_QUOTES, 'UTF-8');
        $mins = htmlspecialchars((string)($p['expiry_minutes'] ?? '10'), ENT_QUOTES, 'UTF-8');
        $out['subject'] = 'Your ' . $site . ' verification code';
        $out['textContent'] = 'Your verification code is ' . $p['otp'] . '. It expires in ' . $mins . ' minutes.';
        $out['htmlContent'] = $wrap('Your verification code', '<p>Use this code to complete your ' . htmlspecialchars((string)($p['action'] ?? 'verification'), ENT_QUOTES, 'UTF-8') . ':</p>'
            . '<p style="font:700 30px/1.2 \'Courier New\',monospace;letter-spacing:6px;background:#f7fef9;border:1.5px dashed #15803d;border-radius:10px;padding:18px;text-align:center;">' . $code . '</p>'
            . '<p style="font-size:13px;">This code expires in <strong>' . $mins . ' minutes</strong>. Do not share it with anyone.</p>'
            . '<p style="font-size:13px;color:#6b7280;">If you did not request this code, you can safely ignore this email.</p>');
        return $out;
    }
    return $body;
}

/** Debug variant: [ok, http status, response snippet] — used by the admin
 *  delivery test so provider failures are visible instead of silent. */
function vayuma_recovery_brevo_post_debug(array $config, array $body): array {
    $ch=curl_init('https://api.brevo.com/v3/smtp/email');
    if (!$ch) return [false, 0, 'HTTP client unavailable'];
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER=>['accept: application/json','content-type: application/json','api-key: '.$config['key']],
        CURLOPT_POSTFIELDS=>json_encode($body,JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15]);
    $response=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$transportError=curl_error($ch);curl_close($ch);
    $ok = is_string($response) && $status>=200 && $status<300;
    $snippet = is_string($response) ? substr(preg_replace('/\s+/', ' ', $response), 0, 300) : '';
    if (!is_string($response) && $transportError !== '') $snippet = 'Transport error: ' . substr(preg_replace('/[\r\n\t]+/', ' ', $transportError), 0, 180);
    return [$ok, $status, $snippet];
}

/** Brevo is accessed over HTTPS; API key and provider responses stay server-side. */
function vayuma_recovery_brevo_post(array $config, array $body): bool {
    [$ok, $status, $snippet] = vayuma_recovery_brevo_post_debug($config, $body);
    // Status only: never the key, the recipient or the provider's response body.
    if (!$ok) error_log('VAYUMA Brevo send failed: HTTP ' . $status . (isset($body['templateId']) ? ' (template ' . (int)$body['templateId'] . ')' : ''));
    return $ok;
}
