<?php
/**
 * VAYUMA — AI provider abstraction (Phase 7, Milestone 7.1).
 *
 * One entry point for every external-model call: `vayuma_ai_complete()`.
 * Business logic NEVER talks to a provider directly. Guarantees:
 *   - per-task configuration (model/timeout chosen by task, from config/ai.php);
 *   - metadata-only logging to ai_request_log (never prompt or response bodies);
 *   - circuit breaker (open after 5 consecutive failures within 120s for a
 *     task — stateless query, no extra infrastructure);
 *   - at most ONE retry on a transport error, no retry on HTTP 4xx;
 *   - graceful failure: callers receive ['ok'=>false, ...] and the platform
 *     continues on deterministic logic (core features never depend on the LLM);
 *   - cost_estimate_usd stays NULL in code — no invented pricing; admins may
 *     add real provider pricing later.
 *
 * Response shape (stable contract for all callers):
 *   ['ok' => bool, 'text' => ?string, 'model' => string, 'task' => string,
 *    'request_ref' => string, 'latency_ms' => int, 'usage' => [tokens],
 *    'status' => ok|timeout|provider_error|circuit_open|not_configured|validation_failed,
 *    'error_code' => ?string]
 */

if (!function_exists('vayuma_ai_config')) {
    /**
     * Stable accessor for the plain-array configuration in config/ai.php
     * (an app-level definition of this function, if present, wins).
     */
    function vayuma_ai_config(): array
    {
        static $vayumaAiConfig = null;
        if ($vayumaAiConfig === null) {
            $vayumaAiConfig = require __DIR__ . '/../../config/ai.php';
        }
        return is_array($vayumaAiConfig) ? $vayumaAiConfig : [];
    }
}

const VAYUMA_AI_TASKS = ['chat', 'recommendation_interpret', 'summary', 'blueprint_review', 'classification', 'vision_interpret', 'daily_plan', 'preference_advisory'];
const VAYUMA_AI_CIRCUIT_THRESHOLD = 5;
const VAYUMA_AI_CIRCUIT_WINDOW_SECONDS = 120;
const VAYUMA_AI_MAX_RETRIES = 1;
const VAYUMA_AI_MAX_TOKENS_CAP = 2048;          // never ask for more output than this
const VAYUMA_AI_REASONING_BUDGET = 512;         // nemotron-3-nano-omni thinking budget
const VAYUMA_AI_DEFAULT_ANSWER_TOKENS = 1024;   // answer room when a task sets none

function vayuma_ai_task_config(string $task): array
{
    $config = vayuma_ai_config();
    $taskConfig = $config['tasks'][$task] ?? [];
    return [
        'provider' => (string)($taskConfig['provider'] ?? $config['provider']),
        'api_key' => (string)($taskConfig['api_key'] ?? $config['api_key']),
        'api_url' => (string)($taskConfig['api_url'] ?? $config['api_url']),
        // vision_interpret requires an EXPLICIT model: silently using the
        // text-only chat model would break image payloads and mislead users.
        'model' => ($task === 'vision_interpret' && !isset($taskConfig['model']))
            ? (string)($config['tasks']['vision_interpret']['model'] ?? '')
            : (string)($taskConfig['model'] ?? $config['model']),
        'timeout' => (int)($taskConfig['timeout'] ?? $config['timeout']),
        'max_tokens' => (int)($taskConfig['max_tokens'] ?? 0),
        'temperature' => (float)($taskConfig['temperature'] ?? 0.4),
        'max_tokens_cap' => max(256, (int)($config['max_tokens_cap'] ?? VAYUMA_AI_MAX_TOKENS_CAP)),
        'reasoning_budget' => max(0, (int)($taskConfig['reasoning_budget'] ?? $config['reasoning_budget'] ?? VAYUMA_AI_REASONING_BUDGET)),
    ];
}

/** NVIDIA Nemotron 3 Nano Omni reasoning models (multimodal, thinking on by default). */
function vayuma_ai_is_omni_reasoning(string $model): bool
{
    return stripos($model, 'nemotron-3-nano-omni') !== false;
}

/**
 * The OpenAI-compatible request body. Always non-streaming; output is capped.
 * Only for nemotron-3-nano-omni: thinking stays on with a small
 * reasoning_budget, and max_tokens leaves room for the answer AFTER the
 * reasoning. $thinking=false asks for a direct answer (used once as a fallback
 * when the reasoning used the whole budget and no answer came back).
 */
