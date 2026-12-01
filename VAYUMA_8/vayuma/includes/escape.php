<?php
/**
 * VAYUMA — shared HTML escaping helper.
 *
 * Many pages declare their own h(); shared partials and libraries used to rely
 * on the including page having done so, which fatally broke any page that had
 * not (the farmer dashboard, market connect, admin marketplace). Require this
 * file wherever h() is used. The guard keeps page-level declarations working.
 */
if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('vayuma_display_label')) {
    /**
     * Farmer-facing label: removes internal test tags such as
     * "[Test Locations]" (any bracketed tag containing "test") and tidies the
     * spacing. Returns $fallback when nothing is left. Escape the result.
     */
    function vayuma_display_label($value, string $fallback = ''): string
    {
        $text = (string)preg_replace('/[\[(]\s*test[^\])]*[\])]/iu', ' ', (string)$value);
        $text = trim((string)preg_replace('/\s{2,}/u', ' ', $text), " \t\n\r\0\x0B-–—·,:");
        return $text === '' ? $fallback : $text;
    }
}

if (!function_exists('vayuma_is_test_label')) {
    /** True when a label is nothing but an internal test tag. */
    function vayuma_is_test_label($value): bool
    {
        return trim((string)$value) !== '' && vayuma_display_label($value) === '';
    }
}
