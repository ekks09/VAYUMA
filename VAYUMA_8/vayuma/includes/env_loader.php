<?php
/**
 * VAYUMA — layered environment loader (2026-12-12 redo).
 *
 * One lookup helper for secrets and switches that mail/recovery code needs,
 * resolving each key from every place a deployment may keep it:
 *
 *   1. the process environment  getenv()/$_SERVER/$_ENV (Render, Apache,
 *      php-fpm — some SAPIs expose a variable to one of these but not to
 *      getenv(), so all three are checked);
 *   2. config/env.php           a local file that RETURNS an array (see
 *      config/env.example.php). If it does not return an array its raw
 *      KEY=VALUE text is parsed instead — an include of a non-PHP secrets
 *      file would otherwise dump its contents into the response;
 *   3. vayuma/.env or the repository-root .env  plain KEY=VALUE lines.
 *
 * Fail-closed: missing values return false so the calling config decides.
 * Values get the same paste-cleanup the AI layer learned the hard way
 * (config/ai.php): surrounding quotes and stray whitespace regularly break
 * Render/dashboard secrets.
 */

if (!function_exists('vayuma_env')) {
    /** Look up a key across process env, config/env.php and .env files. */
    function vayuma_env(string $key)
    {
        static $file = null;
        if ($file === null) {
            $file = array();
            // config/env.php — include defensively: never let a secrets file's
            // stray output or parse quirks leak into pages/API responses.
            $cfg = __DIR__ . '/../config/env.php';
            if (is_file($cfg)) {
                ob_start();
                try {
                    $arr = include $cfg;
                    if (is_array($arr)) $file = $arr;
                } catch (Throwable $e) {
                    error_log('VAYUMA env: config/env.php could not be included.');
                }
                ob_end_clean();
                if (!$file) {
                    // Not a return-array file: parse its raw text as KEY=VALUE.
                    foreach (preg_split('/\r\n|\r|\n/', (string)file_get_contents($cfg)) as $line) {
                        $line = trim($line);
                        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
                        [$k, $val] = explode('=', $line, 2);
                        $file[trim($k)] = trim($val);
                    }
                }
            }
            // .env files (app dir first, then repository root).
            foreach (array(__DIR__ . '/../.env', __DIR__ . '/../../.env') as $path) {
                if (!is_file($path) || !is_readable($path)) continue;
                foreach (preg_split('/\r\n|\r|\n/', (string)file_get_contents($path)) as $line) {
                    $line = trim($line);
                    if ($line === '' || $line[0] === '#') continue;
                    if (strpos($line, 'export ') === 0) $line = substr($line, 7);
                    if (strpos($line, '=') === false) continue;
                    [$k, $val] = explode('=', $line, 2);
                    $k = trim($k);
                    if ($k !== '') $file[$k] = trim($val);
                }
            }
        }
        // 1. Process environment — getenv, then $_SERVER/$_ENV (SAPIs differ).
        $val = getenv($key);
        if ($val === false || $val === null) {
            if (isset($_SERVER[$key])) $val = $_SERVER[$key];
            elseif (isset($_ENV[$key])) $val = $_ENV[$key];
        }
        if ($val !== false && $val !== null && trim((string)$val) !== '') {
            return vayuma_env_clean_value((string)$val);
        }
        // 2-3. File sources.
        if (array_key_exists($key, $file) && trim((string)$file[$key]) !== '') {
            return vayuma_env_clean_value((string)$file[$key]);
        }
        return false;
    }

    /**
     * Trim and strip one layer of pasted quotes (config/ai.php found Render
     * dashboard values arrive quoted, spaced or "Bearer "-prefixed). Only the
     * outer quotes are removed so values like sender names keep their spaces.
     */
    function vayuma_env_clean_value(string $v): string
    {
        $v = trim($v);
        for ($i = 0; $i < 2 && strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]; $i++) {
            $v = trim(substr($v, 1, -1));
        }
        // 2026-12-12 T23: markdown-link pastes ("[https://x](https://x)") from
        // dashboard copy/paste rendered as literal values and broke every URL
        // gate (recovery + OTP email links). Unwrap to the target URL.
        if (preg_match('/^\[[^\]]*\]\(([^)]+)\)$/', $v, $m)) {
            $v = trim($m[1]);
        }
        return $v;
    }

    /**
     * Presence-only report for operator diagnostics (never values): where each
     * key resolves from, or 'missing'. Used by recovery pages so a deployment
     * with a set-but-misplaced secret can see exactly what PHP finds.
     */
    function vayuma_env_presence_report(array $keys): array
    {
        $out = array();
        foreach ($keys as $key) {
            $source = 'missing';
            $raw = getenv($key);
            if (($raw === false || $raw === null || trim((string)$raw) === '') && isset($_SERVER[$key])) $raw = $_SERVER[$key];
            if (($raw === false || $raw === null || trim((string)$raw) === '') && isset($_ENV[$key])) $raw = $_ENV[$key];
            if ($raw !== false && $raw !== null && trim((string)$raw) !== '') {
                $source = 'server environment';
            } else {
                // Touch the resolver so both share one source-of-truth.
                $v = vayuma_env($key);
                if ($v !== false) $source = 'config/env.php or .env file';
            }
            $out[$key] = $source;
        }
        return $out;
    }
}
