<?php
/**
 * VAYUMA — Farmer Dashboard (clean design).
 */
session_start();
require_once __DIR__ . '/includes/language.php';
$simpleShellOnly = true;
$showSidebarMenu = true;
$dashboardShell = true;
$showNav = false;
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/subscription_guard.php';
require_once __DIR__ . '/includes/subscription_banner.php';
require_once __DIR__ . '/includes/farm_workspace.php';

if (!isset($_SESSION["user_id"]) || $_SESSION["logged_in"] !== true) {
    header("Location: login.php");
    exit;
}
if (!isset($_SESSION["role"]) || $_SESSION["role"] !== "farmer") {
    header("Location: dashboard.php");
    exit;
}

$userId = (int)$_SESSION["user_id"];
$full_name = $_SESSION["full_name"] ?? "Farmer";
$userRole = (string)$_SESSION["role"];
$activePage = basename($_SERVER['PHP_SELF']);

$navLinks = [
    'Overview' => 'farmer_dashboard.php',
    'My Farms' => 'my_farms.php',
    'Farm Calendar' => 'calendar.php',
    'Crops & Enterprises' => 'crops_enterprises.php',
    'Farm Profile' => 'farm.php',
    'Agricultural Services' => 'services.php',
    'Help & Support' => 'help_support.php',
    'Profile & Settings' => 'profile.php?return_to=farmer_dashboard.php',
];

// ── Category stats for farmer tabs ──
$categoryStats = [];
$totalListings = 0;
try {
$stmt = $conn->prepare(
    'SELECT pc.id, pc.name, pc.color_hex, pc.slug, COUNT(pl.id) AS listing_count
     FROM produce_categories pc
     LEFT JOIN produce_listings pl ON pl.category_id = pc.id AND pl.farmer_id = ? AND pl.status = "available"
     WHERE pc.is_active = 1
     GROUP BY pc.id
     ORDER BY pc.sort_order ASC, pc.name ASC'
);
if (!$stmt) throw new RuntimeException('Category prepare failed');
$stmt->bind_param('i', $userId);
if (!$stmt->execute()) throw new RuntimeException('Category query failed');
$catResult = $stmt->get_result();
if (!$catResult) throw new RuntimeException('Category results unavailable');
while ($row = $catResult->fetch_assoc()) {
    $categoryStats[] = $row;
    $totalListings += (int)($row['listing_count'] ?? 0);
}
$stmt->close();

} catch (Throwable $e) { error_log('Farmer listing metrics unavailable: '.$e->getMessage()); $categoryStats=[]; $totalListings=null; }

require_once __DIR__ . '/includes/ui_simple.php';

/* ---------- Workspace data (real records only) ---------- */
$farms = vayuma_farmer_farms($conn, $userId);
$dbFailed = $farms === null;
$farms = $farms ?? [];
$ownedIds = array_map(static fn($f) => (int)$f['id'], $farms);

$farmId = (int)($_GET['farm_id'] ?? 0);
if ($farmId < 1 || !in_array($farmId, $ownedIds, true)) $farmId = (int)($_SESSION['fw_farm_id'] ?? 0);
if ($farmId < 1 || !in_array($farmId, $ownedIds, true)) $farmId = $ownedIds[0] ?? 0;
if ($farmId > 0) $_SESSION['fw_farm_id'] = $farmId;
$selectedFarm = null;
foreach ($farms as $f) if ((int)$f['id'] === $farmId) $selectedFarm = $f;

