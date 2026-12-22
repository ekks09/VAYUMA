<?php
/**
 * VAYUMA — Staff Access + Admin navigation (single source of truth).
 *
 * Consumed by the mobile dock (includes/workspace_nav.php), the desktop
 * dashboard sidebars (includes/dashboard_sidebar.php,
 * includes/dashboard_generic_sidebar.php) and the account menu
 * (includes/header_user_menu.php) so the portal entry points survive
 * shell redesigns in ONE place instead of being re-added per shell.
 *
 * Visibility is session-gated, fail-closed:
 *  - Staff group: only when the Staff Access passphrase unlock is active
 *    for this account (vayuma_staff_unlocked, includes/account_admin.php).
 *    Destination pages re-check server-side; hiding a link here is never
 *    authorisation.
 *  - Admin group: only for allow-listed site administrators
 *    (vayuma_account_is_site_admin, config/admin.php). Every admin_*
 *    destination enforces the same allow-list itself.
 *
 * Shapes:
 *  vayuma_staff_admin_groups(): groupLabel => [label => [href, icon]]
 *  vayuma_staff_admin_links():  label => href  (flat, for sidebars)
 * Both are empty arrays for ordinary farmers/stakeholders.
 */
if (!function_exists('vayuma_staff_admin_state')) {
    require_once __DIR__ . '/account_admin.php';

    /** @return array{staff: bool, admin: bool} */
    function vayuma_staff_admin_state(): array
    {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        if ($uid <= 0 || (($_SESSION['logged_in'] ?? false) !== true)) {
            return ['staff' => false, 'admin' => false];
        }
        return [
            'staff' => function_exists('vayuma_staff_unlocked') && vayuma_staff_unlocked($uid),
            'admin' => (function_exists('vayuma_account_is_site_admin') && vayuma_account_is_site_admin($uid)) || (function_exists('vayuma_staff_admin_active') && vayuma_staff_admin_active($uid)),
        ];
    }

    /** Canonical portal destinations. Every href is a real page. */
    function vayuma_staff_admin_groups(): array
    {
        $state = vayuma_staff_admin_state();
        $groups = [];
        if ($state['staff']) {
            $groups['Staff Access'] = [
                'Staff workspace' => ['onboarding.php', 'farm'],
                'Manage accounts' => ['staff_accounts.php', 'profile']
            ];
        }
        if ($state['admin']) {
            $groups['Admin'] = [
                'Admin Control Room' => ['admin_dashboard.php', 'dashboard'],
                'Verification centre' => ['admin.php', 'bank'],
                'Verification queue' => ['admin_verification.php', 'checkmark'],
                'Subscriptions & pricing' => ['admin_subscriptions.php', 'money'],
                'Marketplace console' => ['admin_marketplace.php', 'marketplace'],
                'Categories' => ['admin_categories.php', 'tag'],
                'AI dashboard' => ['admin_ai_dashboard.php', 'ai'],
                'Knowledge base' => ['admin_agro_knowledge.php', 'education'],
                'Scheduling rules' => ['admin_agro_rules.php', 'calendar-days'],
                'Database Setup' => ['admin_setup.php', 'flask-conical'],
            ];
        }
        return $groups;
    }

    /** Flat label => href map for sidebar-style shells. */
    function vayuma_staff_admin_links(): array
    {
        $links = [];
        foreach (vayuma_staff_admin_groups() as $group) {
            foreach ($group as $label => $dest) {
                $links[$label] = $dest[0];
            }
        }
        return $links;
    }
}
