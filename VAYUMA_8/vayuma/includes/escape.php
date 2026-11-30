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
