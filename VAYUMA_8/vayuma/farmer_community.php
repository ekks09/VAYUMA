<?php
/**
 * VAYUMA — Farmer Community: county & enterprise circles.
 *
 * Farmers are auto-grouped by county and enterprise (lib/farmer_hub_intelligence.php
 * vayuma_fh_ensure_circles) into circles for localized pest/fall-armyworm
 * alerts, rainfall observations, agronomy Q&A, pinned extension advisories
 * and pooled input/machinery group orders. Extension officers can pin
 * seasonal advisories into any circle. All writes are CSRF-checked and
 * membership-checked server-side; missing migration tables degrade to an
 * honest notice, never a fatal page.
 */
session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/farm_workspace.php';
require_once __DIR__ . '/lib/farmer_dashboard.php';
require_once __DIR__ . '/lib/farmer_hub_intelligence.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}
$role = (string)($_SESSION['role'] ?? '');
if (!in_array($role, ['farmer', 'extension_officer'], true)) {
    header('Location: dashboard.php');
    exit;
}
$userId = (int)$_SESSION['user_id'];
$canPin = in_array($role, ['extension_officer', 'admin'], true);
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$commFlash = static function (string $kind) use ($userId): void {
    $_SESSION['comm_flash'] = $kind;
};

$isMember = static function (int $circleId) use ($conn, $userId): bool {
    if ($circleId < 1) return false;
    try {
        $stmt = $conn->prepare('SELECT 1 FROM farmer_circle_members WHERE circle_id = ? AND user_id = ? LIMIT 1');
        if (!$stmt) return false;
        $stmt->bind_param('ii', $circleId, $userId);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_assoc() !== null;
        $stmt->close();
        return $found;
    } catch (Throwable $e) {
        return false;
    }
};

