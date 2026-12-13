<?php
require_once __DIR__ . '/svg_glyphs.php';
require_once __DIR__ . '/user_menu_data.php';
if (isset($_SESSION['user_id']) && ($_SESSION['logged_in'] ?? false) === true):
    [$vyUser, $vyPlan] = vayuma_menu_data($conn ?? null);
    [$vyStatus, $vyStatusClass, $vyDate] = vayuma_menu_plan($vyPlan);
    $vyState = vayuma_subscription_state($vyPlan);
    $vyName = trim((string)($vyUser['full_name'] ?? '')) ?: 'Member';
    $vyRole = ucwords(str_replace('_', ' ', (string)($_SESSION['role'] ?? 'Member')));
    $vyContact = trim((string)($vyUser['email'] ?? '')) ?: trim((string)($vyUser['phone'] ?? ''));
    $vyDashboard = vayuma_dashboard_return_route();
    $vyOrigin = basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'subscription.php' ? 'subscription.php' : $vyDashboard;
    $vyProfile = 'profile.php?return_to=' . rawurlencode($vyOrigin);
    $vyAvatarKey = 'avatar_' . (int)$_SESSION['user_id'] . '.jpg';
    require_once __DIR__ . '/avatar_storage.php';
    $vyAvatarDir = vayuma_avatar_uses_tidb() ? null : vayuma_avatar_directory();
    $vyHasAvatar = ($vyUser['avatar_url'] ?? '') === $vyAvatarKey && (vayuma_avatar_uses_tidb()
        ? vayuma_avatar_tidb_exists($conn ?? null, (int)$_SESSION['user_id'])
        : $vyAvatarDir !== null && is_file($vyAvatarDir . '/' . $vyAvatarKey) && !is_link($vyAvatarDir . '/' . $vyAvatarKey));
    // Adapter uploads (api/profile/avatar.php) store a direct URL instead.
    $vyAvatarSrc = null;
    if (!$vyHasAvatar) {
        require_once __DIR__ . '/../lib/media_storage.php';
        $vyAvatarSrc = vayuma_media_avatar_src($vyUser['avatar_url'] ?? null, (int)$_SESSION['user_id'], (int)$_SESSION['user_id']);
    }
    require_once __DIR__ . '/account_admin.php';
    require_once __DIR__ . '/onboarding_policy.php';
    require_once __DIR__ . '/onboarding_config.php';
    $vyUserIdInt = (int)$_SESSION['user_id'];
    $vyStaffPhones = vayuma_onboarding_staff_phones();
    $vyIsStaff = vayuma_account_is_site_admin($vyUserIdInt)
        || vayuma_staff_unlocked($vyUserIdInt)
        || vayuma_staff_admin_active($vyUserIdInt)
        || ($vyStaffPhones !== '' && ($conn ?? null) instanceof mysqli && vayuma_onboarding_authorized($conn, $vyUserIdInt, $vyStaffPhones));
    // 2026-12-13 user correction: the topbar stays exactly as it was — the
    // Admin entry lives INSIDE Staff Access (staff_accounts.php Admin Portal),
    // never pinned on the top header (it crowded the language selector).
    $vyIsAdmin = function_exists('vayuma_account_is_site_admin') && vayuma_account_is_site_admin($vyUserIdInt);
    $vyIsStaffUnlocked = function_exists('vayuma_staff_unlocked') && vayuma_staff_unlocked($vyUserIdInt);
    // D08 (2026-12-12 master spec): Staff Access topbar entry is staff/admin
    // only; the avatar menu keeps the link (multi-staff identities included).
    $vyShowStaffTopbar = $vyIsStaff;
    $vyProfilePill = !empty($showTopbarProfilePill);
    $vyShortName = trim((string)(explode(' ', $vyName)[0] ?? $vyName));
    $vyH = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<div class="vy-account-controls">
