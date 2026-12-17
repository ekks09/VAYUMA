<?php
/**
 * VAYUMA — Admin > Database Setup (2026-12-13). One-tap repair for the live
 * TiDB: apply idempotent migrations, seed distinct community guide facts,
 * and run authorized Brevo delivery diagnostics. Admin-only; actions are
 * POST + CSRF
 * and idempotent — safe to press repeatedly.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/admin.php';
require_once __DIR__ . '/includes/account_admin.php';
require_once __DIR__ . '/lib/setup_databases.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true || !vayuma_admin_panel_access()) {
    header('Location: login.php');
    exit;
}
$adminId = (int)$_SESSION['user_id'];
$actions = [];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!vayuma_csrf_valid()) {
        http_response_code(403);
        exit('Your session expired. Refresh and try again.');
    }
    $do = (string)($_POST['setup_action'] ?? '');
    if ($do === 'migrate') {
        foreach (vayuma_setup_files() as $file) {
            $actions[] = vayuma_setup_run_file($conn, $file);
        }
    } elseif ($do === 'mail_test') {
        require_once __DIR__ . '/includes/password_recovery.php';
        require_once __DIR__ . '/includes/otp.php';
        $mailTo = trim((string)($_POST['mail_to'] ?? ''));
        $recCfg = vayuma_recovery_config();
        if ($recCfg === null) {
            $actions[] = ['file' => 'email delivery test', 'ok' => false, 'error' => 'Recovery mail config is OFF — set BREVO_API_KEY and a https VAYUMA_PUBLIC_URL or RENDER_EXTERNAL_URL, then redeploy.'];
        } elseif (!filter_var($mailTo, FILTER_VALIDATE_EMAIL)) {
            $actions[] = ['file' => 'email delivery test', 'ok' => false, 'error' => 'Enter a valid recipient email address.'];
        } else {
            // 2026-12-13 (user: "Brevo never sends ... Password reset will work
            // first"): a real send through the exact production path, with the
            // provider response surfaced so failures are debuggable live.
            // 2026-12-14: production sends TEMPLATE-FIRST then falls back to
            // inline HTML — test both attempts so the report shows which one
            // Brevo accepted (a wrong template id or an unverified sender each
            // fail differently).
            $testParams = ['reset_url' => $recCfg['url'] . '/reset_password.php#diagnostic-test'];
            $tplBody = ['to' => [['email' => $mailTo]], 'templateId' => $recCfg['template_id'], 'params' => $testParams];
            if ($recCfg['sender'] !== '') $tplBody['sender'] = ['name' => $recCfg['sender_name'], 'email' => $recCfg['sender']];
            [$tplOk, $tplStatus, $tplSnippet] = vayuma_recovery_brevo_post_debug($recCfg, $tplBody);
            $testBody = vayuma_recovery_inline_mail($recCfg, ['to' => [['email' => $mailTo]], 'params' => $testParams]);
            [$mailOk, $mailStatus, $mailSnippet] = vayuma_recovery_brevo_post_debug($recCfg, $testBody);
            if ($tplOk) {
                $mailOk = true;
                $mailSnippet = 'template ' . (int)$recCfg['template_id'] . ' accepted (HTTP ' . $tplStatus . ') — ' . $tplSnippet;
            } else {
                $mailSnippet = 'template attempt HTTP ' . $tplStatus . ' (' . $tplSnippet . ') → inline fallback HTTP ' . $mailStatus . ' (' . $mailSnippet . ')';
            }
            $actions[] = ['file' => 'email delivery test → ' . $mailTo, 'ok' => $mailOk,
                'error' => 'Brevo HTTP ' . $mailStatus . ($mailSnippet !== '' ? ' · ' . $mailSnippet : '')];
        }
        // Exercise the separate OTP/template sender used by account creation.
        // The diagnostic code is intentionally not stored and cannot verify.
        if (!filter_var($mailTo, FILTER_VALIDATE_EMAIL)) {
            $actions[] = ['file' => 'verification-code email test', 'ok' => false, 'error' => 'Enter a valid recipient email address.'];
        } else {
            $otpCfg = vayuma_otp_config();
            if ($otpCfg === null) {
                $actions[] = ['file' => 'verification-code email test', 'ok' => false, 'error' => 'OTP mail config is unavailable. Configure BREVO_API_KEY and either BREVO_SENDER_EMAIL (or BREVO_FROM_EMAIL) as a sender verified in Brevo, or a BREVO_OTP_TEMPLATE_ID whose sender is verified in Brevo plus a valid HTTPS public URL. A public URL alone cannot verify a sender.'];
            } else {
                $otpBody = vayuma_otp_message_payload($otpCfg, $mailTo, '123456', 'diagnostic_test', 'Brevo diagnostic');
                [$otpOk, $otpStatus, $otpSnippet] = vayuma_otp_brevo_post_debug($otpCfg, $otpBody);
                if (!$otpOk && isset($otpBody['templateId'])) {
                    $otpFallback = vayuma_otp_inline_mail($otpCfg, $otpBody, 'VAYUMA TRIX diagnostic verification code');
                    if ($otpFallback !== null) [$otpOk, $otpStatus, $otpSnippet] = vayuma_otp_brevo_post_debug($otpCfg, $otpFallback);
                }
                $actions[] = ['file' => 'verification-code email test → ' . $mailTo, 'ok' => $otpOk,
                    'error' => 'Brevo HTTP ' . $otpStatus . ($otpSnippet !== '' ? ' · ' . $otpSnippet : '') . ' · Diagnostic code is not stored and cannot verify.'];
            }
        }
    } elseif ($do === 'seed') {
        set_time_limit(300);
        // 2026-12-15 fresh start: content ships as TiDB SQL. Convergence
        // self-heals the schema and idempotently seeds starter posts;
        // the knowledge seeder adds one canonical row per distinct fact.
        $conv = vayuma_setup_community_converge($conn);
        require_once __DIR__ . '/lib/community_knowledge_seed.php';
        $kn = vayuma_ck_seed($conn);
        $have = 0;
        if ($q = $conn->query('SELECT COUNT(*) AS n FROM community_posts')) { $row = $q->fetch_assoc(); $have = (int)($row['n'] ?? 0); $q->free(); }
        $seedResult = ['have' => $have, 'errors' => $conv['errors'] ?? []];
        $actions[] = ['file' => 'community starter seed (SQL) → distinct sourced field guides', 'ok' => 0 === count($kn['errors']),
            'error' => $have . ' posts in the database' . (($kn['errors'] ?? []) ? ' — ' . implode('; ', array_slice($kn['errors'], 0, 2)) : '')];
    }
}
$status = vayuma_setup_status($conn);
$acStats = ['total' => 0, 'published' => 0, 'circles' => 0];
if ($q = $conn->query("SELECT (SELECT COUNT(*) FROM community_posts) AS total, (SELECT COUNT(*) FROM community_posts WHERE status='published') AS published, (SELECT COUNT(*) FROM community_circles) AS circles")) { $acStats = $q->fetch_assoc() + $acStats; $q->free(); }
$pageTitle = 'Database Setup · VAYUMA Admin';
$h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= $h($pageTitle) ?></title>
<?php require __DIR__ . '/includes/pwa.php'; ?>
<link rel="stylesheet" href="assets/css/storefront.css?v=5">
</head>
<body>
<main class="va-page-main vayuma-store" id="va-main-content">
  <div class="va-container">
    <header class="mkt-store-head">
      <a class="mkt-store-head__back" href="market_connect.php" aria-label="Back to store">
        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg>
      </a>
      <h1 class="mkt-cart-title">Database Setup</h1>
      <a class="mkt-store-head__sell" href="market_connect.php">Store</a>
    </header>

    <?php if ($actions): ?>
    <section class="mkt-cart-checkout" aria-label="Action results">
      <h2 class="mkt-cart-h2">Results</h2>
      <?php foreach ($actions as $a): ?>
        <div class="mkt-cart-codero">
          <strong><?= $h($a['file']) ?></strong>
          <span><?= $a['ok'] ? 'OK' : 'FAILED' ?><?= $a['error'] !== '' ? ' — ' . $h($a['error']) : '' ?></span>
        </div>
      <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <section class="mkt-cart-checkout" aria-label="Community content">
      <h2 class="mkt-cart-h2">Community content</h2>
      <div class="mkt-cart-codero">
        <strong>Posts in the database</strong>
        <span><?= number_format((int)($acStats['total'] ?? 0)) ?> total · <?= number_format((int)($acStats['published'] ?? 0)) ?> published · <?= (int)($acStats['circles'] ?? 0) ?> circles. Content ships as ready-to-run TiDB SQL (starter field notes converge idempotently from the community migration) — no corpus files.</span>
      </div>
    </section>

    <section class="mkt-cart-checkout" aria-label="Email delivery">
      <h2 class="mkt-cart-h2">Email delivery (Brevo) — reset links and verification codes</h2>
      <?php require_once __DIR__ . '/includes/password_recovery.php'; $recCfg = vayuma_recovery_config(); ?>
      <p class="mkt-cart-pay">Status: <?= $recCfg === null ? 'NOT CONFIGURED (reset emails cannot send)' : 'configured · sender: ' . h($recCfg['sender'] !== '' ? $recCfg['sender'] : 'not explicitly set; template sender may apply') ?>. Sends a reset-link test and a separate diagnostic OTP email through the production Brevo payload paths; the OTP diagnostic is not stored and cannot verify. Provider responses are shown. Set <code>BREVO_SENDER_EMAIL</code> (or <code>BREVO_FROM_EMAIL</code>) to an address verified in Brevo; OTP sends fail closed unless a verified sender is set directly or on the configured OTP template. A provider HTTP success confirms acceptance, not inbox placement; check Brevo transactional logs, sender/domain authentication and recipient suppression/spam after testing.</p>
      <form method="post" style="margin-top:8px">
        <?= vayuma_csrf_field() ?>
        <input type="hidden" name="setup_action" value="mail_test">
        <input type="email" name="mail_to" required placeholder="Send a test to…" style="padding:10px;border:1px solid #E6EDE9;border-radius:10px;min-width:220px">
        <button type="submit" class="mkt-card-order mkt-buyrow__cart">Send reset + verification tests</button>
      </form>
    </section>
    <section class="mkt-cart-checkout" aria-label="Current status">
      <h2 class="mkt-cart-h2">Current status</h2>
      <div class="mkt-cart-codero">
        <strong>Community content source</strong>
        <span>TiDB SQL — starter field notes in the community rebuild migration (INSERT IGNORE on seed_key). The file corpus is retired (2026-12-15).</span>
      </div>
      <?php foreach ($status as $row): ?>
        <div class="mkt-cart-codero">
          <strong><?= $h($row['table']) ?></strong>
          <span><?= $row['exists'] ? ($row['rows'] !== null ? number_format($row['rows']) . ' rows' : 'ready') : 'MISSING' ?></span>
        </div>
      <?php endforeach; ?>
    </section>

    <section class="mkt-cart-checkout" aria-label="Repair actions">
      <h2 class="mkt-cart-h2">Repair actions</h2>
      <p class="mkt-cart-pay">Press in order. Every action is idempotent — pressing twice never duplicates data. Apply Database Setup includes the subscription and marketplace Paystack schema in dependency order. This prepares the database only; payments auto-enable when valid Paystack keys, HTTPS callback/webhook URLs, merchant settings and verified seller settlement accounts are configured. Set PAYMENTS_ENABLED=0 for the emergency stop.</p>
      <form method="post">
        <?= vayuma_csrf_field() ?>
        <input type="hidden" name="setup_action" value="migrate">
        <button type="submit" class="mkt-card-order">1 · Apply Database Setup (core + Paystack schema)</button>
      </form>
      <form method="post" style="margin-top:8px">
        <?= vayuma_csrf_field() ?>
        <input type="hidden" name="setup_action" value="seed">
        <button type="submit" class="mkt-card-order mkt-buyrow__cart">2 · Seed starter content (SQL)</button>
      </form>
      <p class="mkt-cart-pay">After each batch the page imports the next one automatically (Stop button to pause). Progress is saved after every batch — closing the tab or pressing twice never duplicates. Photos arrive with the posts.</p>
    </section>
  </div>
</main>
</body>
</html>