/* ------------------------------------------------------------- POST writes */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string)($_POST['comm_action'] ?? '');
    $circleId = (int)($_POST['circle_id'] ?? 0);
    if (!vayuma_csrf_valid()) {
        $commFlash('error');
        header('Location: farmer_community.php' . ($circleId > 0 ? '?circle=' . $circleId : ''));
        exit;
    }
    try {
        if ($action === 'join' && $circleId > 0) {
            $farmIdJoin = 0;
            try {
                $farmStmt = $conn->prepare('SELECT id FROM farms WHERE user_id = ? AND status = "active" ORDER BY id ASC LIMIT 1');
                if ($farmStmt) {
                    $farmStmt->bind_param('i', $userId);
                    $farmStmt->execute();
                    $farmIdJoin = (int)($farmStmt->get_result()->fetch_assoc()['id'] ?? 0);
                    $farmStmt->close();
                }
            } catch (Throwable $e) {
                $farmIdJoin = 0;
            }
            $stmt = $conn->prepare('INSERT IGNORE INTO farmer_circle_members (circle_id, user_id, farm_id) VALUES (?,?,?)');
            if (!$stmt) throw new RuntimeException('join unavailable');
            $stmt->bind_param('iii', $circleId, $userId, $farmIdJoin);
            $stmt->execute();
            $stmt->close();
            $commFlash('joined');
        } elseif ($action === 'leave' && $circleId > 0) {
            $stmt = $conn->prepare('DELETE FROM farmer_circle_members WHERE circle_id = ? AND user_id = ?');
            if (!$stmt) throw new RuntimeException('leave unavailable');
            $stmt->bind_param('ii', $circleId, $userId);
            $stmt->execute();
            $stmt->close();
            $commFlash('left');
            $circleId = 0;
        } elseif ($action === 'post' && $circleId > 0 && ($canPin || $isMember($circleId))) {
            $kind = (string)($_POST['kind'] ?? 'update');
            if (!in_array($kind, ['update', 'alert', 'question', 'advisory'], true)) $kind = 'update';
            $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 160);
            $body = mb_substr(trim((string)($_POST['body'] ?? '')), 0, 2000);
            $pinned = ($canPin && !empty($_POST['is_pinned'])) ? 1 : 0;
            if ($title === '') throw new RuntimeException('title required');
            $stmt = $conn->prepare('INSERT INTO farmer_circle_posts (circle_id, user_id, kind, title, body, is_pinned) VALUES (?,?,?,?,?,?)');
            if (!$stmt) throw new RuntimeException('post unavailable');
            $stmt->bind_param('iissii', $circleId, $userId, $kind, $title, $body, $pinned);
            $stmt->execute();
            $stmt->close();
            $commFlash('saved');
        } elseif ($action === 'groupbuy' && $circleId > 0 && ($canPin || $isMember($circleId))) {
            $item = mb_substr(trim((string)($_POST['item_name'] ?? '')), 0, 160);
            $qty = isset($_POST['quantity']) && is_numeric($_POST['quantity']) ? (float)$_POST['quantity'] : null;
            $unit = mb_substr(trim((string)($_POST['unit'] ?? '')), 0, 40);
            $price = isset($_POST['target_price']) && is_numeric($_POST['target_price']) ? (float)$_POST['target_price'] : null;
            $closes = trim((string)($_POST['closes_at'] ?? ''));
            $closes = preg_match('/^\d{4}-\d{2}-\d{2}$/', $closes) ? $closes : null;
            if ($item === '') throw new RuntimeException('item required');
            $stmt = $conn->prepare('INSERT INTO farmer_circle_group_buys (circle_id, organizer_id, item_name, quantity, unit, target_price, closes_at) VALUES (?,?,?,?,?,?,?)');
            if (!$stmt) throw new RuntimeException('group buy unavailable');
            $stmt->bind_param('iisddss', $circleId, $userId, $item, $qty, $unit, $price, $closes);
            $stmt->execute();
            $stmt->close();
            $commFlash('saved');
        } elseif ($action === 'close_groupbuy') {
            $buyId = (int)($_POST['groupbuy_id'] ?? 0);
            if ($buyId > 0) {
                if ($canPin) {
                    $stmt = $conn->prepare('UPDATE farmer_circle_group_buys SET status = "closed" WHERE id = ?');
                    $stmt->bind_param('i', $buyId);
                } else {
                    $stmt = $conn->prepare('UPDATE farmer_circle_group_buys SET status = "closed" WHERE id = ? AND organizer_id = ?');
                    $stmt->bind_param('ii', $buyId, $userId);
                }
                if (!$stmt) throw new RuntimeException('close unavailable');
                $stmt->execute();
                $stmt->close();
                $commFlash('saved');
            }
        } else {
            $commFlash('error');
        }
    } catch (Throwable $e) {
        error_log('VAYUMA community write failed: ' . get_class($e));
        $commFlash('error');
    }
    header('Location: farmer_community.php' . ($circleId > 0 ? '?circle=' . $circleId : ''));
    exit;
}

/* ------------------------------------------------------------------- data */
$simpleShellOnly = true;
$showSidebarMenu = true;
$dashboardShell = true;
$showNav = false;
$mobileNav = true;
$fdShell = true;
$bootSkeleton = 'farmer';
$topbarLanguage = 'compact';
$hideNonStaffTopbarEntry = true;
$hideTopbarTrialPill = true;
$showTopbarProfilePill = true;
$pageTitle = 'Farmer Community';
$activePage = basename($_SERVER['PHP_SELF']);
$navGroups = [
    'FARM WORKSPACE' => [
        'Overview' => 'farmer_dashboard.php',
        'My Farms' => 'my_farms.php',
        'Crops & Livestock' => 'crops_enterprises.php',
        'Farm Calendar' => 'calendar.php',
        'Crop Health' => 'crop_health.php',
        'Community' => 'farmer_community.php',
    ],
    'MARKET & FINANCE' => [
        'Marketplace' => 'market_connect.php',
        'List Produce' => 'add_produce.php',
        'Ledger & Cashflow' => 'expenses.php',
        'Gov Schemes' => 'schemes.php',
    ],
    'ACCOUNT & TOOLS' => [
        'VAYUMA TRIX AI' => 'feature_access.php?feature=ai',
        'Climate Guidance' => 'climate.php',
        'Soil Analysis' => 'soil_analysis.php',
        'Farming Score' => 'farming_score.php',
        'Crop Opportunities' => 'crop_opportunities.php',
        'Subscription' => 'subscription.php',
        'Help & Support' => 'help_support.php',
    ],
];
$navLinks = array_merge(...array_values($navGroups));
$hideSidebarSubscriptionBtn = true;

