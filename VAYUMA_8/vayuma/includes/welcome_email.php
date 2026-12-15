<?php
if (is_file(__DIR__ . '/env_loader.php')) require_once __DIR__ . '/env_loader.php';
if (!function_exists('vayuma_env')) {
    function vayuma_env(string $key) {
        $v = getenv($key);
        return ($v !== false && trim((string)$v) !== '') ? (string)$v : false;
    }
}
/** VAYUMA — Welcome email via Brevo (same provider as password reset).
 *
 * Sends a welcome message after a new account is created or claimed.
 * Email-only communication: no SMS is used here.
 *
 * Env: BREVO_API_KEY and a Brevo-verified BREVO_SENDER_EMAIL (required), BREVO_SENDER_NAME,
 *      VAYUMA_PUBLIC_URL or RENDER_EXTERNAL_URL (must be https),
 *      VAYUMA_WELCOME_EMAIL_ENABLED=0 as an emergency stop.
 *
 * Fails closed: if Brevo isn't configured, config returns null and no email
 * is sent — the account still works normally.
 */

function vayuma_welcome_config(): ?array
{
    // Active at all times once Brevo is configured (2026-12-10); setting the
    // legacy VAYUMA_WELCOME_EMAIL_ENABLED flag to exactly '0' is an emergency stop.
    if (vayuma_env('VAYUMA_WELCOME_EMAIL_ENABLED') === '0') {
        return null;
    }
    $key = trim((string)vayuma_env('BREVO_API_KEY'));
    if (strlen($key) >= 2 && (($key[0] === '"' && substr($key, -1) === '"') || ($key[0] === "'" && substr($key, -1) === "'"))) {
        $key = substr($key, 1, -1);
    }
    $key = (string)preg_replace('/^(?:Authorization:\s*)?Bearer\s+/i', '', trim($key));
    $key = (string)preg_replace('/\s+/', '', $key);
    $sender = trim((string)(vayuma_env('BREVO_SENDER_EMAIL') ?: vayuma_env('BREVO_FROM_EMAIL')));
    $senderName = trim((string)(vayuma_env('BREVO_SENDER_NAME') ?: 'VAYUMA TRIX'));
    $url = rtrim(trim((string)(vayuma_env('VAYUMA_PUBLIC_URL') ?: vayuma_env('RENDER_EXTERNAL_URL'))), '/');
    $parsed = parse_url($url);
    if (strlen($key) < 10
        || preg_match('/[\r\n]/', $key)
        || $sender === ''
        || !filter_var($sender, FILTER_VALIDATE_EMAIL)
        || preg_match('/[\r\n]/', $sender)
        || strlen($senderName) > 100
        || preg_match('/[\r\n]/', $senderName)
    ) {
        return null;
    }
    if (!is_array($parsed)
        || !filter_var($url, FILTER_VALIDATE_URL)
        || strtolower($parsed['scheme'] ?? '') !== 'https'
        || empty($parsed['host'])
        || isset($parsed['user'])
        || isset($parsed['pass'])
        || isset($parsed['query'])
        || isset($parsed['fragment'])
        || (isset($parsed['port']) && $parsed['port'] !== 443)
        || !empty($parsed['path'])
    ) {
        return null;
    }

    return [
        'key' => $key,
        'sender' => $sender,
        'sender_name' => $senderName,
        'url' => $url,
    ];
}

function vayuma_welcome_send(array $config, string $email, string $name): bool
{
    $link = $config['url'] . '/login.php';
    $safeName = htmlspecialchars((string)$name, ENT_QUOTES, 'UTF-8');
    $safeLink = htmlspecialchars($link, ENT_QUOTES, 'UTF-8');

    $body = [
        'sender' => ['name' => $config['sender_name'], 'email' => $config['sender']],
        'to' => [['email' => $email]],
        'subject' => 'Welcome to VAYUMA TRIX — your account is ready',
        'textContent' => "Welcome to VAYUMA TRIX, $safeName. Your account is ready. Sign in with your email and password to activate your plan and start: $safeLink",
        'htmlContent' => '<p>Welcome to VAYUMA TRIX, ' . $safeName . '.</p>'
            . '<p>Your account is ready. Sign in with your email and password to activate your plan and start farming.</p>'
            . '<p><a href="' . $safeLink . '">Sign in to VAYUMA TRIX</a></p>',
    ];

    return vayuma_welcome_brevo_send($config, $body);
}

function vayuma_welcome_brevo_send(array $config, array $body): bool
{
    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    if (!$ch) {
        error_log('VAYUMA welcome email send failed: client unavailable.');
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
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
    ]);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $transportError = curl_error($ch);
    curl_close($ch);

    $ok = is_string($response) && $status >= 200 && $status < 300;
    if (!$ok) {
        // Do not log secrets, recipient, or provider payload; the transport
        // class is enough to distinguish network/TLS from Brevo HTTP rejection.
        error_log('VAYUMA welcome email send failed: HTTP ' . $status . ($transportError !== '' ? ' (transport error)' : ''));
    }
    return $ok;
}
