<?php
/**
 * VAYUMA — Shared role-aware workspace navigation (Step 5 consolidation).
 *
 * ONE navigation definition consumed by the mobile bottom navigation
 * (includes/mobile_bottom_nav.php) and available to any shell. Role decides
 * visibility; hiding a link here is never authorisation — every destination
 * still enforces its own server-side role check.
 *
 * Structure per role: ['primary' => label=>[href, icon] (exactly 5),
 *                      'more'    => label=>[href, icon] (secondary services)].
 * Every href must be a real page in the repository (regression-tested).
 */
require_once __DIR__ . '/../includes/role_routes.php';
require_once __DIR__ . '/staff_admin_nav.php';

function vayuma_workspace_nav(string $role): array
{
    $role = strtolower(trim($role));
    $commonTail = [
        'VAYUMA TRIX AI' => ['feature_access.php?feature=ai', 'ai'],
        'Subscription' => ['subscription.php', 'subscription'],
    ];
    /* Staff Access + Admin portal groups (session-gated, see
       staff_admin_nav.php): appended to every role's overflow so the
       portal survives shell redesigns; empty for ordinary accounts. */
    $saGroups = vayuma_staff_admin_groups();
    $saFlat = [];
    foreach ($saGroups as $saGroup) {
        foreach ($saGroup as $saLabel => $saDest) {
            $saFlat[$saLabel] = $saDest;
        }
    }

    switch ($role) {
        case 'farmer':
            /* Master-spec IA: mobile dock = Overview / Enterprises /
               [+ Log centre FAB] / Market / Community + grouped More
               drawer. 'groups' drives the drawer headings (and mirrors
               the dashboard sidebar grouping). */
            return [
                'primary' => [
                    'Overview' => ['farmer_dashboard.php', 'dashboard'],
                    'Enterprises' => ['crops_enterprises.php', 'crops'],
                    'Market' => ['market_connect.php', 'marketplace'],
                    'Community' => ['farmer_community.php', 'globe'],
                ],
                'center' => ['+ Log', 'calendar.php#fc-add-h', 'activity'],
                'groups' => [
                    'Farm' => [
                        'My Farms' => ['my_farms.php', 'farm'],
                        'Tasks & Spray' => ['calendar.php', 'calendar-days'],
                        'Crop Health' => ['crop_health.php', 'diseases'],
                        'Intelligence' => ['intelligence.php', 'ai'],
                        'Profile' => ['profile.php', 'profile'],
                    ],
                    'Market & Finance' => [
                        'Cashbook' => ['expenses.php', 'orders'],
                        'List Produce' => ['add_produce.php', 'marketplace'],
                    ],
                    'Community & Advisory' => [
                        'Local Pulse' => ['farmer_community.php', 'globe'],
                        'Inbox' => ['community_inbox.php', 'bell'],
                        'Gov Schemes' => ['schemes.php', 'target'],
                    ],
                ] + $saGroups,
                'more' => [
                    'Farm Profile' => ['farm.php', 'soil'],
                    'Agricultural Services' => ['services.php', 'agricultural-services'],
                    'Weather' => ['weather.php', 'weather'],
                    'Notifications' => ['notifications.php', 'bell'],
                    'AI Preferences' => ['ai_preferences.php', 'ai'],
                    'Climate Guidance' => ['climate.php', 'globe'],
                    'Soil Analysis' => ['soil_analysis.php', 'soil'],
                    'Crop Calendar' => ['crop_calendar.php', 'education'],
                    'Disease Helper' => ['disease_helper.php', 'diseases'],
                    'Farming Score' => ['farming_score.php', 'target'],
                    'Help & Support' => ['help_support.php', 'help'],
                ] + $commonTail,
            ];

        case 'buyer':
            return [
                'primary' => [
                    'Home' => ['buyer_dashboard.php', 'dashboard'],
                    'Marketplace' => ['market_connect.php', 'marketplace'],
                    'My Orders' => ['my_orders.php', 'orders'],
                    'Deliveries' => ['deliveries.php', 'transport'],
                    'Profile' => ['profile.php', 'profile'],
                ],
                'more' => [
                    'Recommended' => ['recommended.php', 'target'],
                    'My Buyer Profile' => ['buyer_profile.php', 'profile'],
                ] + $commonTail + $saFlat,
            ];

        case 'extension_officer':
            return [
                'primary' => [
                    'Home' => ['extension_dashboard.php', 'dashboard'],
                    'Marketplace' => ['market_connect.php', 'marketplace'],
                    'Requests' => ['stakeholder_requests.php', 'orders'],
                    'Directory' => ['stakeholder_directory.php', 'globe'],
                    'Profile' => ['profile.php', 'profile'],
                ],
                'more' => [
                    'Extension Resources' => ['extension_resources.php', 'education'],
                    'Support Requests' => ['agricultural_support_requests.php', 'help'],
                    'Exchange' => ['stakeholder_offers.php', 'tag'],
                ] + $commonTail + $saFlat,
            ];

        default:
            /* Cooperative, researcher, and every other stakeholder category:
             * the shared operational spine. A role can be given its own case
             * above without touching the shells. */
            $dashboard = vayuma_role_route($role, 'dashboard') ?: 'dashboard.php';
            return [
                'primary' => [
                    'Home' => [$dashboard, 'dashboard'],
                    'Marketplace' => ['market_connect.php', 'marketplace'],
                    'Requests' => ['stakeholder_requests.php', 'orders'],
                    'Directory' => ['stakeholder_directory.php', 'globe'],
                    'Profile' => ['profile.php', 'profile'],
                ],
                'more' => [
                    'Exchange' => ['stakeholder_offers.php', 'tag'],
                ] + $commonTail + $saFlat,
            ];
    }
}