$farms = vayuma_farmer_farms($conn, $userId) ?? [];
$ownedIds = array_map(static fn($f) => (int)$f['id'], $farms);
$farmId = (int)($_GET['farm_id'] ?? 0);
if ($farmId < 1 || !in_array($farmId, $ownedIds, true)) $farmId = $ownedIds[0] ?? 0;
$selectedFarm = null;
foreach ($farms as $f) if ((int)$f['id'] === $farmId) $selectedFarm = $f;
$crops = $farmId > 0 ? vayuma_farm_crops($conn, $farmId) : [];
$loc = null;
if ($farmId > 0) {
    try {
        $locStmt = $conn->prepare('SELECT farm_id, county_id, county_name, sub_county_name, ward_name, village, latitude, longitude, location_source FROM farm_locations WHERE farm_id = ? LIMIT 1');
        if ($locStmt) {
            $locStmt->bind_param('i', $farmId);
            $locStmt->execute();
            $loc = $locStmt->get_result()->fetch_assoc() ?: null;
            $locStmt->close();
        }
    } catch (Throwable $e) {
        $loc = null;
    }
}

$myCircles = [];
$countyCircles = [];
$allCircles = [];
try {
    if ($role === 'farmer' && $selectedFarm) {
        $myCircles = vayuma_fh_ensure_circles($conn, $userId, $selectedFarm, $crops, $loc);
    } elseif ($role === 'farmer') {
        $myCircles = vayuma_fh_my_circles($conn, $userId);
    }
    $county = trim((string)($loc['county_name'] ?? ($selectedFarm['county_name'] ?? '')));
    if ($county !== '') {
        $stmt = $conn->prepare(
            'SELECT c.id, c.county_name, c.enterprise_key, c.enterprise_label, c.name,
                    (SELECT COUNT(*) FROM farmer_circle_members m WHERE m.circle_id = c.id) AS member_count
             FROM farmer_circles c WHERE c.county_name = ? ORDER BY c.enterprise_key = \'general\' DESC, c.name ASC LIMIT 50'
        );
        if ($stmt) {
            $stmt->bind_param('s', $county);
            $stmt->execute();
            $countyCircles = $stmt->get_result()->fetch_all(MYSQLI_ASSOC) ?: [];
            $stmt->close();
        }
    }
    if ($canPin) {
        $stmt = $conn->prepare(
            'SELECT c.id, c.county_name, c.enterprise_key, c.enterprise_label, c.name,
                    (SELECT COUNT(*) FROM farmer_circle_members m WHERE m.circle_id = c.id) AS member_count
             FROM farmer_circles c ORDER BY c.county_name ASC, c.name ASC LIMIT 100'
        );
        if ($stmt) {
            $stmt->execute();
            $allCircles = $stmt->get_result()->fetch_all(MYSQLI_ASSOC) ?: [];
            $stmt->close();
        }
    }
} catch (Throwable $e) {
    error_log('VAYUMA community circles unavailable: ' . get_class($e));
}

$myIds = array_map(static fn($c) => (int)$c['id'], $myCircles);
$activeCircleId = (int)($_GET['circle'] ?? 0);
if ($activeCircleId < 1) $activeCircleId = $myIds[0] ?? ($countyCircles[0]['id'] ?? ($allCircles[0]['id'] ?? 0));
$activeCircle = null;
foreach (array_merge($myCircles, $countyCircles, $allCircles) as $circle) {
    if ((int)$circle['id'] === $activeCircleId) { $activeCircle = $circle; break; }
}
$posts = $activeCircleId > 0 ? vayuma_fh_circle_posts($conn, [$activeCircleId], 20) : [];
$groupBuys = $activeCircleId > 0 ? vayuma_fh_group_buys($conn, [$activeCircleId], 10) : [];
$isMemberActive = $activeCircleId > 0 && ($canPin || $isMember($activeCircleId));
$flash = (string)($_SESSION['comm_flash'] ?? '');
unset($_SESSION['comm_flash']);
$fdLang = vayuma_fd_lang($current_language ?? null);

