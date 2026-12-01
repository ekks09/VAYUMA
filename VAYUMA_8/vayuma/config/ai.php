<?php
// VAYUMA — AI provider configuration (Phase 7 per-task layer).
// Secrets come from the server environment, never from the browser or the
// repository. The top-level block is the DEFAULT provider; `tasks` may
// override model/timeout per task (chat, recommendation_interpret, summary,
// blueprint_review, classification). `fallback` is intentionally disabled
// until an operator adds real credentials — the abstraction degrades to the
// default provider or fails gracefully without it.

if (!function_exists('vayuma_ai_env_clean')) {
    /**
     * Render/dashboard values are often pasted with surrounding quotes,
     * spaces, a trailing newline or a "Bearer " prefix. Any of those made the
     * key or model unusable and every AI feature said "not available".
     */
    function vayuma_ai_env_clean($value, bool $isKey = false): string
    {
        $v = trim((string)($value === false ? '' : $value));
        for ($i = 0; $i < 2 && strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]; $i++) {
            $v = trim(substr($v, 1, -1));
        }
        if ($isKey) {
            $v = (string)preg_replace('/^(?:Authorization:\s*)?Bearer\s+/i', '', $v);
            $v = (string)preg_replace('/\s+/', '', $v); // a key never contains whitespace
        }
        return $v;
    }
    /** NVIDIA_MODEL when it is a valid model id, otherwise the default (never "AI off"). */
    function vayuma_ai_env_model($value, string $default): string
    {
        $m = vayuma_ai_env_clean($value);
        if ($m !== '' && preg_match('/^[a-zA-Z0-9_.\/-]{1,150}$/D', $m) !== 1) {
            error_log('VAYUMA AI: NVIDIA_MODEL is not a valid model id; using ' . $default . ' instead.');
            $m = '';
        }
        return $m !== '' ? $m : $default;
    }
}

return [
    'provider' => 'nvidia',
    'api_key' => vayuma_ai_env_clean(getenv('NVIDIA_API_KEY'), true),
    // Default: NVIDIA's multimodal reasoning model (sees chat photos directly).
    'model' => vayuma_ai_env_model(getenv('NVIDIA_MODEL'), 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning'),
    // Used once when NVIDIA rejects the main model (HTTP 400/404/422: model
    // not found, not enabled for this key, or an unsupported option), so the
    // member still gets an answer. Text only. Set NVIDIA_FALLBACK_MODEL=0 to disable.
    'fallback_model' => vayuma_ai_env_clean(getenv('NVIDIA_FALLBACK_MODEL')) === '0' ? '' : vayuma_ai_env_model(getenv('NVIDIA_FALLBACK_MODEL'), 'meta/llama-3.3-70b-instruct'),
    // OpenAI-compatible endpoint; override for a self-hosted NIM gateway.
    'api_url' => vayuma_ai_env_clean(getenv('NVIDIA_API_URL')) ?: 'https://integrate.api.nvidia.com/v1/chat/completions',
    // The chat model is multimodal: attached photos are sent to it directly.
    // Set NVIDIA_CHAT_IMAGES=0 only if you switch back to a text-only chat
    // model; photos then go through 'vision_interpret' below (if set).
    'chat_images' => getenv('NVIDIA_CHAT_IMAGES') !== '0',
    // Seconds for the whole provider call, kept under the browser's 75s
    // limit and Render's proxy limit. A timeout is not retried: the member
    // gets a clean "try again" message instead of waiting twice as long.
    'timeout' => max(10, min(70, (int)(getenv('NVIDIA_TIMEOUT') ?: 45))),
    // Output cap for every request (answer, plus reasoning on reasoning models).
    'max_tokens_cap' => 2048,
    // Thinking budget for nvidia/nemotron-3-nano-omni-* reasoning models only.
    // Kept small so the reasoning cannot use up the answer's token budget.
    'reasoning_budget' => max(128, min(1536, (int)(getenv('NVIDIA_REASONING_BUDGET') ?: 512))),

    // Per-task overrides (all optional; missing keys inherit the defaults).
    // Classification/summary may use a cheaper/faster model than chat.
    'tasks' => [
        // 'vision_interpret' is the optional FALLBACK describer, used only when
        // the chat model cannot take images. It carries its OWN model via
        // NVIDIA_VISION_MODEL and never silently falls back to a text-only model.
        'vision_interpret' => [
            'model' => getenv('NVIDIA_VISION_MODEL') ?: '',
            // Short, so describing up to 3 photos plus the answer stays inside the browser's wait.
            'timeout' => 20,
        ],
        'chat' => [],
        'recommendation_interpret' => [],
        'summary' => [],
        'blueprint_review' => [],
        'classification' => [],
        // Personalised daily checklist suggestions (lib/farm_daily_plan.php).
        'daily_plan' => ['max_tokens' => 700, 'temperature' => 0.3, 'timeout' => 35],
        // Preference-aware, acknowledged farm advice (lib/ai_suggestion_service.php).
        'preference_advisory' => ['max_tokens' => 900, 'temperature' => 0.3, 'timeout' => 35],
    ],

    // Optional second provider (e.g. OpenAI-compatible). Left empty by
    // default: an empty api_key means the slot is disabled, never invented.
    'fallback' => [
        'provider' => '',
        'api_key' => getenv('VAYUMA_AI_FALLBACK_KEY') ?: '',
        'api_url' => '',
        'model' => '',
        'timeout' => 30,
    ],
];
