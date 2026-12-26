<?php
/**
 * Sidebar icon resolver for the buyer workspace.
 * 2026-12-26 fix: keyed by destination first (labels are translated), label
 * aliases second — no more generic-checkmark fallback for renamed links.
 */
$buyerIconByPath = [
    'buyer_dashboard.php' => 'dashboard', 'dashboard' => 'dashboard',
    'market_connect.php' => 'marketplace', 'category.php' => 'marketplace', 'produce_details.php' => 'marketplace',
    'my_orders.php' => 'orders', 'marketplace_orders.php' => 'orders',
    'deliveries.php' => 'transport',
    'recommended.php' => 'crops',
    'feature_access.php' => 'ai',
    'buyer_profile.php' => 'profile', 'profile.php' => 'profile', 'role.php' => 'profile',
    'notifications.php' => 'bell',
    'subscription.php' => 'subscription',
    'help_support.php' => 'help',
];
$buyerIconByLabel = [
    'Dashboard' => 'dashboard', 'Dashibodi' => 'dashboard',
    'Marketplace' => 'marketplace', 'Soko' => 'marketplace',
    'My Orders' => 'orders', 'Agizo Zangu' => 'orders', 'Maagizo Yangu' => 'orders',
    'Deliveries' => 'transport', 'Usafirishaji' => 'transport',
    'Agricultural Products' => 'crops', 'Bidhaa za Kilimo' => 'crops',
    'Recommended' => 'crops', 'Elimalikiwa' => 'crops',
    'VAYUMA TRIX AI' => 'ai',
    'My Profile' => 'profile', 'Wasifu Wangu' => 'profile',
    'Profile & Settings' => 'profile', 'Wasifu na Mipangilio' => 'profile',
];
$buyerIconHref = (string)($href ?? '');
$buyerIconPath = strtolower((string)(parse_url($buyerIconHref, PHP_URL_PATH) ?: ''));
$icon = $buyerIconByPath[$buyerIconPath] ?? ($buyerIconByLabel[(string)($label ?? '')] ?? 'dashboard');
?><span class="va-nav-icon"><svg class="va-icon" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261218#va-icon-<?= htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') ?>"/></svg></span>
