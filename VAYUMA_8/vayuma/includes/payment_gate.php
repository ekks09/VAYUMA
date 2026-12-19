<?php
/**
 * Paystack configuration and processing gates.
 * New transaction initialization is explicit opt-in. Verification/webhooks
 * remain available with valid credentials when new checkout is paused so an
 * already charged transaction can still be reconciled.
 */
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

        $feeBps = getenv('PAYSTACK_MARKETPLACE_FEE_BPS');
        if ($feeBps !== '200') return false;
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
