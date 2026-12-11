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

?>

<link rel="stylesheet" href="assets/css/storefront.css?v=2">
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
      <?php if ($currentUserRole === 'farmer'): ?>
      <div class="va-section va-mb-4">
        <div class="va-d-flex va-justify-between va-items-center">
          <div>
            <h1 class="va-section--title">Fresh Produce Marketplace</h1>
            <p class="va-section--sub">Discover agricultural products directly from farmers on the VAYUMA ecosystem.</p>
            <p class="mkt-live" role="status"><span class="mkt-live__dot" aria-hidden="true"></span>Storefront live · <?= number_format($totalListings) ?> listing<?= $totalListings === 1 ? '' : 's' ?> today · Prices in KES, updated daily</p>
          </div>
          <a href="add_produce.php" class="va-btn va-btn--primary"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261202#va-icon-checkmark"/></svg> Add Produce</a>
        </div>
      </div>
      <?php else: ?>
      <div class="va-section va-mb-4">
        <div>
          <h1 class="va-section--title">Fresh Produce Marketplace</h1>
          <p class="va-section--sub">Discover agricultural products directly from farmers on the VAYUMA ecosystem.</p>
            <p class="mkt-live" role="status"><span class="mkt-live__dot" aria-hidden="true"></span>Storefront live · <?= number_format($totalListings) ?> listing<?= $totalListings === 1 ? '' : 's' ?> today · Prices in KES, updated daily</p>
        </div>
      </div>
      <?php endif; ?>
      <?php if ($currentUserId > 0 && $currentRole !== '') {
          // One-line next step for signed-in members (nothing when nothing is waiting).
          require_once __DIR__ . '/lib/next_steps.php';
          echo vayuma_ns_render(vayuma_ns_steps($conn, $currentUserId, $currentRole, ['current_page' => 'market_connect.php']), ['compact' => true]);
      } ?>

      <div class="va-dashboard-grid va-mb-6">
        <div class="va-stat-card">
          <div class="va-stat-card--header">
            <div><div class="va-stat-card--label">Available Listings</div></div>
            <div class="va-stat-card--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261202#va-icon-crops"/></svg></div>
          </div>
          <div class="va-stat-card--value"><?= number_format($totalListings) ?></div>
          <div class="va-stat-card--sub">produce listings</div>
        </div>
        <div class="va-stat-card">
          <div class="va-stat-card--header">
            <div><div class="va-stat-card--label">Produce Categories</div></div>
            <div class="va-stat-card--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261202#va-icon-crops"/></svg></div>
          </div>
          <div class="va-stat-card--value"><?= number_format($totalCategories) ?></div>
          <div class="va-stat-card--sub">categories</div>
        </div>
      </div>

      <?php if ($mktView === 'sale'): ?>
