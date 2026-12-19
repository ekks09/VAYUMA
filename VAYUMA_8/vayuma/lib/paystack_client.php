<?php
/**
 * VAYUMA — Single Paystack client module for all payment initiation and
 * verification across subscriptions and marketplace.
 *
 * Every payment flow (subscription checkout, marketplace checkout, split
 * settlement) routes through this module. No other payment gateway is
 * supported. Amounts are computed server-side in KES minor units (×100).
 *
 * Functions:
 *   paystack_client_config() -> array          // validated config, fails closed
 *   paystack_client_initialize(array $payload) -> array  // POST /transaction/initialize
 *   paystack_client_verify(string $reference) -> array   // GET /transaction/verify/:reference
 *   paystack_client_refund(int $transactionId, int $amountMinor, string $reason) -> array  // POST /refund
 *
 * Requires a server-side API secret, explicit merchant-confirmed checkout
 * channels, and a matching currency. Standard webhook HMAC uses the API secret;
 * alternate timestamped-signature secrets are optional. A public key is optional
 * because the browser never initializes this hosted checkout.
 */

declare(strict_types=1);

function paystack_client_config(): array
{
    static $config = null;
    if ($config === null) {
        $configPath = __DIR__ . '/../config/paystack.php';
        if (!is_file($configPath)) {
            throw new RuntimeException('Paystack configuration file is missing.');
        }
        $config = require $configPath;
        if (!is_array($config)) {
            throw new RuntimeException('Paystack configuration must return an array.');
        }

        // Fail startup if required keys are missing or placeholders.
        $required = ['secret_key', 'webhook_secrets', 'currency', 'checkout_channels', 'capabilities_confirmed'];
        foreach ($required as $key) {
            if (!array_key_exists($key, $config)) {
                throw new RuntimeException('Paystack configuration key missing: ' . $key);
            }
            // webhook secrets and checkout channels are arrays; avoid silently
            // coercing them to the string "Array" during configuration checks.
            if ($key === 'webhook_secrets' || $key === 'checkout_channels') {
                if (!is_array($config[$key])) throw new RuntimeException('Paystack configuration key has an invalid type: ' . $key);
                continue;
            }
            if (!is_scalar($config[$key]) || trim((string)$config[$key]) === '') {
                throw new RuntimeException('Paystack configuration key missing: ' . $key);
            }
        }

        $secretKey = (string)($config['secret_key'] ?? '');
        $publicKey = trim((string)($config['public_key'] ?? ''));
        $environment = strtolower(trim((string)($config['environment'] ?? '')));
        $appEnvironment = strtolower(trim((string)getenv('APP_ENV')));
        if (!in_array($appEnvironment, ['production', 'staging', 'development', 'local', 'test'], true)) {
            throw new RuntimeException('APP_ENV must be explicitly configured before payment processing.');
        }
        $requiredMode = $appEnvironment === 'production' ? 'live' : 'test';
        if ($environment !== $requiredMode) {
            throw new RuntimeException('Paystack mode does not match the application environment.');
        }
        if ($secretKey === '' || str_starts_with($secretKey, 'YOUR_')) {
            throw new RuntimeException('PAYSTACK_SECRET_KEY is not configured.');
        }
        $secretPrefix = $environment === 'live' ? 'sk_live_' : 'sk_test_';
        if (!str_starts_with($secretKey, $secretPrefix)) {
            throw new RuntimeException('PAYSTACK_SECRET_KEY does not match the configured environment (' . $environment . ').');
        }

        if ($publicKey !== '' && !str_starts_with($publicKey, 'YOUR_')) {
            $publicPrefix = $environment === 'live' ? 'pk_live_' : 'pk_test_';
            if (!str_starts_with($publicKey, $publicPrefix)) {
                throw new RuntimeException('PAYSTACK_PUBLIC_KEY does not match the configured environment (' . $environment . ').');
            }
        }

        if ((string)$config['capabilities_confirmed'] !== '1') {
            throw new RuntimeException('Paystack merchant capabilities have not been confirmed.');
        }
        $configuredChannels = array_values(array_unique((array)$config['checkout_channels']));
        if ($configuredChannels === [] || array_diff($configuredChannels, (array)($config['channels'] ?? []))) {
            throw new RuntimeException('Paystack checkout channels have not been confirmed.');
        }

        // Paystack's standard X-Paystack-Signature is verified with the API
        // secret above. Optional webhookSecrets support the separate timestamped
        // Paystack-Signature format when that format is configured by the host.
        if (strtoupper(trim((string)($config['currency'] ?? ''))) !== 'KES') {
            throw new RuntimeException('PAYSTACK_CURRENCY must be KES for VAYUMA Kenya.');
        }
    }
    return $config;
}

