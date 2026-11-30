<?php
// VAYUMA — AI provider configuration (Phase 7 per-task layer).
// Secrets come from the server environment, never from the browser or the
// repository. The top-level block is the DEFAULT provider; `tasks` may
// override model/timeout per task (chat, recommendation_interpret, summary,
// blueprint_review, classification). `fallback` is intentionally disabled
// until an operator adds real credentials — the abstraction degrades to the
// default provider or fails gracefully without it.

return [
    'provider' => 'nvidia',
    'api_key' => getenv('NVIDIA_API_KEY') ?: '',
    'model' => getenv('NVIDIA_MODEL') ?: 'meta/llama-3.1-70b-instruct',
    // OpenAI-compatible endpoint; override for a self-hosted NIM gateway.
    'api_url' => getenv('NVIDIA_API_URL') ?: 'https://integrate.api.nvidia.com/v1/chat/completions',
    // The chat model is multimodal: attached photos are sent to it directly.
    // Set NVIDIA_CHAT_IMAGES=0 only if you switch back to a text-only chat
    // model; photos then go through 'vision_interpret' below (if set).
    'chat_images' => getenv('NVIDIA_CHAT_IMAGES') !== '0',
    'timeout' => 30,

    // Per-task overrides (all optional; missing keys inherit the defaults).
    // Classification/summary may use a cheaper/faster model than chat.
    'tasks' => [
        // 'vision_interpret' is the optional FALLBACK describer, used only when
        // the chat model cannot take images. It carries its OWN model via
        // NVIDIA_VISION_MODEL and never silently falls back to a text-only model.
        'vision_interpret' => [
            'model' => getenv('NVIDIA_VISION_MODEL') ?: '',
        ],
        'chat' => [],
        'recommendation_interpret' => [],
        'summary' => [],
        'blueprint_review' => [],
        'classification' => [],
        // Personalised daily checklist suggestions (lib/farm_daily_plan.php).
        'daily_plan' => ['max_tokens' => 700, 'temperature' => 0.3],
        // Preference-aware, acknowledged farm advice (lib/ai_suggestion_service.php).
        'preference_advisory' => ['max_tokens' => 900, 'temperature' => 0.3, 'timeout' => 20],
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
