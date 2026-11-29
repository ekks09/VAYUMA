<?php
/**
 * Farmer national-ID encryption.
 *
 * Key hierarchy (first configured source wins for encryption):
 *   1. VAYUMA_FARMER_ID_KEY       base64-encoded 32-byte key.
 *   2. VAYUMA_APP_SECRET          stable application secret, HKDF-SHA256 derived.
 *   3. VAYUMA_FARMER_ID_KEY_FILE  absolute path to a base64 32-byte key file
 *                                 on confirmed persistent storage, mode 0600.
 *
 * Decryption tries every configured key so an operator can rotate keys without
 * making existing ciphertext unreadable. The stored format is unchanged:
 * base64(nonce || sodium_crypto_secretbox(ciphertext)).
 *
 * There is no random-key fallback. A missing or invalid production key fails
 * closed. Never log a key, plaintext national ID or ciphertext.
 */

function vayuma_farmer_id_valid(string $value): bool
{
    return (bool)preg_match('/^[0-9]{5,20}$/D', $value);
}

/** Decode one base64 key without leaking the value. */
function vayuma_farmer_id_decode_key(string $encoded): string
{
    $key = base64_decode(trim($encoded), true);
    if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException('Farmer ID encryption key is invalid');
    }
    return $key;
}

/** Derive the purpose-specific key from the stable application secret. */
function vayuma_farmer_id_derived_key(string $secret): string
{
    if (strlen($secret) < 32) {
        throw new RuntimeException('Farmer ID encryption secret is too short');
    }
    $key = hash_hkdf(
        'sha256',
        $secret,
        SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
        'vayuma:farmer-id:v1',
        'vayuma:farmer-id:kdf-salt:v1'
    );
    if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException('Farmer ID encryption key derivation failed');
    }
    return $key;
}

/** Read the operator-provisioned persistent key file. Never creates a key. */
function vayuma_farmer_id_file_key(): string
{
    $path = getenv('VAYUMA_FARMER_ID_KEY_FILE');
    if (!is_string($path) || $path === '') {
        throw new RuntimeException('Farmer ID key file is not configured');
    }
    if ($path[0] !== '/' || is_link($path) || !is_file($path) || !is_readable($path)) {
        throw new RuntimeException('Farmer ID key file is unavailable');
    }
    $permissions = fileperms($path);
    if ($permissions === false || ($permissions & 0077) !== 0) {
        throw new RuntimeException('Farmer ID key file permissions are unsafe');
    }
    $contents = file_get_contents($path);
    if (!is_string($contents) || $contents === '') {
        throw new RuntimeException('Farmer ID key file is unreadable');
    }
    return vayuma_farmer_id_decode_key($contents);
}

/**
 * Return configured decryption keys in priority order. Invalid configured
 * sources fail closed instead of silently falling through to a weaker source.
 *
 * @return list<string>
 */
function vayuma_farmer_id_keys(): array
{
    if (!function_exists('sodium_crypto_secretbox')) {
        throw new RuntimeException('ID encryption unavailable');
    }

    $keys = [];
    $explicit = getenv('VAYUMA_FARMER_ID_KEY');
    if (is_string($explicit) && $explicit !== '') {
        $keys[] = vayuma_farmer_id_decode_key($explicit);
    }

    $secret = getenv('VAYUMA_APP_SECRET');
    if (is_string($secret) && $secret !== '') {
        $keys[] = vayuma_farmer_id_derived_key($secret);
    }

    $keyFile = getenv('VAYUMA_FARMER_ID_KEY_FILE');
    if (is_string($keyFile) && $keyFile !== '') {
        $keys[] = vayuma_farmer_id_file_key();
    }

    if (!$keys) {
        throw new RuntimeException('Farmer ID encryption is not configured');
    }

    return array_values(array_unique($keys, SORT_STRING));
}

/** Primary key used for new ciphertext. */
function vayuma_farmer_id_key(): string
{
    return vayuma_farmer_id_keys()[0];
}

function vayuma_farmer_id_encrypt(string $value): string
{
    if (!vayuma_farmer_id_valid($value)) {
        throw new InvalidArgumentException('Invalid ID');
    }
    $key = vayuma_farmer_id_key();
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce . sodium_crypto_secretbox($value, $nonce, $key));
}

function vayuma_farmer_id_decrypt(?string $encoded): string
{
    if ($encoded === null || $encoded === '') {
        return '';
    }
    $bytes = base64_decode($encoded, true);
    if (!is_string($bytes) || strlen($bytes) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
        throw new RuntimeException('ID decryption unavailable');
    }
    $nonce = substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $ciphertext = substr($bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    foreach (vayuma_farmer_id_keys() as $key) {
        $plain = sodium_crypto_secretbox_open($ciphertext, $nonce, $key);
        if (is_string($plain) && vayuma_farmer_id_valid($plain)) {
            return $plain;
        }
    }
    throw new RuntimeException('ID decryption unavailable');
}
