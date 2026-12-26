<?php
/**
 * VAYUMA — Marketplace Storefront (premium design).
 * English-only interface. Clean, fast, online-store experience.
 */
session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/svg_glyphs.php';
require_once __DIR__ . '/includes/language.php';
$simpleShellOnly = true;
$showSidebarMenu = isset($_SESSION['user_id']) && ($_SESSION['logged_in'] ?? false) === true;
$dashboardShell = $showSidebarMenu;
$showNav = false;
$hideDashboardTopbar = true;
$hideWorkspaceBack = true;
require_once __DIR__ . '/includes/ui_simple.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/lib/setup_databases.php';

function vayuma_market_h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function vayuma_market_kes($value): string {
    $f = (float)$value;
    return 'KES ' . number_format($f, $f === floor($f) ? 0 : 2);
}

$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$currentRole = strtolower(trim($_SESSION['role'] ?? ''));
$currentUserRole = $currentRole;
$orderError = (string)($_SESSION['order_error'] ?? '');
unset($_SESSION['order_error']);

if (($_GET['action'] ?? '') === 'create') {
    $mktSellCrop = trim((string)($_GET['crop'] ?? ''));
    $mktSellQ = ['prefill' => '1'];
    if ($mktSellCrop !== '') $mktSellQ['crop'] = $mktSellCrop;
    header('Location: add_produce.php?' . http_build_query($mktSellQ));
    exit;
}

$mktQuoteAction = (string)($_POST['mkt_quote'] ?? '');
$mktQuotesReady = false;
try {
    $mktQR = $conn->query("SHOW TABLES LIKE 'market_quotes'");
    if ($mktQR) { $mktQuotesReady = $mktQR->num_rows > 0; $mktQR->close(); }
} catch (Throwable $e) { $mktQuotesReady = false; }
if ($mktQuoteAction !== '' && $currentUserId > 0) {
    if (!vayuma_csrf_valid()) {
        $_SESSION['order_error'] = 'Your session expired. Refresh and try again.';
    } elseif (!$mktQuotesReady) {
        $_SESSION['order_error'] = 'Quotes are not available yet.';
    } else {
        try {
            if ($mktQuoteAction === 'request') {
                $mktListingId = (int)($_POST['listing_id'] ?? 0);
                $mktPrice = is_numeric($_POST['quote_price'] ?? null) ? (float)$_POST['quote_price'] : 0;
                $mktQty = is_numeric($_POST['quantity'] ?? null) ? (float)$_POST['quantity'] : null;
                $mktMsg = mb_substr(trim((string)($_POST['message'] ?? '')), 0, 255);
                if ($mktListingId > 0 && $mktPrice > 0) {
                    $mktSt = $conn->prepare('SELECT farmer_id FROM produce_listings WHERE id = ? AND status = "available" LIMIT 1');
                    $mktSt->bind_param('i', $mktListingId);
                    $mktSt->execute();
                    $mktRow = $mktSt->get_result()->fetch_assoc();
                    $mktSt->close();
                    if ($mktRow && (int)$mktRow['farmer_id'] !== $currentUserId) {
                        $mktSeller = (int)$mktRow['farmer_id'];
                        $mktM = $mktMsg !== '' ? $mktMsg : null;
                        $mktSt = $conn->prepare('INSERT INTO market_quotes (listing_id, buyer_user_id, seller_user_id, quantity, quote_price, message) VALUES (?,?,?,?,?,?)');
                        $mktSt->bind_param('iiidds', $mktListingId, $currentUserId, $mktSeller, $mktQty, $mktPrice, $mktM);
                        $mktSt->execute();
                        $mktSt->close();
                    }
                }
            } elseif (in_array($mktQuoteAction, ['accept', 'decline', 'counter', 'withdraw'], true)) {
                $mktQuoteId = (int)($_POST['quote_id'] ?? 0);
                $mktSt = $conn->prepare('SELECT id, buyer_user_id, seller_user_id, status FROM market_quotes WHERE id = ? LIMIT 1');
                $mktSt->bind_param('i', $mktQuoteId);
                $mktSt->execute();
                $mktQ = $mktSt->get_result()->fetch_assoc();
                $mktSt->close();
                if ($mktQ) {
                    if ($mktQuoteAction === 'withdraw' && (int)$mktQ['buyer_user_id'] === $currentUserId && (string)$mktQ['status'] === 'pending') {
                        $mktSt = $conn->prepare('UPDATE market_quotes SET status = "withdrawn", responded_at = NOW() WHERE id = ?');
                        $mktSt->bind_param('i', $mktQuoteId);
                        $mktSt->execute();
                        $mktSt->close();
                    } elseif (in_array($mktQuoteAction, ['accept', 'decline'], true) && (int)$mktQ['seller_user_id'] === $currentUserId && in_array((string)$mktQ['status'], ['pending', 'countered'], true)) {
                        $mktNew = $mktQuoteAction === 'accept' ? 'accepted' : 'declined';
                        $mktSt = $conn->prepare('UPDATE market_quotes SET status = ?, responded_at = NOW() WHERE id = ?');
                        $mktSt->bind_param('si', $mktNew, $mktQuoteId);
                        $mktSt->execute();
                        $mktSt->close();
                    } elseif ($mktQuoteAction === 'counter' && (int)$mktQ['seller_user_id'] === $currentUserId && in_array((string)$mktQ['status'], ['pending', 'countered'], true)) {
                        $mktCounter = is_numeric($_POST['counter_price'] ?? null) ? (float)$_POST['counter_price'] : 0;
                        if ($mktCounter > 0) {
                            $mktSt = $conn->prepare('UPDATE market_quotes SET status = "countered", counter_price = ?, responded_at = NOW() WHERE id = ?');
                            $mktSt->bind_param('di', $mktCounter, $mktQuoteId);
                            $mktSt->execute();
                            $mktSt->close();
                        }
                    }
                }
            }
        } catch (Throwable $e) { /* market_quotes optional until the sync runs */ }
    }
    header('Location: market_connect.php#my-quotes');
    exit;
}
$dashboardLink = vayuma_dashboard_return_route();

