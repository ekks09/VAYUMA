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
require_once __DIR__ . '/config/db.php';

function vayuma_market_h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$currentRole = strtolower(trim($_SESSION['role'] ?? ''));
$currentUserRole = $currentRole;
$orderError = (string)($_SESSION['order_error'] ?? '');
unset($_SESSION['order_error']);
$dashboardLink = vayuma_dashboard_return_route();

$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$categoryId = (int)($_GET['category_id'] ?? 0);
$location = isset($_GET['location']) ? trim($_GET['location']) : '';
$minPrice = isset($_GET['min_price']) ? trim($_GET['min_price']) : '';
$maxPrice = isset($_GET['max_price']) ? trim($_GET['max_price']) : '';
$sort = isset($_GET['sort']) ? trim($_GET['sort']) : 'latest';

$allowedSorts = ['latest' => 'pl.created_at DESC', 'price_low' => 'pl.price_per_unit ASC', 'price_high' => 'pl.price_per_unit DESC', 'name' => 'pl.produce_name ASC'];
$sortSql = $allowedSorts[$sort] ?? 'pl.created_at DESC';

$sql = "
    SELECT
        pl.id, pl.farmer_id, pl.produce_name, pl.category, pl.quantity,
        pl.unit, pl.price_per_unit, pl.location, pl.harvest_date,
        pl.description, pl.image, pl.status, pl.created_at,
        u.full_name AS farmer_name,
        sp.verification_status AS farmer_verification
    FROM produce_listings pl
    LEFT JOIN users u ON pl.farmer_id = u.id
    LEFT JOIN stakeholder_profiles sp ON sp.user_id = pl.farmer_id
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
          </div>
          <a href="add_produce.php" class="va-btn va-btn--primary"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261202#va-icon-checkmark"/></svg> Add Produce</a>
        </div>
      </div>
      <?php else: ?>
      <div class="va-section va-mb-4">
        <div>
          <h1 class="va-section--title">Fresh Produce Marketplace</h1>
          <p class="va-section--sub">Discover agricultural products directly from farmers on the VAYUMA ecosystem.</p>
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

      <div class="va-card va-card--p va-mb-6">
        <h2 class="va-section--title"><svg class="va-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-marketplace"/></svg> Search VAYUMA Market</h2>
        <form method="GET" action="market_connect.php" class="va-d-flex va-gap-2 va-wrap va-mb-4">
          <input type="text" name="search" placeholder="Search maize, beans, tomatoes, location..." value="<?= vayuma_market_h($search) ?>" class="va-input va-w-full" style="max-width:260px;">
          <input type="text" name="location" placeholder="Location" value="<?= vayuma_market_h($location) ?>" class="va-input va-text-sm" style="max-width:140px;">
          <input type="number" name="min_price" placeholder="Min KSh" value="<?= vayuma_market_h($minPrice) ?>" class="va-input va-text-sm" style="max-width:110px;">
          <input type="number" name="max_price" placeholder="Max KSh" value="<?= vayuma_market_h($maxPrice) ?>" class="va-input va-text-sm" style="max-width:110px;">
          <select name="category_id" class="va-input va-text-sm">
            <option value="">All categories</option>
            <?php
            $catFilterStmt = $conn->prepare('SELECT id, name FROM produce_categories WHERE is_active = 1 ORDER BY sort_order ASC, name ASC');
            $catFilterStmt->execute();
            $catFilterResult = $catFilterStmt->get_result();
            while ($catFilterRow = $catFilterResult->fetch_assoc()):
            ?>
            <option value="<?= (int)$catFilterRow['id'] ?>" <?= (isset($categoryId) && $categoryId == $catFilterRow['id']) ? 'selected' : '' ?>><?= htmlspecialchars($catFilterRow['name']) ?></option>
            <?php endwhile; $catFilterStmt->close(); ?>
          </select>
          <select name="sort" class="va-input va-text-sm">
            <option value="latest" <?= $sort === 'latest' ? 'selected' : '' ?>>Newest first</option>
            <option value="price_low" <?= $sort === 'price_low' ? 'selected' : '' ?>>Price: low to high</option>
            <option value="price_high" <?= $sort === 'price_high' ? 'selected' : '' ?>>Price: high to low</option>
            <option value="name" <?= $sort === 'name' ? 'selected' : '' ?>>Name: A to Z</option>
          </select>
          <button type="submit" class="va-btn va-btn--primary va-btn--sm">Search</button>
          <?php if ($search !== '' || $categoryId > 0 || $location !== '' || $minPrice !== '' || $maxPrice !== ''): ?>
            <a href="market_connect.php" class="va-btn va-btn--outline va-btn--sm">Clear</a>
          <?php endif; ?>
        </form>
      </div>

      <?php /* Category names resolved ONCE for the page (Step 5C: no per-listing queries). */
      $marketCatMap = [];
      $marketCatStmt = $conn->query('SELECT id, name, color_hex FROM produce_categories');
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
        <h2 class="va-section--title">Fresh Farmer Produce</h2>
          </div>
          <div class="va-text-muted va-text-sm"><?= number_format($totalListings) ?> listing(s)<?php if ($totalPages > 1): ?> · page <?= (int)$page ?> of <?= (int)$totalPages ?><?php endif; ?></div>
        </div>

        <div class="va-d-grid va-gap-4" style="grid-template-columns:repeat(auto-fill,minmax(min(100%,280px),1fr));">
          <?php if ($totalListings > 0): ?>
            <?php while ($product = $result->fetch_assoc()): ?>
            <article class="va-card va-card--p va-mb-4" style="cursor:pointer;" onclick="window.location.href='produce_details.php?id=<?= (int)$product['id'] ?>'">
              <?php if (!empty($product['image'])): ?>
                <img src="<?= vayuma_market_h($product['image']) ?>" alt="<?= vayuma_market_h($product['produce_name']) ?>" loading="lazy" decoding="async" style="width:100%;height:200px;object-fit:cover;border-radius:var(--va-radius);margin-bottom:var(--va-space-3);background:#edf4ed;">
              <?php else: ?>
                <div style="width:100%;height:200px;border-radius:var(--va-radius);background:#edf4ed;display:flex;align-items:center;justify-content:center;font-size:2rem;margin-bottom:var(--va-space-3);">
                  <?php
                  $cat = strtolower($product['category'] ?? '');
                  echo strpos($cat, 'vegetable') !== false ? '<svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261202#va-icon-vegetables"/></svg>' : (strpos($cat, 'fruit') !== false ? '<svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261202#va-icon-apple"/></svg>' : (strpos($cat, 'livestock') !== false ? '<svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261202#va-icon-cattle"/></svg>' : '<svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261202#va-icon-crops"/></svg>'));
                  ?>
                </div>
              <?php endif; ?>
              <div class="va-d-flex va-justify-between va-items-center va-mb-2">
                <span class="va-badge va-badge--paid va-text-xs">Available</span>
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
              <h3 class="va-text-lg va-font-bold va-text-primary va-mb-2"><?= vayuma_market_h($product['produce_name']) ?></h3>
              <p class="va-text-sm va-text-secondary va-mb-3" style="line-height:1.5;min-height:45px;"><?= vayuma_market_h($product['description'] ?? 'Fresh agricultural produce from a VAYUMA farmer.') ?></p>
              <div class="va-d-grid va-gap-2" style="grid-template-columns:1fr 1fr;border-top:1px solid var(--va-border);padding-top:var(--va-space-3);margin-top:var(--va-space-3);">
                <div>
                  <div class="va-text-xs va-text-muted">Quantity</div>
                  <div class="va-font-semibold va-text-sm"><?= vayuma_market_h($product['quantity']) ?> <?= vayuma_market_h($product['unit']) ?></div>
                </div>
                <div>
                  <div class="va-text-xs va-text-muted">Price</div>
                  <div class="va-font-semibold va-text-sm va-text-primary">KSh <?= number_format((float)$product['price_per_unit'], 2) ?>/<?= vayuma_market_h($product['unit']) ?></div>
                </div>
                <div style="grid-column:1/-1;">
                  <div class="va-text-xs va-text-muted">Location</div>
                  <div class="va-font-semibold va-text-sm"><?= vayuma_market_h($product['location'] ?? 'Location not specified') ?></div>
                </div>
                <div style="grid-column:1/-1;">
                  <div class="va-text-xs va-text-muted">Farmer</div>
                  <div class="va-font-semibold va-text-sm"><?= vayuma_market_h($product['farmer_name'] ?? 'VAYUMA Farmer') ?></div>
                <?php
                  $mktTrust = (string)($product['farmer_verification'] ?? 'unverified');
                  $mktTrustLabel = $mktTrust === 'verified' ? 'Verified' : ($mktTrust === 'pending' ? 'Verification pending' : 'Verification not started');
                  $trust_status = $mktTrust;
                  $trust_label = $mktTrustLabel;
                  require __DIR__ . '/includes/trust_badge.php';
                ?>
                </div>
              </div>
              <a href="produce_details.php?id=<?= (int)$product['id'] ?>" class="va-btn va-btn--primary va-btn--sm va-w-full va-mt-3">View Produce</a>
            </article>
            <?php endwhile; ?>
          <?php else: ?>
            <div class="va-empty">
              <div class="va-empty--icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg?v=20261202#va-icon-crops"/></svg></div>
              <div class="va-empty--title">No produce available yet</div>
              <div class="va-empty--desc">
                <?php if ($search !== '' || $categoryId > 0): ?>
                  We couldn't find any active listings matching your search. Try another search.
                <?php else: ?>
                  Farmers have not listed any produce on VAYUMA yet.
                <?php endif; ?>
              </div>
              <?php if ($currentUserRole === 'farmer'): ?>
                <a href="add_produce.php" class="va-btn va-btn--primary">Add Your First Produce</a>
              <?php else: ?>
                <a href="dashboard.php" class="va-btn va-btn--primary">Go to Dashboard</a>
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
        <?php endif; ?>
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