<?php if (empty($hideTopbarTrialPill) && ($vyState['key'] ?? '') === 'trial' && ($vyState['days_left'] ?? null) !== null): ?>
<a class="vy-nav-trial-pill" href="subscription.php" style="display:inline-flex;align-items:center;gap:6px;padding:4px 11px;border-radius:999px;background:rgba(16,185,129,0.12);border:1px solid rgba(16,185,129,0.35);color:#34D399;font-size:12px;font-weight:700;text-decoration:none;font-variant-numeric:tabular-nums;">
  <span style="width:6px;height:6px;border-radius:50%;background:#10B981;" aria-hidden="true"></span>
  Free Trial: <?= (int)$vyState['days_left'] ?> day<?= (int)$vyState['days_left'] === 1 ? '' : 's' ?> left
</a>
<?php endif; ?>
<?php if ($vyShowStaffTopbar): ?><a class="vy-staff-entry" href="onboarding.php">Staff Access</a><?php endif; ?>
<?php if (!empty($vyIsAdmin)): ?><a class="vy-staff-entry" href="admin_dashboard.php">Admin</a><?php endif; ?>
<?php require __DIR__ . '/notification_bell.php'; ?>
<details class="vy-user-menu<?= $vyProfilePill ? ' vy-user-menu--pill' : '' ?>">
  <summary class="vy-user-menu__trigger" aria-label="Open account menu" aria-expanded="false">
    <span class="vy-user-menu__avatar-wrap">
      <?php if ($vyHasAvatar): ?><img class="vy-user-menu__avatar" src="avatar.php" alt="" data-avatar-for="<?= (int)$_SESSION['user_id'] ?>"><?php elseif (!empty($vyAvatarSrc)): ?><img class="vy-user-menu__avatar" src="<?= $vyH($vyAvatarSrc) ?>" alt="" data-avatar-for="<?= (int)$_SESSION['user_id'] ?>"><?php else: ?><span class="vy-user-menu__avatar vy-user-menu__initials" data-avatar-for="<?= (int)$_SESSION['user_id'] ?>"><?= $vyH(vayuma_user_initials($vyName)) ?></span><?php endif; ?>
      <span class="vy-user-menu__dot vy-user-menu__dot--<?= $vyH($vyStatusClass) ?>" aria-hidden="true"></span>
    </span>
    <?php if ($vyProfilePill): ?>
      <span class="vy-user-menu__meta">
        <strong class="vy-user-menu__name"><?= $vyH($vyShortName) ?></strong>
        <span class="vy-user-menu__pill-role"><?= $vyH($vyRole) ?></span>
      </span>
    <?php endif; ?>
  </summary>
  <div class="vy-user-menu__popover">
    <div class="vy-user-menu__summary"><strong><?= $vyH($vyName) ?></strong><span class="vy-user-menu__role"><?= $vyH($vyRole) ?></span><?php if ($vyContact !== ''): ?><span class="vy-user-menu__contact"><?= $vyH($vyContact) ?></span><?php endif; ?></div>
    <div class="vy-user-menu__plan"><strong><?= $vyH($vyPlan['stakeholder_name'] ?? 'Subscription') ?></strong><span class="vy-user-menu__status vy-user-menu__status--<?= $vyH($vyStatusClass) ?>"><?= $vyH($vyStatus) ?></span><?php if ($vyDate && $vyState['date_label']): ?><small><?= $vyH($vyState['date_label']) ?>: <?= $vyH($vyDate) ?></small><?php endif; ?><a href="subscription.php">Manage subscription</a></div>
    <a class="vy-user-menu__link" href="<?= $vyH($vyDashboard) ?>">Dashboard</a>
    <a class="vy-user-menu__link" href="<?= $vyH($vyProfile) ?>">Profile &amp; Settings</a>
    <a class="vy-user-menu__link" href="feature_access.php?feature=ai">VAYUMA TRIX AI</a>
    <a class="vy-user-menu__link" href="role.php">Change account category</a>
    <a class="vy-user-menu__link" href="onboarding.php">Staff Access</a>
    <?php if (!empty($vyIsStaffUnlocked)): ?><a class="vy-user-menu__link" href="staff_accounts.php">Staff accounts</a><?php endif; ?>
    <?php if (!empty($vyIsAdmin)): ?><a class="vy-user-menu__link" href="admin_dashboard.php">Admin dashboard</a><?php endif; ?>
    <a class="vy-user-menu__link" href="auth/logout.php">Sign out</a>
  </div>
</details>
</div>
<?php endif; ?>