/**
 * Initialize a Paystack hosted checkout transaction.
 *
 * $payload keys:
 *   email (required, valid email)
 *   amount (required, decimal KES, e.g. 299.50 → converted to minor units)
 *   currency (optional, defaults to KES)
 *   reference (optional, unique; generated if omitted)
 *   callback_url (optional, defaults to config callback_url)
 *   channels (optional, defaults to config checkout_channels)
 *   metadata (optional, array; domain must be 'subscription' or 'marketplace')
 *   subaccount (optional, for marketplace split)
 *   transaction_charge (optional, minor units, for platform fee)
 *
 * Returns Paystack initialize response data array.
 */
function paystack_amount_minor_units($amount): int
{
    $value = trim((string)$amount);
    if (!preg_match('/^(?:0|[1-9][0-9]*)(?:\\.([0-9]{1,2}))?$/', $value)) {
        throw new InvalidArgumentException('Payment amount must be a positive decimal with at most two places.');
    }
    [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
    if (strlen($whole) > 10) throw new InvalidArgumentException('Payment amount is outside the supported range.');
    $minor = ((int)$whole * 100) + (int)str_pad($fraction, 2, '0');
    if ($minor < 1 || $minor > 1000000000000) {
        throw new InvalidArgumentException('Payment amount is outside the supported range.');
    }
    return $minor;
}

function paystack_client_initialize(array $payload): array
{
    if (getenv('PAYMENTS_ENABLED') !== '1') {
        throw new RuntimeException('New Paystack checkout is not explicitly enabled.');
    }
    $config = paystack_client_config();

    $defaults = [
        'currency' => $config['currency'] ?? '',
        'callback_url' => $config['callback_url'] ?? '',
        'channels' => $config['checkout_channels'] ?? [],
    ];
    $payload = array_merge($defaults, $payload);

    if (empty($payload['email']) || !filter_var($payload['email'], FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('A valid receipt email is required.');
    }
    if (empty($payload['amount']) || (float)$payload['amount'] <= 0) {
        throw new InvalidArgumentException('Payment amount must be greater than zero.');
    }

    // Paystack accepts integer minor units. Parse the server-calculated decimal
    // exactly; do not let binary floating-point rounding change the charge.
    $payload['amount'] = paystack_amount_minor_units($payload['amount']);
    $payloadCurrency = strtoupper(trim((string)($payload['currency'] ?? '')));
    if ($payloadCurrency !== strtoupper((string)$config['currency'])) {
        throw new InvalidArgumentException('Payment currency does not match the configured merchant currency.');
    }
    $allowedCheckoutChannels = (array)$config['checkout_channels'];
    $requestedChannels = $payload['channels'] ?? $allowedCheckoutChannels;
    if (!is_array($requestedChannels) || $requestedChannels === []
        || array_diff($requestedChannels, $allowedCheckoutChannels)) {
        throw new InvalidArgumentException('Checkout methods are not enabled for this merchant account.');
    }
    $payload['channels'] = array_values(array_unique($requestedChannels));
    unset($payload['channel'], $payload['mobile_money']);

    // Metadata must declare a domain for audit and routing.
    $metadata = $payload['metadata'] ?? [];
    if (!is_array($metadata)) {
        $metadata = [];
    }
    if (!in_array($metadata['domain'] ?? '', ['subscription', 'marketplace'], true)) {
        throw new InvalidArgumentException('Payment metadata domain must be subscription or marketplace.');
    }
    $reference = trim((string)($payload['reference'] ?? ''));
    if ($reference === '') $reference = 'VY-' . strtoupper(bin2hex(random_bytes(16)));
    if (strlen($reference) > 100 || !preg_match('/^[A-Za-z0-9._-]+$/', $reference)) {
        throw new InvalidArgumentException('Payment reference is invalid.');
    }
    $payload['reference'] = $reference;
    $callback = trim((string)($payload['callback_url'] ?? ''));
    if (!filter_var($callback, FILTER_VALIDATE_URL) || strtolower((string)parse_url($callback, PHP_URL_SCHEME)) !== 'https') {
        throw new InvalidArgumentException('A verified HTTPS payment callback is required.');
    }

    $response = paystack_api('/transaction/initialize', 'POST', $payload);
    if (empty($response['status']) || $response['status'] !== true) {
        throw new RuntimeException($response['message'] ?? 'Paystack did not accept the payment request.');
    }
    return $response['data'] ?? $response;
}

/**
 * Verify a Paystack transaction server-side before fulfilling any order or
 * activating any subscription. Returns the transaction data array.
 *
 * Never fulfill on the initialize response or client-side callback alone —
 * only on this server-side verification.
 */
function paystack_client_verify(string $reference): array
{
    if (trim($reference) === '') {
        throw new InvalidArgumentException('Paystack reference is required for verification.');
    }
    $response = paystack_api('/transaction/verify/' . urlencode($reference), 'GET');
    if (empty($response['status']) || $response['status'] !== true) {
        throw new RuntimeException($response['message'] ?? 'Paystack verification failed.');
    }
    $data = $response['data'] ?? $response;
    if (!is_array($data) || !hash_equals(trim($reference), (string)($data['reference'] ?? ''))) {
        throw new RuntimeException('Verified transaction reference does not match the request.');
    }
    if (strtoupper((string)($data['currency'] ?? '')) !== 'KES') {
        throw new RuntimeException('Verified transaction currency is not KES.');
    }
    return $data;
}

/**
 * Request a refund via Paystack API. Returns the refund response data.
 */
function paystack_client_refund(int $transactionId, int $amountMinor, string $reason = ''): array
{
    if ($transactionId < 1) {
        throw new InvalidArgumentException('Transaction ID is required for refund.');
    }
    if ($amountMinor < 1) {
        throw new InvalidArgumentException('Refund amount must be greater than zero.');
    }
    $response = paystack_api('/refund', 'POST', [
        'transaction' => $transactionId,
        'amount' => $amountMinor,
        'customer_note' => 'VAYUMA refund',
        'merchant_note' => mb_substr(trim($reason), 0, 240),
    ]);
    if (empty($response['status']) || $response['status'] !== true) {
        throw new RuntimeException($response['message'] ?? 'Paystack refund request failed.');
    }
    return $response['data'] ?? $response;
}

/**
 * Internal: raw Paystack API call with Bearer auth and TLS verification.
 */
function paystack_api(string $path, string $method = 'GET', ?array $payload = null): array
{
    $config = paystack_client_config();
    $secretKey = (string)($config['secret_key'] ?? '');
    if ($secretKey === '' || str_starts_with($secretKey, 'YOUR_')) {
        throw new RuntimeException('Paystack secret key has not been configured.');
    }

    $url = 'https://api.paystack.co' . $path;
    $headers = [
        'Authorization: Bearer ' . $secretKey,
        'Content-Type: application/json',
        'Accept: application/json',
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        }
    }

    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false || $errno) {
        throw new RuntimeException('Paystack connection failed: ' . ($error ?: 'cURL error ' . $errno));
    }

    $data = json_decode($body, true);
    if (!is_array($data)) {
        throw new RuntimeException('Paystack returned an invalid response. HTTP ' . $http);
    }

    if ($http < 200 || $http >= 300) {
        $message = $data['message'] ?? 'Paystack request failed.';
        throw new RuntimeException($message . ' (HTTP ' . $http . ')');
    }

    return $data;
}
