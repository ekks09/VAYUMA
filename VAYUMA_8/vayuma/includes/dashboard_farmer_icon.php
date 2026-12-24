<?php
/**
 * VAYUMA farmer navigation icon (redesigned 2026-12-22).
 *
 * The old partial looked the glyph up by ENGLISH LABEL, so every Kiswahili
 * sidebar collapsed to the same 'checkmark', and three destinations that were
 * never listed ('Tasks & Spray', 'Cashbook', 'Local Pulse') shared it too.
 * Destinations are now keyed by the link target, which no translation changes;
 * the label map survives only as a fallback for pages that build their own
 * $navLinks with labels this file has not seen.
 *
 * data-nav-icon is the single decision. dashboard-sidebar-icons.js reads it and
 * decorates the same symbol instead of re-guessing from link text, so the
 * server-rendered icon and the visible tinted tile can no longer disagree.
 */
$navIcons = [
    'farmer_dashboard.php'         => 'overview',
    'dashboard.php'                => 'overview',
    'my_farms.php'                 => 'farms',
    'farm.php'                     => 'barn',
    'farm_log.php'                 => 'barn',
    'farm_analysis.php'            => 'score',
    'crops_enterprises.php'        => 'livestock',
    'calendar.php'                 => 'tasks',
    'crop_health.php'              => 'crop-health',
    'disease_helper.php'           => 'crop-health',
    'market_connect.php'           => 'market',
    'marketplace.php'              => 'market',
    'expenses.php'                 => 'cashbook',
    'finance_dashboard.php'        => 'cashbook',
    'budget_planner.php'           => 'cashbook',
    'add_produce.php'              => 'produce',
    'my_produce.php'               => 'produce',
    'community.php'                => 'community',
    'schemes.php'                  => 'schemes',
    'services.php'                 => 'services',
    'climate.php'                  => 'climate',
    'weather.php'                  => 'weather',
    'soil_analysis.php'            => 'soil',
    'farming_score.php'            => 'score',
    'crop_opportunities.php'       => 'opportunity',
    'subscription.php'             => 'subscription',
    'admin_subscriptions.php'      => 'subscription',
    'help_support.php'             => 'help',
    'profile.php'                  => 'profile',
    'role.php'                     => 'category',
    'notifications.php'            => 'bell',
    'admin_verification.php'       => 'verify',
    'ai_preferences.php'           => 'ai',
    'orders.php'                   => 'produce',
];
// Query-carrying destinations that share a page but mean different things.
$navFeatureIcons = ['ai' => 'ai', 'marketplace' => 'market', 'finance' => 'cashbook', 'community' => 'community'];

$query = (string)parse_url($href ?? '', PHP_URL_QUERY);
parse_str($query, $navQueryVars);
$key = basename((string)parse_url($href ?? '', PHP_URL_PATH));
$navIcon = $navFeatureIcons[(string)($navQueryVars['feature'] ?? '')] ?? ($navIcons[$key] ?? null);
if ($navIcon === null) {
    // Legacy label fallback, kept so pages outside the farmer shell still get a glyph.
    $navIconsByLabel = [
        'Overview' => 'overview', 'Dashboard' => 'overview', 'My Farms' => 'farms',
        'Farm Calendar' => 'tasks', 'Crop Calendar' => 'tasks', 'Tasks & Spray' => 'tasks',
        'Crops & Enterprises' => 'livestock', 'Crops & Livestock' => 'livestock',
        'Crop Health' => 'crop-health', 'Disease Helper' => 'crop-health',
        'Farm Profile' => 'barn', 'Agricultural Services' => 'services',
        'Help & Support' => 'help', 'Profile & Settings' => 'profile',
        'Subscription' => 'subscription', 'Climate Guidance' => 'climate', 'Weather' => 'weather',
        'Soil Analysis' => 'soil', 'Farming Score' => 'score', 'Crop Opportunities' => 'opportunity',
        'Marketplace' => 'market', 'Market Connect' => 'market', 'Add Produce' => 'produce',
        'List Produce' => 'produce', 'My Produce' => 'produce', 'My Orders' => 'produce',
        'Produce Requests' => 'produce', 'VAYUMA TRIX AI' => 'ai', 'AI Preferences' => 'ai',
        'Notifications' => 'bell', 'Gov Schemes' => 'schemes', 'Government Schemes' => 'schemes',
        'Community' => 'community', 'Local Pulse' => 'community', 'Cashbook' => 'cashbook',
        'Expenses' => 'cashbook', 'Expenses & Ledger' => 'cashbook', 'Ledger & Cashflow' => 'cashbook',
        'Budget Planner' => 'cashbook', 'Verification' => 'verify',
    ];
    $navIcon = $navIconsByLabel[$label ?? ''] ?? 'default';
}
$navSpriteUrl = isset($vayumaNavUse) ? $vayumaNavUse($navIcon)
    : 'frontend/images/nav-icons.svg?v=1#va-nav-' . htmlspecialchars($navIcon, ENT_QUOTES, 'UTF-8');
?><span class="va-nav-icon" data-nav-icon="<?= htmlspecialchars($navIcon, ENT_QUOTES, 'UTF-8') ?>"><svg class="va-icon" width="20" height="20" aria-hidden="true" focusable="false"><use href="<?= $navSpriteUrl ?>"/></svg></span>
