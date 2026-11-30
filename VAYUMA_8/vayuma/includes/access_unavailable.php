<?php
/**
 * VAYUMA — branded "temporarily unavailable" page for access checks.
 *
 * Used when an access check cannot be completed (a real database fault).
 * Access is never granted in that state; the member gets a clear page with
 * a retry, a way to the subscription page and sign-out — not a bare 503.
 * Self-contained: it must render even when the database is down.
 */
if (!function_exists('vayuma_render_access_unavailable')) {
    function vayuma_render_access_unavailable(string $heading = 'Your workspace is temporarily unavailable', string $detail = 'We could not confirm your account access just now. Nothing has changed on your account. Please try again in a moment.'): void
    {
        if (!headers_sent()) {
            http_response_code(503);
            header('Retry-After: 30');
            header('Cache-Control: no-store');
            header('Content-Type: text/html; charset=UTF-8');
        }
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">'
            . '<meta name="theme-color" content="#0B3D2E"><title>' . $e($heading) . ' · VAYUMA</title>'
            . '<style>'
            . ':root{color-scheme:light}*{box-sizing:border-box}'
            . 'body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;font:16px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:#13261D;'
            . 'background:radial-gradient(1200px 600px at 10% -10%,#DCEFE4 0,transparent 60%),radial-gradient(900px 500px at 110% 110%,#F6E7C1 0,transparent 55%),#F5F7F4}'
            . '.card{max-width:460px;width:100%;background:rgba(255,255,255,.86);backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px);border:1px solid rgba(19,38,29,.08);border-radius:24px;padding:32px;box-shadow:0 24px 60px -24px rgba(11,61,46,.35);animation:rise .45s cubic-bezier(.2,.8,.2,1) both}'
            . '.mark{width:48px;height:48px;border-radius:14px;display:grid;place-items:center;background:#FFF4DB;color:#8A5A00;margin-bottom:18px}'
            . 'h1{font-size:1.35rem;line-height:1.3;margin:0 0 8px;color:#0B3D2E}p{margin:0 0 22px;color:#4A5A52}'
            . '.row{display:flex;flex-wrap:wrap;gap:10px}'
            . 'a{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:0 18px;border-radius:12px;font-weight:600;text-decoration:none}'
            . '.primary{background:#0B3D2E;color:#fff}.primary:hover{background:#082E22}'
            . '.ghost{color:#0B3D2E;border:1px solid rgba(11,61,46,.2);background:#fff}.ghost:hover{border-color:#0B3D2E}'
            . '.quiet{color:#4A5A52;padding:0 8px}'
            . '@keyframes rise{from{opacity:0;transform:translateY(10px)}to{opacity:1;transform:none}}'
            . '@media (prefers-reduced-motion:reduce){.card{animation:none}}'
            . '</style></head><body><main class="card" role="alert">'
            . '<div class="mark" aria-hidden="true"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 8v5"/><path d="M12 16.5h.01"/><path d="M10.3 3.9 2.4 17.6A2 2 0 0 0 4.1 20.6h15.8a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/></svg></div>'
            . '<h1>' . $e($heading) . '</h1><p>' . $e($detail) . '</p>'
            . '<div class="row"><a class="primary" href="">Try again</a><a class="ghost" href="subscription.php">Subscription</a><a class="quiet" href="auth/logout.php">Sign out</a></div>'
            . '</main></body></html>';
    }
}
