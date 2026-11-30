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
    'api_url' => 'https://integrate.api.nvidia.com/v1/chat/completions',
    'timeout' => 30,

    // Per-task overrides (all optional; missing keys inherit the defaults).
    // Classification/summary may use a cheaper/faster model than chat.
    'tasks' => [
        // 'vision_interpret' carries its OWN model via NVIDIA_VISION_MODEL.
        // It must never silently fall back to a text-only chat model.
        'vision_interpret' => [
            'model' => getenv('NVIDIA_VISION_MODEL') ?: '',
        ],
        'chat' => [],
        'recommendation_interpret' => [],
        'summary' => [],
        'blueprint_review' => [],
        'classification' => [],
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
