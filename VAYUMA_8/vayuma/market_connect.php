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
require_once __DIR__ . '/lib/setup_databases.php';
try { vayuma_setup_autoload($conn, 300); } catch (Throwable $mktBootError) { error_log('VAYUMA market autoload unavailable.'); }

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
        " . ($mktHasCategoryId ? 'pc.name AS category_name,' : 'NULL AS category_name,') . "
        " . ($mktHasAvail ? 'pl.availability AS availability,' : 'NULL AS availability,') . "
        u.full_name AS farmer_name, u.role AS farmer_role,
        " . ($mktHasProfileVerification ? 'sp.verification_status AS farmer_verification' : "'unverified' AS farmer_verification") . "
    FROM produce_listings pl
    " . ($mktHasCategoryId ? 'LEFT JOIN produce_categories pc ON pc.id = pl.category_id' : '') . "
    LEFT JOIN users u ON pl.farmer_id = u.id
    " . ($mktHasProfileVerification ? 'LEFT JOIN stakeholder_profiles sp ON sp.user_id = pl.farmer_id' : '') . "
    WHERE pl.status = 'available'
";
$params = [];
$types = '';

if ($search !== '') {
    $sql .= " AND (pl.produce_name LIKE ? OR pl.category LIKE ? OR pl.location LIKE ? OR pl.description LIKE ?" . ($mktHasCategoryId ? " OR pc.name LIKE ?" : '') . ")";
    $st = "%" . $search . "%";
    $params[] = $st; $params[] = $st; $params[] = $st; $params[] = $st;
    $types .= 'ssss';
    if ($mktHasCategoryId) { $params[] = $st; $types .= 's'; }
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
// Mirror the optional category join so category-name searches count correctly.
$countSql = "SELECT COUNT(*) AS n FROM produce_listings pl " . ($mktHasCategoryId ? 'LEFT JOIN produce_categories pc ON pc.id = pl.category_id ' : '') . substr($sql, $whereStart, $whereEnd - $whereStart);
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
<link rel="stylesheet" href="assets/css/storefront.css?v=20261228-market-premium-2">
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
      // Premium UX (2026-12-26): pre-light the favourite hearts the viewer
      // already saved. The saved_items table is feature-detected so the store
      // still renders while migrations are pending.
      $msSavedIds = [];
      if ($currentUserId > 0) {
          try {
              $msSavedStmt = $conn->prepare('SELECT produce_listing_id FROM saved_items WHERE user_id = ?');
              if ($msSavedStmt) {
                  $msSavedStmt->bind_param('i', $currentUserId);
                  $msSavedStmt->execute();
                  $msSavedRes = $msSavedStmt->get_result();
                  while ($msSavedRes && ($msSavedRow = $msSavedRes->fetch_row())) {
                      $msSavedIds[(int)$msSavedRow[0]] = true;
                  }
                  $msSavedStmt->close();
              }
          } catch (Throwable $e) { /* saved_items optional until setup runs */ }
      }
      foreach ($msFeedRows as $msIndex => $msRow) {
          $msFeedRows[$msIndex]['viewer_fav'] = isset($msSavedIds[(int)($msRow['id'] ?? 0)]);
      }
      $msCats = vayuma_ms_fetch_categories($conn);
      // Compact, predictable category navigation: icons use the same visual
      // language and each tile targets a catalog category when it exists.
      $marketCatMap = [];
      $mktCatCounts = [];
      foreach ($msCats as $msCat) {
          $marketCatMap[(int)$msCat['id']] = ['name' => (string)$msCat['name'], 'color_hex' => (string)$msCat['color_hex']];
          $mktCatCounts[(int)$msCat['id']] = (int)$msCat['listing_count'];
      }
      $mktQuickDefs = [
          ['label' => 'Cereals', 'name' => t('mkt_cat_cereals'), 'match' => ['cereal', 'grain', 'maize'], 'icon' => 'grain'],
          ['label' => 'Vegetables', 'name' => t('mkt_cat_veggies'), 'match' => ['vegetable'], 'icon' => 'leaf'],
          ['label' => 'Fruits', 'name' => t('mkt_cat_fruits'), 'match' => ['fruit'], 'icon' => 'fruit'],
          ['label' => 'Dairy', 'name' => t('mkt_cat_dairy'), 'match' => ['dairy'], 'icon' => 'dairy'],
          ['label' => 'Livestock', 'name' => t('mkt_cat_animals'), 'match' => ['livestock'], 'icon' => 'livestock'],
          ['label' => 'Seeds', 'name' => t('mkt_cat_seeds'), 'match' => ['seed'], 'icon' => 'seed'],
          ['label' => 'Farm inputs', 'name' => t('mkt_cat_inputs'), 'match' => ['fertiliz', 'input', 'soil', 'compost'], 'icon' => 'inputs'],
          ['label' => 'All items', 'name' => t('mkt_cat_all'), 'match' => [], 'icon' => 'all'],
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
          if ($mktQd['icon'] === 'all') {
              $mktQHref = 'market_connect.php';
          } elseif ($mktQId > 0) {
              $mktQHref = 'market_connect.php?category_id=' . $mktQId;
          }
          $mktQuickCats[] = ['label' => ($mktQd['name'] ?? $mktQd['label']), 'icon' => $mktQd['icon'],
              'href' => $mktQHref, 'active' => ($mktQId > 0 && $categoryId === $mktQId) || ($mktQd['icon'] === 'all' && $categoryId === 0)];
      }
      ?>
      <!-- 2026-12-13 Kilimall-style sticky search header (user-ordered redesign) -->
      <header class="mkt-store-head">
        <a class="mkt-store-head__brand" href="market_connect.php" aria-label="<?= vayuma_market_h($current_language === 'sw' ? 'Soko' : 'Marketplace') ?>"><span class="mkt-store-head__brand-mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10h16l-1.2 10H5.2L4 10Z"/><path d="M3 10 5 4h14l2 6M8 10V7m4 3V7m4 3V7M12 4c0-1.3.8-2.2 2.2-2.7"/></svg></span><span><?= vayuma_market_h($current_language === 'sw' ? 'Soko' : 'Marketplace') ?></span></a>
        <form method="GET" action="market_connect.php" class="mkt-store-head__form" aria-label="<?= vayuma_market_h(($current_language ?? 'en') === 'sw' ? 'Tafuta mazao' : 'Search produce') ?>">
          <input type="hidden" name="category_id" value="<?= (int)$categoryId > 0 ? (int)$categoryId : '' ?>">
          <input type="text" name="search" id="mktSearchInput" class="mkt-store-head__search" placeholder="<?= vayuma_market_h(t('mkt_search_crops')) ?>" value="<?= vayuma_market_h($search) ?>" autocomplete="off">
          <button type="submit" class="mkt-store-head__go" aria-label="<?= vayuma_market_h(($current_language ?? 'en') === 'sw' ? 'Tafuta' : 'Search') ?>"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg></button>
          <div class="mkt-suggest" id="mktSuggest" hidden></div>
        </form>
        <a class="mkt-store-head__cart" href="cart.php" data-market-cart-drawer aria-label="My cart"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="21" r="1.6"/><circle cx="18" cy="21" r="1.6"/><path d="M2 3h3l2.6 12.4a1.5 1.5 0 0 0 1.5 1.2h8.4a1.5 1.5 0 0 0 1.5-1.2L21 7H6"/></svg><span class="mkt-cart-badge" hidden>0</span></a>
        <?php if ($currentUserId > 0): ?>
        <a class="mkt-store-head__notify" href="notifications.php" aria-label="Notifications">
          <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg>
          <span class="mkt-notify-badge" data-market-notify-badge hidden></span>
        </a>
        <?php endif; ?>
        <a class="mkt-store-head__sell" href="add_produce.php"><?= vayuma_market_h(t('mkt_sell')) ?></a>
        <div class="mkt-store-head__lang"><?php vayuma_language_selector(true); ?></div>
      </header>

      <section class="mkt-cart-drawer" id="mktCartDrawer" hidden aria-hidden="true">
        <button class="mkt-cart-drawer__backdrop" type="button" data-market-drawer-close aria-label="Close cart"></button>
        <div class="mkt-cart-drawer__panel" role="dialog" aria-modal="true" aria-labelledby="mktCartDrawerTitle" tabindex="-1">
          <header class="mkt-cart-drawer__head">
            <h2 id="mktCartDrawerTitle"><?= vayuma_market_h($current_language === 'sw' ? 'Kapu lako' : 'Your cart') ?></h2>
            <button type="button" class="mkt-cart-drawer__close" data-market-drawer-close aria-label="Close cart">×</button>
          </header>
          <div class="mkt-cart-drawer__items" id="mktCartDrawerItems" aria-live="polite"></div>
          <div class="mkt-cart-drawer__empty" id="mktCartDrawerEmpty" hidden>
            <span class="mkt-cart-drawer__empty-icon" aria-hidden="true">＋</span>
            <strong><?= vayuma_market_h($current_language === 'sw' ? 'Kapu lako ni tupu' : 'Your cart is empty') ?></strong>
            <a href="market_connect.php"><?= vayuma_market_h($current_language === 'sw' ? 'Vinjari sokoni' : 'Browse marketplace') ?></a>
          </div>
          <footer class="mkt-cart-drawer__foot" id="mktCartDrawerFoot">
            <div class="mkt-cart-drawer__subtotal"><span><?= vayuma_market_h($current_language === 'sw' ? 'Makadirio ya bidhaa' : 'Estimated subtotal') ?></span><strong id="mktCartDrawerSubtotal">KES 0</strong></div>
            <p><?= vayuma_market_h($current_language === 'sw' ? 'Bei na upatikanaji huthibitishwa tena kabla ya malipo.' : 'Prices and stock are checked again before payment.') ?></p>
            <a class="mkt-cart-drawer__checkout" href="cart.php"><?= vayuma_market_h($current_language === 'sw' ? 'Endelea kwenye malipo' : 'Continue to checkout') ?></a>
          </footer>
        </div>
      </section>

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
      <section class="mkt-promo mkt-shop-hero" aria-label="<?= vayuma_market_h(($current_language ?? 'en') === 'sw' ? 'Soko la mazao' : 'VAYUMA produce marketplace') ?>">
        <div class="mkt-shop-hero__eyebrow"><?= vayuma_market_h(($current_language ?? 'en') === 'sw' ? 'SOKO LA VAYUMA' : 'VAYUMA FARM MARKET') ?></div>
        <div class="mkt-promo__copy">
          <strong><?= vayuma_market_h(($current_language ?? 'en') === 'sw' ? 'Mazao mazuri kutoka mashambani, karibu nawe.' : 'Good produce, straight from farms near you.') ?></strong>
          <span><?= vayuma_market_h(($current_language ?? 'en') === 'sw' ? 'Angalia stoki na bei kwa uwazi. Weka unachohitaji kwenye kapu.' : 'See real stock and clear prices. Add what you need to your cart.') ?></span>
        </div>
        <div class="mkt-shop-hero__trust" aria-label="Shopping benefits">
          <span><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m10 2 6 2v5c0 4-2.5 7-6 9-3.5-2-6-5-6-9V4l6-2Zm-3 7 2 2 4-4"/></svg><?= vayuma_market_h(($current_language ?? 'en') === 'sw' ? 'Wakulima halisi' : 'Real farmers') ?></span>
          <span><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 5h14M3 10h10M3 15h7"/><circle cx="15" cy="14" r="3"/><path d="M15 12v2l1.5 1"/></svg><?= vayuma_market_h(($current_language ?? 'en') === 'sw' ? 'Stoki ya sasa' : 'Current stock') ?></span>
          <span><svg viewBox="0 0 20 20" aria-hidden="true"><rect x="2" y="4" width="16" height="12" rx="2"/><path d="M2 8h16m-12 4h3"/></svg><?= vayuma_market_h(($current_language ?? 'en') === 'sw' ? 'Malipo ya Paystack' : 'Paystack checkout') ?></span>
        </div>
        <a class="mkt-promo__cta" href="#market-results"><?= vayuma_market_h(($current_language ?? 'en') === 'sw' ? 'Angalia mazao' : 'Shop fresh produce') ?> <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
      </section>

      <!-- exactly 8 quick categories: 4 cols x 2 rows (no 0 counters — user order) -->
      <nav class="mkt-cats" aria-label="Quick categories">
        <?php foreach ($mktQuickCats as $mktQc): ?>
        <a class="mkt-cat-tile<?= $mktQc['active'] ? ' is-active' : '' ?>" href="<?= vayuma_market_h($mktQc['href']) ?>">
          <span class="mkt-cat-tile__badge" aria-hidden="true">
            <svg viewBox="0 0 32 32" width="30" height="30" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <?php switch ($mktQc['icon']):
                case 'grain': ?><path d="M16 27V7M16 12c-5 0-7-3-7-6 5 0 7 2 7 6Zm0 5c5 0 7-3 7-6-5 0-7 2-7 6Zm0 5c-4 0-6-2-6-5 4 0 6 2 6 5Zm0-9c-4 0-6-2-6-5 4 0 6 2 6 5Z"/><?php break;
                case 'leaf': ?><path d="M26 6C15 6 7 10 7 19c0 5 4 8 8 7 8-1 11-9 11-20ZM6 27c4-6 8-10 14-14"/><?php break;
                case 'fruit': ?><path d="M16 11c-6-6-13 0-10 8 2 6 7 9 10 6 3 3 8 0 10-6 3-8-4-14-10-8Zm0 0c0-4 2-6 6-7"/><path d="M17 5c3-2 6-1 7 1-3 2-5 2-7-1Z"/><?php break;
                case 'dairy': ?><path d="M11 5h10l3 5v16H8V10l3-5Z"/><path d="M8 11h16M12 5l-2 6m10-6 2 6M12 17h8"/><?php break;
                case 'livestock': ?><path d="M7 13 4 9l6 1 3-3h6l3 3 6-1-3 4v9H9v-9Z"/><path d="M12 17h.01M20 17h.01M14 22v2m4-2v2"/><?php break;
                case 'seed': ?><path d="M16 27V16m0 4c-6 0-9-3-9-8 6 0 9 3 9 8Zm0-4c0-6 3-9 9-9 0 6-3 9-9 9Z"/><path d="M11 27h10"/><?php break;
                case 'inputs': ?><path d="M9 5h14v5H9zM11 10v15h10V10M14 15h4m-4 4h4"/><path d="M7 25h18"/><?php break;
                default: ?><path d="M5 7h9v8H5zM18 7h9v8h-9zM5 18h9v8H5zM18 18h9v8h-9z"/><?php endswitch; ?>
            </svg>
          </span>
          <span class="mkt-cat-tile__name"><?= vayuma_market_h($mktQc['label']) ?></span>
        </a>
        <?php endforeach; ?>
      </nav>

      <?php endif; ?>

      <!-- feed-first product grid -->
      <?php if ($mktView === 'sale'): ?>
        <h2 class="va-section--title" id="market-results"><?= vayuma_market_h(t('mkt_fresh_title')) ?> <span class="mkt-results-count">(<?= number_format($totalListings) ?>)</span></h2>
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
        <div class="mkt-empty mkt-empty--filtered" role="status">
          <span class="mkt-empty--filtered__mark" aria-hidden="true">⌕</span>
          <h3><?= vayuma_market_h(t('mkt_empty_search')) ?></h3>
          <?php if ($search !== ''): ?><p><?= vayuma_market_h(($current_language ?? 'en') === 'sw' ? 'Umetafuta: ' : 'Search: ') ?><strong><?= vayuma_market_h($search) ?></strong></p><?php endif; ?>
          <a class="mkt-empty--filtered__link" href="market_connect.php"><?= vayuma_market_h(($current_language ?? 'en') === 'sw' ? 'Ondoa vichujio na uone mazao yote' : 'Clear filters and browse all produce') ?></a>
        </div>
        <?php endif; ?>
      <?php endif; ?>

      <?php if ($mktView === 'sale' && $msFeedRows): ?>
      <!-- Field guides stay available after the listings, so shopping remains
           the primary task when buyers first open the market. -->
      <nav class="mkt-guides mkt-guides--after-feed" aria-label="<?= vayuma_market_h(t('mkt_field_guides')) ?>">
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
<script src="assets/js/store-cart.js?v=4" defer></script>
<script src="assets/js/market-store.js?v=2" defer></script>
<script src="assets/js/market-orders.js?v=4" defer></script>
<script src="assets/js/market-premium.js?v=1" defer></script>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
