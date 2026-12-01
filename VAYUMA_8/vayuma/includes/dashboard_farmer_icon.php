<?php
// Navigation icons map to existing VAYUMA symbols; all destinations remain unchanged.
$farmerIcons = [
    'Overview'=>'dashboard', 'My Farms'=>'farm', 'Farm Calendar'=>'calendar-days', 'Crops & Enterprises'=>'maize',
    'Farm Profile'=>'soil', 'Agricultural Services'=>'agricultural-services',
    'Help & Support'=>'help', 'Profile & Settings'=>'profile',
    'Climate Guidance'=>'weather', 'Soil Analysis'=>'soil',
    'Farming Score'=>'target', 'Crop Opportunities'=>'crops', 'Crop Calendar'=>'education',
    'Disease Helper'=>'diseases', 'Budget Planner'=>'money', 'Market Connect'=>'marketplace',
    'Add Produce'=>'crops', 'My Produce'=>'crops', 'My Orders'=>'orders',
    'Produce Requests'=>'orders', 'VAYUMA TRIX AI'=>'ai',
    'Weather'=>'weather', 'Notifications'=>'bell', 'AI Preferences'=>'ai',
];
$farmerIcon = $farmerIcons[$label] ?? 'checkmark';
?><span class="va-nav-icon"><svg class="va-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261201#va-icon-<?= htmlspecialchars($farmerIcon, ENT_QUOTES, 'UTF-8') ?>"/></svg></span>
