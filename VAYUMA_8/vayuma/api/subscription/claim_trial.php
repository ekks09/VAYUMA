<?php
declare(strict_types=1);

/**
 * POST /api/subscription/claim_trial.php
 *
 * Authenticated, CSRF-protected JSON endpoint to claim the one-time 30-day free
 * trial via `vayuma_claim_free_trial()`, enforcing `has_used_trial = 1` and
 * `trial_started_at` / `trial_ends_at` in an atomic transaction.
 */

require_once __DIR__ . '/../_json_bootstrap.php';
require_once __DIR__ . '/../../lib/subscription_lib.php';

vayuma_api_require_method(['POST']);
$auth = vayuma_api_require_auth();
$input = vayuma_api_json_input();
vayuma_api_require_csrf($input);

try {
    $result = vayuma_claim_free_trial($conn, (int)$auth['user_id'], (string)$auth['role']);
    if (empty($result['ok'])) {
        vayuma_api_error((string)($result['message'] ?? 'Trial is not available for this account.'), 409, 'trial_ineligible');
    }
    $sub = $result['subscription'] ?? [];
    vayuma_api_ok([
        'message' => (string)($result['message'] ?? '30-day free trial activated.'),
        'status' => (string)($sub['status'] ?? 'trialing'),
        'has_used_trial' => (int)($sub['has_used_trial'] ?? 1),
        'trial_started_at' => $sub['trial_started_at'] ?? null,
        'trial_ends_at' => $sub['trial_ends_at'] ?? null,
    ]);
} catch (Throwable $e) {
    error_log('VAYUMA api/subscription/claim_trial error: ' . $e->getMessage());
    vayuma_api_error('Unable to activate free trial right now.', 500, 'trial_error');
}
