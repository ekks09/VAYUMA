<?php
if (is_file(__DIR__ . '/env_loader.php')) require_once __DIR__ . '/env_loader.php';
if (!function_exists('vayuma_env')) {
    function vayuma_env(string $key) {
        $v = getenv($key);
        return ($v !== false && trim((string)$v) !== '') ? (string)$v : false;
    }
}
/** VAYUMA — Email OTP (one-time password) for password reset and email-verified actions.
 *
 * Sends a 6-digit numeric code by email (Brevo, same provider as password reset).
 * Only sha256(code) is stored; codes are single-use and time-limited.
 *
 * Env: BREVO_API_KEY (required), BREVO_SENDER_EMAIL, BREVO_SENDER_NAME,
 *      VAYUMA_PUBLIC_URL or RENDER_EXTERNAL_URL (https),
 *      VAYUMA_OTP_ENABLED=1 to switch the feature on,
 *      VAYUMA_OTP_TTL_MINUTES (default 10).
 *
 * 2026-12-12 (user order): a 6-digit code must generate for every onboarding
 * / recovery email validation whenever Brevo is configured. The public URL
 * is optional, but OTP delivery needs a Brevo-verified sender either in
 * BREVO_SENDER_EMAIL/BREVO_FROM_EMAIL or on the configured OTP template.
 * Deriving no-reply@ from a public hostname does not verify that sender.
 */

// 2026-12-12 security hardening: 5-minute codes (was 10).
const VAYUMA_OTP_TTL_MINUTES_DEFAULT = 5;
const VAYUMA_OTP_MAX_ATTEMPTS_PER_HOUR = 5;
const VAYUMA_OTP_CODE_LENGTH = 6;

/** OTP settings, or null when OTP is unavailable (fails closed). */
function vayuma_otp_config(): ?array
{
    // Active at all times once Brevo is configured (2026-12-10); setting the
    // legacy VAYUMA_OTP_ENABLED flag to exactly '0' is an emergency stop.
    if (vayuma_env('VAYUMA_OTP_ENABLED') === '0') return null;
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
    $templateRaw = vayuma_env('BREVO_OTP_TEMPLATE_ID');
    $templateId = ($templateRaw === false || trim((string)$templateRaw) === '') ? null : trim((string)$templateRaw);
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

    $ttl = (int)(vayuma_env('VAYUMA_OTP_TTL_MINUTES') ?: VAYUMA_OTP_TTL_MINUTES_DEFAULT);
    if ($ttl < 2 || $ttl > 15) $ttl = VAYUMA_OTP_TTL_MINUTES_DEFAULT;  // hard cap 15 min
    $parsed = parse_url($url);
    if (strlen($key) < 10 || preg_match('/[\r\n]/', $key)
        || ($sender !== '' && (!filter_var($sender, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $sender)))
        || ($templateId !== null && !preg_match('/^[1-9][0-9]{0,8}$/D', $templateId))
        || strlen($senderName) > 100 || preg_match('/[\r\n]/', $senderName)
    ) {
        return null;
    }
    // Inline OTP requires an explicitly verified sender. If a Brevo OTP
    // template is configured, it may use the verified sender stored on that
    // template; never invent a hostname-derived no-reply address.
    if ($sender === '' && !($templateId !== null && $url !== '')) return null;
    if ($url !== '') {
        if (!is_array($parsed) || !filter_var($url, FILTER_VALIDATE_URL)
            || strtolower($parsed['scheme'] ?? '') !== 'https' || empty($parsed['host'])
            || isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['query'])
            || isset($parsed['fragment']) || (isset($parsed['port']) && $parsed['port'] !== 443)
            || !empty($parsed['path'])
        ) {
            return null;
        }
    }
    return ['key' => $key, 'sender' => $sender, 'sender_name' => $senderName, 'url' => $url, 'ttl' => $ttl, 'template_id' => $templateId];
}

/** 6-digit zero-padded numeric code. */
function vayuma_otp_generate_code(int $length = VAYUMA_OTP_CODE_LENGTH): string
{
    $min = str_repeat('0', $length - 1) . '1';
    $max = str_repeat('9', $length);
    $code = (string)random_int((int)$min, (int)$max);
    return str_pad($code, $length, '0', STR_PAD_LEFT);
}

/** Hash of a code (never stored plaintext). */
function vayuma_otp_hash_code(string $code): string
{
    return hash('sha256', 'vayuma-otp-v1:' . $code);
}

/** Email digest for storage (no raw addresses in the DB). */
function vayuma_otp_email_hash(string $email, string $key): string
{
    return hash_hmac('sha256', 'otp:' . strtolower(trim($email)), $key);
}

