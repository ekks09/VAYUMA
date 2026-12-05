<?php
/**
 * VAYUMA — GET api/next_steps/feed.php
 *
 * Returns ranked, role-filtered, snooze-aware next steps plus journey
 * completion percentage for the authenticated member. JSON envelope:
 *   { "ok": true, "data": { "steps": [...], "progress": {...}, "lang": "en" },
 *     "error": null }
 *
 * CSRF is not required for reads; the member must be authenticated.
 * Deterministic only: no AI, no invented URLs, prices or agronomic advice.
 */
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../lib/next_steps.php';
require_once __DIR__ . '/../../lib/next_steps_rules.php';
require_once __DIR__ . '/../../includes/language.php';

$respond = function ($ok, $data = null, $error = null, $code = 200) use (&$respond) {
    http_response_code($code);
    echo json_encode(['ok' => $ok, 'data' => $data, 'error' => $error], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    exit;
};

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    $respond(false, null, 'authentication required', 401);
}
$userId = (int)$_SESSION['user_id'];
$role = (string)($_SESSION['role'] ?? '');
$lang = (string)($_GET['lang'] ?? '');
if ($lang !== 'en' && $lang !== 'sw') {
    $lang = function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw() ? 'sw' : 'en';
}
$currentPage = basename((string)($_GET['current_page'] ?? ($_SERVER['REQUEST_URI'] ?? '')));
$return = (string)($_GET['return'] ?? 'farmer_dashboard.php');

try {
    $ns = vayuma_ns_steps_db($conn, $userId, $role, [
        'current_page' => $currentPage,
        'return' => $return,
        'lang' => $lang,
        'skip' => (array)($_GET['skip'] ?? []),
    ]);
    $primary = $ns['primary'] ?? null;
    $more = array_slice((array)($ns['more'] ?? []), 0, 2);

    // Deep-link every step URL with standardized return context.
    $deepLink = function (string $url, string $stepKey) use ($return): string {
        $sep = strpos($url, '?') === false ? '?' : '&';
        return $url . $sep . 'from=next_steps&step=' . rawurlencode($stepKey) . '&return_to=' . rawurlencode($return);
    };

    $steps = [];
    if ($primary) {
        $steps[] = [
            'key' => (string)($primary['key'] ?? ''),
            'tier' => 'primary',
            'urgent' => !empty($primary['urgent']) || ($primary['tone'] ?? '') === 'urgent',
            'title' => (string)($primary['title'] ?? ''),
            'detail' => (string)($primary['detail'] ?? $primary['body'] ?? ''),
            'cta' => (string)($primary['cta'] ?? ''),
            'url' => $deepLink((string)($primary['url'] ?? '#'), (string)($primary['key'] ?? '')),
        ];
    }
    foreach ($more as $step) {
        $sKey = (string)($step['key'] ?? '');
        $steps[] = [
            'key' => $sKey,
            'tier' => 'secondary',
            'urgent' => !empty($step['urgent']) || ($step['tone'] ?? '') === 'urgent',
            'title' => (string)($step['title'] ?? ''),
            'detail' => (string)($step['detail'] ?? $step['body'] ?? ''),
            'cta' => (string)($step['cta'] ?? ''),
            'url' => $deepLink((string)($step['url'] ?? '#'), $sKey),
        ];
    }

    // Journey progress (DB-backed when available).
    $progress = ['pct' => 0, 'note' => ''];
    try {
        $roleNorm = vayuma_ns_role($role);
        $stmt = $conn->prepare(
            'SELECT status, COUNT(*) AS n FROM user_step_states WHERE user_id=? AND role_code=? GROUP BY status');
        if ($stmt) {
            $stmt->bind_param('is', $userId, $roleNorm);
            if ($stmt->execute()) {
                $res = $stmt->get_result();
                $done = 0; $total = 0;
                while ($row = $res->fetch_assoc()) {
                    $total += (int)($row['n'] ?? 0);
                    if ((string)($row['status'] ?? '') === 'completed') $done = (int)($row['n'] ?? 0);
                }
                $stmt->close();
                if ($total > 0) {
                    $progress['pct'] = (int)round(($done / $total) * 100);
                    $progress['note'] = $lang === 'sw'
                        ? sprintf('Umekamilika hatua %d kati ya %d.', $done, $total)
                        : sprintf('Completed %d of %d steps.', $done, $total);
                } else {
                    $progress['note'] = $lang === 'sw' ? 'Hatua zitakapatikana hapa huenda.' : 'Steps will appear here as you use VAYUMA.';
                }
            }
        }
    } catch (Throwable $e) {
        // table not migrated yet
    }

    $respond(true, [
        'steps' => $steps,
        'progress' => $progress,
        'lang' => $lang,
    ]);
} catch (Throwable $e) {
    error_log('VAYUMA api/next_steps/feed.php failed: ' . $e->getMessage());
    $respond(false, null, 'next steps unavailable', 500);
}