function vayuma_ai_request_body(array $cfg, array $messages, array $payload, bool $thinking = true): array
{
    $cap = (int)$cfg['max_tokens_cap'];
    $answerTokens = $cfg['max_tokens'] > 0 ? (int)$cfg['max_tokens'] : VAYUMA_AI_DEFAULT_ANSWER_TOKENS;
    if (isset($payload['max_tokens']) && (int)$payload['max_tokens'] > 0) $answerTokens = (int)$payload['max_tokens'];
    $temperature = isset($payload['temperature']) && $payload['temperature'] !== null ? (float)$payload['temperature'] : (float)$cfg['temperature'];
    $body = ['model' => $cfg['model'], 'messages' => $messages, 'temperature' => $temperature, 'stream' => false];
    if (vayuma_ai_is_omni_reasoning($cfg['model'])) {
        $budget = min((int)$cfg['reasoning_budget'], intdiv($cap, 2));
        if ($thinking && $budget > 0) {
            $body['max_tokens'] = min($cap, $answerTokens + $budget);
            $body['reasoning_budget'] = $budget;
            $body['chat_template_kwargs'] = ['enable_thinking' => true];
        } else {
            $body['max_tokens'] = min($cap, $answerTokens);
            $body['chat_template_kwargs'] = ['enable_thinking' => false];
        }
    } else {
        $body['max_tokens'] = min($cap, $answerTokens);
        // This model's default thinking mode can consume the output budget before an answer.
        if ($cfg['model'] === 'nvidia/nemotron-3.5-bolt-e4b') $body['chat_template_kwargs'] = ['enable_thinking' => false];
    }
    return $body;
}

/**
 * The member-facing answer from choices[0].message.content ONLY. The separate
 * reasoning fields (reasoning, reasoning_content) are never read, and any
 * inline <think> trace is removed. Returns '' when only reasoning came back.
 */
function vayuma_ai_clean_content($content): string
{
    if (is_array($content)) {
        $text = '';
        foreach ($content as $part) {
            if (is_array($part) && ($part['type'] ?? '') === 'text' && is_string($part['text'] ?? null)) $text .= $part['text'];
        }
        $content = $text;
    }
    if (!is_string($content)) return '';
    // Complete <think>…</think> blocks anywhere in the text.
    $content = (string)preg_replace('#<think>.*?</think>#is', '', $content);
    // The chat template may open <think> in the prompt, so only "</think>" arrives.
    $close = strripos($content, '</think>');
    if ($close !== false) $content = substr($content, $close + strlen('</think>'));
    // An unclosed <think> means the reply was cut off inside the reasoning.
    if (stripos($content, '<think>') !== false) $content = (string)substr($content, 0, (int)stripos($content, '<think>'));
    return trim($content);
}