/** Rate-limit check for OTP requests (per email hash, per hour). */
function vayuma_otp_rate_ok($conn, string $emailHash, string $key): bool
{
    $digest = hash_hmac('sha256', 'otp:limit:' . $emailHash, $key);
    $stmt = $conn->prepare("INSERT INTO otp_rate_limits (subject_hash, window_started_at, attempts)
                            VALUES (?, UTC_TIMESTAMP(), 1)
                            ON DUPLICATE KEY UPDATE attempts=IF(window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR), 1, attempts+1),
                            window_started_at=IF(window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR), UTC_TIMESTAMP(), window_started_at)");
    if (!$stmt) throw new RuntimeException('OTP rate limit unavailable');
    $stmt->bind_param('s', $digest);
    if (!$stmt->execute()) throw new RuntimeException('OTP rate limit unavailable');
    $stmt->close();
    $stmt = $conn->prepare('SELECT attempts FROM otp_rate_limits WHERE subject_hash=? LIMIT 1');
    if (!$stmt) throw new RuntimeException('OTP rate limit unavailable');
    $stmt->bind_param('s', $digest);
    if (!$stmt->execute()) throw new RuntimeException('OTP rate limit unavailable');
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($row) || !isset($row['attempts'])) throw new RuntimeException('OTP rate limit unavailable');
    return (int)$row['attempts'] <= VAYUMA_OTP_MAX_ATTEMPTS_PER_HOUR;
}

