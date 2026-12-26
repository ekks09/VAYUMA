<?php
/**
 * Sidebar icon resolver for the consumer workspace.
 * 2026-12-26 fix: keyed by destination first (labels are translated), label
 * aliases second — no more generic-checkmark fallback for renamed links.
 */
$consumerIconByPath = [
    'consumer_dashboard.php' => 'dashboard', 'dashboard' => 'dashboard',
    'market_connect.php' => 'marketplace', 'category.php' => 'marketplace', 'produce_details.php' => 'marketplace',
    'my_orders.php' => 'orders', 'marketplace_orders.php' => 'orders',
    'deliveries.php' => 'transport',
    'recommended.php' => 'crops',
    'feature_access.php' => 'ai',
    'profile.php' => 'profile', 'role.php' => 'profile',
    'notifications.php' => 'bell',
    'subscription.php' => 'subscription',
    'help_support.php' => 'help',
];
$consumerIconByLabel = [
    'Dashboard' => 'dashboard', 'Dashibodi' => 'dashboard',
    'Marketplace' => 'marketplace', 'Soko' => 'marketplace',
    'My Orders' => 'orders', 'Maagizo Yangu' => 'orders',
    'Deliveries' => 'transport', 'Usafirishaji' => 'transport',
    'Agricultural Products' => 'crops', 'Bidhaa za Kilimo' => 'crops',
    'Recommended' => 'crops',
    'VAYUMA TRIX AI' => 'ai',
    'My Profile' => 'profile', 'Wasifu Wangu' => 'profile',
    'Profile & Settings' => 'profile', 'Wasifu na Mipangilio' => 'profile',
];
$consumerIconHref = (string)($href ?? '');
$consumerIconPath = strtolower((string)(parse_url($consumerIconHref, PHP_URL_PATH) ?: ''));
$icon = $consumerIconByPath[$consumerIconPath] ?? ($consumerIconByLabel[(string)($label ?? '')] ?? 'dashboard');
?><span class="va-nav-icon"><svg class="va-icon" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261218#va-icon-<?= htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') ?>"/></svg></span>