$crops = $farmId > 0 ? vayuma_farm_crops($conn, $farmId) : [];
$progress = null;
try {
    $stmt = $conn->prepare('SELECT current_step, identity_done, location_done, baseline_done, review_done, active_farm_id, agronomic_consent_at FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $userId); $stmt->execute();
        $progress = $stmt->get_result()->fetch_assoc() ?: null; $stmt->close();
    }
} catch (Throwable $e) { $progress = null; }
$completeness = $selectedFarm ? vayuma_farm_completeness($selectedFarm, null, [], $progress) : null;
/* Recompute with the real location row for the selected farm. */
if ($selectedFarm) {
    try {
        $locStmt = $conn->prepare('SELECT farm_id, county_id, county_name, sub_county_name, ward_name, village, location_source FROM farm_locations WHERE farm_id=? LIMIT 1');
        if ($locStmt) {
            $locStmt->bind_param('i', $farmId); $locStmt->execute();
            $selLoc = $locStmt->get_result()->fetch_assoc() ?: null; $locStmt->close();
            $completeness = vayuma_farm_completeness($selectedFarm, $selLoc, $crops, $progress);
        }
    } catch (Throwable $e) { /* completeness stays partial rather than lying */ }
}
$activities = vayuma_recent_farm_activities($conn, $userId, 8);
$greetName = trim($full_name) !== '' ? $full_name : 'there';
?>