$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$categoryId = (int)($_GET['category_id'] ?? 0);
$location = isset($_GET['location']) ? trim($_GET['location']) : '';
$minPrice = isset($_GET['min_price']) ? trim($_GET['min_price']) : '';
$maxPrice = isset($_GET['max_price']) ? trim($_GET['max_price']) : '';
$sort = isset($_GET['sort']) ? trim($_GET['sort']) : 'latest';
$availability = isset($_GET['availability']) ? trim((string)$_GET['availability']) : '';
if (!in_array($availability, ['ready', 'preharvest', 'bulk'], true)) $availability = '';
$verifiedOnly = (string)($_GET['verified'] ?? '') === '1';
$mktHasAvail = false;
try {
    $availRes = $conn->query("SHOW COLUMNS FROM produce_listings LIKE 'availability'");
    if ($availRes) { $mktHasAvail = $availRes->num_rows > 0; $availRes->close(); }
} catch (Throwable $e) { $mktHasAvail = false; }
$mktHasCategories = false;
$mktHasCategoryId = false;
try {
    $categoryTableRes = $conn->query("SHOW TABLES LIKE 'produce_categories'");
    if ($categoryTableRes) { $mktHasCategories = $categoryTableRes->num_rows > 0; $categoryTableRes->close(); }
    if ($mktHasCategories) {
        $categoryColumnRes = $conn->query("SHOW COLUMNS FROM produce_listings LIKE 'category_id'");
        if ($categoryColumnRes) { $mktHasCategoryId = $categoryColumnRes->num_rows > 0; $categoryColumnRes->close(); }
    }
} catch (Throwable $e) { $mktHasCategories = false; $mktHasCategoryId = false; }
if (!$mktHasCategories || !$mktHasCategoryId) $categoryId = 0;

