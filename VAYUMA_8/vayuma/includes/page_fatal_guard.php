<?php
/**
 * VAYUMA — visible fallback when a page dies half-way.
 *
 * Production runs with display_errors=Off, so a fatal error after <head> has
 * been sent leaves members looking at an empty dark page with only the
 * floating AI button (it is created by deferred JavaScript). This shutdown
 * hook turns that into:
 *   - one searchable log line: "VAYUMA FATAL ref=XXXXXXXX: <message> in <file>:<line>"
 *   - a small card on the page with a Reload button and the same reference,
 *     so the member (or support) can find the exact log line in Render.
 * The page never shows the error text itself (no paths, SQL or secrets).
 * Included from includes/pwa.php, i.e. only on HTML pages that render a head.
 */

if (!function_exists('vayuma_page_fatal_guard')) {
    function vayuma_page_fatal_guard(): void
    {
        $e = error_get_last();
        $fatal = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
        if (!is_array($e) || !($e['type'] & $fatal)) return;

        $ref = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        $root = dirname(__DIR__) . DIRECTORY_SEPARATOR;
        $file = str_replace($root, '', (string)($e['file'] ?? ''));
        $message = preg_replace('/\s+/', ' ', (string)($e['message'] ?? ''));
        error_log('VAYUMA FATAL ref=' . $ref . ': ' . substr((string)$message, 0, 600) . ' in ' . $file . ':' . (int)($e['line'] ?? 0)
            . ' [' . ($_SERVER['REQUEST_METHOD'] ?? 'CLI') . ' ' . strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?') . ']');

        // Only decorate HTML responses (never JSON, CSV, images or downloads).
        foreach (headers_list() as $h) {
            if (stripos($h, 'content-type:') === 0 && stripos($h, 'text/html') === false) return;
        }
        $sw = strtolower((string)($GLOBALS['current_language'] ?? 'en')) === 'sw';
        $title = $sw ? 'Ukurasa huu haukumaliza kupakia' : 'This page did not finish loading';
        $body = $sw
            ? 'Tafadhali pakia upya. Tatizo likiendelea, tuma nambari hii kwa msaada:'
            : 'Please reload. If it keeps happening, send this code to support:';
        $reload = $sw ? 'Pakia upya' : 'Reload';
        $home = $sw ? 'Dashibodi' : 'Dashboard';
        $h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        echo "\n" . '</script></style></textarea></select></template></svg>'
            . '<div id="vy-page-fatal" role="alert" style="position:fixed;inset:auto 16px calc(96px + env(safe-area-inset-bottom,0px)) 16px;z-index:9998;'
            . 'max-width:420px;margin:0 auto;padding:18px 18px 16px;border-radius:22px;background:#111814;color:#F3F6F4;'
            . 'border:1px solid rgba(255,255,255,.12);box-shadow:0 18px 40px -18px rgba(0,0,0,.8);font-family:Plus Jakarta Sans,system-ui,-apple-system,Segoe UI,Roboto,sans-serif;font-size:14px;line-height:1.45;font-weight:500;box-sizing:border-box;overflow-wrap:anywhere;word-break:break-word">'
            . '<strong style="display:block;font-family:inherit;font-size:16px;font-weight:800;margin-bottom:6px;overflow-wrap:anywhere">' . $h($title) . '</strong>'
            . '<span style="color:#9CAFA4;font-family:inherit;overflow-wrap:anywhere;word-break:break-word">' . $h($body) . '</span> '
            . '<code style="display:inline-block;margin-top:6px;padding:2px 8px;border-radius:8px;background:#18221D;color:#F59E0B;font-family:ui-monospace,Menlo,Consolas,monospace;font-size:13px;line-height:1.6;font-weight:700;font-variant-numeric:tabular-nums;max-width:100%;overflow-wrap:anywhere;word-break:break-all;white-space:normal">' . $h($ref) . '</code>'
            . '<span style="display:flex;gap:8px;margin-top:14px">'
            . '<a href="" onclick="location.reload();return false" style="flex:1;display:inline-flex;align-items:center;justify-content:center;min-height:44px;border-radius:14px;background:#10B981;color:#03140D;font-weight:800;text-decoration:none">' . $h($reload) . '</a>'
            . '<a href="dashboard.php" style="flex:1;display:inline-flex;align-items:center;justify-content:center;min-height:44px;border-radius:14px;border:1px solid rgba(255,255,255,.16);color:#F3F6F4;font-weight:700;text-decoration:none">' . $h($home) . '</a>'
            . '</span></div>';
    }
    register_shutdown_function('vayuma_page_fatal_guard');
}
