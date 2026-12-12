<?php
/** VAYUMA — environment lookup with deployment-friendly fallbacks.
 *
 * 2026-12-12 (user order): mail/OTP settings must load wherever the host puts
 * them. Many PHP hosts never pass panel/.env values through getenv(), which
 * silently disabled password recovery "despite Brevo setup".
 *
 * Lookup order: real environment first (getenv), then config/env.php
 * (returns an array), then a .env file next to it. Empty values are treated
 * as unset so later fallbacks can fill them.
 */
function vayuma_env(string $key)
{
    $v = getenv($key);
    if ($v !== false && trim((string)$v) !== '') return (string)$v;
    static $file = null;
    if ($file === null) {
        $file = [];
        $cfg = __DIR__ . '/../config/env.php';
        if (is_file($cfg)) {
            $arr = include $cfg;
            if (is_array($arr)) {
                foreach ($arr as $k => $val) $file[(string)$k] = (string)$val;
            }
        }
        $envPath = __DIR__ . '/../.env';
        if (is_file($envPath)) {
            foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
                [$k, $val] = explode('=', $line, 2);
                $k = trim($k);
                $val = trim($val, " \t\"'");
                if ($k !== '' && !array_key_exists($k, $file)) $file[$k] = $val;
            }
        }
    }
    return (array_key_exists($key, $file) && trim((string)$file[$key]) !== '') ? (string)$file[$key] : false;
}