$mktView = (($_GET['view'] ?? 'sale') === 'wanted') ? 'wanted' : 'sale';
$allowedSorts = ['latest' => 'pl.created_at DESC', 'price_low' => 'pl.price_per_unit ASC', 'price_high' => 'pl.price_per_unit DESC', 'name' => 'pl.produce_name ASC'];
$sortSql = $allowedSorts[$sort] ?? 'pl.created_at DESC';

$sql = "
    SELECT
        pl.id, pl.farmer_id, pl.produce_name, pl.category, pl.quantity,
        pl.unit, pl.price_per_unit, pl.location, pl.harvest_date,
        pl.description, pl.image, pl.status, pl.created_at,
        " . ($mktHasCategoryId ? 'pl.category_id AS category_id,' : 'NULL AS category_id,') . "
        " . ($mktHasAvail ? 'pl.availability AS availability,' : 'NULL AS availability,') . "
        u.full_name AS farmer_name, u.role AS farmer_role,
        " . ($mktHasProfileVerification ? 'sp.verification_status AS farmer_verification' : "'unverified' AS farmer_verification") . "
    FROM produce_listings pl
    LEFT JOIN users u ON pl.farmer_id = u.id
    " . ($mktHasProfileVerification ? 'LEFT JOIN stakeholder_profiles sp ON sp.user_id = pl.farmer_id' : '') . "
    WHERE pl.status = 'available'
";
$params = [];
$types = '';

if ($search !== '') {
    $sql .= " AND (pl.produce_name LIKE ? OR pl.category LIKE ? OR pl.location LIKE ? OR pl.description LIKE ?)";
    $st = "%" . $search . "%";
    $params[] = $st; $params[] = $st; $params[] = $st; $params[] = $st;
    $types .= 'ssss';
}
if ($categoryId > 0) {
    $sql .= " AND pl.category_id = ?";
    $params[] = $categoryId;
    $types .= 'i';
}
if ($location !== '') {
    $sql .= " AND pl.location LIKE ?";
    $st = "%" . $location . "%";
    $params[] = $st;
    $types .= 's';
}
if ($minPrice !== '' && is_numeric($minPrice)) {
    $sql .= " AND pl.price_per_unit >= ?";
    $params[] = (float)$minPrice;
    $types .= 'd';
}
if ($maxPrice !== '' && is_numeric($maxPrice)) {
    $sql .= " AND pl.price_per_unit <= ?";
    $params[] = (float)$maxPrice;
    $types .= 'd';
}
if ($mktHasAvail && $availability !== '') {
    $sql .= " AND pl.availability = ?";
    $params[] = $availability;
    $types .= 's';
}
if ($verifiedOnly && $mktHasProfileVerification) {
    $sql .= " AND pl.farmer_id IN (SELECT user_id FROM stakeholder_profiles WHERE verification_status = 'verified')";
}
$sql .= " ORDER BY " . $sortSql;

$totalListings = 0; $result = null;
try {
    $whereStart = strpos($sql, "WHERE pl.status = 'available'");
    $whereEnd = strpos($sql, " ORDER BY");
    $countSql = "SELECT COUNT(*) AS n FROM produce_listings pl " . substr($sql, $whereStart, $whereEnd - $whereStart);
    $countStmt = $conn->prepare($countSql);
    if ($params) {
        $countStmt->bind_param($types, ...$params);
    }
    $countStmt->execute();
    $countRow = $countStmt->get_result()->fetch_assoc();
    $countStmt->close();
    $totalListings = (int)($countRow['n'] ?? 0);

    $perPage = 20;
    $totalPages = max(1, (int)ceil($totalListings / $perPage));
    $requestPage = (int)($_GET['page'] ?? 1);
    if ($requestPage < 1 || $requestPage > 1000) $requestPage = 1;
    $page = min($requestPage, $totalPages);
    $offset = ($page - 1) * $perPage;

    $sql .= " LIMIT ? OFFSET ?";
    $types .= 'ii';
    $params[] = $perPage;
    $params[] = $offset;

    $stmt = $conn->prepare($sql);
    if ($params) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
} catch (Throwable $mktListError) {
    error_log('VAYUMA market listing query unavailable: ' . $mktListError->getMessage());
    $result = null;
}

