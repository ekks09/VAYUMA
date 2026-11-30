<?php
require_once __DIR__ . '/role_routes.php';

function vayuma_payment_navigation(string $backHref, string $backLabel): void
{
    $homeUrl = htmlspecialchars(vayuma_platform_home_route(), ENT_QUOTES, 'UTF-8');
    $safeBackHref = htmlspecialchars($backHref, ENT_QUOTES, 'UTF-8');
    $safeBackLabel = htmlspecialchars($backLabel, ENT_QUOTES, 'UTF-8');

    echo '<nav class="va-payment-navigation" aria-label="Payment navigation">';
    echo '<a class="va-payment-navigation__brand" href="' . $homeUrl . '" aria-label="VAYUMA TRIX home">';
    echo '<img src="assets/images/brand/app-icon-192.png" alt="">';
    echo '<span>VAYUMA TRIX</span>';
    echo '</a>';
    echo '<a class="va-payment-navigation__back" href="' . $safeBackHref . '">';
    echo '<svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>' . $safeBackLabel;
    echo '</a>';
    echo '</nav>';
}
