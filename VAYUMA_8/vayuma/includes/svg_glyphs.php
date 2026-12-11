<?php
/**
 * VAYUMA official SVG glyph helper.
 *
 * Every UI symbol is drawn from the shared sprite at
 * frontend/images/icons.svg (va-icon-*), the one official symbol language for
 * the product. Emoji and unicode glyph characters are not used in rendered UI
 * so every surface — web and PWA — renders identically.
 */

if (!function_exists('vayuma_svg_glyph')) {
    function vayuma_svg_glyph(string $name, string $size = '1em'): string
    {
        $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        $safeSize = htmlspecialchars($size, ENT_QUOTES, 'UTF-8');
        return '<svg class="va-icon" width="' . $safeSize . '" height="' . $safeSize . '" aria-hidden="true" focusable="false">'
            . '<use href="frontend/images/icons.svg?v=20261210#va-icon-' . $safeName . '"></use></svg>';
    }
}
