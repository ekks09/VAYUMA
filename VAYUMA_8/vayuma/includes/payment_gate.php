<?php
/**
 * Paystack configuration and processing gates.
 * New transaction initialization is explicit opt-in. Verification/webhooks
 * remain available with valid credentials when new checkout is paused so an
 * already charged transaction can still be reconciled.
 */

/**
 * Operator-configured marketplace platform fee in basis points.
 *
 * The value is an intentional per-environment commercial setting (staging
 * blueprint: 200 = 2%; production: 299 = 2.99%). It must be an explicit
 * integer within the split library's supported range (0–3000 bps); anything
 * missing, malformed, negative or out of range returns null and fails the
 * configuration gate closed. Whitespace around the value is tolerated.
 */
function vayuma_marketplace_fee_bps(): ?int
{
    $raw = getenv('PAYSTACK_MARKETPLACE_FEE_BPS');
    if ($raw === false || !preg_match('/^\s*\d{1,4}\s*$/', (string)$raw)) {
        return null;
    }
    $bps = (int)$raw;
    return ($bps >= 0 && $bps <= 3000) ? $bps : null;
}

/** Human-readable fee label for operator/buyer copy (never a secret). */
function vayuma_marketplace_fee_label(): string
{
    $bps = vayuma_marketplace_fee_bps();
    return $bps === null ? 'the configured platform fee' : number_format($bps / 100, 2) . '%';
}

/**
 * The checkout payment methods this environment actually enables, read from
 * PAYSTACK_CHECKOUT_CHANNELS (the same allowlist the configuration gate
 * validates). Human-readable channel names only — never keys, URLs or secrets.
 * Returns [] when nothing (or nothing valid) is configured; callers fall back
 * to generic copy instead of inventing methods.
 */
function vayuma_checkout_methods(): array
{
    static $cached = null;
    if ($cached !== null) return $cached;
    $labels = [
        'card' => 'Card (Visa, Mastercard, Verve)',
        'bank' => 'Bank transfer',
        'bank_account' => 'Bank account',
        'ussd' => 'USSD',
        'mobile_money' => 'Mobile money (M-Pesa)',
        'qr' => 'QR code',
        'paylater' => 'Pay later',
    ];
    $valid = array_keys($labels);
    $raw = trim((string)(getenv('PAYSTACK_CHECKOUT_CHANNELS') ?: ''));
    $out = [];
    if ($raw !== '') {
        foreach (array_map('trim', explode(',', $raw)) as $channel) {
            if (isset($labels[$channel]) && !in_array($labels[$channel], $out, true)) {
                $out[] = $labels[$channel];
            }
        }
    }
    // $valid is referenced to keep the allowlist explicit and greppable.
    unset($valid);
    return $cached = $out;
}

/**
 * One-line sentence fragment listing the enabled checkout methods
 * ("Card (Visa, Mastercard, Verve) · Mobile money (M-Pesa) · Bank transfer"),
 * or '' when no methods are configured.
 */
function vayuma_checkout_methods_label(): string
{
    return implode(' · ', vayuma_checkout_methods());
}

/**
 * Named, value-free readiness report for health diagnostics.
 *
 * Every entry is a boolean derived from the environment (the production
 * source of truth) — no configuration values, key prefixes or URLs are ever
 * returned. `ready` is kept equivalent to vayuma_payment_configuration_ready()
 * by tests; `payments_enabled` and `processing` mirror the processing gate.
 */
