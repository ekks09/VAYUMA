<?php
/**
 * VAYUMA — Admin > Database Setup (2026-12-13). One-tap repair for the live
 * TiDB: apply the repo's idempotent migrations, import the 50,000+ community
 * seed posts in web-sized batches so the
 * store grid is visible immediately. Admin-only; every action is POST + CSRF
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

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true || !(is_vayuma_admin((int)$_SESSION['user_id']) || vayuma_staff_admin_active((int)$_SESSION['user_id']))) {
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
    } elseif ($do === 'seed') {
        set_time_limit(180);
        $seedResult = vayuma_setup_seed_batch($conn, 3000);
        $seedCycles = min(70, (int)($_POST['seed_cycles'] ?? 0) + 1);
        $actions[] = ['file' => 'community seed batch', 'ok' => !isset($seedResult['error']), 'error' => json_encode($seedResult)];
    }
}
$status = vayuma_setup_status($conn);
$corpus = vayuma_setup_corpus_status();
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
<link rel="stylesheet" href="assets/css/storefront.css?v=4">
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

    <?php if (!empty($seedResult)): $sr = $seedResult; ?>
    <section class="mkt-cart-checkout" aria-label="Import progress">
      <h2 class="mkt-cart-h2">Import progress</h2>
      <div class="mkt-cart-codero">
        <strong>Community posts in database</strong>
        <span><?= number_format((int)($sr['total'] ?? 0)) ?> rows · <?= number_format((int)($sr['inserted'] ?? 0)) ?> added this round · <?= number_format(max(0, $corpus['total'] - (int)($sr['total'] ?? 0))) ?> still to import</span>
      </div>
      <?php if (empty($sr['done']) && empty($sr['error']) && ($seedCycles ?? 0) < 70): ?>
      <form method="post" id="vayuma-seed-auto">
        <?= vayuma_csrf_field() ?>
        <input type="hidden" name="setup_action" value="seed">
        <input type="hidden" name="seed_cycles" value="<?= (int)($seedCycles ?? 1) ?>">
        <p class="mkt-cart-pay" id="vayuma-seed-progress" role="status">Importing automatically — next batch in 3s. Keep this tab open. Every batch is saved, so closing the tab or pressing Stop is safe.</p>
        <button type="button" class="mkt-card-order" id="vayuma-seed-stop">Stop importing</button>
      </form>
      <script>
        (function () {
          var n = 3, done = false;
          var out = document.getElementById('vayuma-seed-progress');
          var stop = document.getElementById('vayuma-seed-stop');
          if (stop) stop.addEventListener('click', function (e) {
            e.preventDefault(); done = true;
            if (out) out.textContent = 'Paused. Press Import Community Posts to continue — it resumes where it stopped.';
          });
          var t = setInterval(function () {
            if (done) { clearInterval(t); return; }
            n--;
            if (out && n > 0) out.textContent = 'Importing automatically — next batch in ' + n + 's. Keep this tab open. Every batch is saved.';
            if (n <= 0) {
              clearInterval(t);
              if (done) return;
              if (out) out.textContent = 'Importing next batch…';
              var f = document.getElementById('vayuma-seed-auto');
              if (f) f.submit();
            }
          }, 1000);
        })();
      </script>
      <?php elseif (!empty($sr['done'])): ?>
      <p class="mkt-cart-pay"><strong>Import complete</strong> — every record in the corpus is now in the database. The feed should be full.</p>
      <?php else: ?>
      <p class="mkt-cart-pay">Paused for this visit. Press Import Community Posts to continue — it resumes where it stopped.</p>
      <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="mkt-cart-checkout" aria-label="Email delivery">
      <h2 class="mkt-cart-h2">Email delivery (Brevo) — password reset</h2>
      <?php require_once __DIR__ . '/includes/password_recovery.php'; $recCfg = vayuma_recovery_config(); ?>
      <p class="mkt-cart-pay">Status: <?= $recCfg === null ? 'NOT CONFIGURED (reset emails cannot send)' : 'configured · sender: ' . h($recCfg['sender'] !== '' ? $recCfg['sender'] : 'auto (no-reply@' . parse_url($recCfg['url'], PHP_URL_HOST) . ')') ?>. Sends a real test through the exact production path and shows Brevo's answer, so delivery problems are visible instead of silent.</p>
      <form method="post" style="margin-top:8px">
        <?= vayuma_csrf_field() ?>
        <input type="hidden" name="setup_action" value="mail_test">
        <input type="email" name="mail_to" required placeholder="Send a test to…" style="padding:10px;border:1px solid #E6EDE9;border-radius:10px;min-width:220px">
        <button type="submit" class="mkt-card-order mkt-buyrow__cart">Send test email</button>
      </form>
    </section>
    <section class="mkt-cart-checkout" aria-label="Current status">
      <h2 class="mkt-cart-h2">Current status</h2>
      <div class="mkt-cart-codero">
        <strong>Seed corpus on disk</strong>
        <span><?= number_format($corpus['total']) ?> posts ready to import (<?php foreach ($corpus['files'] as $cf): ?><?= $h($cf['label']) ?>: <?= $cf['found'] ? number_format($cf['records']) . ' records' : 'FILE MISSING' ?> · <?php endforeach; ?>shipped inside the deploy)</span>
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
      <p class="mkt-cart-pay">Press in order. Every action is idempotent — pressing twice never duplicates data.</p>
      <form method="post">
        <?= vayuma_csrf_field() ?>
        <input type="hidden" name="setup_action" value="migrate">
        <button type="submit" class="mkt-card-order">1 · Apply Database Setup (tables + circles)</button>
      </form>
      <form method="post" style="margin-top:8px">
        <?= vayuma_csrf_field() ?>
        <input type="hidden" name="setup_action" value="seed">
        <button type="submit" class="mkt-card-order mkt-buyrow__cart">2 · Import Community Posts (auto-loads the corpus)</button>
      </form>
      <p class="mkt-cart-pay">After each batch the page imports the next one automatically (Stop button to pause). Progress is saved after every batch — closing the tab or pressing twice never duplicates. Photos arrive with the posts.</p>
    </section>
  </div>
</main>
</body>
</html>
