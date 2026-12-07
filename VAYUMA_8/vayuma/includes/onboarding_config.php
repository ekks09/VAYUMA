<?php
/**
 * Shared onboarding configuration and schema checks.
 *
 * Feature flags never grant access by themselves: the claim page still
 * requires CSRF, the staff workspace still requires a signed-in account and
 * its separate passphrase, and every farm write remains ownership-checked.
 */
require_once __DIR__ . '/schema_guard.php';

function vayuma_onboarding_claim_enabled(): bool
{
    return getenv('VAYUMA_ONBOARDING_ENABLED') === '1'
        && getenv('VAYUMA_CLAIM_ENABLED') === '1';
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

/** Validate the encoded key shape here; farmer_identity.php owns encryption. */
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
        'onboarding_records' => ['farmer_id_ciphertext', 'claim_attempts', 'claimed_by_user_id'],
        'users' => ['phone_identity', 'email_identity'],
    ];
    if ($staff) {
        $tables[] = 'onboarding_unlock_limits';
        $columns['farmer_profiles'] = ['farmer_id_ciphertext'];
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
