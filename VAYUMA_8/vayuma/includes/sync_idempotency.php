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
    function vayuma_sync_seen($conn, int $userId, string $key): bool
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
    function vayuma_sync_record($conn, int $userId, string $key, string $endpoint): void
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

/*
 * Atomic idempotency for crop-stage operations (PR #141 final pass).
 *
 * The claim row is written INSIDE the same transaction as the stage change, so
 * the stage update and its record commit or roll back together. The primary key
 * (user_id, idempotency_key) is the lock: a second transaction with the same key
 * waits, then fails with 1062 and reads the committed result. Callers MUST run
 * vayuma_sync_claim() after begin_transaction() and vayuma_sync_finish() before
 * commit(). Requires the 2026_12_synced_mutation_fingerprint migration.
 */
if (!function_exists('vayuma_sync_fingerprint')) {
    /** Identity of one operation. The endpoint is deliberately NOT part of it, so the
     *  same queued change replayed through another stage endpoint is recognised. */
    function vayuma_sync_fingerprint(array $operation): string
    {
        ksort($operation);
        return hash('sha256', json_encode($operation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
if (!function_exists('vayuma_sync_ready')) {
    /** Read-only check that the fingerprint columns exist (migration applied). */
    function vayuma_sync_ready($conn): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;
        try {
            $res = $conn->query("SELECT COUNT(*) AS n FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'synced_mutations' AND column_name IN ('request_hash','result_json')");
            $row = $res ? $res->fetch_assoc() : null;
            $ready = (int)($row['n'] ?? 0) === 2;
        } catch (Throwable $e) {
            $ready = false;
        }
        return $ready;
    }
}
if (!function_exists('vayuma_sync_claim')) {
    /**
     * Must run inside an open transaction. Returns one of:
     *   ['state' => 'new']                          key claimed; apply the change
     *   ['state' => 'replay', 'result' => array|null] same key, same operation: return the original result
     *   ['state' => 'reused']                       same key, different operation (or a legacy row): refuse
     * Throws on any other database failure, so the caller rolls back.
     */
    function vayuma_sync_claim($conn, int $userId, string $key, string $endpoint, string $fingerprint): array
    {
        $endpoint = substr($endpoint, 0, 60);
        $ins = $conn->prepare('INSERT INTO synced_mutations (user_id, idempotency_key, endpoint, request_hash) VALUES (?, ?, ?, ?)');
        if (!$ins) throw new RuntimeException('sync claim unavailable');
        $ins->bind_param('isss', $userId, $key, $endpoint, $fingerprint);
        $duplicate = false;
        try {
            $ok = $ins->execute();
            if (!$ok) {
                $duplicate = (int)$ins->errno === 1062;
                if (!$duplicate) throw new RuntimeException('sync claim failed');
            }
        } catch (Throwable $e) {
            if ((int)$e->getCode() !== 1062) throw $e;
            $duplicate = true;
        } finally {
            $ins->close();
        }
        if (!$duplicate) return ['state' => 'new'];

        // Locking read: sees the committed row of the transaction that won the key.
        $sel = $conn->prepare('SELECT request_hash, result_json FROM synced_mutations WHERE user_id = ? AND idempotency_key = ? FOR UPDATE');
        if (!$sel) throw new RuntimeException('sync claim lookup unavailable');
        $sel->bind_param('is', $userId, $key);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc() ?: null;
        $sel->close();
        if (!is_array($row) || $row['request_hash'] === null || !hash_equals((string)$row['request_hash'], $fingerprint)) {
            return ['state' => 'reused'];
        }
        $result = is_string($row['result_json'] ?? null) ? json_decode($row['result_json'], true) : null;
        return ['state' => 'replay', 'result' => is_array($result) ? $result : null];
    }
}
if (!function_exists('vayuma_sync_finish')) {
    /** Stores the committed result on the claim row. Same transaction as the change. */
    function vayuma_sync_finish($conn, int $userId, string $key, array $result): void
    {
        $json = json_encode($result, JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || strlen($json) > 255) throw new RuntimeException('sync result too large');
        $upd = $conn->prepare('UPDATE synced_mutations SET result_json = ? WHERE user_id = ? AND idempotency_key = ?');
        if (!$upd) throw new RuntimeException('sync finish unavailable');
        $upd->bind_param('sis', $json, $userId, $key);
        $ok = $upd->execute();
        $upd->close();
        if (!$ok) throw new RuntimeException('sync finish failed');
    }
}