/** Circuit breaker: consecutive recent failures for this task (stateless). */
function vayuma_ai_circuit_open($conn, string $task): bool
{
    try {
        $stmt = $conn->prepare(
            'SELECT COUNT(*) AS n FROM ai_request_log
             WHERE task = ? AND status IN (\'timeout\',\'provider_error\')
               AND created_at > (NOW() - INTERVAL ' . VAYUMA_AI_CIRCUIT_WINDOW_SECONDS . ' SECOND)'
        );
        if (!$stmt) return false; // logging unavailable: never block on the breaker
        $stmt->bind_param('s', $task);
        $stmt->execute();
        $n = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
        $stmt->close();
        return $n >= VAYUMA_AI_CIRCUIT_THRESHOLD;
    } catch (Throwable $e) {
        error_log('AI circuit check unavailable: ' . $e->getMessage());
        return false;
    }
}

function vayuma_ai_log_request(
    $conn,
    ?int $userId,
    string $task,
    string $provider,
    string $model,
    string $status,
    ?int $promptTokens,
    ?int $completionTokens,
    ?int $latencyMs,
    ?string $errorCode
): string {
    $ref = bin2hex(random_bytes(12));
    if (!$conn instanceof mysqli) {
        return $ref; // logging target unavailable: call still returns a trace id
    }
    try {
        $stmt = $conn->prepare(
            'INSERT INTO ai_request_log
                (user_id, task, provider, model, prompt_tokens, completion_tokens, latency_ms, status, error_code, request_ref)
             VALUES (?,?,?,?,?,?,?,?,?,?)'
        );
        if (!$stmt) return $ref;
        $stmt->bind_param(
            'isssiiiisss',
            $userId,
            $task,
            $provider,
            $model,
            $promptTokens,
            $completionTokens,
            $latencyMs,
            $status,
            $errorCode,
            $ref
        );
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        // Missing migration or transient fault: the AI result still returns.
        error_log('AI request log unavailable: ' . $e->getMessage());
    }
    return $ref;
}

/**
 * The single external-model entry point.
 * $payload: ['system' => string, 'user' => string] (required), or
 *           ['messages' => [['role'=>'system'|'user'|'assistant','content'=>...], ...]]
 *           plus optional ['temperature' => float, 'max_tokens' => int].
 */
/** Short, secret-free reason from a provider error body (for the server log only). */
function vayuma_ai_provider_error_snippet($raw): string
{
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    $msg = '';
    if (is_array($decoded)) {
        $err = $decoded['error'] ?? $decoded['detail'] ?? $decoded['message'] ?? $decoded['title'] ?? '';
        $msg = is_array($err) ? (string)($err['message'] ?? json_encode($err)) : (string)$err;
    } elseif (is_string($raw)) {
        $msg = strip_tags($raw);
    }
    $msg = (string)preg_replace('/nvapi-[A-Za-z0-9_\-]+/', 'nvapi-***', (string)preg_replace('/\s+/', ' ', $msg));
    return substr(trim($msg), 0, 220);
}

/** Same conversation without image parts (for the text-only fallback model). */
function vayuma_ai_text_only_messages(array $messages): array
{
    $out = [];
    foreach ($messages as $m) {
        if (!is_array($m['content'] ?? null)) { $out[] = $m; continue; }
        $text = []; $images = 0;
        foreach ($m['content'] as $part) {
            if (($part['type'] ?? '') === 'text') $text[] = (string)$part['text'];
            elseif (($part['type'] ?? '') === 'image_url') $images++;
        }
        if ($images) $text[] = '(The user attached ' . $images . ' photo(s) that cannot be viewed right now. Do not pretend to see them; ask the user to describe what the photo shows.)';
        $joined = trim(implode("\n\n", $text));
        if ($joined !== '') $out[] = ['role' => $m['role'], 'content' => $joined];
    }
    return $out;
}

function vayuma_ai_complete($conn, string $task, array $payload): array
{
    $userId = isset($payload['user_id']) ? (int)$payload['user_id'] : null;
    if (!in_array($task, VAYUMA_AI_TASKS, true)) {
        return ['ok' => false, 'text' => null, 'model' => '', 'task' => $task, 'request_ref' => '',
                'latency_ms' => 0, 'usage' => [], 'status' => 'validation_failed', 'error_code' => 'unknown_task'];
    }
    $cfg = vayuma_ai_task_config($task);
    // A call site may pin the provider endpoint in code (never request input);
    // anything else resolves from configuration as usual.
    if (isset($payload['api_url']) && is_string($payload['api_url']) && $payload['api_url'] !== '') {
        $cfg['api_url'] = $payload['api_url'];
    }

    if ($cfg['api_key'] === '' || $cfg['api_url'] === '' || $cfg['model'] === '') {
        $ref = vayuma_ai_log_request($conn, $userId, $task, $cfg['provider'], $cfg['model'], 'not_configured', null, null, null, 'not_configured');
        return ['ok' => false, 'text' => null, 'model' => $cfg['model'], 'task' => $task, 'request_ref' => $ref,
                'latency_ms' => 0, 'usage' => [], 'status' => 'not_configured', 'error_code' => 'not_configured'];
    }

    if (vayuma_ai_circuit_open($conn, $task)) {
        $ref = vayuma_ai_log_request($conn, $userId, $task, $cfg['provider'], $cfg['model'], 'circuit_open', null, null, null, 'circuit_open');
        return ['ok' => false, 'text' => null, 'model' => $cfg['model'], 'task' => $task, 'request_ref' => $ref,
                'latency_ms' => 0, 'usage' => [], 'status' => 'circuit_open', 'error_code' => 'circuit_open'];
    }

    // Message assembly: system instructions stay code-owned; user content is
    // passed as data. No caller may inject arbitrary roles.
    $messages = [];
    if (isset($payload['messages']) && is_array($payload['messages'])) {
        foreach ($payload['messages'] as $message) {
            if (!is_array($message) || !isset($message['role'], $message['content'])) continue;
            $role = (string)$message['role'];
            if (!in_array($role, ['system', 'user', 'assistant'], true)) continue;
            if (is_array($message['content'])) {
                /* Vision-style structured content: text parts + one or more
                   image_url parts. Only data:/https image URLs pass. */
                $parts = [];
                foreach ($message['content'] as $part) {
                    if (!is_array($part) || !isset($part['type'])) continue;
                    if ($part['type'] === 'text' && isset($part['text']) && is_string($part['text']) && $part['text'] !== '' && strlen($part['text']) <= 20000) {
                        $parts[] = ['type' => 'text', 'text' => $part['text']];
                    } elseif ($part['type'] === 'image_url' && isset($part['image_url']['url']) && is_string($part['image_url']['url'])) {
                        $url = $part['image_url']['url'];
                        if (strlen($url) <= 9000000 && (preg_match('#^data:image/(jpeg|png|webp);base64,#', $url) || strpos($url, 'https://') === 0)) {
                            $parts[] = ['type' => 'image_url', 'image_url' => ['url' => $url]];
                        }
                    }
                }
                if ($parts) $messages[] = ['role' => $role, 'content' => $parts];
                continue;
            }
            $content = (string)$message['content'];
            if ($content === '' || strlen($content) > 20000) continue;
            $messages[] = ['role' => $role, 'content' => $content];
        }
    } else {
        if (isset($payload['system']) && is_string($payload['system']) && $payload['system'] !== '') {
            $messages[] = ['role' => 'system', 'content' => $payload['system']];
        }
        $userText = (string)($payload['user'] ?? '');
        if ($userText === '' || strlen($userText) > 20000) {
            $ref = vayuma_ai_log_request($conn, $userId, $task, $cfg['provider'], $cfg['model'], 'validation_failed', null, null, null, 'empty_user_payload');
            return ['ok' => false, 'text' => null, 'model' => $cfg['model'], 'task' => $task, 'request_ref' => $ref,
                    'latency_ms' => 0, 'usage' => [], 'status' => 'validation_failed', 'error_code' => 'empty_user_payload'];
        }
        $messages[] = ['role' => 'user', 'content' => $userText];
    }
    if (count($messages) === 0) {
        $ref = vayuma_ai_log_request($conn, $userId, $task, $cfg['provider'], $cfg['model'], 'validation_failed', null, null, null, 'no_valid_messages');
        return ['ok' => false, 'text' => null, 'model' => $cfg['model'], 'task' => $task, 'request_ref' => $ref,
                'latency_ms' => 0, 'usage' => [], 'status' => 'validation_failed', 'error_code' => 'no_valid_messages'];
    }

    $body = vayuma_ai_request_body($cfg, $messages, $payload, true);
    $thinkingFallbackUsed = false;
    // NVIDIA_FALLBACK_MODEL (config 'fallback_model'): one retry when the main
    // model is rejected. Never for vision_interpret (explicit model only).
    $modelFallback = $task === 'vision_interpret' ? '' : trim((string)(vayuma_ai_config()['fallback_model'] ?? ''));
    $modelFallbackUsed = false;

    // One deadline for the whole call (all attempts). A timeout is never
    // retried, so the member waits at most ~timeout seconds before seeing a
    // clean "try again" message.
    $deadline = microtime(true) + max(5, (int)$cfg['timeout']);
    $attempt = 0;
    $lastStatus = 'provider_error';
    $lastError = 'unknown';
    $latencyMs = 0;
    $promptTokens = null;
    $completionTokens = null;
    $text = null;
    $started = (int)(microtime(true) * 1000);

    while ($attempt <= VAYUMA_AI_MAX_RETRIES + 1) {
        $remaining = (int)floor($deadline - microtime(true));
        if ($remaining < 3) {
            if ($attempt === 0) { $lastStatus = 'timeout'; $lastError = 'deadline'; }
            break;
        }
        $attempt++;
        $ch = curl_init($cfg['api_url']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $cfg['api_key'],
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $remaining,
            CURLOPT_CONNECTTIMEOUT => min(8, $remaining),
        ]);
        $raw = curl_exec($ch);
        $curlErrNo = curl_errno($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $latencyMs = max(0, (int)(microtime(true) * 1000) - $started);

        if ($raw === false || $curlErrNo !== 0) {
            if ($curlErrNo === 28) { // CURLE_OPERATION_TIMEDOUT
                $lastStatus = 'timeout';
                $lastError = 'timeout';
                break; // waiting again would double the delay; the member can retry
            }
            $lastStatus = 'provider_error';
            $lastError = 'transport';
            if ($attempt > VAYUMA_AI_MAX_RETRIES) break;
            continue; // connection-level failure: retry once if time remains
        }
        if ($httpCode === 429 || $httpCode >= 500) {
            $lastStatus = 'provider_error';
            $lastError = 'http_' . $httpCode;
            error_log('VAYUMA AI provider HTTP ' . $httpCode . ' (task ' . $task . ', model ' . $cfg['model'] . '): ' . vayuma_ai_provider_error_snippet($raw));
            if ($httpCode === 429 || $attempt > VAYUMA_AI_MAX_RETRIES) break; // rate limited: never hammer
            continue;
        }
        if ($httpCode !== 200) {
            $lastStatus = 'provider_error';
            $lastError = 'http_' . $httpCode;
            // 401/403 = key rejected (wrong, expired or not activated on build.nvidia.com).
            error_log('VAYUMA AI provider HTTP ' . $httpCode . ' (task ' . $task . ', model ' . $cfg['model'] . '): ' . vayuma_ai_provider_error_snippet($raw));
            // 400/404/422 = this model id or one of its options is not accepted
            // for this key: answer once with the plain text fallback model.
            if (in_array($httpCode, [400, 404, 422], true) && !$modelFallbackUsed && $modelFallback !== '' && $modelFallback !== $cfg['model']) {
                $modelFallbackUsed = true;
                error_log('VAYUMA AI: retrying task ' . $task . ' with fallback model ' . $modelFallback . '.');
                $cfg['model'] = $modelFallback;
                $messages = vayuma_ai_text_only_messages($messages);
                $body = vayuma_ai_request_body($cfg, $messages, $payload, true);
                $attempt = min($attempt, VAYUMA_AI_MAX_RETRIES); // the fallback gets a full attempt
                continue;
            }
            break; // other 4xx: our request is wrong; retrying cannot help
        }

        $decoded = json_decode((string)$raw, true);
        $choice = is_array($decoded) ? ($decoded['choices'][0] ?? null) : null;
        // Only the final answer: choices[0].message.content, reasoning removed.
        $text = is_array($choice) ? vayuma_ai_clean_content($choice['message']['content'] ?? null) : '';
        $promptTokens = isset($decoded['usage']['prompt_tokens']) ? (int)$decoded['usage']['prompt_tokens'] : null;
        $completionTokens = isset($decoded['usage']['completion_tokens']) ? (int)$decoded['usage']['completion_tokens'] : null;
        if ($text === '') {
            $lastStatus = 'validation_failed';
            $lastError = is_array($choice) && ($choice['finish_reason'] ?? '') === 'length' ? 'reasoning_exhausted' : 'unexpected_response_shape';
            // The reasoning used the whole budget: ask once more for a direct answer.
            if (!$thinkingFallbackUsed && vayuma_ai_is_omni_reasoning($cfg['model'])) {
                $thinkingFallbackUsed = true;
                $body = vayuma_ai_request_body($cfg, $messages, $payload, false);
                continue;
            }
            $text = null;
            break;
        }
        $lastStatus = 'ok';
        $lastError = '';
        break;
    }

    $ref = vayuma_ai_log_request($conn, $userId, $task, $cfg['provider'], $cfg['model'], $lastStatus, $promptTokens, $completionTokens, $latencyMs, $lastError !== '' ? $lastError : null);

    if ($lastStatus !== 'ok') {
        return ['ok' => false, 'text' => null, 'model' => $cfg['model'], 'task' => $task, 'request_ref' => $ref,
                'latency_ms' => $latencyMs, 'usage' => [], 'status' => $lastStatus, 'error_code' => $lastError];
    }
    return ['ok' => true, 'text' => $text, 'model' => $cfg['model'], 'task' => $task, 'request_ref' => $ref,
            'latency_ms' => $latencyMs,
            'usage' => ['prompt_tokens' => $promptTokens, 'completion_tokens' => $completionTokens],
            'status' => 'ok', 'error_code' => null];
}
