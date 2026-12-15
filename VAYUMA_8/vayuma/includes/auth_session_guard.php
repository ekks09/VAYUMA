<?php
/* Render's PHP auto-prepend guard. A changed password invalidates every older
 * authenticated session on its next request. No database schema change is needed.
 * Existing sessions without a fingerprint must sign in again after deployment. */
define('VAYUMA_SESSION_GUARD_ACTIVE', true);
function vayuma_session_fingerprint(string $passwordHash): string {
    return hash('sha256', 'vayuma-session-password-v1:' . $passwordHash);
}
function vayuma_session_matches($conn, int $userId, $fingerprint): bool {
    if ($userId <= 0 || !is_string($fingerprint) || !preg_match('/^[a-f0-9]{64}$/D', $fingerprint)) return false;
    $stmt = $conn->prepare('SELECT password FROM users WHERE id=? LIMIT 1');
    if (!$stmt) throw new RuntimeException('Session verification unavailable');
    $stmt->bind_param('i', $userId);
    if (!$stmt->execute()) throw new RuntimeException('Session verification unavailable');
    $result = $stmt->get_result();
    if (!$result) throw new RuntimeException('Session verification unavailable');
    $row = $result->fetch_assoc(); $stmt->close();
    return is_string($row['password'] ?? null) && hash_equals(vayuma_session_fingerprint($row['password']), $fingerprint);
}
function vayuma_session_guard(): void {
    if (empty($_COOKIE[session_name()])) return;
    if (!session_start()) { http_response_code(503); exit('Session service is temporarily unavailable.'); }
    if (($_SESSION['logged_in'] ?? false) !== true) { session_write_close(); return; }
    try {
        // Includes execute in this function's scope; expose only the connection
        // so later require_once calls can reuse it without leaking DB variables.
        $vayumaDbReadinessProbe = true;
        require __DIR__ . '/../config/db.php';
        if (!isset($conn) || !$conn) throw new RuntimeException('Database unavailable');
        $GLOBALS['conn'] = $conn;
        $valid = vayuma_session_matches($conn, (int)($_SESSION['user_id'] ?? 0), $_SESSION['vayuma_auth_fingerprint'] ?? null);
    } catch (Throwable $ignored) {
        session_write_close(); error_log('VAYUMA session verification unavailable.');
        http_response_code(503); exit('Session verification is temporarily unavailable. Please try again.');
    }
    if (!$valid) {
        $_SESSION = []; session_destroy();
        header('Cache-Control: no-store');
        header('Location: /login.php?error=session'); exit;
    }
    // Session lifetimes (2026-12-13 security hardening): a signed-in session
    // expires after 30 minutes of inactivity (idle timeout) and 12 hours after
    // sign-in (absolute timeout). Expired sessions are destroyed and the user
    // is asked to sign in again with a clear reason. Sessions that predate
    // these stamps get a fresh 12h window from their next request.
    $vayumaNow = time();
    $vayumaLast = (int)($_SESSION['vayuma_last_activity'] ?? 0);
    $vayumaBorn = (int)($_SESSION['vayuma_login_at'] ?? 0);
    if ($vayumaBorn > 0 && ($vayumaNow - $vayumaBorn) > 43200) {
        $_SESSION = []; session_destroy();
        header('Cache-Control: no-store');
        header('Location: /login.php?error=timeout'); exit;
    }
    if ($vayumaLast > 0 && ($vayumaNow - $vayumaLast) > 1800) {
        $_SESSION = []; session_destroy();
        header('Cache-Control: no-store');
        header('Location: /login.php?error=timeout'); exit;
    }
    if ($vayumaBorn <= 0) { $_SESSION['vayuma_login_at'] = $vayumaNow; }
    $_SESSION['vayuma_last_activity'] = $vayumaNow;
    // Privacy-minimal admin presence: one timestamp per account, throttled to
    // once/minute. Missing migration or a transient write issue must never
    // block normal sign-in/session requests.
    if ((int)($_SESSION['vayuma_presence_touched_at'] ?? 0) < $vayumaNow - 60) {
        $_SESSION['vayuma_presence_touched_at'] = $vayumaNow;
        try {
            $presenceUserId = (int)($_SESSION['user_id'] ?? 0);
            if ($presenceUserId > 0) {
                $presence = $conn->prepare('INSERT INTO user_presence (user_id, last_seen) VALUES (?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE last_seen=UTC_TIMESTAMP()');
                if ($presence) { $presence->bind_param('i', $presenceUserId); $presence->execute(); $presence->close(); }
            }
        } catch (Throwable $ignored) { /* dashboard reports no presence until migration is applied */ }
    }
    session_write_close();
}
vayuma_session_guard();