<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php if ($userId > 0): ?>
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>
    <?php endif; ?>

    <div class="va-main--content" style="min-width:0;">
      <link rel="stylesheet" href="frontend/css/farm-workspace.css?v=1">

      <nav class="fw-subnav" aria-label="Workspace sections">
        <a href="farmer_dashboard.php" aria-current="page">Overview</a>
        <a href="my_farms.php">My Farms</a>
        <a href="crops_enterprises.php">Crops &amp; Enterprises</a>
        <a href="farm.php">Farm Profile</a>
        <a href="services.php">Services</a>
        <a href="help_support.php">Help</a>
        <a href="profile.php?return_to=farmer_dashboard.php">Settings</a>
      </nav>

      <?php echo render_subscription_banner($conn, $userId); ?>

      <header class="fw-header va-mb-4">
        <h1 class="fw-greet">Good day, <?= htmlspecialchars($greetName, ENT_QUOTES, 'UTF-8') ?></h1>
        <p class="fw-greet-sub">This is your farm workspace. Your farms, what you grow, and the VAYUMA services for your account — all in one place.</p>
        <div class="fw-headerrow">
          <?php if (count($farms) > 1): ?>
          <form method="GET" action="farmer_dashboard.php" class="fw-farmselect">
            <label for="fwFarmSelect">Selected farm</label>
            <select id="fwFarmSelect" name="farm_id" data-base="farmer_dashboard.php">
              <?php foreach ($farms as $f): ?>
              <option value="<?= (int)$f['id'] ?>" <?= (int)$f['id'] === $farmId ? 'selected' : '' ?>><?= htmlspecialchars((string)$f['farm_name'], ENT_QUOTES, 'UTF-8') ?></option>
              <?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="va-btn va-btn--outline va-btn--sm">Switch</button></noscript>
          </form>
          <?php endif; ?>
          <a class="va-btn va-btn--outline va-btn--sm" href="farm_setup.php?step=identity&intent=new">+ Add another farm</a>
        </div>
      </header>

      <?php if ($dbFailed): ?>
        <div class="fw-errorbox va-mb-6" role="alert">
          We could not load your farm information right now. Check your connection and <a href="farmer_dashboard.php" style="color:inherit;">refresh</a> — your records are safe on the server.
        </div>
      <?php elseif (!$farms): ?>
        <div class="fw-empty va-mb-6">
          <h3>Welcome — start by registering your farm</h3>
          <p>Your farm record powers VAYUMA's guidance, planning and market tools. Setup takes about three minutes and saves at every step, so you can come back anytime.</p>
          <a class="va-btn va-btn--primary" href="farm_setup.php?step=identity&start=1">Start farm setup →</a>
        </div>
      <?php else: ?>

        <?php /* ---- Finish-setup nudge (real onboarding state) ---- */
        if ($progress && !(int)$progress['review_done']): ?>
        <div class="va-section va-mb-4" style="border:1px solid #bcd9c6;background:#f2fbf5;border-radius:14px;padding:16px 18px;">
          <div class="va-d-flex va-justify-between va-items-center" style="gap:12px;flex-wrap:wrap;">
            <div>
              <strong style="color:#173D2A;">Finish setting up your farm</strong>
              <p class="va-section--sub" style="margin:4px 0 0;">Your progress is saved — continue where you left off.</p>
            </div>
            <a href="farm_setup.php" class="va-btn va-btn--primary va-btn--sm">Continue farm setup →</a>
          </div>
        </div>
        <?php endif; ?>

        <?php if ($selectedFarm): ?>
        <section class="fw-section">
          <div class="fw-section--head">
            <div>
              <h2><?= htmlspecialchars((string)$selectedFarm['farm_name'], ENT_QUOTES, 'UTF-8') ?></h2>
              <p><?= count($farms) > 1 ? 'Selected farm' : 'Your farm' ?> — open it for the full profile.</p>
            </div>
            <a class="fw-more" href="farm.php?id=<?= $farmId ?>">Open farm →</a>
          </div>
          <div class="fw-focus">
            <dl class="fw-focus--grid">
              <div><dt>Location</dt><dd><?= htmlspecialchars((string)($selectedFarm['county_name'] ?? ($selectedFarm['village'] ?? 'Not set')), ENT_QUOTES, 'UTF-8') ?><?= ($selectedFarm['location_source'] ?? '') === 'manual' ? ' <em style="font-size:11px;color:#6d5310;">(manual entry)</em>' : '' ?></dd></div>
              <div><dt>Size</dt><dd><?= $selectedFarm['farm_size'] !== null ? htmlspecialchars(rtrim(rtrim((string)$selectedFarm['farm_size'], '0'), '.') . ' ' . (string)$selectedFarm['farm_size_unit'], ENT_QUOTES, 'UTF-8') : 'Not set' ?></dd></div>
              <div><dt>Tenure</dt><dd><?= htmlspecialchars((string)($selectedFarm['land_tenure'] ?? 'Not set'), ENT_QUOTES, 'UTF-8') ?></dd></div>
              <div><dt>Enterprises</dt><dd><?= (int)$selectedFarm['crop_count'] ?> recorded</dd></div>
              <div><dt>Main</dt><dd><?= $selectedFarm['primary_crop'] ? htmlspecialchars((string)$selectedFarm['primary_crop'], ENT_QUOTES, 'UTF-8') : 'Not set' ?></dd></div>
            </dl>
            <div class="fw-focus--actions">
              <a class="va-btn va-btn--outline va-btn--sm" href="farm_edit.php?id=<?= $farmId ?>">Update farm details</a>
              <a class="va-btn va-btn--outline va-btn--sm" href="crops_enterprises.php?farm_id=<?= $farmId ?>">Manage crops &amp; enterprises</a>
            </div>
          </div>
        </section>

        <?php if ($completeness): ?>
        <section class="fw-section">
          <div class="fw-section--head">
            <div><h2>Farm profile completeness</h2><p>What is recorded for <?= htmlspecialchars((string)$selectedFarm['farm_name'], ENT_QUOTES, 'UTF-8') ?> — not a farm performance score.</p></div>
          </div>
          <div class="fw-complete">
            <div class="fw-complete--top">
              <strong><?= $completeness['done_count'] ?> of <?= $completeness['total'] ?> records complete</strong>
              <span class="fw-complete--pct"><?= $completeness['percent'] ?>%</span>
            </div>
            <div class="fw-bar" role="img" aria-label="Profile completeness: <?= $completeness['percent'] ?> percent"><span style="width:<?= $completeness['percent'] ?>%;"></span></div>
            <ul class="fw-checklist">
              <?php foreach ($completeness['items'] as $item): ?>
              <li class="<?= $item['done'] ? 'is-done' : 'is-todo' ?>">
                <span class="fw-dot" aria-hidden="true"><?= $item['done'] ? '✓' : '!' ?></span>
                <span><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></span>
                <?php if (!$item['done']): ?><a href="<?= htmlspecialchars($item['href'], ENT_QUOTES, 'UTF-8') ?>">Complete →</a><?php endif; ?>
              </li>
              <?php endforeach; ?>
            </ul>
          </div>
        </section>
        <?php endif; ?>

        <?php if (count($farms) > 1): ?>
        <section class="fw-section">
          <div class="fw-section--head"><div><h2>All my farms</h2></div><a class="fw-more" href="my_farms.php">Manage farms →</a></div>
          <div class="fw-farmgrid">
            <?php foreach ($farms as $f): ?>
            <a class="fw-farmcard" href="farmer_dashboard.php?farm_id=<?= (int)$f['id'] ?>">
              <div class="fw-farmcard--head">
                <strong><?= htmlspecialchars((string)$f['farm_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                <?php if ((int)$f['id'] === $farmId): ?><span class="fw-tag">Selected</span><?php endif; ?>
              </div>
              <p class="fw-farmcard--meta">
                <?= $f['farm_size'] !== null ? htmlspecialchars(rtrim(rtrim((string)$f['farm_size'], '0'), '.') . ' ' . (string)$f['farm_size_unit'], ENT_QUOTES, 'UTF-8') . ' · ' : '' ?>
                <?= htmlspecialchars((string)($f['county_name'] ?? 'Location not set'), ENT_QUOTES, 'UTF-8') ?> · <?= (int)$f['crop_count'] ?> enterprises
              </p>
            </a>
            <?php endforeach; ?>
          </div>
        </section>
        <?php endif; ?>

        <section class="fw-section">
          <div class="fw-section--head">
            <div><h2>Enterprises on <?= htmlspecialchars((string)$selectedFarm['farm_name'], ENT_QUOTES, 'UTF-8') ?></h2><p>From your farm records — nothing is estimated here.</p></div>
            <a class="fw-more" href="crops_enterprises.php?farm_id=<?= $farmId ?>">Manage →</a>
          </div>
          <?php if (!$crops): ?>
            <div class="fw-empty">
              <h3>No enterprises recorded yet</h3>
              <p>Add your main crop or livestock so recommendations and market matching fit what you actually grow.</p>
              <a class="va-btn va-btn--primary va-btn--sm" href="crops_enterprises.php?farm_id=<?= $farmId ?>&add=1">Add an enterprise →</a>
            </div>
          <?php else: ?>
          <div class="fw-entlist">
            <?php $shown = 0; foreach ($crops as $c): if ($shown >= 6) break; $shown++; ?>
            <div class="fw-ent">
              <span class="fw-ent--icon"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg#va-icon-<?= htmlspecialchars(vayuma_enterprise_icon((string)$c['crop_name'], (string)$c['crop_category']), ENT_QUOTES, 'UTF-8') ?>"/></svg></span>
              <div class="fw-ent--body">
                <strong><?= htmlspecialchars((string)$c['crop_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                <span>
                  <?= $c['crop_category'] === 'livestock' ? 'Livestock' : ($c['production_type'] === 'perennial' ? 'Perennial crop' : 'Seasonal crop') ?>
                  <?= !empty($c['planting_date']) ? ' · planted ' . htmlspecialchars((string)$c['planting_date'], ENT_QUOTES, 'UTF-8') : '' ?>
                  <?= !empty($c['establishment_date']) ? ' · established ' . htmlspecialchars((string)$c['establishment_date'], ENT_QUOTES, 'UTF-8') : '' ?>
                </span>
              </div>
              <span class="fw-ent--side"><?= (int)$c['is_primary'] === 1 ? '<span class="fw-tag">Main</span>' : '' ?></span>
            </div>
            <?php endforeach; ?>
            <?php if (count($crops) > 6): ?><a class="fw-more" style="font-size:13px;font-weight:700;color:var(--va-primary);text-decoration:none;" href="crops_enterprises.php?farm_id=<?= $farmId ?>">View all <?= count($crops) ?> enterprises →</a><?php endif; ?>
          </div>
          <?php endif; ?>
        </section>
        <?php endif; ?>

        <section class="fw-section">
          <div class="fw-section--head"><div><h2>Quick actions</h2></div></div>
          <div class="fw-quick">
            <a href="farm_setup.php?step=identity&intent=new"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg#va-icon-crops"/></svg> Add a farm</a>
            <a href="my_farms.php"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg#va-icon-dashboard"/></svg> View my farms</a>
            <?php if ($farmId > 0): ?><a href="farm_edit.php?id=<?= $farmId ?>"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg#va-icon-soil"/></svg> Update farm details</a><?php endif; ?>
            <a href="crops_enterprises.php<?= $farmId > 0 ? '?farm_id=' . $farmId : '' ?>"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg#va-icon-maize"/></svg> Manage crops &amp; enterprises</a>
            <a href="services.php"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg#va-icon-agricultural-services"/></svg> Explore agricultural services</a>
          </div>
        </section>

        <section class="fw-section">
          <div class="fw-section--head">
            <div><h2>Recent farm activity</h2><p>Records of real changes you made to your farms.</p></div>
            <a class="fw-more" href="help_support.php#coming">What's coming →</a>
          </div>
          <?php if (!$activities): ?>
            <div class="fw-empty">
              <h3>No farm activity recorded yet</h3>
              <p>Activity tracking becomes available through the upcoming operational tools. Changes you make here — like updating farm details or enterprises — will appear here.</p>
            </div>
          <?php else: ?>
          <ul class="fw-activity">
            <?php foreach ($activities as $a): ?>
            <li>
              <strong><?= htmlspecialchars(vayuma_activity_label((string)$a['activity_type']), ENT_QUOTES, 'UTF-8') ?></strong>
              <?php if ($a['description']): ?><span><?= htmlspecialchars((string)$a['description'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
              <time><?= htmlspecialchars(date('j M Y', strtotime((string)$a['created_at'])), ENT_QUOTES, 'UTF-8') ?></time>
            </li>
            <?php endforeach; ?>
          </ul>
          <?php endif; ?>
        </section>
      <?php endif; ?>

      <section class="farmer-services-note va-mb-6" aria-label="Service availability">
        <strong>More ways to get help</strong>
        <p>Voice support and SMS / USSD are not available yet. You can use VAYUMA TRIX AI Support when enabled.</p>
        <a href="feature_access.php?feature=ai">Open the text assistant →</a>
      </section>

      <!-- Produce Category Tabs (real listing counts) -->
      <?php if (!empty($categoryStats)): ?>
      <div class="va-section va-mb-6">
        <h2 class="va-section--title">Your Produce by Category</h2>
        <p class="va-text-muted va-text-sm">Click a category to view listings in that category.</p>
      </div>
      <div class="va-d-grid va-gap-3 va-mb-6" style="grid-template-columns:repeat(auto-fill,minmax(200px,1fr));">
        <?php foreach ($categoryStats as $catStat): ?>
        <a href="market_connect.php?category_id=<?= (int)$catStat['id'] ?>" class="va-btn va-btn--outline va-btn--sm va-w-full" style="text-align:left;position:relative;overflow:hidden;">
          <div class="va-d-flex va-justify-between va-items-center va-mb-2">
            <div class="va-font-semibold va-text-primary"><?= h($catStat['name']) ?></div>
            <span class="va-badge va-badge--paid va-text-xs" style="background:<?= h($catStat['color_hex'] ?? '#087d42') ?>;"><?= (int)($catStat['listing_count'] ?? 0) ?></span>
          </div>
          <div class="va-text-xs va-text-muted">Manage your <?= h(strtolower($catStat['name'])) ?> listings</div>
        </a>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

    </div>
  </div>
</main>

<div class="va-netstatus" id="vaNetStatus" role="status" aria-live="polite"></div>
<script src="frontend/js/farm-workspace.js?v=1" defer></script>
<?php require __DIR__ . '/includes/recommendations_drawer.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
