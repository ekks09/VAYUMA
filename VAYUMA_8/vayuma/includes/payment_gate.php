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

/* ------------------------------------------------------------------ panel §P3
 * Operator-facing payments readiness.
 *
 * 22 call sites gate on vayuma_require_payment_processing(), so a single unset
 * variable silently removes every pay button from the storefront and the only
 * place that said why was /health.php?check=payments — JSON nobody opens. Staff
 * Access now reports the same verdict with the NAMES of the checks that failed.
 *
 * Contract: this returns check identifiers, plain-language descriptions and the
 * environment variable each check reads. It never returns, echoes or logs a
 * configuration VALUE — no key, prefix, URL or fee amount — because the panel it
 * feeds renders inside an admin page whose contents are cached and screenshared.
 *
 * @return array{available: bool, error: string, ready: bool, processing: bool,
 *               enabled: bool, checks: list<array{key: string, label: string,
 *               env: string, passed: bool}>, failing: list<string>}
 */
function vayuma_payment_readiness_panel(): array
{
    $panel = ['available' => false, 'error' => '', 'ready' => false, 'processing' => false,
        'enabled' => false, 'checks' => [], 'failing' => []];
    try {
        $report = vayuma_payment_readiness_report();
    } catch (Throwable $e) {
        // A readiness read must not take the admin page down; say what could not be read.
        $panel['error'] = 'Readiness could not be evaluated on this host.';
        error_log('VAYUMA payments readiness failed: ' . $e->getMessage());
        return $panel;
    }
    $descriptions = [
        'app_env_valid' => ['APP_ENV is one of production, staging, development, local, test.', 'APP_ENV'],
        'paystack_env_matches_app' => ['PAYSTACK_ENV is live in production and test everywhere else.', 'PAYSTACK_ENV'],
        'secret_key_present' => ['A Paystack secret key is configured.', 'PAYSTACK_SECRET_KEY'],
        'secret_key_mode_prefix' => ['The secret key belongs to the environment the app runs in.', 'PAYSTACK_SECRET_KEY'],
        'public_key_mode_prefix' => ['If a public key is set, it matches the environment too.', 'PAYSTACK_PUBLIC_KEY'],
        'currency_kes' => ['Checkout currency is KES.', 'PAYSTACK_CURRENCY'],
        'capabilities_confirmed' => ['Account capabilities have been confirmed once by an operator.', 'PAYSTACK_CAPABILITIES_CONFIRMED'],
        'checkout_channels_valid' => ['At least one checkout channel is enabled and every name is a channel Paystack knows.', 'PAYSTACK_CHECKOUT_CHANNELS'],
        'subscription_callback_https' => ['The subscription return URL is a valid https address.', 'PAYSTACK_SUBSCRIPTION_CALLBACK_URL'],
        'marketplace_callback_https' => ['The marketplace return URL is a valid https address.', 'PAYSTACK_MARKETPLACE_CALLBACK_URL'],
        'webhook_url_https' => ['The webhook URL registered at Paystack is a valid https address.', 'PAYSTACK_WEBHOOK_URL'],
        'marketplace_fee_bps_valid' => ['The marketplace fee is an integer between 0 and 3000 basis points.', 'PAYSTACK_MARKETPLACE_FEE_BPS'],
        'config_loader' => ['lib/paystack_client.php loads and builds a usable client configuration.', 'config/paystack.php'],
    ];
    foreach ($descriptions as $key => [$label, $env]) {
        $passed = !empty($report[$key]);
        $panel['checks'][] = ['key' => $key, 'label' => $label, 'env' => $env, 'passed' => $passed];
        if (!$passed) {
            $panel['failing'][] = $key;
        }
    }
    $panel['available'] = true;
    $panel['ready'] = !empty($report['ready']);
    $panel['enabled'] = !empty($report['payments_enabled']);
    $panel['processing'] = !empty($report['processing']);
    return $panel;
}
