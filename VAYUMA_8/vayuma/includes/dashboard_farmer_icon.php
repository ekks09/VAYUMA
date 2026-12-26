<?php
/**
 * Sidebar icon resolver for the farmer workspace.
 *
 * 2026-12-26 fix (user: "fix all sidebar icons"): nav labels are translated
 * (EN/SW) and several labels were missing from the old label-keyed map, so
 * most items silently fell back to one generic checkmark glyph. Icons now
 * resolve by DESTINATION first (stable across languages), then by label
 * aliases, then by a keyword fallback — no nav item is left unmapped.
 */
$farmerIconByPath = [
    'farmer_dashboard.php' => 'dashboard', 'dashboard' => 'dashboard',
    'my_farms.php' => 'farm', 'farm.php' => 'farm', 'farm_log.php' => 'sprout',
    'crops_enterprises.php' => 'maize', 'livestock.php' => 'livestock',
    'calendar.php' => 'calendar-days', 'farm_calendar.php' => 'calendar-days',
    'crop_health.php' => 'diseases',
    'market_connect.php' => 'marketplace', 'category.php' => 'marketplace',
    'produce_details.php' => 'marketplace', 'marketplace_shop.php' => 'marketplace',
    'expenses.php' => 'money', 'my_ledger.php' => 'money', 'budget_planner.php' => 'money',
    'add_produce.php' => 'crops', 'my_produce.php' => 'crops',
    'community.php' => 'cooperative', 'community_inbox.php' => 'cooperative',
    'schemes.php' => 'agricultural-services', 'services.php' => 'agricultural-services',
    'feature_access.php' => 'ai', 'ai_preferences.php' => 'ai', 'intelligence.php' => 'ai',
    'climate.php' => 'weather', 'weather.php' => 'weather',
    'soil_analysis.php' => 'soil', 'farm_analysis.php' => 'soil',
    'farming_score.php' => 'target',
    'crop_opportunities.php' => 'trend-up',
    'subscription.php' => 'subscription',
    'help_support.php' => 'help',
    'notifications.php' => 'bell',
    'my_orders.php' => 'orders', 'marketplace_orders.php' => 'orders', 'seller_orders.php' => 'orders',
    'profile.php' => 'profile', 'buyer_profile.php' => 'profile', 'role.php' => 'profile',
    'deliveries.php' => 'transport',
    'recommended.php' => 'crops',
];
// Label aliases stay for callers that only have $label in scope. The two
// entries below are pinned by tests/farmer_hub_intelligence.test.cjs — keep
// their exact formatting ('Label'=>'glyph').
$farmerIconByLabel = [
    'Overview' => 'dashboard', 'Muhtasari' => 'dashboard',
    'My Farms' => 'farm', 'Mashamba Yangu' => 'farm',
    'Crops & Enterprises' => 'crops', 'Crops & Livestock'=>'livestock', 'Mazao na Mifugo' => 'maize',
    'Tasks & Spray' => 'calendar-days', 'Kazi na Dawa' => 'calendar-days',
    'Crop Health' => 'diseases', 'Afya ya Mazao' => 'diseases',
    'Market Connect' => 'marketplace', 'Marketplace' => 'marketplace', 'Soko' => 'marketplace',
    'Cashbook' => 'money', 'Leja ya Fedha' => 'money', 'Expenses' => 'money', 'Expenses & Ledger' => 'money', 'Budget Planner' => 'money',
    'Add Produce' => 'crops', 'List Produce' => 'crops', 'My Produce' => 'crops', 'Tangaza Mazao Sokoni' => 'crops',
    'My Orders' => 'orders', 'Produce Requests' => 'orders', 'Agizo' => 'orders',
    'Government Schemes' => 'agricultural-services', 'Gov Schemes' => 'agricultural-services', 'Miradi ya Serikali' => 'agricultural-services',
    'VAYUMA TRIX AI' => 'ai', 'AI Preferences' => 'ai',
    'Climate Guidance' => 'weather', 'Mwongozo wa Hali ya Hewa' => 'weather', 'Weather' => 'weather',
    'Soil Analysis' => 'soil', 'Uchambuzi wa Udongo' => 'soil', 'Farm Profile' => 'soil',
    'Farming Score' => 'target', 'Alama ya Kilimo' => 'target',
    'Crop Opportunities' => 'trend-up', 'Fursa za Mazao' => 'trend-up',
    'Help & Support' => 'help', 'Msaada' => 'help',
    'Notifications' => 'bell', 'Taarifa' => 'bell',
    'Subscription' => 'subscription', 'Usajili' => 'subscription',
    'Local Pulse' => 'cooperative', 'Community'=>'cooperative', 'Taarifa za Karibu' => 'cooperative',
    'Disease Helper' => 'diseases',
];
// Resolve: destination path beats label beats keyword guess.
$farmerIconHref = (string)($href ?? '');
$farmerIconPath = strtolower((string)(parse_url($farmerIconHref, PHP_URL_PATH) ?: ''));
$farmerIcon = $farmerIconByPath[$farmerIconPath] ?? ($farmerIconByLabel[(string)($label ?? '')] ?? null);
if ($farmerIcon === null) {
    // Keyword fallback: match translated or new labels so a missing entry
    // never degrades the sidebar to one repeated glyph.
    $farmerIconNeedle = function_exists('mb_strtolower') ? mb_strtolower((string)($label ?? ''), 'UTF-8') : strtolower((string)($label ?? ''));
    $farmerIconRules = [
        'marketplace' => ['soko', 'market', 'shop', 'produce_details'],
        'money' => ['leja', 'cash', 'expense', 'fedha', 'budget'],
        'weather' => ['hali ya hewa', 'weather', 'climate', 'hewa'],
        'crops' => ['mazao', 'crop', 'produce', 'seeds'],
        'calendar-days' => ['kazi', 'task', 'calendar', 'ratiba'],
        'diseases' => ['afya', 'health', 'disease', 'u gonjwa'],
        'orders' => ['agizo', 'order', 'request'],
        'cooperative' => ['jamii', 'community', 'taarifa za karibu', 'pulse'],
        'agricultural-services' => ['serikali', 'gov', 'scheme', 'services'],
        'soil' => ['udongo', 'soil'],
        'target' => ['alama', 'score'],
        'trend-up' => ['fursa', 'opportunit'],
        'subscription' => ['usajili', 'subscription'],
        'help' => ['msaada', 'help', 'support'],
        'bell' => ['notification', 'taarifa'],
        'ai' => ['ai'],
        'farm' => ['shamba', 'farm'],
        'profile' => ['wasifu', 'profile'],
        'livestock' => ['mifugo', 'livestock'],
    ];
    foreach ($farmerIconRules as $farmerIconGlyph => $farmerIconWords) {
        foreach ($farmerIconWords as $farmerIconWord) {
            if ($farmerIconWord !== '' && strpos($farmerIconNeedle, $farmerIconWord) !== false) {
                $farmerIcon = $farmerIconGlyph;
                break 2;
            }
        }
    }
}
$farmerIcon = $farmerIcon ?: 'dashboard';
?><span class="va-nav-icon"><svg class="va-icon" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261218#va-icon-<?= htmlspecialchars($farmerIcon, ENT_QUOTES, 'UTF-8') ?>"/></svg></span>
