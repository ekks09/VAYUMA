<?php
/** Policy helpers for the staff onboarding workspace.
 * A record is not an account, and a phone number is not proof of ownership.
 */
// A phone is an allowlist identifier, not proof of phone ownership. The account
// must also sign in and unlock with the separate staff passphrase.
function vayuma_onboarding_phone_allowed(string $phone, string $allowedPhones): bool
{
    $normalized = vayuma_onboarding_phone($phone);
    if ($normalized === null) return false;
    foreach (explode(',', $allowedPhones) as $candidate) {
        $allowed = vayuma_onboarding_phone(trim($candidate));
        if ($allowed !== null && hash_equals($allowed, $normalized)) return true;
    }
    return false;
}

/** Always look up the current account in the database; never trust a session phone. */
function vayuma_onboarding_authorized($conn, int $userId, string $allowedPhones): bool
{
    if ($userId <= 0 || $allowedPhones === '' || !$conn) return false;
    try {
        $stmt = $conn->prepare('SELECT phone FROM users WHERE id=? LIMIT 1');
        if (!$stmt) return false;
        $stmt->bind_param('i', $userId);
        if (!$stmt->execute()) { $stmt->close(); return false; }
        $result = $stmt->get_result();
        if (!$result) { $stmt->close(); return false; }
        $row = $result->fetch_assoc(); $stmt->close();
        $phone = is_string($row['phone'] ?? null) ? $row['phone'] : '';
        if (!vayuma_onboarding_phone_allowed($phone, $allowedPhones)) return false;
        // Fail closed if a legacy equivalent phone belongs to another account.
        require_once __DIR__ . '/login_identity.php';
        [$phone1, $phone2, $phone3] = vayuma_login_phone_variants($phone);
        $stmt = $conn->prepare("SELECT id FROM users WHERE phone_identity=? OR REPLACE(phone_identity, '.', '') IN (?, ?, ?) LIMIT 2");
        if (!$stmt) return false;
        $stmt->bind_param('ssss', $phone1, $phone1, $phone2, $phone3);
        if (!$stmt->execute()) { $stmt->close(); return false; }
        $result = $stmt->get_result();
        if (!$result) { $stmt->close(); return false; }
        $owner = $result->fetch_assoc(); $second = $result->fetch_assoc(); $stmt->close();
        return $owner && (int)$owner['id'] === $userId && !$second;
    } catch (Throwable $ignored) {
        error_log('VAYUMA staff authorization unavailable.');
        return false;
    }
}

/** Normalize phone numbers in the same way as the users.phone_identity index. */
function vayuma_onboarding_phone(string $raw): ?string
{
    $phone = preg_replace('/[\s.\-()]/', '', trim($raw));
    if (!is_string($phone) || !preg_match('/^\+?[0-9]{9,15}$/D', $phone)) return null;
    if (preg_match('/^\+?254([0-9]{9})$/D', $phone, $match)) return '0' . $match[1];
    return $phone;
}

/** Canonicalize county display variants (e.g. legacy Muranga and Murang'a) to one saved value. */
function vayuma_onboarding_county_key(string $name): string
{
    return strtolower((string)(preg_replace('/[^a-z]/i', '', trim($name)) ?? ''));
}

function vayuma_onboarding_counties(): array
{
    require_once __DIR__ . '/farm_setup_catalogue.php';
    return vayuma_kenya_counties_static();
}

function vayuma_onboarding_canonical_county(string $raw, array $allowed = []): ?string
{
    $key = vayuma_onboarding_county_key($raw);
    if ($key === '') return null;
    $canonical = null;
    foreach (vayuma_onboarding_counties() as $county) {
        if (vayuma_onboarding_county_key($county) === $key) { $canonical = $county; break; }
    }
    if ($canonical === null) return null;
    if ($allowed !== []) {
        $allowedKeys = array_map(static fn($name) => vayuma_onboarding_county_key((string)$name), $allowed);
        if (!in_array($key, $allowedKeys, true)) return null;
    }
    return $canonical;
}

