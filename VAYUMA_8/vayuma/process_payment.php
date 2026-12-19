<?php
/** Retired legacy payment submission. It must never mutate payment state. */
session_start();
require_once __DIR__ . '/includes/language.php';
header('Cache-Control: no-store');
http_response_code(410);
$sw = function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw();
$message = $sw
    ? 'Njia hii ya malipo haipatikani tena. Kagua hali ya agizo lako kabla ya kujaribu tena.'
    : 'This payment option is no longer available. Review your order status before trying again.';
?>
<!doctype html>
<html lang="<?= htmlspecialchars($current_language ?? 'en', ENT_QUOTES, 'UTF-8') ?>">
<head><?php require __DIR__ . '/includes/pwa.php'; ?>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title><?= htmlspecialchars($sw ? 'Malipo hayapatikani' : 'Payment unavailable', ENT_QUOTES, 'UTF-8') ?> · VAYUMA</title>
  <link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
  <link rel="stylesheet" href="frontend/css/components.css">
</head>
<body>
  <main class="va-container" style="max-width:620px;padding:2rem 1rem">
    <section class="va-card va-card--p" role="status">
      <h1><?= htmlspecialchars($sw ? 'Malipo hayapatikani' : 'Payment unavailable', ENT_QUOTES, 'UTF-8') ?></h1>
      <p><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
      <a class="va-btn va-btn--primary" href="my_orders.php"><?= htmlspecialchars($sw ? 'Maagizo yangu' : 'My Orders', ENT_QUOTES, 'UTF-8') ?></a>
    </section>
  </main>
</body>
</html>
