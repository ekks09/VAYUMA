<?php
// VAYUMA administrator allow-list.
// Add your own user ID here so you can access the Admin Control Room directly
// (without needing the Staff Access passphrase).
//
// Preferred local XAMPP setup: create config/admin.local.php (not publicly
// distributed) returning: <?php return [1, 7];  // replace with trusted admin IDs.
// Or set the VAYUMA_ADMIN_USER_IDS environment variable (comma-separated IDs).
//
// Two ways to get admin access:
//   1. Site admin allow-list (this file): add your user ID to $ADMIN_USER_IDS
//      — direct access, no passphrase needed.
//   2. Staff Access passphrase: set VAYUMA_STAFF_ADMIN_KEY in Render →
//      Environment (must differ from VAYUMA_STAFF_ONBOARD_KEY), then unlock
//      admin tools inside Staff Access (onboarding.php).
$ADMIN_USER_IDS = [120001];
$localAdminFile = __DIR__ . '/admin.local.php';
if (is_file($localAdminFile)) {
    $localIds = require $localAdminFile;
    if (is_array($localIds)) {
        $ADMIN_USER_IDS = array_merge($ADMIN_USER_IDS, $localIds);
    }
}
$rawAdminIds = getenv('VAYUMA_ADMIN_USER_IDS') ?: '';
if ($rawAdminIds !== '') {
    $ADMIN_USER_IDS = array_merge($ADMIN_USER_IDS, preg_split('/\s*,\s*/', $rawAdminIds));
}
$ADMIN_USER_IDS = array_values(array_unique(array_filter(array_map('intval', $ADMIN_USER_IDS), static fn($id) => $id > 0)));
function is_vayuma_admin(int $userId): bool {
    global $ADMIN_USER_IDS;
    return in_array($userId, $ADMIN_USER_IDS, true);
}
