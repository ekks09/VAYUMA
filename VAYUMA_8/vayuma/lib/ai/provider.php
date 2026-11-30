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
    ];
}

/** Circuit breaker: consecutive recent failures for this task (stateless). */
function vayuma_ai_circuit_open(mysqli $conn, string $task): bool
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
    ?mysqli $conn,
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
            'isssssiiss',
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
function vayuma_ai_complete(mysqli $conn, string $task, array $payload): array
{
    $userId = isset($payload['user_id']) ? (int)$payload['user_id'] : null;
    if (!in_array($task, VAYUMA_AI_TASKS, true)) {
        return ['ok' => false, 'text' => null, 'model' => '', 'task' => $task, 'request_ref' => '',
                'latency_ms' => 0, 'usage' => [], 'status' => 'validation_failed', 'error_code' => 'unknown_task'];
    }
    $cfg = vayuma_ai_task_config($task);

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

    $body = ['model' => $cfg['model'], 'messages' => $messages, 'temperature' => $cfg['temperature']];
    if ($cfg['max_tokens'] > 0) $body['max_tokens'] = $cfg['max_tokens'];
    if (isset($payload['max_tokens']) && (int)$payload['max_tokens'] > 0) $body['max_tokens'] = (int)$payload['max_tokens'];
    if (isset($payload['temperature'])) $body['temperature'] = (float)$payload['temperature'];

    $attempt = 0;
    $lastStatus = 'provider_error';
    $lastError = 'unknown';
    $latencyMs = 0;
    $promptTokens = null;
    $completionTokens = null;
    $text = null;

    while ($attempt <= VAYUMA_AI_MAX_RETRIES) {
        $attempt++;
        $started = (int)(microtime(true) * 1000);
        $ch = curl_init($cfg['api_url']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $cfg['api_key'],
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $cfg['timeout'],
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        $raw = curl_exec($ch);
        $curlErr = curl_errno($ch) ? curl_error($ch) : '';
        $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $latencyMs = max(0, (int)(microtime(true) * 1000) - $started);

        if ($raw === false || $curlErr !== '') {
            $lastStatus = ($httpCode === 0 && strpos($curlErr, 'timed out') !== false) ? 'timeout' : 'provider_error';
            $lastError = 'transport';
            continue; // transport error: retry once
        }
        if ($httpCode === 429 || $httpCode >= 500) {
            $lastStatus = $httpCode === 429 ? 'provider_error' : 'provider_error';
            $lastError = 'http_' . $httpCode;
            if ($httpCode === 429) break; // rate limited: do not retry immediately
            continue;
        }
        if ($httpCode !== 200) {
            $lastStatus = 'provider_error';
            $lastError = 'http_' . $httpCode;
            break; // 4xx: our request is wrong; retrying cannot help
        }

        $decoded = json_decode((string)$raw, true);
        $text = is_array($decoded) ? ($decoded['choices'][0]['message']['content'] ?? null) : null;
        if (!is_string($text) || $text === '') {
            $lastStatus = 'validation_failed';
            $lastError = 'unexpected_response_shape';
            break;
        }
        $promptTokens = isset($decoded['usage']['prompt_tokens']) ? (int)$decoded['usage']['prompt_tokens'] : null;
        $completionTokens = isset($decoded['usage']['completion_tokens']) ? (int)$decoded['usage']['completion_tokens'] : null;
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
