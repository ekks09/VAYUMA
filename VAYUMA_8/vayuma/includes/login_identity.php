<?php
<?php
/** Match Kenyan phone numbers entered in local or international form. */
function vayuma_login_phone_variants(string $identifier): array
{
    $phone = preg_replace('/[\s.\-\(\)]/', '', $identifier);
    if (!preg_match('/^\+?[0-9]{9,15}$/', $phone)) return [null, null, null];
    $local = $phone;
    if (preg_match('/^\+?254([0-9]{9})$/', $phone, $m)) $local = '0' . $m[1];
    if (preg_match('/^0([0-9]{9})$/', $local, $m)) return [$local, '254' . $m[1], '+254' . $m[1]];
    return [$phone, $phone, $phone];
}

/** Normalise a Kenyan phone identifier to a single canonical local form (0XXXXXXXXX).
 *
 * Both 0712345678 and +254712345678 normalise to 0712345678, so the login
 * lookup matches one canonical phone_identity value instead of probing three
 * variants that could each match a different user and trigger a false
 * "ambiguous identity" lockout.
 *
 * Returns null when the identifier is not a plausible phone number.
 */
function vayuma_login_phone_normalise(string $identifier): ?string
{
    $phone = preg_replace('/[\s.\-\(\)]/', '', $identifier);
    if (!preg_match('/^\+?[0-9]{9,15}$/', $phone)) return null;
    // +254XXXXXXXXX -> 0XXXXXXXXX
    if (preg_match('/^\+?254([0-9]{9})$/', $phone, $m)) {
        return '0' . $m[1];
    }
    // 0XXXXXXXXX is already canonical
    if (preg_match('/^0([0-9]{9})$/', $phone)) {
        return $phone;
    }
    return $phone;
}
