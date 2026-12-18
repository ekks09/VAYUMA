<?php
// Navigation icons map to existing VAYUMA symbols; all destinations remain unchanged.
$farmerIcons = [
    'Overview'=>'dashboard', 'My Farms'=>'farm', 'Farm Calendar'=>'calendar-days', 'Crop Calendar'=>'calendar-days', 'Crops & Enterprises'=>'maize',
    'Crop Health'=>'diseases', 'Farm Profile'=>'soil', 'Agricultural Services'=>'agricultural-services',
    'Help & Support'=>'help', 'Profile & Settings'=>'profile', 'Subscription'=>'checkmark',
    'Climate Guidance'=>'weather', 'Soil Analysis'=>'soil',
    'Farming Score'=>'target', 'Crop Opportunities'=>'crops',
    'Disease Helper'=>'diseases', 'Budget Planner'=>'money', 'Expenses'=>'money', 'Expenses & Ledger'=>'money',
    'Government Schemes'=>'agricultural-services', 'Market Connect'=>'marketplace', 'Marketplace'=>'marketplace',
    'Add Produce'=>'crops', 'List Produce'=>'crops', 'My Produce'=>'crops', 'My Orders'=>'orders',
    'Produce Requests'=>'orders', 'VAYUMA TRIX AI'=>'ai',
    'Weather'=>'weather', 'Notifications'=>'bell', 'AI Preferences'=>'ai',
    'Crops & Livestock'=>'livestock', 'Ledger & Cashflow'=>'money', 'Gov Schemes'=>'agricultural-services', 'Community'=>'cooperative',
];
$farmerIcon = $farmerIcons[$label] ?? 'checkmark';
?><span class="va-nav-icon"><svg class="va-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-<?= htmlspecialchars($farmerIcon, ENT_QUOTES, 'UTF-8') ?>"/></svg></span>
