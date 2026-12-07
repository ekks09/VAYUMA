<?php
/**
 * VAYUMA — Offline sync idempotency helpers.
 *
 * The browser queue (assets/js/vayuma-offline-queue.js) stamps every
 * mutation with a client UUID `idempotency_key`. Endpoints check
 * vayuma_sync_seen() before applying and call vayuma_sync_record() after a
 * successful apply, so a retried flush can never double-apply. When the
 * synced_mutations table does not exist yet (migration pending) both
 * helpers degrade to no-ops and the mutation simply applies — the explicit
 * done/status values the toggles send are naturally idempotent anyway.
 */
if (!function_exists('vayuma_sync_key')) {
    function vayuma_sync_key(array $source): string
    {
        $key = trim((string)($source['idempotency_key'] ?? ''));
        return preg_match('/^[A-Za-z0-9-]{8,64}$/', $key) === 1 ? $key : '';
    }
}
if (!function_exists('vayuma_sync_seen')) {
    function vayuma_sync_seen(mysqli $conn, int $userId, string $key): bool
    {
        if ($key === '' || $userId < 1) return false;
        try {
            $stmt = $conn->prepare('SELECT 1 FROM synced_mutations WHERE user_id = ? AND idempotency_key = ? LIMIT 1');
            if (!$stmt) return false;
            $stmt->bind_param('is', $userId, $key);
            $stmt->execute();
            $seen = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
            return $seen;
        } catch (Throwable $e) {
            return false;
        }
    }
}
if (!function_exists('vayuma_sync_record')) {
    function vayuma_sync_record(mysqli $conn, int $userId, string $key, string $endpoint): void
    {
        if ($key === '' || $userId < 1) return;
        try {
            $stmt = $conn->prepare('INSERT IGNORE INTO synced_mutations (user_id, idempotency_key, endpoint) VALUES (?, ?, ?)');
            if (!$stmt) return;
            $endpoint = substr($endpoint, 0, 60);
            $stmt->bind_param('iss', $userId, $key, $endpoint);
            $stmt->execute();
            $stmt->close();
        } catch (Throwable $e) {
            // Table pending migration — the apply already succeeded.
        }
    }
}
