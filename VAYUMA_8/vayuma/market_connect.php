<?php
/**
 * VAYUMA — Market Connect (clean design).
 * Produce marketplace with search, category filters, and genuine listings.
 */
session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/svg_glyphs.php';
require_once __DIR__ . '/includes/language.php';
$simpleShellOnly = true;
$showSidebarMenu = isset($_SESSION['user_id']) && ($_SESSION['logged_in'] ?? false) === true;
$dashboardShell = $showSidebarMenu;
$showNav = false;
// 2026-12-13 UI audit (user order): the store keeps ONE compact sticky
// header — the global top bar and the workspace back pill are hidden here.
$hideDashboardTopbar = true;
$hideWorkspaceBack = true;
require_once __DIR__ . '/includes/ui_simple.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/config/db.php';
// 2026-12-13 (user: Market page "did not finish loading" — wrong rendering):
// self-heal the schema from the repo migrations before any market query, and
// never let a half-built database take the page down (the fatal guard card is
// NOT a loading error — it is this page dying mid-render).
// Schema is provisioned once via Admin → Database Setup, not per-request.
require_once __DIR__ . '/lib/setup_databases.php';

function vayuma_market_h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** Storefront money format: KES only, tabular, no forced decimals. */
function vayuma_market_kes($value): string {
    $f = (float)$value;
    return 'KES ' . number_format($f, $f === floor($f) ? 0 : 2);
}

$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$currentRole = strtolower(trim($_SESSION['role'] ?? ''));
$currentUserRole = $currentRole;
$orderError = (string)($_SESSION['order_error'] ?? '');
unset($_SESSION['order_error']);

/* Command-deck deep link: dashboard crop tile "Sell" pre-fills the create form. */
if (($_GET['action'] ?? '') === 'create') {
    $mktSellCrop = trim((string)($_GET['crop'] ?? ''));
    $mktSellQ = ['prefill' => '1'];
    if ($mktSellCrop !== '') $mktSellQ['crop'] = $mktSellCrop;
    header('Location: add_produce.php?' . http_build_query($mktSellQ));
    exit;
}

/* In-app buyer quote flow: Request Quote -> Accept / Counter / Decline /
   Withdraw. Strictly in-app: no SMS, no external payment redirects. */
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
/* Availability column (2026_12_listing_availability.sql): the filter and
   pill only exist once the migration has run — never a dead control. */
$mktHasAvail = false;
try {
    $availRes = $conn->query("SHOW COLUMNS FROM produce_listings LIKE 'availability'");
    if ($availRes) { $mktHasAvail = $availRes->num_rows > 0; $availRes->close(); }
} catch (Throwable $e) { $mktHasAvail = false; }
$mktHasCategories = false;
$mktHasCategoryId = false;
$mktHasProfiles = false;
$mktHasProfileVerification = false;
try {
    $categoryTableRes = $conn->query("SHOW TABLES LIKE 'produce_categories'");
    if ($categoryTableRes) { $mktHasCategories = $categoryTableRes->num_rows > 0; $categoryTableRes->close(); }
    if ($mktHasCategories) {
        $categoryColumnRes = $conn->query("SHOW COLUMNS FROM produce_listings LIKE 'category_id'");
        if ($categoryColumnRes) { $mktHasCategoryId = $categoryColumnRes->num_rows > 0; $categoryColumnRes->close(); }
    }
    $profileTableRes = $conn->query("SHOW TABLES LIKE 'stakeholder_profiles'");
    $mktHasProfiles = $profileTableRes && $profileTableRes->num_rows > 0;
    if ($profileTableRes) $profileTableRes->close();
    if ($mktHasProfiles) {
        $profileColumnRes = $conn->query("SHOW COLUMNS FROM stakeholder_profiles LIKE 'verification_status'");
        $mktHasProfileVerification = $profileColumnRes && $profileColumnRes->num_rows > 0;
        if ($profileColumnRes) $profileColumnRes->close();
    }
} catch (Throwable $e) {
    $mktHasCategories = false;
    $mktHasCategoryId = false;
    $mktHasProfileVerification = false;
}
// Category filters are an optional migration. Ignore stale category URLs if
// the deployed database has not applied it yet, so the rest of the market loads.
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
    // pl.*-only subquery so the COUNT query (which has no join) stays correct.
    $sql .= " AND pl.farmer_id IN (SELECT user_id FROM stakeholder_profiles WHERE verification_status = 'verified')";
}
$sql .= " ORDER BY " . $sortSql;