$navLinks = [
    'Dashboard' => $dashboardLink,
    'Add Produce' => 'add_produce.php',
    'My Produce' => 'my_produce.php',
];
$mktCounties = ['Baringo','Bomet','Bungoma','Busia','Elgeyo-Marakwet','Embu','Garissa','Homa Bay','Isiolo','Kajiado','Kakamega','Kericho','Kiambu','Kilifi','Kirinyaga','Kisii','Kisumu','Kitui','Kwale','Laikipia','Lamu','Machakos','Makueni','Mandera','Marsabit','Meru','Migori','Mombasa','Murang\'a','Nairobi','Nakuru','Nandi','Narok','Nyamira','Nyandarua','Nyeri','Samburu','Siaya','Taita-Taveta','Tana River','Tharaka-Nithi','Trans Nzoia','Turkana','Uasin Gishu','Vihiga','Wajir','West Pokot'];
require_once __DIR__ . '/lib/market_store.php';
?>
<link rel="stylesheet" href="assets/css/storefront.css?v=20261227-premium">
<main class="va-page-main vayuma-store" id="va-main-content">
  <div class="va-container<?= $dashboardShell ? ' va-simple-dashboard-grid' : '' ?>">
    <?php if ($dashboardShell): ?>
      <?php $activePage = 'market_connect.php'; $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <?php endif; ?>
    <div class="va-main--content<?= $dashboardShell ? '' : ' va-market-guest-content' ?>">

      <?php if (empty($hideWorkspaceBack)) { $workspaceBackMenu = false; require __DIR__ . '/includes/workspace_back.php'; } ?>
      <?php if ($orderError !== ''): ?>
        <div class="va-alert va-alert--error" role="alert"><?= vayuma_market_h($orderError) ?></div>
      <?php endif; ?>

      <?php
      $msFeedRows = [];
      while ($result && ($msRow = $result->fetch_assoc())) {
          $msFeedRows[] = $msRow;
      }
      $msCats = vayuma_ms_fetch_categories($conn);
      $marketCatMap = [];
      $mktCatCounts = [];
      foreach ($msCats as $msCat) {
          $marketCatMap[(int)$msCat['id']] = ['name' => (string)$msCat['name'], 'color_hex' => (string)$msCat['color_hex']];
          $mktCatCounts[(int)$msCat['id']] = (int)$msCat['listing_count'];
      }
      $mktQuickDefs = [
          ['label' => 'Cereals', 'name' => 'Cereals', 'match' => ['cereals', 'maize', 'grain'], 'img' => 'assets/images/agro/crop-maize.webp', 'tint' => '#13221C'],
          ['label' => 'Vegetables', 'name' => 'Vegetables', 'match' => ['vegetable', 'sukuma'], 'img' => 'assets/images/agro/crop-kale.webp', 'tint' => '#13221C'],
          ['label' => 'Fruits', 'name' => 'Fruits', 'match' => ['fruit'], 'img' => 'assets/images/agro/crop-banana.webp', 'tint' => '#13221C'],
          ['label' => 'Dairy', 'name' => 'Dairy', 'match' => ['dairy', 'egg', 'poultry'], 'img' => 'assets/images/agro/icon-dairy.png', 'tint' => '#13221C'],
          ['label' => 'Livestock', 'name' => 'Livestock', 'match' => ['livestock', 'animal'], 'img' => 'assets/images/agro/icon-livestock.png', 'tint' => '#13221C'],
          ['label' => 'Seeds', 'name' => 'Seeds', 'match' => ['seed'], 'img' => 'assets/images/agro/crop-beans.webp', 'tint' => '#13221C'],
          ['label' => 'Fertilizer', 'name' => 'Fertilizer', 'match' => ['fertiliz', 'farm input', 'soil', 'compost'], 'img' => 'assets/images/agro/icon-fertilizer.png', 'tint' => '#13221C'],
          ['label' => 'All Items', 'name' => 'All Items', 'match' => [], 'img' => 'assets/images/agro/icon-allitems.png', 'tint' => '#13221C'],
      ];
      $mktQuickCats = [];
      foreach ($mktQuickDefs as $mktQd) {
          $mktQHref = 'market_connect.php?search=' . rawurlencode($mktQd['label']);
          $mktQId = 0;
          foreach ($marketCatMap as $mktCid => $mktCrow) {
              $mktCname = mb_strtolower((string)$mktCrow['name']);
              foreach ($mktQd['match'] as $mktToken) {
                  if ($mktCname !== '' && str_contains($mktCname, $mktToken)) {
                      $mktQId = (int)$mktCid;
                      break 2;
                  }
              }
          }
          if ($mktQd['label'] === 'All Items') {
              $mktQHref = 'market_connect.php';
          } elseif ($mktQId > 0) {
              $mktQHref = 'market_connect.php?category_id=' . $mktQId;
          }
          $mktQuickCats[] = ['label' => ($mktQd['name'] ?? $mktQd['label']), 'img' => $mktQd['img'], 'tint' => $mktQd['tint'],
              'href' => $mktQHref, 'active' => ($mktQId > 0 && $categoryId === $mktQId) || ($mktQd['label'] === 'All Items' && $categoryId === 0)];
      }
      ?>
      <header class="mkt-store-head">
        <a class="mkt-store-head__brand" href="market_connect.php" aria-label="VAYUMA Marketplace">
          <svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
          <span>VAYUMA Market</span>
        </a>
        <form method="GET" action="market_connect.php" class="mkt-store-head__form" aria-label="Search produce">
          <input type="hidden" name="category_id" value="<?= (int)$categoryId > 0 ? (int)$categoryId : '' ?>">
          <input type="text" name="search" id="mktSearchInput" class="mkt-store-head__search" placeholder="Search crops, vegetables, fruits…" value="<?= vayuma_market_h($search) ?>" autocomplete="off">
          <button type="submit" class="mkt-store-head__go" aria-label="Search"><?= vayuma_svg_glyph('search') ?></button>
          <div class="mkt-suggest" id="mktSuggest" hidden></div>
        </form>
        <a class="mkt-store-head__cart" href="cart.php" aria-label="My cart"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="21" r="1.6"/><circle cx="18" cy="21" r="1.6"/><path d="M2 3h3l2.6 12.4a1.5 1.5 0 0 0 1.5 1.2h8.4a1.5 1.5 0 0 0 1.5-1.2L21 7H6"/></svg><span class="mkt-cart-badge" hidden>0</span></a>
        <a class="mkt-store-head__sell" href="add_produce.php">Sell Produce</a>
      </header>

      <script>
