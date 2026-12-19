<?php
/** Retired legacy marketplace payment page. Historical rows remain readable. */
session_start();
require_once __DIR__ . '/includes/language.php';
header('Cache-Control: no-store');
http_response_code(410);
$sw = function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw();
$h = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$title = $sw ? 'Malipo ya agizo haya hayapatikani' : 'Payment for this order is unavailable';
$message = $sw
    ? 'Tafadhali kagua hali ya agizo lako. Maagizo mapya hulipiwa kupitia ukurasa salama wa malipo kwenye Soko au Kikapu.'
    : 'Please review your order status. New marketplace orders are paid through the secure checkout on the current product or cart screens.';
?>
<!doctype html>
<html lang="<?= $h($current_language ?? 'en') ?>">
<head><?php require __DIR__ . '/includes/pwa.php'; ?>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title><?= $h($title) ?> · VAYUMA</title>
  <link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
  <link rel="stylesheet" href="frontend/css/components.css">
</head>
<body>
  <main class="va-container" style="max-width:620px;padding:2rem 1rem">
    <section class="va-card va-card--p" role="status">
      <h1><?= $h($title) ?></h1>
      <p><?= $h($message) ?></p>
      <p><a class="va-btn va-btn--primary" href="my_orders.php"><?= $h($sw ? 'Kagua maagizo yangu' : 'Review My Orders') ?></a></p>
      <p><a href="marketplace_orders.php"><?= $h($sw ? 'Maagizo ya Soko' : 'Marketplace Orders') ?></a></p>
    </section>
  </main>
</body>
</html>
