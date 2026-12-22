<?php
require __DIR__ . '/../vayuma/includes/user_menu_data.php';
function check($condition, $message) { if (!$condition) { fwrite(STDERR, "FAIL: $message\n"); exit(1); } }
check(vayuma_user_initials('Mary Wanjiku') === 'MW', 'initials');
check(vayuma_menu_plan(['status'=>'free_account'])[1] === 'active', 'free status');
check(vayuma_menu_plan(['status'=>'active','expires_at'=>'2000-01-01'])[0] === 'Expired', 'expired active status');
check(vayuma_menu_plan(['status'=>'payment_due','grace_period_ends_at'=>'2999-01-01'])[0] === 'Grace Period', 'grace status');
check(vayuma_menu_plan(['status'=>'payment_due','grace_period_ends_at'=>'2000-01-01'])[0] === 'Expired', 'elapsed grace status');
check(vayuma_menu_plan(['status'=>'negotiated_plan','negotiated_approved'=>0])[1] === 'unavailable', 'unapproved negotiated');
check(vayuma_menu_plan(null)[0] === 'Unavailable', 'missing plan');
$now = strtotime('2026-01-01 00:00:00 UTC');
check(vayuma_menu_plan(['status'=>'payment_due','grace_period_ends_at'=>'2026-01-02 00:00:00 UTC'], $now)[1] === 'grace', 'fixed-time grace');
check(vayuma_menu_plan(['status'=>'payment_due','grace_period_ends_at'=>'2025-12-31 00:00:00 UTC'], $now)[0] === 'Expired', 'fixed-time expired grace');
check(vayuma_menu_plan(['status'=>'active','expires_at'=>'2026-01-02 00:00:00 UTC'], $now)[0] === 'Active', 'fixed-time active');
check(vayuma_menu_plan(['status'=>'active','expires_at'=>'2025-12-31 00:00:00 UTC'], $now)[0] === 'Expired', 'fixed-time expired active');
$_SESSION = ['user_id'=>1,'logged_in'=>true,'role'=>'consumer','full_name'=>'<script>alert(1)</script>'];
ob_start(); require __DIR__ . '/../vayuma/includes/header_user_menu.php'; $html=ob_get_clean();
check(strpos($html,'<script>alert') === false, 'escape name');
check(strpos($html,'profile.php?return_to=consumer_dashboard.php') !== false, 'profile return');
check(strpos($html,'auth/logout.php') !== false, 'logout');
// 2026-12-22: user id 1 is NOT a site admin and this session has never entered the
// staff passphrase, yet the Staff Access entry must still be offered — access is the
// passphrase's job, not the menu's. The roster entry stays unlock-gated.
check(strpos($html,'href="onboarding.php">Staff Access</a>') !== false, 'staff entry offered to a plain member account');
check(strpos($html,'href="staff_accounts.php"') === false, 'staff roster still hidden until unlocked');
check(strpos($html,'vy-staff-entry') === false, 'no staff entry in the top bar markup');
// 2026-12-22 (user: "some complain they Cant see Staff Access portal from the User
// Profile"): below the pill breakpoint the menu trigger is a bare avatar, so the
// control now says what it is and what is inside it.
check(strpos($html, '<span class="vy-user-menu__label" aria-hidden="true">Menu</span>') !== false,
    'menu trigger is labelled on small screens');
check(strpos($html, 'title="Account menu \u2014 Profile, Staff Access, notifications, sign out"') !== false
    || strpos($html, 'title="Account menu — Profile, Staff Access, notifications, sign out"') !== false,
    'trigger title names Staff Access');
// A mismatched unlock fingerprint must not reveal the roster link either.
$_SESSION['onboarding_unlocked_user_id'] = 1;
$_SESSION['onboarding_key_fingerprint'] = 'not-a-real-fingerprint';
ob_start(); require __DIR__ . '/../vayuma/includes/header_user_menu.php'; $fakeUnlockHtml = ob_get_clean();
check(strpos($fakeUnlockHtml, 'href="staff_accounts.php"') === false, 'roster stays hidden unless the fingerprint matches');
unset($_SESSION['onboarding_unlocked_user_id'], $_SESSION['onboarding_key_fingerprint']);
$_SERVER['SCRIPT_NAME'] = '/subscription.php';
ob_start(); require __DIR__ . '/../vayuma/includes/header_user_menu.php'; $subscriptionHtml=ob_get_clean();
check(strpos($subscriptionHtml,'profile.php?return_to=subscription.php') !== false, 'subscription origin');
echo "PASS menu status, initials, escaping and role return\n";