/** Create (or replace) an OTP for an email + purpose. Returns the plain code only in memory; stores the hash. */
function vayuma_otp_create($conn, string $email, string $purpose, array $config): ?string
{
    $emailHash = vayuma_otp_email_hash($email, $config['key']);
    if (!vayuma_otp_rate_ok($conn, $emailHash, $config['key'])) return null;
    $code = vayuma_otp_generate_code();
    $codeHash = vayuma_otp_hash_code($code);
    $expires = date('Y-m-d H:i:s', time() + ($config['ttl'] * 60));
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (!$conn->begin_transaction()) throw new RuntimeException('OTP create unavailable');
    try {
        // Void previous unused codes for this email + purpose.
        $stmt = $conn->prepare("UPDATE otp_codes SET used_at = UTC_TIMESTAMP() WHERE email_hash=? AND purpose=? AND used_at IS NULL");
        if (!$stmt) throw new RuntimeException('OTP create unavailable');
        $stmt->bind_param('ss', $emailHash, $purpose);
        if (!$stmt->execute()) throw new RuntimeException('OTP create unavailable');
        $stmt->close();
        $stmt = $conn->prepare("INSERT INTO otp_codes (email_hash, purpose, code_hash, expires_at, request_ip)
                                VALUES (?, ?, ?, ?, ?)");
        if (!$stmt) throw new RuntimeException('OTP create unavailable');
        $stmt->bind_param('sssss', $emailHash, $purpose, $codeHash, $expires, $ip);
        if (!$stmt->execute()) throw new RuntimeException('OTP create unavailable');
        $stmt->close();
        if (!$conn->commit()) throw new RuntimeException('OTP create unavailable');
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        throw $e;
    }
    return $code;
}

/** Verify and consume an OTP. Returns true on success, throws DomainException on failure. */
function vayuma_otp_verify($conn, string $email, string $code, string $purpose, array $config): bool
{
    $emailHash = vayuma_otp_email_hash($email, $config['key']);
    $codeHash = vayuma_otp_hash_code($code);
    $stmt = $conn->prepare("SELECT id, code_hash, expires_at, used_at FROM otp_codes
                            WHERE email_hash=? AND purpose=? AND used_at IS NULL
                            ORDER BY created_at DESC LIMIT 1");
    if (!$stmt) throw new RuntimeException('OTP verify unavailable');
    $stmt->bind_param('ss', $emailHash, $purpose);
    if (!$stmt->execute()) throw new RuntimeException('OTP verify unavailable');
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) throw new DomainException('Invalid or expired code.');
    if ((int)($row['used_at'] !== null)) throw new DomainException('Code already used.');
    if (strtotime((string)$row['expires_at']) <= time()) {
        $stmt = $conn->prepare('UPDATE otp_codes SET used_at = UTC_TIMESTAMP() WHERE id=?');
        if ($stmt) { $stmt->bind_param('i', (int)$row['id']); $stmt->execute(); $stmt->close(); }
        throw new DomainException('Code has expired. Request a new one.');
    }
    if (!hash_equals($row['code_hash'], $codeHash)) {
        // 2026-12-12 hardening: one wrong guess consumes the code (6-digit
        // codes must not be brute-forceable). The user simply requests a new one.
        $stmt = $conn->prepare('UPDATE otp_codes SET used_at = UTC_TIMESTAMP() WHERE id=?');
        if ($stmt) { $stmt->bind_param('i', (int)$row['id']); $stmt->execute(); $stmt->close(); }
        throw new DomainException('Invalid code. Request a new one.');
    }
    $stmt = $conn->prepare('UPDATE otp_codes SET used_at = UTC_TIMESTAMP() WHERE id=?');
    if (!$stmt) throw new RuntimeException('OTP verify unavailable');
    $stmt->bind_param('i', (int)$row['id']);
    if (!$stmt->execute()) throw new RuntimeException('OTP verify unavailable');
    $stmt->close();
    return true;
}

/** Build the same OTP payload used by production and admin diagnostics. */
function vayuma_otp_message_payload(array $config, string $email, string $code, string $purpose, string $name = ''): array
{
    $ttl = (int)($config['ttl'] ?? VAYUMA_OTP_TTL_MINUTES_DEFAULT);
    $purposeLabels = ['password_reset' => 'password reset', 'registration' => 'account registration'];
    $purposeLabel = $purposeLabels[$purpose] ?? ucfirst(str_replace('_', ' ', $purpose));
    $verifyUrl = rtrim((string)$config['url'], '/') . '/verify_otp.php';
    $subject = 'Your VAYUMA TRIX ' . $purposeLabel . ' code';
    $safeName = mb_substr(trim($name), 0, 100);
    $senderEmail = trim((string)($config['sender'] ?? ''));
    $sender = $senderEmail !== '' ? ['name' => $config['sender_name'], 'email' => $senderEmail] : null;

    // A configured Brevo template may supply its own sender. Do not override
    // it with an empty sender object; an explicit configured sender wins.
    if ($config['template_id'] !== null && $config['url'] !== '') {
        $body = [
            'to' => [['email' => $email]],
            'templateId' => (int)$config['template_id'],
            'params' => [
                'name' => $safeName, 'action' => $purposeLabel, 'otp' => $code,
                'expiry_minutes' => (string)$ttl, 'verify_url' => $verifyUrl,
            ],
        ];
        if ($sender !== null) $body['sender'] = $sender;
        return $body;
    }

    $safeCode = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');
    $safePurpose = htmlspecialchars($purposeLabel, ENT_QUOTES, 'UTF-8');
    $body = [
        'to' => [['email' => $email]], 'subject' => $subject,
        'textContent' => "Your VAYUMA TRIX $purposeLabel code is $code. It expires in $ttl minutes. If you didn't request this, ignore this email.",
        'htmlContent' => '<p>Your VAYUMA TRIX <strong>' . $safePurpose . '</strong> code is:</p>'
            . '<h1 style="font-size:28px;letter-spacing:8px;">' . $safeCode . '</h1>'
            . '<p>It expires in <strong>' . $ttl . ' minutes</strong>.</p>'
            . '<p>If you didn’t request this, you can safely ignore this email.</p>',
    ];
    if ($sender !== null) $body['sender'] = $sender;
    return $body;
}

/** Send a six-digit code through Brevo, template-first with inline fallback. */
function vayuma_otp_send(array $config, string $email, string $code, string $purpose, string $name = ''): bool
{
    $body = vayuma_otp_message_payload($config, $email, $code, $purpose, $name);
    return vayuma_otp_brevo_send($config, $body, 'Your VAYUMA TRIX ' . ucfirst(str_replace('_', ' ', $purpose)) . ' code');
}

/**
 * Post one Brevo payload. When a template send fails (missing template id,
 * template inactive, Brevo rejecting editor-polluted templates, slow network),
 * retry once with an inline HTML mail carrying the same params — the code
 * always reaches the farmer (2026-12-13 onboarding order).
 */
function vayuma_otp_brevo_send(array $config, array $body, string $subject = ''): bool
{
    if (vayuma_otp_brevo_post($config, $body)) return true;
    if (isset($body['templateId'])) {
        $fallback = vayuma_otp_inline_mail($config, $body, $subject);
        if ($fallback !== null) return vayuma_otp_brevo_post($config, $fallback);
    }
    return false;
}

/** Build the inline-HTML fallback mail from a template payload's params. */
function vayuma_otp_inline_mail(array $config, array $body, string $subject): ?array
{
    $params = is_array($body['params'] ?? null) ? $body['params'] : [];
    $code = (string)($params['otp'] ?? '');
    if ($code === '' || !is_array($body['sender'] ?? null) || trim((string)($body['sender']['email'] ?? '')) === '') return null;
    $action = (string)($params['action'] ?? 'verification');
    $name = trim((string)($params['name'] ?? ''));
    $ttl = (string)($params['expiry_minutes'] ?? '15');
    $verifyUrl = (string)($params['verify_url'] ?? '');
    $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $greeting = $name !== '' ? 'Hello ' . $h($name) . ',' : 'Hello there,';
    $cta = $verifyUrl !== ''
        ? '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 22px 0;"><tr><td align="center" style="background:#10b981;border-radius:8px;"><a href="' . $h($verifyUrl) . '" style="display:inline-block;padding:11px 22px;font-size:13px;font-weight:700;color:#06110b;text-decoration:none;">Open VAYUMA TRIX</a></td></tr></table>'
        : '';
    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"></head>'
        . '<body style="margin:0;padding:0;background:#0b130e;font-family:Arial,Helvetica,sans-serif;color:#e5e7eb;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#0b130e;padding:28px 14px;"><tr><td align="center">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:480px;background:#111c16;border:1px solid #1f3529;border-radius:12px;overflow:hidden;">'
        . '<tr><td style="padding:24px 30px 18px;border-bottom:1px solid #1f3529;"><span style="font-size:20px;font-weight:800;letter-spacing:1.5px;color:#10b981;">VAYUMA TRIX</span><span style="display:inline-block;margin-left:8px;font-size:11px;font-weight:600;letter-spacing:0.8px;color:#fbbf24;background:#29210e;padding:3px 8px;border-radius:4px;">Security</span></td></tr>'
        . '<tr><td style="padding:30px;">'
        . '<p style="margin:0 0 12px;font-size:16px;line-height:24px;color:#f9fafb;font-weight:600;">' . $greeting . '</p>'
        . '<p style="margin:0 0 22px;font-size:14px;line-height:22px;color:#9ca3af;">Use this one-time code to complete your ' . $h($action) . ' on VAYUMA TRIX. Enter it in the app to proceed.</p>'
        . '<div style="background:#09100c;border:1.5px dashed #10b981;border-radius:10px;padding:22px 16px;margin:0 0 22px;text-align:center;">'
        . '<div style="font:700 11px/16px Arial,Helvetica,sans-serif;letter-spacing:1.2px;color:#10b981;margin-bottom:8px;">ONE-TIME PASSCODE</div>'
        . '<div style="font-family:\'Courier New\',Courier,monospace;font-size:30px;font-weight:700;letter-spacing:5px;color:#fbbf24;user-select:all;-webkit-user-select:all;">' . $h($code) . '</div></div>'
        . $cta
        . '<p style="margin:0 0 10px;font-size:13px;line-height:20px;color:#d1d5db;">This code expires in <strong style="color:#f9fafb;">' . $h($ttl) . ' minutes</strong>. For your security, do not share it with anyone.</p>'
        . '<p style="margin:0;font-size:13px;line-height:20px;color:#6b7280;">If you did not request this code, please ignore this message. Your VAYUMA TRIX account remains secure.</p>'
        . '</td></tr>'
        . '<tr><td style="padding:20px 30px;background:#09100c;border-top:1px solid #1f3529;"><p style="margin:0;font-size:12px;line-height:18px;color:#6b7280;">VAYUMA TRIX Security Notification &bull; Automated message, please do not reply.</p></td></tr>'
        . '</table></td></tr></table></body></html>';
    return [
        'sender' => $body['sender'],
        'to' => is_array($body['to'] ?? null) ? $body['to'] : [],
        'subject' => $subject !== '' ? $subject : 'Your VAYUMA TRIX code',
        'htmlContent' => $html,
    ];
}

function vayuma_otp_brevo_post(array $config, array $body): bool
{
    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    if (!$ch) {
        error_log('VAYUMA OTP send failed: client unavailable.');
        return false;
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => [
            'accept: application/json',
            'content-type: application/json',
            'api-key: ' . $config['key'],
        ],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        // 2026-12-13: 2/3s timeouts were cutting template sends off mid-flight —
        // the root cause of farmers never receiving onboarding OTP emails.
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
    ]);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $ok = is_string($response) && $status >= 200 && $status < 300;
    if (!$ok) error_log('VAYUMA OTP send failed: HTTP ' . $status);
    return $ok;
}

/** Debug variant used by the authorized admin delivery check. */
function vayuma_otp_brevo_post_debug(array $config, array $body): array
{
    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    if (!$ch) return [false, 0, 'HTTP client unavailable'];
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => ['accept: application/json', 'content-type: application/json', 'api-key: ' . $config['key']],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
    ]);
    $response = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $transportError = curl_error($ch); curl_close($ch);
    $ok = is_string($response) && $status >= 200 && $status < 300;
    $snippet = is_string($response) ? substr((string)preg_replace('/\\s+/', ' ', $response), 0, 300) : '';
    if (!is_string($response) && $transportError !== '') $snippet = 'Transport error: ' . substr((string)preg_replace('/[\\r\\n\\t]+/', ' ', $transportError), 0, 180);
    return [$ok, $status, $snippet];
}
