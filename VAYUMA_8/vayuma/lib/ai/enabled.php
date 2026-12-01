<?php
/**
 * VAYUMA — one switch for every external AI feature (chat, Today's checklist,
 * AI suggestions, farm recommendations, intelligence page).
 *
 * VAYUMA_AI_EXTERNAL_ENABLED:
 *   1 / true / yes / on   → on (when NVIDIA_API_KEY is set)
 *   0 / false / no / off  → off, whatever else is set
 *   unset / ''            → on when NVIDIA_API_KEY is set
 *   anything else         → on when the key is set (logged). Before, values
 *                           such as "true" or "yes" failed closed and every
 *                           AI feature showed "AI unavailable".
 * NVIDIA_MODEL that is missing or not a valid id falls back to the default
 * model (config/ai.php) instead of turning AI off.
 * When AI is off, the reason is written once per request to the error log:
 *   "VAYUMA AI off: <reason>"  (never the key itself).
 */
if (!function_exists('vayuma_ai_external_enabled')) {
    function vayuma_ai_off_reason(): string
    {
        $flag = getenv('VAYUMA_AI_EXTERNAL_ENABLED');
        $flag = strtolower(trim((string)($flag === false ? '' : $flag), " \t\n\r\0\x0B\"'"));
        if (in_array($flag, ['0', 'false', 'no', 'off', 'disabled'], true)) return 'VAYUMA_AI_EXTERNAL_ENABLED=' . $flag;
        if (!in_array($flag, ['', '1', 'true', 'yes', 'on', 'enabled'], true)) {
            static $warned = false;
            if (!$warned) { $warned = true; error_log('VAYUMA AI: VAYUMA_AI_EXTERNAL_ENABLED has an unrecognised value; treating it as on. Use 1 or 0.'); }
        }
        $config = require __DIR__ . '/../../config/ai.php';
        $key = trim((string)($config['api_key'] ?? ''));
        $model = trim((string)($config['model'] ?? ''));
        if ($key === '') return 'NVIDIA_API_KEY is not set on this server';
        if (preg_match('/[\r\n]/', $key)) return 'NVIDIA_API_KEY contains a line break';
        if ($model === '' || preg_match('/^[a-zA-Z0-9_.\/-]{1,150}$/D', $model) !== 1) return 'no valid NVIDIA_MODEL';
        return '';
    }

    function vayuma_ai_external_enabled(): bool
    {
        static $logged = false;
        $reason = vayuma_ai_off_reason();
        if ($reason !== '' && !$logged) { $logged = true; error_log('VAYUMA AI off: ' . $reason); }
        return $reason === '';
    }
}
