<?php
/**
 * Canonical identity normalization shared by registration, login, profile
 * edits and the TiDB generated-column contract.
 *
 * Phone: trim; remove space, dot, hyphen, parentheses and ASCII whitespace;
 *        map +254XXXXXXXXX or 254XXXXXXXXX to 0XXXXXXXXX; require 9-15 digits.
 * Email: trim and lowercase; blank stays blank.
 */
function vayuma_identity_phone(string $raw): ?string
{
    $phone = preg_replace('/[\s.\-()]/', '', trim($raw));
    if (!is_string($phone) || !preg_match('/^\+?[0-9]{9,15}$/D', $phone)) return null;
    if (preg_match('/^\+?254([0-9]{9})$/D', $phone, $match)) return '0' . $match[1];
    return $phone;
}

function vayuma_identity_email(string $value): string
{
    return strtolower(trim($value));
}

/** Match Kenyan phone numbers entered in local or international form. */
function vayuma_login_phone_variants(string $identifier): array
{
    $phone = vayuma_identity_phone($identifier);
    if ($phone === null) return [null, null, null];
    if (preg_match('/^0([0-9]{9})$/D', $phone, $match)) {
        return [$phone, '254' . $match[1], '+254' . $match[1]];
    }
    return [$phone, $phone, $phone];
}
