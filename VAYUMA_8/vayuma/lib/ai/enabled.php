<?php
/**
 * VAYUMA — one switch for every external AI feature (chat, Today's checklist,
 * AI suggestions, farm recommendations, intelligence page).
 *
 * VAYUMA_AI_EXTERNAL_ENABLED:
 *   '1'          → on (when NVIDIA_API_KEY and NVIDIA_MODEL are usable)
 *   '0'          → off, whatever else is set
 *   unset / ''   → on when NVIDIA_API_KEY is set. Before, a missing flag
 *                  silently disabled every AI feature even with a valid key,
 *                  and they all showed "AI unavailable".
 */
if (!function_exists('vayuma_ai_external_enabled')) {
    function vayuma_ai_external_enabled(): bool
    {
        $flag = getenv('VAYUMA_AI_EXTERNAL_ENABLED');
        $flag = $flag === false ? '' : trim((string)$flag);
        if ($flag === '0') return false;
        if ($flag !== '1' && $flag !== '') return false; // unknown values fail closed
        $config = require __DIR__ . '/../../config/ai.php';
        $key = trim((string)($config['api_key'] ?? ''));
        $model = trim((string)($config['model'] ?? ''));
        return $key !== '' && !preg_match('/[\r\n]/', $key)
            && $model !== '' && preg_match('/^[a-zA-Z0-9_.\/-]{1,150}$/D', $model) === 1;
    }
}