(function () {
  var input = document.getElementById('mktSearchInput');
  var suggest = document.getElementById('mktSuggest');
  if (!input || !suggest) return;
  var timer = null;
  var seq = 0;
  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'})[c];
    });
  }
  function render(categories, products) {
    var parts = [];
    if (categories && categories.length) {
      parts.push('<div class="mkt-suggest__label">Categories</div>');
      categories.forEach(function (c) {
        parts.push('<a class="mkt-suggest__item" href="market_connect.php?category_id=' + (c.id || 0) + '" data-kind="category"><span class="mkt-suggest__kind">Category</span>' + escapeHtml(c.name || '') + '</a>');
      });
    }
    if (products && products.length) {
      parts.push('<div class="mkt-suggest__label">Products</div>');
      products.forEach(function (p) {
        parts.push('<a class="mkt-suggest__item" href="produce_details.php?id=' + (p.id || 0) + '" data-kind="product"><span class="mkt-suggest__kind">Product</span>' + escapeHtml(p.produce_name || '') + '<span style="float:right;font-size:11px;color:var(--va-muted,#5A6B60);">KES ' + Number(p.price_per_unit || 0).toFixed(0) + '</span></a>');
      });
    }
    if (parts.length) {
      suggest.innerHTML = parts.join('');
      suggest.hidden = false;
    } else {
      suggest.hidden = true;
    }
  }
  input.addEventListener('input', function () {
    var q = input.value.trim();
    clearTimeout(timer);
    var mySeq = ++seq;
    if (q === '') { suggest.hidden = true; return; }
    timer = setTimeout(function () {
      if (mySeq !== seq) return;
      fetch('api/market/suggest.php?q=' + encodeURIComponent(q), {credentials: 'same-origin'})
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (mySeq !== seq) return;
          if (!data || !data.ok) { suggest.hidden = true; return; }
          render(data.categories || [], data.products || []);
        })
        .catch(function () { suggest.hidden = true; });
    }, 300);
  });
  document.addEventListener('click', function (e) {
    if (!suggest.contains(e.target) && e.target !== input) suggest.hidden = true;
  });
})();
</script>

      <form method="GET" action="market_connect.php" class="mkt-bar" aria-label="Filter listings">
        <input type="hidden" name="category_id" value="<?= (int)$categoryId > 0 ? (int)$categoryId : '' ?>">
        <div class="mkt-bar__wrap">
          <div class="mkt-bar__selects">
            <select name="location" class="mkt-bar__loc" aria-label="County">
              <option value="">County</option>
              <?php foreach ($mktCounties as $mktCounty): ?>
                <option value="<?= vayuma_market_h($mktCounty) ?>"<?= $location === $mktCounty ? ' selected' : '' ?>><?= vayuma_market_h($mktCounty) ?></option>
              <?php endforeach; ?>
            </select>
            <select name="sort" class="mkt-bar__sort" aria-label="Sort listings">
              <option value="latest" <?= $sort === 'latest' ? 'selected' : '' ?>><?= vayuma_market_h(t('mkt_sort_latest')) ?></option>
              <option value="price_low" <?= $sort === 'price_low' ? 'selected' : '' ?>><?= vayuma_market_h(t('mkt_sort_price_low')) ?></option>
            </select>
          </div>
          <div class="mkt-bar__extras">
            <details class="mkt-more">
              <summary>More filters</summary>
              <div class="mkt-more__panel">
                <?php if ($mktHasAvail): ?>
                  <button type="submit" name="availability" value="ready" class="mkt-chip<?= $availability === 'ready' ? ' is-active' : '' ?>"><?= vayuma_market_h(t('mkt_avail_ready')) ?></button>
                  <button type="submit" name="availability" value="preharvest" class="mkt-chip<?= $availability === 'preharvest' ? ' is-active' : '' ?>"><?= vayuma_market_h(t('mkt_avail_preharvest')) ?></button>
                  <button type="submit" name="availability" value="bulk" class="mkt-chip<?= $availability === 'bulk' ? ' is-active' : '' ?>"><?= vayuma_market_h(t('mkt_avail_bulk')) ?></button>
                <?php endif; ?>
                <input type="number" name="min_price" placeholder="Min price" value="<?= vayuma_market_h($minPrice) ?>" inputmode="numeric">
                <input type="number" name="max_price" placeholder="Max price" value="<?= vayuma_market_h($maxPrice) ?>" inputmode="numeric">
                <button type="submit" class="mkt-chip is-active">Apply</button>
              </div>
            </details>
          </div>
          <div class="mkt-bar__row">
              <button type="submit" name="verified" value="1" class="mkt-chip<?= $verifiedOnly ? ' is-active' : '' ?>"><?= vayuma_svg_glyph('star') ?> Verified sellers</button>
              <span class="mkt-bar__count tnum"><?= number_format($totalListings) ?> listings</span>
              <a class="mkt-chip mkt-chip--clear" href="market_connect.php">Clear filters</a>
          </div>
        </div>
      </form>

      <nav class="mkt-tabs" aria-label="Marketplace sections">
        <a class="mkt-tab<?= $mktView === 'sale' ? ' is-active' : '' ?>" href="market_connect.php"><?= vayuma_svg_glyph('tag') ?> Store</a>
        <a class="mkt-tab<?= $mktView === 'wanted' ? ' is-active' : '' ?>" href="market_connect.php?view=wanted"><?= vayuma_svg_glyph('orders') ?> Buy requests</a>
        <a class="mkt-tab" href="marketplace_orders.php"><?= vayuma_svg_glyph('orders') ?> My orders</a>
      </nav>

      <?php if ($mktView === 'sale'): ?>
      <section class="mkt-promo" aria-label="Direct farm-to-buyer market">
        <div class="mkt-promo__copy">
          <strong>Fresh from Kenyan farms</strong>
          <span>Buy direct from farmers &mdash; fresh produce, fair prices</span>
        </div>
        <a class="mkt-promo__cta" href="add_produce.php">List your produce <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
      </section>

      <nav class="mkt-cats" aria-label="Quick categories">
        <?php foreach ($mktQuickCats as $mktQc): ?>
        <a class="mkt-cat-tile<?= $mktQc['active'] ? ' is-active' : '' ?>" href="<?= vayuma_market_h($mktQc['href']) ?>">
          <span class="mkt-cat-tile__badge" aria-hidden="true">
            <img src="<?= vayuma_market_h($mktQc['img']) ?>" alt="" width="30" height="30" loading="lazy">
          </span>
          <span class="mkt-cat-tile__name"><?= vayuma_market_h($mktQc['label']) ?></span>
        </a>
        <?php endforeach; ?>
      </nav>

      <h2 class="va-section--title">Fresh from farms</h2>
      <?php if ($msFeedRows): ?>
      <div class="mkt-feed" id="mktFeed" data-offset="<?= count($msFeedRows) ?>">
        <?php foreach ($msFeedRows as $msRow): ?>
        <article class="mkt-product-card" id="mkt-product-card-<?= (int)$msRow['id'] ?>">
          <a class="mkt-product-card__link" href="produce_details.php?id=<?= (int)$msRow['id'] ?>">
            <div class="mkt-product-card__media">
              <?php if ((string)($msRow['image'] ?? '') !== ''): ?>
                <img class="mkt-product-card__image" src="<?= vayuma_market_h($msRow['image']) ?>" alt="<?= vayuma_market_h($msRow['produce_name']) ?>" loading="lazy">
              <?php else: ?>
                <span class="mkt-product-card__placeholder" aria-hidden="true"></span>
              <?php endif; ?>
              <?php if ((string)($msRow['location'] ?? '') !== ''): ?>
                <span class="mkt-product-card__county"><?= vayuma_market_h($msRow['location']) ?></span>
              <?php endif; ?>
              <?php if ((string)$msRow['status'] === 'sold'): ?>
                <span class="mkt-soldout">SOLD OUT</span>
              <?php endif; ?>
            </div>
          </a>
          <div class="mkt-product-card__body">
            <div class="mkt-product-card__header">
              <span class="mkt-product-card__verified"><?= ((string)$msRow['farmer_verification'] ?? '') === 'verified' ? 'Verified farmer' : '' ?></span>
              <span class="mkt-product-card__price">KES <?= number_format((float)$msRow['price_per_unit'], 0) ?></span>
            </div>
            <a class="mkt-product-card__title" href="produce_details.php?id=<?= (int)$msRow['id'] ?>"><?= vayuma_market_h($msRow['produce_name']) ?></a>
            <p class="mkt-product-card__unit"><?= vayuma_market_h((string)$msRow['unit']) ?></p>
            <p class="mkt-product-card__meta"><?= vayuma_market_h((string)$msRow['farmer_name']) ?> &middot; <?= (string)$msRow['location'] ?? '' ?></p>
          </div>
          <div class="mkt-product-card__actions">
            <a class="mkt-card-order" href="#request-produce-<?= (int)$msRow['id']">Order / WhatsApp</a>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
      <div id="mktFeedSentinel" aria-hidden="true"></div>
      <button type="button" class="mkt-load-more" id="mktLoadMore" data-busy-label="Loading…"<?= count($msFeedRows) < VAYUMA_MS_PAGE_SIZE ? ' hidden' : '' ?><?= count($msFeedRows) < VAYUMA_MS_PAGE_SIZE ? ' hidden' : '' ?>><?= vayuma_market_h(t('mkt_load_more')) ?></button>
      <?php elseif ($totalListings < 1): ?>
      <div class="va-empty mkt-ready mkt-empty-card">
        <div class="va-empty--title">No listings yet</div>
        <div class="va-empty--desc">No produce is currently available. Be the first to list your farm products.</div>
        <a href="add_produce.php" class="va-btn va-btn--primary va-btn--sm">List your produce</a>
      </div>
      <?php else: ?>
      <p class="mkt-empty-line">No listings match your search.</p>
      <?php endif;
      endif; ?>

      <?php if ($mktView === 'wanted'): ?>
      <section class="va-card va-card--p mkt-wanted" aria-label="Buy requests">
        <h2 class="va-section--title">Buy requests</h2>
        <p class="mkt-wanted__lead">Buyers are looking for produce. Respond to their requests.</p>
        <a class="va-btn va-btn--primary va-btn--sm" href="rfq.php">Post a buy request</a>
        <?php
        $mktRfqRows = [];
        try {
            $mktRfqStmt = $conn->query("SELECT id, buyer_id, produce_type, quantity, unit, county, details, created_at FROM rfq_requests WHERE status = 'open' ORDER BY created_at DESC LIMIT 20");
            if ($mktRfqStmt) { while ($mktRfqRow = $mktRfqStmt->fetch_assoc()) { $mktRfqRows[] = $mktRfqRow; } }
        } catch (Throwable $e) { $mktRfqRows = []; }
        ?>
        <?php if ($mktRfqRows): ?>
        <div class="mkt-wanted__grid">
          <?php foreach ($mktRfqRows as $mktRfqRow): ?>
          <article class="mkt-wanted-card">
            <h3 class="mkt-wanted-card__title"><?= vayuma_market_h((string)$mktRfqRow['produce_type']) ?></h3>
            <p class="mkt-wanted-card__qty tnum"><?= vayuma_market_h((string)$mktRfqRow['quantity']) ?> <?= vayuma_market_h((string)$mktRfqRow['unit']) ?></p>
            <p class="mkt-wanted-card__loc"><?= vayuma_svg_glyph('target') ?> <?= vayuma_market_h((string)$mktRfqRow['county']) ?></p>
            <div class="mkt-card__actions">
              <a class="va-btn va-btn--outline va-btn--sm" href="rfq.php">Respond</a>
            </div>
          </article>
          <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="va-empty mkt-ready">
          <div class="va-empty--title">No buy requests</div>
          <div class="va-empty--desc">No buyers are currently looking for produce.</div>
          <a href="market_connect.php" class="va-btn va-btn--outline va-btn--sm">Browse store</a>
        </div>
        <?php endif; ?>
      </section>
      <?php endif; ?>

    </div>
  </div>
</main>
<script src="assets/js/store-cart.js?v=3" defer></script>
<script src="assets/js/market-store.js?v=2" defer></script>
<script src="assets/js/market-orders.js?v=3" defer></script>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>