<div class="va-card va-card--p va-mb-6">
        <h2 class="va-section--title"><svg class="va-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-marketplace"/></svg> <?= vayuma_market_h(t('mkt_search_title')) ?></h2>
        <form method="GET" action="market_connect.php" class="mkt-bar" aria-label="Search and filter listings">
          <div class="mkt-bar__row">
            <input type="text" name="search" class="va-input mkt-bar__search" placeholder="<?= vayuma_market_h(t('mkt_search_ph')) ?>" value="<?= vayuma_market_h($search) ?>">
            <select name="sort" class="va-input mkt-bar__sort" aria-label="<?= vayuma_market_h(t('mkt_sort_latest')) ?>">
              <option value="latest" <?= $sort === 'latest' ? 'selected' : '' ?>><?= vayuma_market_h(t('mkt_sort_latest')) ?></option>
              <option value="price_low" <?= $sort === 'price_low' ? 'selected' : '' ?>><?= vayuma_market_h(t('mkt_sort_price_low')) ?></option>
              <option value="price_high" <?= $sort === 'price_high' ? 'selected' : '' ?>><?= vayuma_market_h(t('mkt_sort_price_high')) ?></option>
              <option value="name" <?= $sort === 'name' ? 'selected' : '' ?>><?= vayuma_market_h(t('mkt_sort_name')) ?></option>
            </select>
            <button type="submit" class="va-btn va-btn--primary va-btn--sm"><?= vayuma_market_h(t('mkt_search_btn')) ?></button>
            <span class="mkt-bar__count tnum"><?= number_format($totalListings) ?> listings</span>
          </div>
          <div class="mkt-bar__chips" role="group" aria-label="Quick filters">
            <button type="submit" name="category_id" value="" class="mkt-chip<?= $categoryId <= 0 ? ' is-active' : '' ?>">All produce</button>
            <?php if ($mktHasCategories && $mktHasCategoryId):
              $mktChipCats = $conn->query('SELECT id, name FROM produce_categories WHERE is_active = 1 ORDER BY sort_order ASC, name ASC LIMIT 12');
              if ($mktChipCats): while ($mktChipCat = $mktChipCats->fetch_assoc()): ?>
            <button type="submit" name="category_id" value="<?= (int)$mktChipCat['id'] ?>" class="mkt-chip<?= (int)$categoryId === (int)$mktChipCat['id'] ? ' is-active' : '' ?>"><?= vayuma_market_h((string)$mktChipCat['name']) ?></button>
            <?php endwhile; endif; endif; ?>
            <?php if ($mktHasAvail): ?>
            <button type="submit" name="availability" value="ready" class="mkt-chip<?= $availability === 'ready' ? ' is-active' : '' ?>"><?= vayuma_market_h(t('mkt_avail_ready')) ?></button>
            <button type="submit" name="availability" value="preharvest" class="mkt-chip<?= $availability === 'preharvest' ? ' is-active' : '' ?>"><?= vayuma_market_h(t('mkt_avail_preharvest')) ?></button>
            <button type="submit" name="availability" value="bulk" class="mkt-chip<?= $availability === 'bulk' ? ' is-active' : '' ?>"><?= vayuma_market_h(t('mkt_avail_bulk')) ?></button>
            <?php endif; ?>
            <button type="submit" name="verified" value="1" class="mkt-chip<?= $verifiedOnly ? ' is-active' : '' ?>"><?= vayuma_svg_glyph('checkmark') ?> Verified sellers</button>
            <details class="mkt-more">
              <summary class="mkt-chip">More filters</summary>
              <div class="mkt-more__panel">
                <input type="text" name="location" class="va-input" placeholder="<?= vayuma_market_h(t('mkt_location_ph')) ?>" value="<?= vayuma_market_h($location) ?>">
                <input type="number" name="min_price" class="va-input" placeholder="<?= vayuma_market_h(t('mkt_min_price')) ?>" value="<?= vayuma_market_h($minPrice) ?>">
                <input type="number" name="max_price" class="va-input" placeholder="<?= vayuma_market_h(t('mkt_max_price')) ?>" value="<?= vayuma_market_h($maxPrice) ?>">
              </div>
            </details>
            <?php if ($search !== '' || $categoryId > 0 || $location !== '' || $minPrice !== '' || $maxPrice !== '' || ($mktHasAvail && $availability !== '') || $verifiedOnly): ?>
            <a href="market_connect.php" class="mkt-chip mkt-chip--clear">Clear all</a>
            <?php endif; ?>
          </div>
        </form>
      </div>

      <nav class="mkt-tabs" aria-label="Marketplace sections">
        <a class="mkt-tab<?= $mktView === 'sale' ? ' is-active' : '' ?>" href="market_connect.php"><?= vayuma_svg_glyph('tag') ?> For sale</a>
        <a class="mkt-tab<?= $mktView === 'wanted' ? ' is-active' : '' ?>" href="market_connect.php?view=wanted"><?= vayuma_svg_glyph('orders') ?> Buy requests</a>
      </nav>

      <?php /* Category names resolved ONCE for the page (Step 5C: no per-listing queries). */
      $marketCatMap = [];
      $marketCatStmt = $mktHasCategories ? $conn->query('SELECT id, name, color_hex FROM produce_categories') : false;
      if ($marketCatStmt) {
          while ($marketCatRow = $marketCatStmt->fetch_assoc()) {
              $marketCatMap[(int)$marketCatRow['id']] = $marketCatRow;
          }
          $marketCatStmt->close();
      }
      $marketPageParams = $_GET;
      unset($marketPageParams['page']);
      $marketPageBase = 'market_connect.php?' . htmlspecialchars(http_build_query($marketPageParams), ENT_QUOTES, 'UTF-8');
      $marketPageBase = $marketPageBase === 'market_connect.php?' ? 'market_connect.php' : $marketPageBase;
      ?>
      <?php if ($mktView === 'sale' && $mktHasCategories && $mktHasCategoryId): ?>
      <section class="mkt-cats" aria-label="Browse produce categories">
        <?php
        $mktCatCounts = [];
        try {
            $mktCC = $conn->query("SELECT category_id, COUNT(*) AS c FROM produce_listings WHERE status = 'available' GROUP BY category_id");
            if ($mktCC) { while ($mktCCRow = $mktCC->fetch_assoc()) { $mktCatCounts[(int)$mktCCRow['category_id']] = (int)$mktCCRow['c']; } }
        } catch (Throwable $e) { $mktCatCounts = []; }
        foreach ($marketCatMap as $mktCatId => $mktCatRow): ?>
        <a class="mkt-cat-tile<?= (int)$categoryId === (int)$mktCatId ? ' is-active' : '' ?>" href="market_connect.php?category_id=<?= (int)$mktCatId ?>">
          <span class="mkt-cat-tile__dot" aria-hidden="true" style="background: <?= vayuma_market_h((string)($mktCatRow['color_hex'] ?? '#10B981')) ?>"></span>
          <span class="mkt-cat-tile__name"><?= vayuma_market_h((string)$mktCatRow['name']) ?></span>
          <span class="mkt-cat-tile__count tnum"><?= number_format($mktCatCounts[(int)$mktCatId] ?? 0) ?></span>
        </a>
        <?php endforeach; ?>
      </section>
      <?php endif; ?>


      <div class="va-section va-mb-4">
        <div class="va-d-flex va-justify-between va-items-center va-mb-3">
          <div>
            <h2 class="va-section--title">From the VAYUMA team — market bulletins</h2>
        <p class="va-text-sm va-text-muted" style="margin:4px 0 12px;">Availability added by administrators/staff. Ask through the platform — contact details are never shared here.</p>
        <?php $vayumaBulletins = [];
        try {
            $bulletinStmt = $conn->prepare('SELECT title, produce_name, quantity_available, unit, price_range, region, notes, published_at FROM marketplace_bulletins WHERE is_active = 1 ORDER BY published_at DESC, id DESC LIMIT 5');
            if ($bulletinStmt) {
                $bulletinStmt->execute();
                $vayumaBulletins = $bulletinStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $bulletinStmt->close();
            }
        } catch (Throwable $bulletinError) { $vayumaBulletins = []; }
        if (!$vayumaBulletins): ?>
          <p class="va-text-sm va-text-muted" style="margin:0 0 12px;">No market bulletins right now. Check back — new availability is announced here.</p>
        <?php else: foreach ($vayumaBulletins as $vayumaBulletin): ?>
          <div class="va-bulletin">
            <strong><?= h((string)$vayumaBulletin['produce_name']) ?> available</strong> — <?= h((string)$vayumaBulletin['title']) ?>
            <p class="va-text-sm" style="margin:4px 0 0;">
              <?= !empty($vayumaBulletin['quantity_available']) ? 'Quantity: ' . h((string)$vayumaBulletin['quantity_available']) . (!empty($vayumaBulletin['unit']) ? ' ' . h((string)$vayumaBulletin['unit']) : '') . ' · ' : '' ?>
              <?= !empty($vayumaBulletin['price_range']) ? 'Price guide: ' . h((string)$vayumaBulletin['price_range']) . ' · ' : '' ?>
              <?= !empty($vayumaBulletin['region']) ? 'Region: ' . h((string)$vayumaBulletin['region']) . ' · ' : '' ?>
              Announced <?= !empty($vayumaBulletin['published_at']) ? h(substr((string)$vayumaBulletin['published_at'], 0, 10)) : '' ?>
            </p>
            <?= !empty($vayumaBulletin['notes']) ? '<p class="va-text-sm va-text-muted" style="margin:4px 0 0;">' . h((string)$vayumaBulletin['notes']) . '</p>' : '' ?>
          </div>
        <?php endforeach; endif; ?>
        <?php if ($mktQuotesReady && $currentUserId > 0):
    $mktMyQuotes = [];
    try {
        $mktQQ = $conn->prepare("SELECT mq.*, pl.produce_name, pl.unit AS listing_unit, bu.full_name AS buyer_name, su.full_name AS seller_name FROM market_quotes mq LEFT JOIN produce_listings pl ON pl.id = mq.listing_id LEFT JOIN users bu ON bu.id = mq.buyer_user_id LEFT JOIN users su ON su.id = mq.seller_user_id WHERE mq.buyer_user_id = ? OR mq.seller_user_id = ? ORDER BY mq.created_at DESC LIMIT 12");
        if ($mktQQ) {
            $mktQQ->bind_param('ii', $currentUserId, $currentUserId);
            $mktQQ->execute();
            $mktQRes = $mktQQ->get_result();
            while ($mktQR2 = $mktQRes->fetch_assoc()) $mktMyQuotes[] = $mktQR2;
            $mktQQ->close();
        }
    } catch (Throwable $e) { $mktMyQuotes = []; }
    if ($mktMyQuotes): ?>
      <?php endif; ?>

      <?php if ($mktView === 'wanted'): ?>
      <section class="va-card va-card--p mkt-wanted" aria-label="Buy requests">
        <h2 class="va-section--title">Buy requests from buyers</h2>
        <p class="mkt-wanted__lead">Buyers post the produce they need. Respond with your stock, price and delivery terms.</p>
        <a class="va-btn va-btn--primary" href="rfq.php">Post a buyer request</a>
        <?php
        $mktRfqRows = [];
        try {
            $mktRfqStmt = $conn->query("SELECT id, buyer_id, produce_type, quantity, unit, county, details, created_at FROM rfq_requests WHERE status = 'open' ORDER BY created_at DESC LIMIT 12");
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
            <?php if (trim((string)($mktRfqRow['details'] ?? '')) !== ''): ?><p class="mkt-wanted-card__detail"><?= vayuma_market_h(mb_substr((string)$mktRfqRow['details'], 0, 140)) ?></p><?php endif; ?>
            <div class="mkt-card__actions">
              <a class="va-btn va-btn--outline va-btn--sm" href="rfq.php">Respond with a quote</a>
              <span class="mkt-pill">Open request</span>
            </div>
          </article>
          <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="va-empty mkt-ready">
          <div class="va-empty--title">No open buyer requests yet</div>
          <div class="va-empty--desc">Post what you need and farmers in your county are notified — or browse what is for sale right now.</div>
          <a href="market_connect.php" class="va-btn va-btn--outline">Browse what is for sale</a>
        </div>
        <?php endif; ?>
      </section>
      <?php endif; ?>

<div class="va-card va-card--p va-mb-6" id="my-quotes">
        <h2 class="va-section--title">My Quotes</h2>
        <p class="va-text-sm va-text-muted" style="margin:0 0 12px;">Buyer offers and your responses — all handled right here in VAYUMA.</p>
        <?php foreach ($mktMyQuotes as $mktQRow): $mktIsSeller = (int)$mktQRow['seller_user_id'] === $currentUserId; ?>
          <div class="va-bulletin" style="margin-bottom:10px;">
            <strong><?= vayuma_market_h((string)($mktQRow['produce_name'] ?? 'Listing')) ?></strong>
            · <span class="tnum"><?= vayuma_market_h(vayuma_market_kes($mktQRow['quote_price'])) ?></span><?= !empty($mktQRow['quantity']) ? ' × ' . vayuma_market_h((string)$mktQRow['quantity']) . ' ' . vayuma_market_h((string)($mktQRow['listing_unit'] ?? '')) : '' ?>
            · <span class="mkt-pill"><?= vayuma_market_h(ucfirst((string)$mktQRow['status'])) ?></span>
            <p class="va-text-sm" style="margin:4px 0 0;"><?= $mktIsSeller ? 'From ' . vayuma_market_h((string)($mktQRow['buyer_name'] ?? 'buyer')) : 'To ' . vayuma_market_h((string)($mktQRow['seller_name'] ?? 'seller')) ?><?= !empty($mktQRow['counter_price']) ? ' · Counter: ' . vayuma_market_h(vayuma_market_kes($mktQRow['counter_price'])) : '' ?><?= !empty($mktQRow['message']) ? ' · “' . vayuma_market_h((string)$mktQRow['message']) . '”' : '' ?></p>
            <?php if ($mktIsSeller && in_array((string)$mktQRow['status'], ['pending', 'countered'], true)): ?>
              <form method="post" action="market_connect.php" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-top:8px;">
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="quote_id" value="<?= (int)$mktQRow['id'] ?>">
                <button type="submit" name="mkt_quote" value="accept" data-busy-label="Saving…" class="va-btn va-btn--primary va-btn--sm">Accept</button>
                <input type="number" name="counter_price" step="0.01" min="1" placeholder="Counter (KES)" class="va-input va-text-sm" style="width:120px;" aria-label="Counter price">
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
      <?php if ($mktView === 'sale'): ?>
<h2 class="va-section--title"><?= vayuma_market_h(t('mkt_fresh_title')) ?></h2>
          </div>
          <div class="va-text-muted va-text-sm"><?= number_format($totalListings) ?> listing(s)<?php if ($totalPages > 1): ?> · page <?= (int)$page ?> of <?= (int)$totalPages ?><?php endif; ?></div>
        </div>

        <div class="va-d-grid va-gap-4" style="grid-template-columns:repeat(auto-fill,minmax(min(100%,280px),1fr));">
          <?php if ($totalListings > 0): ?>
            <?php while ($product = $result->fetch_assoc()): ?>
            <article class="va-card va-card--p mkt-product-card" aria-labelledby="mkt-product-title-<?= (int)$product['id'] ?>">
              <?php if (!empty($product['image'])): ?>
                <img class="mkt-product-card__image" src="<?= vayuma_market_h($product['image']) ?>" alt="" loading="lazy" decoding="async">
              <?php else: ?>
                <div class="mkt-product-card__placeholder" aria-hidden="true">
                  <?php
                  $cat = strtolower($product['category'] ?? '');
                  echo strpos($cat, 'vegetable') !== false ? '<svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261202#va-icon-vegetables"/></svg>' : (strpos($cat, 'fruit') !== false ? '<svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261202#va-icon-apple"/></svg>' : (strpos($cat, 'livestock') !== false ? '<svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261202#va-icon-cattle"/></svg>' : '<svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261202#va-icon-crops"/></svg>'));
                  ?>
                </div>
              <?php endif; ?>
              <div class="va-d-flex va-justify-between va-items-center va-mb-2">
                <span class="va-badge va-badge--paid va-text-xs"><?= vayuma_market_h(t('mkt_available_badge')) ?></span>
                <?php if ($mktHasAvail && !empty($product['availability']) && $product['availability'] !== 'ready'): ?>
                  <span class="mkt-pill"><?= vayuma_market_h(t('mkt_avail_' . $product['availability'])) ?></span>
                <?php endif; ?>
              </div>
              <?php
              $catBadgeColor = '#087d42';
              $catBadgeLabel = 'Agricultural Produce';
              if (!empty($product['category_id']) && isset($marketCatMap[(int)$product['category_id']])) {
                  $catBadgeColor = $marketCatMap[(int)$product['category_id']]['color_hex'];
                  $catBadgeLabel = $marketCatMap[(int)$product['category_id']]['name'];
              } elseif (!empty($product['category'])) {
                  $catBadgeLabel = $product['category'];
              }
              ?>
              <div class="va-text-xs va-font-semibold va-text-uppercase va-text-xs va-mb-1" style="color:<?= $catBadgeColor ?>;"><?= vayuma_market_h($catBadgeLabel) ?></div>
              <h3 class="va-text-lg va-font-bold va-text-primary va-mb-2 mkt-product-card__heading" id="mkt-product-title-<?= (int)$product['id'] ?>"><a class="mkt-product-card__title" href="produce_details.php?id=<?= (int)$product['id'] ?>"><?= vayuma_market_h($product['produce_name']) ?></a></h3>
              <p class="va-text-sm va-text-secondary va-mb-3" style="line-height:1.5;min-height:45px;"><?= vayuma_market_h($product['description'] ?? 'Fresh agricultural produce from a VAYUMA farmer.') ?></p>
              <div class="va-d-grid va-gap-2" style="grid-template-columns:1fr 1fr;border-top:1px solid var(--va-border);padding-top:var(--va-space-3);margin-top:var(--va-space-3);">
                <div>
                  <div class="va-text-xs va-text-muted"><?= vayuma_market_h(t('mkt_quantity')) ?></div>
                  <div class="va-font-semibold va-text-sm"><?= vayuma_market_h($product['quantity']) ?> <?= vayuma_market_h($product['unit']) ?></div>
                </div>
                <div>
                  <div class="va-text-xs va-text-muted"><?= vayuma_market_h(t('mkt_price')) ?></div>
                  <div class="va-font-bold va-text-lg va-text-primary tnum"><?= vayuma_market_h(vayuma_market_kes($product['price_per_unit'])) ?>/<?= vayuma_market_h($product['unit']) ?></div>
                  <span class="mkt-pill is-negotiable">Negotiable</span>
                </div>
                <div style="grid-column:1/-1;">
                  <div class="va-text-xs va-text-muted"><?= vayuma_market_h(t('mkt_location_ph')) ?></div>
                  <div class="va-font-semibold va-text-sm"><?= vayuma_market_h($product['location'] ?? 'Location not specified') ?></div>
                </div>
                <div style="grid-column:1/-1;">
                  <div class="va-text-xs va-text-muted"><?= vayuma_market_h(t('mkt_seller')) ?></div>
                  <div class="va-font-semibold va-text-sm"><?= vayuma_market_h($product['farmer_name'] ?? 'VAYUMA Farmer') ?><?php
                    $mktRole = trim((string)($product['farmer_role'] ?? ''));
                    if ($mktRole !== '') {
                        $mktRoleLabel = function_exists('vayuma_role_label') ? vayuma_role_label($mktRole) : ucfirst(str_replace('_', ' ', $mktRole));
                        echo ' · <span class="mkt-seller-role">' . vayuma_market_h($mktRoleLabel) . '</span>' . ($product['farmer_verification'] === 'verified' ? ' <span class="mkt-pill is-verified">' . vayuma_svg_glyph('checkmark') . ' Verified</span>' : '');
                    }
                  ?></div>
                <?php
                  $mktTrust = (string)($product['farmer_verification'] ?? 'unverified');
                  $mktTrustLabel = $mktTrust === 'verified' ? 'Verified' : ($mktTrust === 'pending' ? 'Verification pending' : 'Verification not started');
                  $trust_status = $mktTrust;
                  $trust_label = $mktTrustLabel;
                  require __DIR__ . '/includes/trust_badge.php';
                ?>
                </div>
              </div>
              <?php if ($currentUserId > 0 && (int)($product['farmer_id'] ?? 0) === $currentUserId): ?>
                <div class="mkt-card__actions">
                  <span class="mkt-pill is-owner"><?= vayuma_market_h(t('mkt_your_listing')) ?></span>
                  <a href="my_produce.php" class="va-btn va-btn--outline va-btn--sm"><?= vayuma_market_h(t('mkt_manage_listing')) ?></a>
                </div>
              <?php else: ?>
                <div class="mkt-card__actions">
                  <a href="produce_details.php?id=<?= (int)$product['id'] ?>" class="va-btn va-btn--primary va-btn--sm"><?= vayuma_market_h(t('mkt_view_details')) ?></a>
                  <a href="produce_details.php?id=<?= (int)$product['id'] ?>#request-produce" class="va-btn va-btn--outline va-btn--sm"><?= vayuma_market_h(t('mkt_order_reserve')) ?></a>
                  <a href="produce_details.php?id=<?= (int)$product['id'] ?>#message-seller" class="va-btn va-btn--outline va-btn--sm"><?= vayuma_market_h(t('mkt_message_seller')) ?></a>
                  <?php if ($mktQuotesReady && $currentUserId > 0): ?>
                  <form method="post" action="market_connect.php" class="mkt-quote-form" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="mkt_quote" value="request">
                    <input type="hidden" name="listing_id" value="<?= (int)$product['id'] ?>">
                    <input type="number" name="quote_price" step="0.01" min="1" required placeholder="Your price (KES)" class="va-input va-text-sm" style="width:120px;" aria-label="Your quote price">
                    <button type="submit" data-busy-label="Sending…"  class="va-btn va-btn--outline va-btn--sm">Request Quote</button>
                  </form>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
            </article>
            <?php endwhile; ?>
          <?php else: ?>
            <div class="va-empty mkt-ready">
              <div class="va-empty--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261202#va-icon-crops"/></svg></div>
              <div class="va-empty--title">The storefront is live and ready</div>
              <div class="mkt-cats mkt-cats--empty" aria-label="Browse categories">
                <?php foreach ($marketCatMap as $mktCatId2 => $mktCatRow2): ?>
                <a class="mkt-cat-tile" href="market_connect.php?category_id=<?= (int)$mktCatId2 ?>">
                  <span class="mkt-cat-tile__dot" aria-hidden="true" style="background: <?= vayuma_market_h((string)($mktCatRow2['color_hex'] ?? '#10B981')) ?>"></span>
                  <span class="mkt-cat-tile__name"><?= vayuma_market_h((string)$mktCatRow2['name']) ?></span>
                </a>
                <?php endforeach; ?>
              </div>
              <div class="va-empty--desc">
                <?php if ($search !== '' || $categoryId > 0): ?>
                  <?= vayuma_market_h(t('mkt_empty_search')) ?>
                <?php else: ?>
                  <?= vayuma_market_h(t('mkt_empty_none')) ?>
                <?php endif; ?>
              </div>
              <?php if ($currentUserRole === 'farmer'): ?>
                <a href="add_produce.php" class="va-btn va-btn--primary">Add Your First Produce</a>
                <p class="mkt-ready__hint">Your listing posts to this storefront instantly — set your price per unit and mark it ready, pre-harvest, or bulk.</p>
              <?php else: ?>
                <a href="dashboard.php" class="va-btn va-btn--primary">Go to Dashboard</a>
                <p class="mkt-ready__hint">This storefront opens the moment a farmer lists produce. Request or reserve straight from any listing card.</p>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </div>

        <?php if ($totalPages > 1): ?>
        <nav class="va-d-flex va-gap-2 va-items-center va-mt-4" aria-label="Marketplace pages" style="flex-wrap:wrap;">
          <?php if ($page > 1): ?><a class="va-btn va-btn--outline va-btn--sm" href="<?= $marketPageBase ?><?= strpos($marketPageBase, '?') === false ? '?' : '&amp;' ?>page=<?= $page - 1 ?>" rel="prev"><svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>Previous</a><?php endif; ?>
          <span class="va-text-sm va-text-muted">Page <?= (int)$page ?> of <?= (int)$totalPages ?></span>
          <?php if ($page < $totalPages): ?><a class="va-btn va-btn--outline va-btn--sm" href="<?= $marketPageBase ?><?= strpos($marketPageBase, '?') === false ? '?' : '&amp;' ?>page=<?= $page + 1 ?>" rel="next">Next <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a><?php endif; ?>
        </nav>
        <?php endif; ?><?php endif; ?>

      </div>

    </div>
  </div>
</main>

<!-- Search debounce -->
<script>
(function() {
    var searchInput = document.querySelector('input[name="search"]');
    if (!searchInput) return;
    var timeout = null;
    searchInput.addEventListener('input', function() {
        clearTimeout(timeout);
        timeout = setTimeout(function() {
            var form = searchInput.closest('form');
            if (form) form.submit();
        }, 500);
    });
})();
</script>

<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