function vayuma_payment_readiness_report(): array
{
    $app = strtolower(trim((string)getenv('APP_ENV')));
    $appValid = in_array($app, ['production', 'staging', 'development', 'local', 'test'], true);
    $requiredMode = $app === 'production' ? 'live' : 'test';

    $paystackEnvRaw = getenv('PAYSTACK_ENV');
    $paystackEnv = $paystackEnvRaw === false ? '' : strtolower(trim((string)$paystackEnvRaw));
    $modeMatch = $appValid && $paystackEnv === $requiredMode;

    $secret = trim((string)(getenv('PAYSTACK_SECRET_KEY') ?: ''));
    $secretPresent = $secret !== '' && !str_starts_with($secret, 'YOUR_');
    $secretPrefixOk = $secretPresent
        && str_starts_with($secret, $requiredMode === 'live' ? 'sk_live_' : 'sk_test_');

    $public = trim((string)(getenv('PAYSTACK_PUBLIC_KEY') ?: ''));
    $publicOk = $public === '' || str_starts_with($public, 'YOUR_')
        || str_starts_with($public, $requiredMode === 'live' ? 'pk_live_' : 'pk_test_');

    $currencyOk = strtoupper(trim((string)(getenv('PAYSTACK_CURRENCY') ?: ''))) === 'KES';
    $capabilitiesOk = trim((string)(getenv('PAYSTACK_CAPABILITIES_CONFIRMED') ?: '')) === '1';

    $validChannels = ['card', 'bank', 'ussd', 'mobile_money', 'qr', 'bank_account', 'paylater'];
    $channelsRaw = trim((string)(getenv('PAYSTACK_CHECKOUT_CHANNELS') ?: ''));
    $channels = array_values(array_unique(array_filter(array_map('trim', explode(',', $channelsRaw)))));
    $channelsOk = $channels !== [] && array_diff($channels, $validChannels) === [];

    $httpsOk = static function (string $name): bool {
        $url = trim((string)(getenv($name) ?: ''));
        if (filter_var($url, FILTER_VALIDATE_URL) === false) return false;
        $parts = parse_url($url);
        return is_array($parts)
            && strtolower((string)($parts['scheme'] ?? '')) === 'https'
            && !empty($parts['host']);
    };

    $checks = [
        'app_env_valid' => $appValid,
        'paystack_env_matches_app' => $modeMatch,
        'secret_key_present' => $secretPresent,
        'secret_key_mode_prefix' => $secretPrefixOk,
        'public_key_mode_prefix' => $publicOk,
        'currency_kes' => $currencyOk,
        'capabilities_confirmed' => $capabilitiesOk,
        'checkout_channels_valid' => $channelsOk,
        'subscription_callback_https' => $httpsOk('PAYSTACK_SUBSCRIPTION_CALLBACK_URL'),
        'marketplace_callback_https' => $httpsOk('PAYSTACK_MARKETPLACE_CALLBACK_URL'),
        'webhook_url_https' => $httpsOk('PAYSTACK_WEBHOOK_URL'),
        'marketplace_fee_bps_valid' => vayuma_marketplace_fee_bps() !== null,
    ];

    try {
        require_once __DIR__ . '/../lib/paystack_client.php';
        paystack_client_config();
        $checks['config_loader'] = true;
    } catch (Throwable $e) {
        $checks['config_loader'] = false;
    }

    $ready = !in_array(false, $checks, true);
    $checks['ready'] = $ready;
    $checks['payments_enabled'] = getenv('PAYMENTS_ENABLED') === '1';
    $checks['processing'] = $ready && $checks['payments_enabled'];
    return $checks;
}

function vayuma_payment_configuration_ready(): bool
{
    try {
        require_once __DIR__ . '/../lib/paystack_client.php';
        $config = paystack_client_config();
        $environment = strtolower(trim((string)($config['environment'] ?? '')));
        if (!in_array($environment, ['test', 'live'], true)) return false;

        $appEnvironment = strtolower(trim((string)getenv('APP_ENV')));
        if ($environment === 'live' && $appEnvironment !== 'production') return false;
        if ($environment === 'test' && $appEnvironment === 'production') return false;

        $secretKey = (string)($config['secret_key'] ?? '');
        $secretPrefix = $environment === 'live' ? 'sk_live_' : 'sk_test_';
        if (!str_starts_with($secretKey, $secretPrefix) || str_starts_with($secretKey, 'YOUR_')) return false;
        // Hosted checkout is server-side and needs no public key. If one is
        // configured, reject a key whose mode differs from the backend.
        $publicKey = trim((string)($config['public_key'] ?? ''));
        if ($publicKey !== '' && !str_starts_with($publicKey, 'YOUR_')) {
            $publicPrefix = $environment === 'live' ? 'pk_live_' : 'pk_test_';
            if (!str_starts_with($publicKey, $publicPrefix)) return false;
        }

        if (strtoupper(trim((string)($config['currency'] ?? ''))) !== 'KES') return false;
        if (($config['capabilities_confirmed'] ?? '') !== '1'
            || empty($config['checkout_channels'])
            || array_diff((array)$config['checkout_channels'], (array)($config['channels'] ?? []))) return false;

        foreach ([
            $config['subscription_callback_url'] ?? '',
            $config['marketplace_callback_url'] ?? '',
            $config['webhook_url'] ?? '',
        ] as $url) {
            if (!is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) return false;
            $parts = parse_url($url);
            if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) return false;
        }

        // Intentional per-environment commercial setting (staging 200 = 2%,
        // production 299 = 2.99%). Must be an explicit valid integer; never
        // hard-code a single basis-points value here.
        if (vayuma_marketplace_fee_bps() === null) return false;
        return true;
    } catch (Throwable $e) {
        // Fail closed; never disclose configuration values or exception details.
        error_log('VAYUMA Paystack readiness configuration unavailable.');
        return false;
    }
}

/** Gate new hosted checkouts, not incoming transaction reconciliation. */
function vayuma_payment_processing_enabled(): bool
{
    return getenv('PAYMENTS_ENABLED') === '1' && vayuma_payment_configuration_ready();
}

/** Gate browser returns/webhooks that only verify an existing payment. */
function vayuma_require_payment_verification(): void
{
    if (!vayuma_payment_configuration_ready()) {
        http_response_code(503);
        header('Cache-Control: no-store');
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Payment verification is temporarily unavailable.';
        exit;
    }
}

function vayuma_require_payment_processing(): void
{
    if (!vayuma_payment_processing_enabled()) {
        http_response_code(503);
        header('Cache-Control: no-store');
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Payment processing is temporarily unavailable.';
        exit;
    }
}