require_once __DIR__ . '/includes/ui_simple.php';
?>
<link rel="stylesheet" href="assets/css/farmer-dashboard.css?v=11">
<style>
  .comm-grid { display: grid; grid-template-columns: minmax(0, 320px) minmax(0, 1fr); gap: 16px; align-items: start; }
  @media (max-width: 900px) { .comm-grid { grid-template-columns: minmax(0, 1fr); } }
  .comm-card { display: grid; gap: 12px; min-width: 0; }
  .comm-circle { display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 10px 12px; border: 1px solid var(--border-subtle); border-radius: 12px; text-decoration: none; color: inherit; min-width: 0; }
  .comm-circle.is-active { border-color: rgba(16,185,129,.5); background: rgba(16,185,129,.07); }
  .comm-circle strong { overflow-wrap: anywhere; }
  .comm-post { border: 1px solid var(--border-subtle); border-radius: 12px; padding: 12px; display: grid; gap: 4px; min-width: 0; }
  .comm-post.is-pinned { border-color: rgba(16,185,129,.5); background: rgba(16,185,129,.06); }
  .comm-post p { margin: 0; font-size: .875rem; overflow-wrap: anywhere; white-space: pre-wrap; }
  .comm-meta { font-size: .75rem; color: var(--text-muted); display: flex; flex-wrap: wrap; gap: 6px 10px; }
  .comm-tag { font-size: .6875rem; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; color: #047857; }
  .comm-form { display: grid; gap: 10px; }
  .comm-form label { font-size: .8125rem; font-weight: 700; display: grid; gap: 4px; }
  .comm-row { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; }
  .comm-row > * { min-width: 0; }
</style>

<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid" data-va-drawer-until="1023">
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <div class="va-main--content" style="min-width:0;">
      <header class="vy-workspace-bar">
        <div class="vy-workspace-bar__left">
          <h1 class="vy-workspace-bar__title"><?= $h(vayuma_fd_tr('fd_comm_title', $fdLang)) ?></h1>
          <p class="vy-card-sub"><?= $h($county ?? '') ? $h(vayuma_fd_tr('fd_comm_sub', $fdLang)) . ' · ' . $h($county) : $h(vayuma_fd_tr('fd_comm_sub', $fdLang)) ?></p>
        </div>
      </header>

      <?php if ($flash === 'saved'): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg">Saved.</div></div><?php endif; ?>
      <?php if ($flash === 'joined'): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg">You joined the circle.</div></div><?php endif; ?>
      <?php if ($flash === 'left'): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg">You left the circle.</div></div><?php endif; ?>
      <?php if ($flash === 'error'): ?><div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg">That could not be saved. If community tables are missing, ask your administrator to run the December 2026 community migration, then try again.</div></div><?php endif; ?>

      <?php if (!$myCircles && !$countyCircles && !$allCircles): ?>
      <section class="vy-bento-card">
        <h2 class="vy-card-title">Your circles are being prepared</h2>
        <p class="vy-card-copy">County and enterprise circles appear here once your farm location and enterprises are recorded. Add your farm location and a crop or livestock enterprise on the dashboard, then return here.</p>
        <div class="vy-card-actions"><a class="va-btn va-btn--primary va-btn--sm" href="farmer_dashboard.php">Go to dashboard</a></div>
      </section>
      <?php else: ?>
      <div class="comm-grid">
        <div style="display:grid;gap:16px;min-width:0;">
          <section class="vy-bento-card comm-card" aria-label="Your circles">
            <h2 class="vy-card-title">My circles</h2>
            <?php if ($myCircles): foreach ($myCircles as $circle): ?>
            <a class="comm-circle<?= (int)$circle['id'] === $activeCircleId ? ' is-active' : '' ?>" href="farmer_community.php?circle=<?= (int)$circle['id'] ?>">
              <strong><?= $h($circle['name']) ?></strong><span class="tnum"><?= (int)($circle['member_count'] ?? 0) ?></span>
            </a>
            <?php endforeach; else: ?>
            <p class="vy-card-copy">You have not joined a circle yet. County circles appear below.</p>
            <?php endif; ?>
          </section>

          <?php if ($countyCircles): ?>
          <section class="vy-bento-card comm-card" aria-label="County circles">
            <h2 class="vy-card-title"><?= $h($county) ?> circles</h2>
            <?php foreach ($countyCircles as $circle):
              $joined = in_array((int)$circle['id'], $myIds, true); ?>
            <div class="comm-circle<?= (int)$circle['id'] === $activeCircleId ? ' is-active' : '' ?>">
              <a href="farmer_community.php?circle=<?= (int)$circle['id'] ?>" style="color:inherit;text-decoration:none;min-width:0;"><strong><?= $h($circle['name']) ?></strong></a>
              <?php if ($joined): ?>
              <form method="post" action="farmer_community.php"><?= vayuma_csrf_field() ?><input type="hidden" name="comm_action" value="leave"><input type="hidden" name="circle_id" value="<?= (int)$circle['id'] ?>"><button type="submit" class="va-btn va-btn--outline va-btn--sm">Leave</button></form>
              <?php else: ?>
              <form method="post" action="farmer_community.php"><?= vayuma_csrf_field() ?><input type="hidden" name="comm_action" value="join"><input type="hidden" name="circle_id" value="<?= (int)$circle['id'] ?>"><button type="submit" class="va-btn va-btn--primary va-btn--sm">Join</button></form>
              <?php endif; ?>
            </div>
            <?php endforeach; ?>
          </section>
          <?php endif; ?>

          <?php if ($canPin && $allCircles): ?>
          <section class="vy-bento-card comm-card" aria-label="All circles">
            <h2 class="vy-card-title">All circles (extension view)</h2>
            <?php foreach ($allCircles as $circle): ?>
            <a class="comm-circle<?= (int)$circle['id'] === $activeCircleId ? ' is-active' : '' ?>" href="farmer_community.php?circle=<?= (int)$circle['id'] ?>"><strong><?= $h($circle['name']) ?></strong><span class="tnum"><?= (int)($circle['member_count'] ?? 0) ?></span></a>
            <?php endforeach; ?>
          </section>
          <?php endif; ?>
        </div>

        <div style="display:grid;gap:16px;min-width:0;">
          <?php if ($activeCircle): ?>
          <section class="vy-bento-card comm-card" aria-labelledby="comm-active-title">
            <h2 class="vy-card-title" id="comm-active-title"><?= $h($activeCircle['name']) ?></h2>
            <?php if ($posts): foreach ($posts as $post): ?>
            <article class="comm-post<?= !empty($post['is_pinned']) ? ' is-pinned' : '' ?>">
              <div class="comm-meta">
                <?php if (!empty($post['is_pinned'])): ?><span class="comm-tag"><?= $h(vayuma_fd_tr('fd_comm_pinned', $fdLang)) ?></span><?php endif; ?>
                <span class="comm-tag"><?= $h(ucfirst((string)($post['kind'] ?? 'update'))) ?></span>
                <span><?= $h((string)($post['author_name'] ?? 'Member')) ?></span>
                <time><?= $h((string)($post['created_at'] ?? '')) ?></time>
              </div>
              <strong><?= $h($post['title']) ?></strong>
              <?php if (trim((string)($post['body'] ?? '')) !== ''): ?><p><?= $h($post['body']) ?></p><?php endif; ?>
            </article>
            <?php endforeach; else: ?>
            <p class="vy-card-copy">No posts yet. Share the first rainfall note, pest alert or question with this circle.</p>
            <?php endif; ?>
          </section>

          <section class="vy-bento-card comm-card" aria-label="Group orders">
            <h2 class="vy-card-title">Group orders & machinery sharing</h2>
            <?php if ($groupBuys): foreach ($groupBuys as $buy): ?>
            <article class="comm-post">
              <div class="comm-meta"><span class="comm-tag"><?= $h(vayuma_fd_tr('fd_comm_groupbuy', $fdLang)) ?></span>
                <?php if (!empty($buy['closes_at'])): ?><span>Closes <?= $h((string)$buy['closes_at']) ?></span><?php endif; ?></div>
              <strong><?= $h($buy['item_name']) ?></strong>
              <p><?php
                $bits = [];
                if (isset($buy['quantity']) && $buy['quantity'] !== null && $buy['quantity'] !== '') $bits[] = rtrim(rtrim((string)(float)$buy['quantity'], '0'), '.') . ' ' . (string)($buy['unit'] ?? '');
                if (isset($buy['target_price']) && $buy['target_price'] !== null && $buy['target_price'] !== '') $bits[] = 'Target KSh ' . number_format((float)$buy['target_price'], 0);
                echo $h(implode(' · ', $bits));
              ?></p>
              <?php if ($canPin || (int)($buy['organizer_id'] ?? 0) === $userId): ?>
              <form method="post" action="farmer_community.php"><?= vayuma_csrf_field() ?><input type="hidden" name="comm_action" value="close_groupbuy"><input type="hidden" name="circle_id" value="<?= $activeCircleId ?>"><input type="hidden" name="groupbuy_id" value="<?= (int)$buy['id'] ?>"><button type="submit" class="va-btn va-btn--outline va-btn--sm">Close order</button></form>
              <?php endif; ?>
            </article>
            <?php endforeach; else: ?>
            <p class="vy-card-copy">No open group orders. Pool a seed or fertilizer order, or book a shared tractor, sheller or sprayer below.</p>
            <?php endif; ?>
          </section>

          <?php if ($isMemberActive): ?>
          <section class="vy-bento-card comm-card" aria-label="Share with this circle">
            <h2 class="vy-card-title">Share with this circle</h2>
            <form method="post" action="farmer_community.php" class="comm-form">
              <?= vayuma_csrf_field() ?>
              <input type="hidden" name="comm_action" value="post">
              <input type="hidden" name="circle_id" value="<?= $activeCircleId ?>">
              <div class="comm-row">
                <label>Type
                  <select name="kind" class="vy-input vy-input--select">
                    <option value="update">Rainfall / field update</option>
                    <option value="alert">Pest or disease alert</option>
                    <option value="question">Question for the circle</option>
                    <?php if ($canPin): ?><option value="advisory">Extension advisory</option><?php endif; ?>
                  </select>
                </label>
                <?php if ($canPin): ?>
                <label style="display:inline-flex;flex-direction:row;align-items:center;gap:6px;"><input type="checkbox" name="is_pinned" value="1"> Pin advisory</label>
                <?php endif; ?>
              </div>
              <label>Title<input type="text" name="title" maxlength="160" required class="vy-input" placeholder="e.g. Fall armyworm seen in maize at Ruiru"></label>
              <label>Details<textarea name="body" rows="4" maxlength="2000" class="vy-input" placeholder="What did you observe? Which ward, which crop stage, what did you do?"></textarea></label>
              <div><button type="submit" class="va-btn va-btn--primary va-btn--sm">Post to circle</button></div>
            </form>
          </section>

          <section class="vy-bento-card comm-card" aria-label="Start a group order">
            <h2 class="vy-card-title">Start a group order</h2>
            <form method="post" action="farmer_community.php" class="comm-form">
              <?= vayuma_csrf_field() ?>
              <input type="hidden" name="comm_action" value="groupbuy">
              <input type="hidden" name="circle_id" value="<?= $activeCircleId ?>">
              <label>Item (seed, fertilizer, tractor hire…)<input type="text" name="item_name" maxlength="160" required class="vy-input" placeholder="e.g. Certified maize seed — 50kg bags"></label>
              <div class="comm-row">
                <label>Quantity<input type="text" name="quantity" inputmode="decimal" class="vy-input" placeholder="20"></label>
                <label>Unit<input type="text" name="unit" maxlength="40" class="vy-input" placeholder="bags / acres / hours"></label>
                <label>Target price (KSh, optional)<input type="text" name="target_price" inputmode="decimal" class="vy-input" placeholder="3200"></label>
                <label>Closes on<input type="date" name="closes_at" class="vy-input"></label>
              </div>
              <div><button type="submit" class="va-btn va-btn--outline va-btn--sm">Open group order</button></div>
            </form>
          </section>
          <?php else: ?>
          <section class="vy-bento-card comm-card">
            <p class="vy-card-copy">Join this circle to read and post. County circles meet farmers in your ward with the same enterprises.</p>
          </section>
          <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
      <?php endif; ?>

      <footer class="vy-dash-footer" role="contentinfo">
        <p class="vy-dash-footer__copy">&copy; 2026 VAYUMA TRIX &middot; Agritech Innovations Kenya</p>
      </footer>
    </div>
  </div>
</main>
<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
