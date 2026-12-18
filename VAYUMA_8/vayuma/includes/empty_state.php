<?php
/**
 * VAYUMA — Reusable empty-state component (Step 5A).
 *
 * vayuma_empty_state(
 *     string $icon,       // symbol id from frontend/images/icons.svg (no "va-icon-" prefix)
 *     string $title,      // what is missing
 *     string $why,        // why the section may be empty
 *     ?string $ctaLabel,  // next action label (rendered only with $ctaHref)
 *     ?string $ctaHref    // next action target — callers pass only links the
 *                         // current role is authorised to use
 * ): string
 *
 * Renders the shared .va-empty pattern (assets/css/vayuma-ui.css). Every part
 * is escaped; the component never invents content or fake counts.
 */
if (!function_exists('vayuma_empty_state')) {
    function vayuma_empty_state(string $icon, string $title, string $why, ?string $ctaLabel = null, ?string $ctaHref = null): string
    {
        $hd = static function (?string $v): string {
            return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        };
        $cta = '';
        if ($ctaLabel !== null && $ctaHref !== null && $ctaLabel !== '' && $ctaHref !== '') {
            $cta = '<a class="va-btn va-btn--outline va-btn--sm" href="' . $hd($ctaHref) . '">' . $hd($ctaLabel) . '</a>';
        }
        return '<section class="va-empty">'
            . '<svg class="va-icon" width="34" height="34" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-' . $hd($icon) . '"/></svg>'
            . '<h3>' . $hd($title) . '</h3>'
            . '<p>' . $hd($why) . '</p>'
            . $cta
            . '</section>';
    }
}
