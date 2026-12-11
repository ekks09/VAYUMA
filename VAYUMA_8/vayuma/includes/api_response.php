<?php
/**
 * VAYUMA — standardized API envelope + offline idempotency receipts.
 *
 * Every browser endpoint answers one envelope:
 *   { "status": "success|error", "data": ..., "message": "...",
 *     "retryable": true|false, "ok": true|false }
 * `ok` is kept for the existing fetch handlers; `status`/`message`/`retryable`
 * are the contract the offline queue and low-bandwidth clients rely on.
 *
 * Idempotency: vayuma_idempotency_begin() claims a client_request_uuid in
 * vayuma_sync_receipts (PRIMARY KEY). A replayed offline submission finds its
 * receipt and is answered as a duplicate — never applied twice.
 */

if (!function_exists('vayuma_api_envelope')) {
    /** Build the standard envelope array. */
    function vayuma_api_envelope(bool $ok, $data, string $message = '', bool $retryable = false): array
    {
        return [
            'ok' => $ok,
            'status' => $ok ? 'success' : 'error',
            'data' => $data === null ? new stdClass() : $data,
            'message' => $message,
            'retryable' => $retryable,
        ];
    }

    /** Emit the envelope as JSON and stop. $http mirrors the status. */
    function vayuma_api_json(bool $ok, $data, string $message = '', bool $retryable = false, int $http = 200): void
    {
        if (!headers_sent()) {
            http_response_code($ok ? $http : ($http === 200 ? 400 : $http));
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode(vayuma_api_envelope($ok, $data, $message, $retryable));
        exit;
    }

    /**
     * Claim an idempotency receipt. Returns:
     *   'fresh'     — first time seeing this uuid; proceed and save.
     *   'duplicate' — already applied earlier; answer success without re-saving.
     *   'unkeyed'   — no uuid supplied (legacy caller); proceed (not queued).
     */
    function vayuma_idempotency_begin($conn, ?string $uuid, string $endpoint, int $userId): string
    {
        $uuid = $uuid !== null ? trim($uuid) : '';
        if ($uuid === '' || strlen($uuid) > 64) return 'unkeyed';
        if (!preg_match('/^[A-Za-z0-9._-]{8,64}$/', $uuid)) return 'unkeyed';
        try {
            $st = $conn->prepare('INSERT IGNORE INTO vayuma_sync_receipts (client_request_uuid, user_id, endpoint) VALUES (?, ?, ?)');
            if (!$st) return 'unkeyed';
            $st->bind_param('sis', $uuid, $userId, $endpoint);
            $st->execute();
            $applied = $st->affected_rows === 1;
            $st->close();
            return $applied ? 'fresh' : 'duplicate';
        } catch (Throwable $e) {
            error_log('VAYUMA idempotency receipt unavailable: ' . $e->getMessage());
            return 'unkeyed';
        }
    }
}
