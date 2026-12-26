<?php
/**
 * VAYUMA — Farmer dashboard navigation icons.
 * Maps each nav label to an official SVG symbol id from frontend/images/icons.svg.
 * All destinations remain unchanged.
 */
$farmerIcons = [
    // Overview
    'Overview'           => 'dashboard',
    'Dashboard'          => 'dashboard',
    // Farm
    'My Farms'           => 'farm',
    'Crops & Livestock'  => 'livestock',
    'Tasks & Spray'      => 'spray-can',
    'Crop Health'        => 'diseases',
    'Farm Profile'       => 'soil',
    'Agricultural Services'=> 'agricultural-services',
    // Marketplace
    'Marketplace'        => 'marketplace',
    'Add Produce'        => 'crops',
    'List Produce'       => 'crops',
    'My Produce'         => 'crops',
    'My Orders'          => 'orders',
    'Produce Requests'   => 'orders',
    'RFQ Requests'       => 'orders',
    // Community & Advisory
    'Community'          => 'cooperative',
    'Local Pulse'        => 'bell',
    'Crop Health'        => 'diseases',
    'Disease Helper'     => 'diseases',
    'Government Schemes' => 'agricultural-services',
    'Gov Schemes'        => 'agricultural-services',
    // Account & Tools
    'VAYUMA TRIX AI'     => 'ai',
    'AI Preferences'     => 'ai',
    'Climate Guidance'   => 'weather',
    'Weather'            => 'weather',
    'Soil Analysis'      => 'soil',
    'Farming Score'      => 'target',
    'Crop Opportunities' => 'crops',
    'Subscription'       => 'subscription',
    'Help & Support'     => 'help',
    'Help'               => 'help',
    'Settings'           => 'profile',
    'Profile & Settings' => 'profile',
    'Profile'            => 'profile',
    // Navigation helpers
    'calendar-days'      => 'calendar-days',
    'orders'             => 'orders',
    'crops'              => 'crops',
    'livestock'          => 'livestock',
    'soil'               => 'soil',
    'agricultural-services'=> 'agricultural-services',
];
$farmerIcon = $farmerIcons[$label] ?? 'checkmark';
?><span class="va-nav-icon"><svg class="va-icon" width="20" height="20" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261218#va-icon-<?= htmlspecialchars($farmerIcon, ENT_QUOTES, 'UTF-8') ?>"/></svg></span>