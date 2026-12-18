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
 * Requires: PAYSTACK_SECRET_KEY, PAYSTACK_PUBLIC_KEY, PAYSTACK_WEBHOOK_SECRET
 * All must be non-placeholder values matching the configured environment.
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
        $required = ['secret_key', 'public_key', 'webhook_secrets', 'currency', 'checkout_channels'];
        foreach ($required as $key) {
            if (!array_key_exists($key, $config) || (string)$config[$key] === '') {
                throw new RuntimeException('Paystack configuration key missing: ' . $key);
            }
        }

        $secretKey = (string)($config['secret_key'] ?? '');
        $publicKey = (string)($config['public_key'] ?? '');
        $environment = strtolower(trim((string)($config['environment'] ?? 'test')));

        if ($secretKey === '' || str_starts_with($secretKey, 'YOUR_')) {
            throw new RuntimeException('PAYSTACK_SECRET_KEY is not configured.');
        }
        $secretPrefix = $environment === 'live' ? 'sk_live_' : 'sk_test_';
        if (!str_starts_with($secretKey, $secretPrefix)) {
            throw new RuntimeException('PAYSTACK_SECRET_KEY does not match the configured environment (' . $environment . ').');
        }

        if ($publicKey === '' || str_starts_with($publicKey, 'YOUR_')) {
            throw new RuntimeException('PAYSTACK_PUBLIC_KEY is not configured.');
        }
        $publicPrefix = $environment === 'live' ? 'pk_live_' : 'pk_test_';
        if (!str_starts_with($publicKey, $publicPrefix)) {
            throw new RuntimeException('PAYSTACK_PUBLIC_KEY does not match the configured environment (' . $environment . ').');
        }

        $webhookSecrets = array_filter((array)($config['webhook_secrets'] ?? []), static function ($s): bool {
            return is_string($s) && trim($s) !== '' && !str_starts_with(trim($s), 'YOUR_');
        });
        if ($webhookSecrets === []) {
            throw new RuntimeException('PAYSTACK_WEBHOOK_SECRET is not configured.');
        }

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
function paystack_client_initialize(array $payload): array
{
    $config = paystack_client_config();

    $defaults = [
        'currency' => 'KES',
        'callback_url' => $config['callback_url'] ?? '',
        'channels' => $config['checkout_channels'] ?? ['mobile_money'],
    ];
    $payload = array_merge($defaults, $payload);

    if (empty($payload['email']) || !filter_var($payload['email'], FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('A valid receipt email is required.');
    }
    if (empty($payload['amount']) || (float)$payload['amount'] <= 0) {
        throw new InvalidArgumentException('Payment amount must be greater than zero.');
    }

    // Amount in KES minor units (cents equivalent). Server-computed — never trust client amounts.
    $payload['amount'] = (int)round((float)$payload['amount'] * 100);
    if ($payload['amount'] < 1 || $payload['amount'] > 1000000000000) {
        throw new InvalidArgumentException('Payment amount is outside the supported range.');
    }

    $channel = $payload['channel'] ?? 'mobile_money';
    if (!in_array($channel, (array)($config['channels'] ?? []), true)) {
        throw new InvalidArgumentException('Unsupported Paystack channel: ' . $channel);
    }

    // Metadata must declare a domain for audit and routing.
    $metadata = $payload['metadata'] ?? [];
    if (!is_array($metadata)) {
        $metadata = [];
    }
    if (!in_array($metadata['domain'] ?? '', ['subscription', 'marketplace'], true)) {
        throw new InvalidArgumentException('Payment metadata domain must be subscription or marketplace.');
    }

    // Mobile money requires phone and provider
    if ($channel === 'mobile_money') {
        if (empty($payload['mobile_money']['phone'])) {
            throw new InvalidArgumentException('Mobile money phone number is required.');
        }
        if (empty($payload['mobile_money']['provider'])) {
            throw new InvalidArgumentException('Mobile money provider is required.');
        }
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
