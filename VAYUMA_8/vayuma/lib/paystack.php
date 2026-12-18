<?php
/**
 * Backwards-compatible function names backed by the unified Paystack client.
 * New payment code must use lib/paystack_client.php directly. Keeping these
 * wrappers preserves older internal helpers without a second API client.
 */
require_once __DIR__ . '/paystack_client.php';

function paystack_config(): array
{
    return paystack_client_config();
}

function paystack_initialize(array $payload): array
{
    return paystack_client_initialize($payload);
}

function paystack_verify(string $reference): array
{
    return paystack_client_verify($reference);
}
