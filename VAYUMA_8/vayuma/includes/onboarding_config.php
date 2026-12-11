<?php
/**
 * Onboarding is the product's registration gateway and is ACTIVE AT ALL TIMES.
 *
 * The legacy VAYUMA_ONBOARDING_ENABLED / VAYUMA_CLAIM_ENABLED variables were
 * opt-in gates: a fresh deployment that never set them silently ran with the
 * entire workflow off. They can no longer switch the workflow ON — it is on by
 * default — and remain only as an explicit emergency stop: setting either one
 * to exactly '0' pauses claiming during an incident. Unset (or any other
 * value) means active.
 *
 * Feature flags never grant access by themselves: the claim page still
 * requires CSRF, the staff workspace still requires a signed-in account and
 * its separate passphrase, and every farm write remains ownership-checked.
 */
require_once __DIR__ . '/schema_guard.php';

function vayuma_onboarding_claim_enabled(): bool
{
    return getenv('VAYUMA_ONBOARDING_ENABLED') !== '0'
        && getenv('VAYUMA_CLAIM_ENABLED') !== '0';
}

/** Canonical phone allowlist, with the two older names kept as aliases. */
function vayuma_onboarding_staff_phones(): string
{
    foreach (['VAYUMA_ONBOARDING_PHONES', 'VAYUMA_ONBOARDING_ALLOWED_PHONES', 'VAYUMA_STAFF_ONBOARD_PHONES'] as $name) {
        $value = getenv($name);
        if (is_string($value) && trim($value) !== '') return trim($value);
    }
    return '';
}

function vayuma_onboarding_staff_key_configured(): bool
{
    $value = getenv('VAYUMA_STAFF_ONBOARD_KEY');
    return is_string($value) && $value !== '';
}

/** Optional compatibility key for reading IDs saved by the legacy encrypted flow. */
function vayuma_onboarding_id_key_configured(): bool
{
    $value = getenv('VAYUMA_FARMER_ID_KEY');
    if (!is_string($value) || $value === '') return false;
    $key = base64_decode($value, true);
    return is_string($key) && strlen($key) === 32;
}

/**
 * Missing pieces are returned as generic table/column names, never driver
 * errors. Unknown schema inspection is treated optimistically by schema_guard
 * so a transient introspection problem does not silently disable a flow.
 */
function vayuma_onboarding_schema_missing($conn, bool $staff = false): array
{
    if (!$conn) return ['database connection'];
    $missing = [];
    $tables = ['onboarding_records', 'onboarding_phone_locks'];
    $columns = [
        'onboarding_records' => ['farmer_id', 'claim_attempts', 'claimed_by_user_id'],
        'users' => ['phone_identity', 'email_identity'],
    ];
    if ($staff) {
        $tables[] = 'onboarding_unlock_limits';
        $columns['farmer_profiles'] = ['farmer_id'];
    }
    foreach ($tables as $table) {
        if (!vayuma_schema_has_table($conn, $table)) $missing[] = 'table ' . $table;
    }
    foreach ($columns as $table => $names) {
        foreach ($names as $name) {
            if (!vayuma_schema_has_column($conn, $table, $name)) $missing[] = $table . '.' . $name;
        }
    }
    return $missing;
}

function vayuma_onboarding_schema_ready($conn, bool $staff = false): bool
{
    return vayuma_onboarding_schema_missing($conn, $staff) === [];
}

/**
 * The passphrase remains mandatory. When a phone allowlist is configured it
 * is an additional current-database-identity check; site administrators are
 * trusted account IDs. With no allowlist, behaviour remains compatible with
 * existing passphrase-only installations.
 */
function vayuma_onboarding_staff_authorized($conn, int $userId): bool
{
    if ($userId < 1 || !vayuma_onboarding_staff_key_configured()) return false;
    $phones = vayuma_onboarding_staff_phones();
    if ($phones === '') return true;
    require_once __DIR__ . '/account_admin.php';
    if (vayuma_account_is_site_admin($userId)) return true;
    require_once __DIR__ . '/onboarding_policy.php';
    return vayuma_onboarding_authorized($conn, $userId, $phones);
}
