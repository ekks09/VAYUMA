<?php
/**
 * Paystack processing gate. Complete, mode-matched configuration auto-opens
 * processing; PAYMENTS_ENABLED=0 is an emergency stop. Live mode is restricted
 * to APP_ENV=production.
 */
function vayuma_payment_processing_enabled(): bool
{
    // Payments automatically become available once the complete Paystack
    // configuration is valid. Keep an explicit emergency kill switch: 0
    // always disables processing; unsupported values fail closed.
    $paymentSwitch = getenv('PAYMENTS_ENABLED');
    if ($paymentSwitch === '0') return false;
    if ($paymentSwitch !== false && $paymentSwitch !== '' && $paymentSwitch !== '1') return false;

    try {
        require_once __DIR__ . '/../lib/paystack.php';
        $config = paystack_config();
        $environment = strtolower(trim((string)($config['environment'] ?? '')));
        if (!in_array($environment, ['test', 'live'], true)) return false;

        $appEnvironment = strtolower(trim((string)getenv('APP_ENV')));
        if ($environment === 'live' && $appEnvironment !== 'production') return false;
        if ($environment === 'test' && $appEnvironment === 'production') return false;

        $secretPrefix = $environment === 'live' ? 'sk_live_' : 'sk_test_';
        $secretKey = (string)($config['secret_key'] ?? '');
        if (!str_starts_with($secretKey, $secretPrefix) || str_starts_with($secretKey, 'YOUR_')) return false;
        // Hosted checkout is server-side and needs only the secret key. If a
        // public key is configured, still reject a mode mismatch.
        $publicKey = trim((string)($config['public_key'] ?? ''));
        $publicPrefix = $environment === 'live' ? 'pk_live_' : 'pk_test_';
        if ($publicKey !== '' && !str_starts_with($publicKey, 'YOUR_')
            && !str_starts_with($publicKey, $publicPrefix)) return false;

        if (strtoupper(trim((string)($config['currency'] ?? ''))) !== 'KES') return false;
        if (!in_array('mobile_money', (array)($config['checkout_channels'] ?? []), true)) return false;

        $webhookSecrets = array_filter((array)($config['webhook_secrets'] ?? []), static function ($secret): bool {
            return is_string($secret) && trim($secret) !== '' && !str_starts_with(trim($secret), 'YOUR_');
        });
        if ($webhookSecrets === []) return false;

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
        if ($feeBps !== false && $feeBps !== '' && $feeBps !== '200') return false;
        return true;
    } catch (Throwable $e) {
        // Fail closed; never disclose configuration values or exception details.
        error_log('VAYUMA Paystack readiness configuration unavailable.');
        return false;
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