/** Validation does not grant consent or create a VAYUMA login. National ID is optional for staff intake; account claim still verifies it separately. */
function vayuma_onboarding_validate(array $input, array $counties, bool $farmerIdOptional = true): array
{
    $get = static fn(string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
    $name = $get('full_name');
    $phone = vayuma_onboarding_phone($get('phone'));
    $county = vayuma_onboarding_canonical_county($get('county'), $counties) ?? '';
    $activity = $get('activity');
    $size = $get('farm_size');
    $unit = $get('farm_size_unit');
    $language = $get('preferred_language');
    $role = $get('role');
    $location = $get('farmer_location');
    require_once __DIR__ . '/onboarding_location.php';
    if ($location === '' && $role === 'farmer') {
        // 2026-12-12 staff rework: the recorded location IS the farm location.
        // The redundant free-text "Village or farm location" field is gone, so
        // derive the label from the recorded location: ward/sub-county names
        // first, then the captured GPS point (beats a bare county), then the
        // county. Manual entry still works when maps fail.
        $chain = [];
        foreach (['ward', 'sub_county'] as $chainKey) {
            $piece = $get($chainKey);
            if ($piece !== '' && !in_array($piece, $chain, true)) $chain[] = $piece;
        }
        if (count($chain) > 0) {
            $location = implode(', ', $chain);
        } elseif (vayuma_onboarding_gps_valid($get('latitude'), $get('longitude'))) {
            $location = 'GPS ' . $get('latitude') . ', ' . $get('longitude');
        } elseif ($get('county') !== '') {
            $location = $get('county');
        }
    }
    if (mb_strlen($location, 'UTF-8') > 255) $location = mb_substr($location, 0, 255, 'UTF-8');
    require_once __DIR__ . '/farmer_identity.php';
    $farmerIdInput = $get('farmer_id');
    $farmerId = function_exists('vayuma_farmer_id_normalize')
        ? vayuma_farmer_id_normalize($farmerIdInput)
        : preg_replace('/[^0-9]/', '', $farmerIdInput);
    require_once __DIR__ . '/role_routes.php';
    if ($name === '' || mb_strlen($name, 'UTF-8') > 100 || mb_strlen($name, 'UTF-8') < 2) return [null, 'Enter a full name of 2 to 100 characters.'];
    if ($phone === null) return [null, 'Enter a valid phone number.'];
    if ($county === '') return [null, 'Choose one of the 47 Kenyan counties from the County list.'];
    if (vayuma_role_route($role, 'dashboard') === null) return [null, 'Select a valid stakeholder category.'];
    if (!in_array($language, ['en', 'sw'], true)) return [null, 'Select a preferred language.'];
    if ($get('consent') !== 'yes') return [null, 'Confirm the person agreed to this record.'];
    if (mb_strlen($activity, 'UTF-8') > 255) return [null, 'Crops or livestock must be 255 characters or less.'];
    if ($role === 'farmer' && !$farmerIdOptional && !vayuma_farmer_id_valid($farmerId)) return [null, 'Enter a valid farmer ID number (5 to 20 digits).'];
    if ($role === 'farmer' && $farmerIdOptional && $farmerIdInput !== '' && !vayuma_farmer_id_valid($farmerId)) return [null, 'Enter a valid farmer ID number (5 to 20 digits).'];
    if ($role === 'farmer' && ($location === '' || mb_strlen($location, 'UTF-8') > 255)) return [null, 'Enter the farmer location (up to 255 characters).'];
    if ($role === 'farmer' && $activity === '') return [null, 'Enter primary crops or livestock.'];
    if ($role === 'farmer' && ($size === '' || $unit === '')) return [null, 'Enter farm size and unit.'];
    if (($size === '') !== ($unit === '')) return [null, 'Provide both farm size and unit.'];
    if ($size !== '' && (!preg_match('/^(?:0|[1-9][0-9]{0,6})(?:\.[0-9]{1,2})?$/D', $size) || (float)$size <= 0 || (float)$size > 1000000 || !in_array($unit, ['acres', 'hectares'], true))) return [null, 'Enter a valid farm size and unit.'];
    // Structured Kenyan location: county (above) plus optional sub-county and
    // ward, and optional GPS. Ward pinpoints Open-Meteo weather; without it
    // weather falls back to the sub-county/county centroid.
    require_once __DIR__ . '/onboarding_location.php';
    [$locationData, $locationError] = vayuma_onboarding_location_input($input, $counties);
    if ($locationError !== null) return [null, $locationError];
    return [['full_name'=>$name, 'phone'=>$phone, 'county'=>$county, 'role'=>$role, 'activity'=>$activity,
        'farm_size'=>$size !== '' ? $size : null, 'farm_size_unit'=>$unit !== '' ? $unit : null,
        'preferred_language'=>$language, 'farmer_id'=>$role === 'farmer' ? $farmerId : '', 'farmer_location'=>$role === 'farmer' ? $location : null,
        'location' => $locationData], null];
}
