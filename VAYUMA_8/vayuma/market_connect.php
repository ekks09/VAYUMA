<?php
/**
 * VAYUMA — Market Connect (clean design).
 * Produce marketplace with search, category filters, and genuine listings.
 */
session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
$simpleShellOnly = true;
$showSidebarMenu = isset($_SESSION['user_id']) && ($_SESSION['logged_in'] ?? false) === true;
$dashboardShell = $showSidebarMenu;
$showNav = false;
require_once __DIR__ . '/includes/ui_simple.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/config/db.php';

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

$navLinks = [
    'Dashboard' => $dashboardLink,
    'Add Produce' => 'add_produce.php',
    'My Produce' => 'my_produce.php',
];
require_once __DIR__ . '/lib/market_store.php';
?>
<link rel="stylesheet" href="assets/css/storefront.css?v=3">
<main class="va-page-main" id="va-main-content">
  <div class="va-container<?= $dashboardShell ? ' va-simple-dashboard-grid' : '' ?>">
    <?php if ($dashboardShell): ?>
      <?php $activePage = 'market_connect.php'; $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <?php endif; ?>
    <div class="va-main--content<?= $dashboardShell ? '' : ' va-market-guest-content' ?>">
      <?php $workspaceBackMenu = false; require __DIR__ . '/includes/workspace_back.php'; ?>
      <?php if ($orderError !== ''): ?>
        <div class="va-alert va-alert--error" role="alert"><?= vayuma_market_h($orderError) ?></div>
      <?php endif; ?>
      <?php
      // Store feed data: compact product rows + the category catalog (all
      // agricultural practices) with per-category listing counts.
      $msFeedRows = [];
      while ($msRow = $result->fetch_assoc()) {
          $msFeedRows[] = $msRow;
      }
      $msCats = vayuma_ms_fetch_categories($conn);
      $marketCatMap = [];
      $mktCatCounts = [];
      foreach ($msCats as $msCat) {
          $marketCatMap[(int)$msCat['id']] = ['name' => (string)$msCat['name'], 'color_hex' => (string)$msCat['color_hex']];
          $mktCatCounts[(int)$msCat['id']] = (int)$msCat['listing_count'];
      }
      ?>
      <!-- store header -->
      <div class="va-section va-mb-2">
        <div class="va-d-flex va-justify-between va-items-center">
          <div>
            <h1 class="va-section--title">VAYUMA Agri Store</h1>
            <p class="mkt-live" role="status"><span class="mkt-live__dot" aria-hidden="true"></span>Storefront live · <?= number_format($totalListings) ?> listings · <?= number_format($totalCategories) ?> categories</p>
          </div>
          <?php if ($currentUserRole === 'farmer'): ?>
            <a href="add_produce.php" class="va-btn va-btn--primary va-btn--sm">Add Produce</a>
          <?php endif; ?>
        </div>
      </div>

      <!-- smart search bar: category-scoped search with live suggestions -->
      <form method="GET" action="market_connect.php" class="mkt-bar" aria-label="Search and filter listings">
        <div class="mkt-bar__wrap">
          <div class="mkt-bar__row">
            <input type="text" name="search" id="mktSearchInput" class="mkt-bar__search" placeholder="<?= vayuma_market_h(t('mkt_search_ph')) ?>" value="<?= vayuma_market_h($search) ?>" autocomplete="off">
            <select name="category_id" class="mkt-bar__cat" aria-label="<?= vayuma_market_h(t('mkt_sort_latest')) ?>">
              <option value="">All categories</option>
              <?php foreach ($marketCatMap as $msCatId => $msCatRow): ?>
                <option value="<?= (int)$msCatId ?>"<?= $categoryId === (int)$msCatId ? ' selected' : '' ?>><?= vayuma_market_h((string)$msCatRow['name']) ?></option>
              <?php endforeach; ?>
            </select>
            <select name="sort" class="mkt-bar__sort" aria-label="<?= vayuma_market_h(t('mkt_sort_latest')) ?>">
              <option value="latest" <?= $sort === 'latest' ? 'selected' : '' ?>><?= vayuma_market_h(t('mkt_sort_latest')) ?></option>
              <option value="price_low" <?= $sort === 'price_low' ? 'selected' : '' ?>><?= vayuma_market_h(t('mkt_sort_price_low')) ?></option>
            </select>
            <button type="submit" class="mkt-bar__go" aria-label="<?= vayuma_market_h(t('mkt_search_ph')) ?>"><?= vayuma_svg_glyph('search') ?></button>
          </div>
          <div class="mkt-suggest" id="mktSuggest" hidden></div>
          <span class="mkt-bar__count tnum"><?= number_format($totalListings) ?> listings</span>
          <div class="mkt-bar__chips" role="group" aria-label="Quick filters">
            <?php if ($mktHasAvail): ?>
              <button type="submit" name="availability" value="ready" class="mkt-chip<?= $availability === 'ready' ? ' is-active' : '' ?>">Ready</button>
              <button type="submit" name="availability" value="preharvest" class="mkt-chip<?= $availability === 'preharvest' ? ' is-active' : '' ?>">Pre-harvest</button>
              <button type="submit" name="availability" value="bulk" class="mkt-chip<?= $availability === 'bulk' ? ' is-active' : '' ?>">Bulk</button>
            <?php endif; ?>
            <button type="submit" name="verified" value="1" class="mkt-chip<?= $verifiedOnly ? ' is-active' : '' ?>"><?= vayuma_svg_glyph('star') ?> Verified</button>
            <a class="mkt-chip mkt-chip--clear" href="market_connect.php">Clear all</a>
          </div>
          <details class="mkt-more">
            <summary><?= vayuma_market_h(t('mkt_location_ph')) ?> · <?= vayuma_market_h(t('mkt_min_price')) ?></summary>
            <div class="mkt-more__panel">
              <input type="text" name="location" placeholder="<?= vayuma_market_h(t('mkt_location_ph')) ?>" value="<?= vayuma_market_h($location) ?>">
              <input type="number" name="min_price" placeholder="<?= vayuma_market_h(t('mkt_min_price')) ?>" value="<?= vayuma_market_h($minPrice) ?>">
              <input type="number" name="max_price" placeholder="<?= vayuma_market_h(t('mkt_max_price')) ?>" value="<?= vayuma_market_h($maxPrice) ?>">
              <button type="submit" class="mkt-chip is-active">Apply</button>
            </div>
          </details>
        </div>
      </form>

      <!-- compact tabs: store feed / buy requests -->
      <nav class="mkt-tabs" aria-label="Marketplace sections">
        <a class="mkt-tab<?= $mktView === 'sale' ? ' is-active' : '' ?>" href="market_connect.php"><?= vayuma_svg_glyph('tag') ?> Store</a>
        <a class="mkt-tab<?= $mktView === 'wanted' ? ' is-active' : '' ?>" href="market_connect.php?view=wanted"><?= vayuma_svg_glyph('orders') ?> Buy requests</a>
      </nav>

      <!-- category tiles: all agricultural practices -->
      <?php if ($mktView === 'sale' && $marketCatMap): ?>
      <section class="mkt-cats" aria-label="Browse store categories">
        <?php foreach ($marketCatMap as $mktCatId => $mktCatRow): ?>
        <a class="mkt-cat-tile<?= (int)$categoryId === (int)$mktCatId ? ' is-active' : '' ?>" href="market_connect.php?category_id=<?= (int)$mktCatId ?>">
          <span class="mkt-cat-tile__dot" aria-hidden="true" style="background: <?= vayuma_market_h((string)$mktCatRow['color_hex']) ?>"></span>
          <span class="mkt-cat-tile__name"><?= vayuma_market_h((string)$mktCatRow['name']) ?></span>
          <span class="mkt-cat-tile__count tnum"><?= number_format($mktCatCounts[(int)$mktCatId] ?? 0) ?></span>
        </a>
        <?php endforeach; ?>
      </section>
      <?php endif; ?>

      <!-- feed-first product grid -->
      <?php if ($mktView === 'sale'): ?>
        <h2 class="va-section--title"><?= vayuma_market_h(t('mkt_fresh_title')) ?></h2>
        <?php if ($msFeedRows): ?>
        <div class="mkt-feed" id="mktFeed" data-offset="<?= count($msFeedRows) ?>">
          <?= vayuma_ms_render_grid($msFeedRows, 'en', $currentUserId, $mktQuotesReady && $currentUserId > 0) ?>
        </div>
        <div id="mktFeedSentinel" aria-hidden="true"></div>
        <button type="button" class="mkt-load-more" id="mktLoadMore" data-busy-label="Loading..."<?= count($msFeedRows) < VAYUMA_MS_PAGE_SIZE ? ' hidden' : '' ?>>Load more products</button>
        <?php endif; ?>
      <?php endif; ?>

      <?php if ($mktView === 'wanted'): ?>
      <section class="va-card va-card--p mkt-wanted" aria-label="Buy requests">
        <h2 class="va-section--title">Buy requests from buyers</h2>
        <p class="mkt-wanted__lead">Buyers post the produce they need. Respond with your stock, price and delivery terms.</p>
        <a class="va-btn va-btn--primary va-btn--sm" href="rfq.php">Post a buyer request</a>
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
              <a class="va-btn va-btn--outline va-btn--sm" href="rfq.php">Respond with a quote</a>
            </div>
          </article>
          <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="va-empty mkt-ready">
          <div class="va-empty--title">No open buyer requests yet</div>
          <div class="va-empty--desc">Post what you need and farmers in your county are notified — or browse what is for sale right now.</div>
          <a href="market_connect.php" class="va-btn va-btn--outline va-btn--sm">Browse what is for sale</a>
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
        <h2 class="va-section--title">My Quotes</h2>
        <p class="va-text-sm va-text-muted" style="margin:0 0 12px;">Buyer offers and your responses — all handled right here in VAYUMA.</p>
        <?php foreach ($mktMyQuotes as $mktQRow): $mktIsSeller = (int)$mktQRow['seller_user_id'] === $currentUserId; ?>
          <div class="va-bulletin" style="margin-bottom:10px;">
            <strong><?= vayuma_market_h((string)($mktQRow['produce_name'] ?? 'Listing')) ?></strong>
            · <span class="tnum"><?= vayuma_market_h(vayuma_market_kes($mktQRow['quote_price'])) ?></span>
            · <span class="mkt-pill"><?= vayuma_market_h(ucfirst((string)$mktQRow['status'])) ?></span>
            <p class="va-text-sm" style="margin:4px 0 0;"><?= $mktIsSeller ? 'From ' . vayuma_market_h((string)($mktQRow['buyer_name'] ?? 'buyer')) : 'To ' . vayuma_market_h((string)($mktQRow['seller_name'] ?? 'seller')) ?></p>
            <?php if ($mktIsSeller && in_array((string)$mktQRow['status'], ['pending', 'countered'], true)): ?>
              <form method="post" action="market_connect.php" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-top:8px;">
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="quote_id" value="<?= (int)$mktQRow['id'] ?>">
                <button type="submit" name="mkt_quote" value="accept" data-busy-label="Saving…" class="va-btn va-btn--primary va-btn--sm">Accept</button>
                <input type="number" name="counter_price" step="0.01" min="1" placeholder="Counter (KES)" class="va-input va-text-sm" style="width:130px;">
                <button type="submit" name="mkt_quote" value="counter" data-busy-label="Saving…" class="va-btn va-btn--outline va-btn--sm">Counter</button>
                <button type="submit" name="mkt_quote" value="decline" data-busy-label="Saving…" class="va-btn va-btn--outline va-btn--sm">Decline</button>
              </form>
            <?php elseif (!$mktIsSeller && (string)$mktQRow['status'] === 'pending'): ?>
              <form method="post" action="market_connect.php" style="margin-top:8px;">
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="quote_id" value="<?= (int)$mktQRow['id'] ?>">
                <button type="submit" name="mkt_quote" value="withdraw" data-busy-label="Saving…" class="va-btn va-btn--outline va-btn--sm">Withdraw</button>
              </form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; endif; ?>

      <!-- ready state: zero listings -->
      <?php if ($totalListings < 1): ?>
            <div class="va-empty mkt-ready">
              <p class="mkt-live" role="status"><span class="mkt-live__dot" aria-hidden="true"></span>Storefront live</p>
              <div class="va-empty--title">The storefront is live and ready</div>
              <div class="va-empty--desc">List your first product and buyers can find it straight away.</div>
              <a href="add_produce.php" class="va-btn va-btn--primary va-btn--sm">Add Your First Produce</a>
              <div class="mkt-cats mkt-cats--empty" aria-label="Browse categories">
                <?php foreach ($marketCatMap as $mktCatId2 => $mktCatRow2): ?>
                <a class="mkt-cat-tile" href="market_connect.php?category_id=<?= (int)$mktCatId2 ?>">
                  <span class="mkt-cat-tile__dot" aria-hidden="true" style="background: <?= vayuma_market_h((string)($mktCatRow2['color_hex'] ?? '#087d42')) ?>"></span>
                  <span class="mkt-cat-tile__name"><?= vayuma_market_h((string)$mktCatRow2['name']) ?></span>
                  <span class="mkt-cat-tile__count tnum">0</span>
                </a>
                <?php endforeach; ?>
              </div>
              <p class="mkt-ready__hint">Your listing posts to this storefront instantly — set your price per unit and mark it ready, pre-harvest or bulk.</p>
            </div>
      <?php endif; ?>
    </div>
  </div>
</main>
<script src="assets/js/market-store.js" defer></script>
<script src="assets/js/market-orders.js" defer></script>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