/* Step 5C: real pagination — a COUNT for the true total, then one page of rows
   from the database. Filters never load the whole marketplace into memory. */
$totalListings = 0; $totalCategories = 0; $result = null;
try {
$whereStart = strpos($sql, "WHERE pl.status = 'available'");
$whereEnd = strpos($sql, " ORDER BY");
// The filters only reference pl.* columns, so the count needs no join.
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

$catSql = "SELECT COUNT(DISTINCT category) AS total_categories FROM produce_listings WHERE status = 'available'";
$catResult = $conn->query($catSql);
$totalCategories = 0;
if ($catResult) {
    $row = $catResult->fetch_assoc();
    $totalCategories = (int)($row['total_categories'] ?? 0);
}
} catch (Throwable $mktListError) {
    // Honest degraded state — the page still renders; listings show an empty
    // state instead of a fatal-error card.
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
<link rel="stylesheet" href="assets/css/storefront.css?v=20261219-p4">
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
      // Store feed data: compact product rows + the category catalog (all
      // agricultural practices) with per-category listing counts.
      $msFeedRows = [];
      while ($result && ($msRow = $result->fetch_assoc())) {
          $msFeedRows[] = $msRow;
      }
      $msCats = vayuma_ms_fetch_categories($conn);
      // 2026-12-13 Kilimall redesign (user order): the 26-tile grid is gone —
      // one 4-col x 2-row icon grid of exactly 8 quick categories, no counters.
      // 2026-12-13 UI audit: every tile gets a real icon on one uniform
      // #13221C squircle — no colored frames, no letter squares (user order).
      $marketCatMap = [];
      $mktCatCounts = [];
      foreach ($msCats as $msCat) {
          $marketCatMap[(int)$msCat['id']] = ['name' => (string)$msCat['name'], 'color_hex' => (string)$msCat['color_hex']];
          $mktCatCounts[(int)$msCat['id']] = (int)$msCat['listing_count'];
      }
      // 2026-12-15 user: zero text truncation in the tiles — the DISPLAY name
      // is short while 'label' stays the matching/search token.
      $mktQuickDefs = [
          ['label' => 'Cereals', 'name' => t('mkt_cat_cereals'), 'match' => ['cereals', 'maize', 'grain'], 'img' => 'assets/images/agro/crop-maize.webp', 'tint' => '#13221C'],
          ['label' => 'Vegetables', 'name' => t('mkt_cat_veggies'), 'match' => ['vegetable', 'sukuma'], 'img' => 'assets/images/agro/crop-kale.webp', 'tint' => '#13221C'],
          ['label' => 'Fruits', 'name' => t('mkt_cat_fruits'), 'match' => ['fruit'], 'img' => 'assets/images/agro/crop-banana.webp', 'tint' => '#13221C'],
          ['label' => 'Dairy', 'name' => t('mkt_cat_dairy'), 'match' => ['dairy', 'egg', 'poultry'], 'img' => 'assets/images/agro/icon-dairy.png', 'tint' => '#13221C'],
          ['label' => 'Livestock', 'name' => t('mkt_cat_animals'), 'match' => ['livestock', 'animal'], 'img' => 'assets/images/agro/icon-livestock.png', 'tint' => '#13221C'],
          ['label' => 'Seeds', 'name' => t('mkt_cat_seeds'), 'match' => ['seed'], 'img' => 'assets/images/agro/crop-beans.webp', 'tint' => '#13221C'],
          ['label' => 'Fertilizer', 'name' => t('mkt_cat_inputs'), 'match' => ['fertiliz', 'farm input', 'soil', 'compost'], 'img' => 'assets/images/agro/icon-fertilizer.png', 'tint' => '#13221C'],
          ['label' => 'All Items', 'name' => t('mkt_cat_all'), 'match' => [], 'img' => 'assets/images/agro/icon-allitems.png', 'tint' => '#13221C'],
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
      <!-- 2026-12-13 Kilimall-style sticky search header (user-ordered redesign) -->
      <header class="mkt-store-head">
        <button type="button" class="mkt-store-head__back" id="mktStoreBack" aria-label="Back"><?= vayuma_svg_glyph('arrow-left') ?></button>
        <form method="GET" action="market_connect.php" class="mkt-store-head__form" aria-label="Search produce">
          <input type="hidden" name="category_id" value="<?= (int)$categoryId > 0 ? (int)$categoryId : '' ?>">
          <input type="text" name="search" id="mktSearchInput" class="mkt-store-head__search" placeholder="<?= vayuma_market_h(t('mkt_search_crops')) ?>" value="<?= vayuma_market_h($search) ?>" autocomplete="off">
          <button type="submit" class="mkt-store-head__go" aria-label="Search"><?= vayuma_svg_glyph('search') ?></button>
          <div class="mkt-suggest" id="mktSuggest" hidden></div>
        </form>
        <a class="mkt-store-head__cart" href="cart.php" aria-label="My cart"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="21" r="1.6"/><circle cx="18" cy="21" r="1.6"/><path d="M2 3h3l2.6 12.4a1.5 1.5 0 0 0 1.5 1.2h8.4a1.5 1.5 0 0 0 1.5-1.2L21 7H6"/></svg><span class="mkt-cart-badge" hidden>0</span></a>
      </header>

      <!-- 2026-12-26: smart search suggestions — debounced fetch to
           api/market/suggest.php, categories first then products. -->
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
        <a class="mkt-store-head__sell" href="add_produce.php"><?= vayuma_market_h(t('mkt_sell')) ?></a>
        <div class="mkt-store-head__lang"><?php vayuma_language_selector(true); ?></div>
      </header>

      <!-- 2026-12-13: slim sticky filter strip (was the bulky mkt-bar row) -->
      <form method="GET" action="market_connect.php" class="mkt-bar" aria-label="Filter listings">
        <input type="hidden" name="category_id" value="<?= (int)$categoryId > 0 ? (int)$categoryId : '' ?>">
        <div class="mkt-bar__wrap">
          <!-- 2026-12-15 user polish: the two dropdowns sit in a fixed
               2-col grid so "Mpya kwanza" never clips at the right edge; the
               chips ride their own scrollable rail below. -->
          <div class="mkt-bar__selects">
            <select name="location" class="mkt-bar__loc" aria-label="County">
              <option value=""><?= vayuma_market_h(t('mkt_filter_counties')) ?></option>
              <?php foreach ($mktCounties as $mktCounty): ?>
                <option value="<?= vayuma_market_h($mktCounty) ?>"<?= $location === $mktCounty ? ' selected' : '' ?>><?= vayuma_market_h($mktCounty) ?></option>
              <?php endforeach; ?>
            </select>
            <select name="sort" class="mkt-bar__sort" aria-label="Sort listings">
              <option value="price_low" <?= $sort === 'price_low' ? 'selected' : '' ?>><?= vayuma_market_h(t('mkt_sort_price_low')) ?></option>
              <option value="latest" <?= $sort === 'latest' ? 'selected' : '' ?>><?= vayuma_market_h(t('mkt_sort_latest')) ?></option>
            </select>
          </div>
          <!-- 2026-12-19 Phase 4: the More-filters dropdown lives OUTSIDE
               the scrollable chip rail — an overflow-x rail clips absolutely
               positioned panels, so the price/availability popover was cut
               off at every width. The rail keeps only inline chips. -->
          <div class="mkt-bar__extras">
            <details class="mkt-more">
              <summary><?= vayuma_market_h(t('mkt_filter_more')) ?></summary>
              <div class="mkt-more__panel">
                <?php if ($mktHasAvail): ?>
                  <button type="submit" name="availability" value="ready" class="mkt-chip<?= $availability === 'ready' ? ' is-active' : '' ?>"><?= vayuma_market_h(t('mkt_avail_ready')) ?></button>
                  <button type="submit" name="availability" value="preharvest" class="mkt-chip<?= $availability === 'preharvest' ? ' is-active' : '' ?>"><?= vayuma_market_h(t('mkt_avail_preharvest')) ?></button>
                  <button type="submit" name="availability" value="bulk" class="mkt-chip<?= $availability === 'bulk' ? ' is-active' : '' ?>"><?= vayuma_market_h(t('mkt_avail_bulk')) ?></button>
                <?php endif; ?>
                <input type="number" name="min_price" placeholder="<?= vayuma_market_h(t('mkt_min_price')) ?>" value="<?= vayuma_market_h($minPrice) ?>" inputmode="numeric" aria-label="<?= vayuma_market_h(t('mkt_min_price')) ?>">
                <input type="number" name="max_price" placeholder="<?= vayuma_market_h(t('mkt_max_price')) ?>" value="<?= vayuma_market_h($maxPrice) ?>" inputmode="numeric" aria-label="<?= vayuma_market_h(t('mkt_max_price')) ?>">
                <button type="submit" class="mkt-chip is-active"><?= vayuma_market_h(t('mkt_filter_apply')) ?></button>
              </div>
            </details>
          </div>
          <div class="mkt-bar__row">
              <button type="submit" name="verified" value="1" class="mkt-chip<?= $verifiedOnly ? ' is-active' : '' ?>"><?= vayuma_svg_glyph('star') ?> <?= vayuma_market_h(t('mkt_filter_verified')) ?></button>
              <span class="mkt-bar__count tnum"><?= number_format($totalListings) ?> <?= vayuma_market_h(t('mkt_listings')) ?></span>
              <a class="mkt-chip mkt-chip--clear" href="market_connect.php"><?= vayuma_market_h(t('mkt_filter_clear')) ?></a>
          </div>
        </div>
      </form>

      <!-- compact tabs: store feed / buy requests -->
      <nav class="mkt-tabs" aria-label="Marketplace sections">
        <a class="mkt-tab<?= $mktView === 'sale' ? ' is-active' : '' ?>" href="market_connect.php"><?= vayuma_svg_glyph('tag') ?> <?= vayuma_market_h(t('mkt_tab_store')) ?></a>
        <a class="mkt-tab<?= $mktView === 'wanted' ? ' is-active' : '' ?>" href="market_connect.php?view=wanted"><?= vayuma_svg_glyph('orders') ?> <?= vayuma_market_h(t('mkt_tab_wanted')) ?></a>
        <a class="mkt-tab" href="marketplace_orders.php"><?= vayuma_svg_glyph('orders') ?> <?= vayuma_market_h(t('mkt_tab_orders')) ?></a>
      </nav>

      <!-- 2026-12-13: 96px emerald promo banner (was 26-tile category grid) -->
      <?php if ($mktView === 'sale'): ?>
      <section class="mkt-promo" aria-label="Direct farm-to-buyer market">
        <div class="mkt-promo__copy">
          <strong><?= vayuma_market_h(t('mkt_promo_title')) ?></strong>
          <span><?= vayuma_market_h(t('mkt_promo_sub')) ?></span>
        </div>
        <a class="mkt-promo__cta" href="add_produce.php"><?= vayuma_market_h(t('mkt_list_produce')) ?> <?= vayuma_svg_glyph('arrow-right') ?></a>
      </section>

      <!-- exactly 8 quick categories: 4 cols x 2 rows (no 0 counters — user order) -->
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

      <!-- 2026-12-14: curated field guides (real photos, credited sources)
           integrated into the marketplace — tap opens the community circle. -->
      <nav class="mkt-guides" aria-label="<?= vayuma_market_h(t('mkt_field_guides')) ?>">
        <h2 class="mkt-guides__title"><?= vayuma_market_h(t('mkt_field_guides')) ?></h2>
        <div class="mkt-guides__row">
          <?php
          $mktGuides = [
              ['maize', 'Maize harvest', 'assets/images/field/field-03-maize-harvest.jpg'],
              ['vegetables', 'Vegetables', 'assets/images/field/field-02-weeding-greens.jpg'],
              ['dairy', 'Dairy fodder', 'assets/images/field/field-06-napier-fodder.jpg'],
              ['poultry', 'Poultry', 'assets/images/field/field-04-village-poultry.jpg'],
              ['fruits', 'Avocado & fruit', 'assets/images/field/field-07-avocado-harvest.jpg'],
          ];
          foreach ($mktGuides as [$mktGSlug, $mktGLabel, $mktGImg]): ?>
            <a class="mkt-guide" href="community.php?circle=<?= rawurlencode($mktGSlug) ?>">
              <img src="<?= vayuma_market_h($mktGImg) ?>" alt="" width="132" height="88" loading="lazy">
              <span><?= vayuma_market_h($mktGLabel) ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      </nav>
      <?php endif; ?>

      <!-- feed-first product grid -->
      <?php if ($mktView === 'sale'): ?>
        <h2 class="va-section--title"><?= vayuma_market_h(t('mkt_fresh_title')) ?></h2>
        <?php if ($msFeedRows): ?>
        <div class="mkt-feed" id="mktFeed" data-offset="<?= count($msFeedRows) ?>">
          <?= vayuma_ms_render_grid($msFeedRows, (($current_language ?? 'en') === 'sw' ? 'sw' : 'en'), $currentUserId, $mktQuotesReady && $currentUserId > 0) ?>
        </div>
        <div id="mktFeedSentinel" aria-hidden="true"></div>
        <button type="button" class="mkt-load-more" id="mktLoadMore" data-busy-label="Loading..."<?= count($msFeedRows) < VAYUMA_MS_PAGE_SIZE ? ' hidden' : '' ?>><?= vayuma_market_h(t('mkt_load_more')) ?></button>
        <?php elseif ($totalListings < 1): ?>
        <!-- 2026-12-15 user: ONE unified empty state, one List Produce CTA -->
        <div class="va-empty mkt-ready mkt-empty-card">
          <div class="va-empty--title"><?= vayuma_market_h(t('mkt_empty_title')) ?></div>
          <div class="va-empty--desc"><?= vayuma_market_h(t('mkt_empty_desc')) ?></div>
          <a href="add_produce.php" class="va-btn va-btn--primary va-btn--sm"><?= vayuma_market_h(t('mkt_list_produce')) ?></a>
        </div>
        <?php else: ?>
        <p class="mkt-empty-line"><?= vayuma_market_h(t('mkt_empty_search')) ?></p>
        <?php endif; ?>
      <?php endif; ?>

      <?php if ($mktView === 'wanted'): ?>
      <section class="va-card va-card--p mkt-wanted" aria-label="Buy requests">
        <h2 class="va-section--title"><?= vayuma_market_h(t('mkt_wanted_title')) ?></h2>
        <p class="mkt-wanted__lead"><?= vayuma_market_h(t('mkt_wanted_lead')) ?></p>
        <a class="va-btn va-btn--primary va-btn--sm" href="rfq.php"><?= vayuma_market_h(t('mkt_wanted_cta')) ?></a>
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
            <p class="mkt-wanted-card__qty tnum"><?= vayuma_market_h((string)$mktRfqRow['quantity']) ?> <?= vayuma_market_h((string)($mktRfqRow['unit'] ?? '')) ?></p>
            <p class="mkt-wanted-card__loc"><?= vayuma_svg_glyph('target') ?> <?= vayuma_market_h((string)$mktRfqRow['county']) ?></p>
            <div class="mkt-card__actions">
              <a class="va-btn va-btn--outline va-btn--sm" href="rfq.php"><?= vayuma_market_h(t('mkt_quote_respond')) ?></a>
            </div>
          </article>
          <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="va-empty mkt-ready">
          <div class="va-empty--title"><?= vayuma_market_h(t('mkt_wanted_empty_title')) ?></div>
          <div class="va-empty--desc"><?= vayuma_market_h(t('mkt_wanted_empty_desc')) ?></div>
          <a href="market_connect.php" class="va-btn va-btn--outline va-btn--sm"><?= vayuma_market_h(t('mkt_wanted_browse')) ?></a>
        </div>
        <?php endif; ?>
      </section>
      <?php endif; ?>

      <!-- my quotes: request/accept/counter/decline/withdraw -->
      <?php if ($mktQuotesReady && $currentUserId > 0):
    $mktMyQuotes = [];
    try {
        $mktQQ = $conn->prepare("SELECT mq.*, pl.produce_name, pl.unit AS listing_unit, bu.full_name AS buyer_name, su.full_name AS seller_name FROM market_quotes mq LEFT JOIN produce_listings pl ON pl.id = mq.listing_id LEFT JOIN users bu ON bu.id = mq.buyer_user_id LEFT JOIN users su ON su.id = mq.seller_user_id WHERE mq.buyer_user_id = ? OR mq.seller_user_id = ? ORDER BY mq.created_at DESC LIMIT 20");
        if ($mktQQ) {
            $mktQQ->bind_param('ii', $currentUserId, $currentUserId);
            $mktQQ->execute();
            $mktQRes = $mktQQ->get_result();
            while ($mktQR2 = $mktQRes->fetch_assoc()) $mktMyQuotes[] = $mktQR2;
            $mktQQ->close();
        }
    } catch (Throwable $e) { $mktMyQuotes = []; }
    if ($mktMyQuotes): ?>
      <div class="va-card va-card--p va-mb-6" id="my-quotes">
        <h2 class="va-section--title"><?= vayuma_market_h(t('mkt_my_quotes')) ?></h2>
        <p class="va-text-sm va-text-muted" style="margin:0 0 12px;"><?= vayuma_market_h(t('mkt_my_quotes_lead')) ?></p>
        <?php foreach ($mktMyQuotes as $mktQRow): $mktIsSeller = (int)$mktQRow['seller_user_id'] === $currentUserId; ?>
          <div class="va-bulletin" style="margin-bottom:10px;">
            <strong><?= vayuma_market_h((string)($mktQRow['produce_name'] ?? t('mkt_quote_listing'))) ?></strong>
            · <span class="tnum"><?= vayuma_market_h(vayuma_market_kes($mktQRow['quote_price'])) ?></span>
            · <span class="mkt-pill"><?= vayuma_market_h(ucfirst((string)$mktQRow['status'])) ?></span>
            <p class="va-text-sm" style="margin:4px 0 0;"><?= $mktIsSeller ? vayuma_market_h(t('mkt_quote_from')) . vayuma_market_h((string)($mktQRow['buyer_name'] ?? t('mkt_quote_buyer'))) : vayuma_market_h(t('mkt_quote_to')) . vayuma_market_h((string)($mktQRow['seller_name'] ?? t('mkt_quote_seller'))) ?></p>
            <?php if ($mktIsSeller && in_array((string)$mktQRow['status'], ['pending', 'countered'], true)): ?>
              <form method="post" action="market_connect.php" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-top:8px;">
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="quote_id" value="<?= (int)$mktQRow['id'] ?>">
                <button type="submit" name="mkt_quote" value="accept" data-busy-label="<?= vayuma_market_h(t('mkt_quote_saving')) ?>" class="va-btn va-btn--primary va-btn--sm"><?= vayuma_market_h(t('mkt_quote_accept')) ?></button>
                <input type="number" name="counter_price" step="0.01" min="1" placeholder="<?= vayuma_market_h(t('mkt_quote_counter_ph')) ?>" class="va-input va-text-sm" style="width:130px;">
                <button type="submit" name="mkt_quote" value="counter" data-busy-label="<?= vayuma_market_h(t('mkt_quote_saving')) ?>" class="va-btn va-btn--outline va-btn--sm"><?= vayuma_market_h(t('mkt_quote_counter')) ?></button>
                <button type="submit" name="mkt_quote" value="decline" data-busy-label="<?= vayuma_market_h(t('mkt_quote_saving')) ?>" class="va-btn va-btn--outline va-btn--sm"><?= vayuma_market_h(t('mkt_quote_decline')) ?></button>
              </form>
            <?php elseif (!$mktIsSeller && (string)$mktQRow['status'] === 'pending'): ?>
              <form method="post" action="market_connect.php" style="margin-top:8px;">
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="quote_id" value="<?= (int)$mktQRow['id'] ?>">
                <button type="submit" name="mkt_quote" value="withdraw" data-busy-label="<?= vayuma_market_h(t('mkt_quote_saving')) ?>" class="va-btn va-btn--outline va-btn--sm"><?= vayuma_market_h(t('mkt_quote_withdraw')) ?></button>
              </form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; endif; ?>

    </div>
  </div>
</main>
<script src="assets/js/store-cart.js?v=3" defer></script>
<script src="assets/js/market-store.js?v=2" defer></script>
<script src="assets/js/market-orders.js?v=3" defer></script>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
