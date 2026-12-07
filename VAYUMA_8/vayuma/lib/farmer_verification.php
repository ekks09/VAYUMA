<?php
/**
 * VAYUMA — Farmer verification gate for marketplace listing.
 *
 * Only fully verified farmers may list produce: the add-produce form and
 * the save endpoint both require stakeholder_profiles.verification_status
 * === 'verified' (the same status the storefront trust badge and the
 * "verified sellers only" filter read). Verification itself is granted by
 * staff/admins in the Verification Centre after the profile is complete;
 * this helper only reads the verdict. Fail-closed: a missing row, an
 * unmigrated table or a failed query all answer "not verified".
 */
if (!function_exists('vayuma_farmer_is_verified')) {
    function vayuma_farmer_is_verified(mysqli $conn, int $userId): bool
    {
        if ($userId < 1) {
            return false;
        }
        try {
            $stmt = $conn->prepare('SELECT verification_status FROM stakeholder_profiles WHERE user_id = ? LIMIT 1');
            if (!$stmt) {
                return false;
            }
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return ($row['verification_status'] ?? '') === 'verified';
        } catch (Throwable $e) {
            return false;
        }
    }
}
