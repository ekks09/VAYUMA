<?php
/**
 * VAYUMA Paystack configuration. Secrets are provided by the server runtime;
 * this file never contains credentials. Production only accepts explicit Live
 * Mode environment variables. Non-production only accepts explicit Test Mode.
 */
$appEnvironment = strtolower(trim((string)(getenv('APP_ENV') ?: '')));
if (!in_array($appEnvironment, ['production', 'staging', 'development', 'local', 'test'], true)) {
    throw new RuntimeException('APP_ENV must be explicitly set to production, staging, development, local, or test.');
}

$modeValue = getenv('PAYSTACK_ENV');
$paystackEnvironment = $modeValue === false ? '' : strtolower(trim((string)$modeValue));
$requiredMode = $appEnvironment === 'production' ? 'live' : 'test';
if ($paystackEnvironment !== $requiredMode) {
    throw new RuntimeException('PAYSTACK_ENV must be explicitly set to ' . $requiredMode . ' for APP_ENV=' . $appEnvironment . '.');
}
$isProduction = $appEnvironment === 'production';

// A private local config remains available for non-production developer setups
// only. Production never loads or falls back to a local file.
$localConfig = [];
$localConfigPath = __DIR__ . '/paystack.local.php';
if (!$isProduction && is_file($localConfigPath)) {
    $loadedConfig = require $localConfigPath;
    if (!is_array($loadedConfig)) {
        throw new RuntimeException('config/paystack.local.php must return an array.');
    }
    $localConfig = $loadedConfig;
}

$setting = static function (string $environmentVariable, string $configKey, string $default = '') use ($localConfig, $isProduction): string {
    $environmentValue = getenv($environmentVariable);
    // Trim at the source: Render/portal edits routinely introduce a stray
    // trailing newline or space that would otherwise poison key, URL and
    // channel values and fail every downstream validation.
    if ($environmentValue !== false && trim((string)$environmentValue) !== '') {
        return trim((string)$environmentValue);
    }
    if ($isProduction) return $default;
    $localValue = $localConfig[$configKey] ?? '';
    return is_string($localValue) && trim($localValue) !== '' ? trim($localValue) : $default;
};

$subscriptionCallbackUrl = $setting('PAYSTACK_SUBSCRIPTION_CALLBACK_URL', 'subscription_callback_url');
$marketplaceCallbackUrl = $setting('PAYSTACK_MARKETPLACE_CALLBACK_URL', 'marketplace_callback_url');
$webhookSecrets = array_filter(array_map('trim', explode(',', $setting('PAYSTACK_WEBHOOK_SECRETS', 'webhook_secrets'))));
if (!$isProduction) {
    $localWebhookSecrets = $localConfig['webhook_secrets'] ?? [];
    if (is_array($localWebhookSecrets)) {
        $webhookSecrets = array_merge($webhookSecrets, array_filter(array_map('trim', $localWebhookSecrets)));
    }
}
$singleWebhookSecret = trim($setting('PAYSTACK_WEBHOOK_SECRET', 'webhook_secret'));
if ($singleWebhookSecret !== '') $webhookSecrets[] = $singleWebhookSecret;

$validChannels = ['card', 'bank', 'ussd', 'mobile_money', 'qr', 'bank_account', 'paylater'];
$checkoutChannels = array_values(array_unique(array_filter(array_map(
    'trim',
    explode(',', $setting('PAYSTACK_CHECKOUT_CHANNELS', 'checkout_channels'))
))));
if (array_diff($checkoutChannels, $validChannels)) {
    throw new RuntimeException('Paystack checkout channels contain an unsupported channel name.');
}

return [
    'environment' => $paystackEnvironment,
    'secret_key' => $setting('PAYSTACK_SECRET_KEY', 'secret_key'),
    // Hosted checkout is server-initialized; no public key is needed in the browser.
    'public_key' => $setting('PAYSTACK_PUBLIC_KEY', 'public_key'),
    'webhook_secrets' => array_values(array_unique($webhookSecrets)),
    // Retained for legacy config consumers; current checkout uses the two scoped callback URLs.
    'callback_url' => $setting('PAYSTACK_CALLBACK_URL', 'callback_url'),
    'subscription_callback_url' => $subscriptionCallbackUrl,
    'marketplace_callback_url' => $marketplaceCallbackUrl,
    'webhook_url' => $setting('PAYSTACK_WEBHOOK_URL', 'webhook_url'),
    'channels' => $validChannels,
    'checkout_channels' => $checkoutChannels,
    'capabilities_confirmed' => $setting('PAYSTACK_CAPABILITIES_CONFIRMED', 'capabilities_confirmed'),
    'currency' => strtoupper(trim($setting('PAYSTACK_CURRENCY', 'currency'))),
];
