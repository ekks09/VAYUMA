<?php
/** VAYUMA Phase 4 — Marketplace map browse.
 *
 * CSS-only county/ward browse: no JS map library. Farmers list produce by
 * county; buyers can filter by county / sub-county / ward and see what's
 * available near them. Reuses vayuma_kenya_counties_static() and the
 * administrative_units catalogue already used by farm_setup.php.
 *
 * Steps:
 *   1. Pick a county (or "All counties")
 *   2. Optionally narrow by sub-county / ward
 *   3. See available listings in that area
 *
 * Listings come from produce_listings (already exists). No new tables.
 */

session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/farm_setup_catalogue.php';
require_once __DIR__ . '/lib/ratings.php';

$simpleShellOnly = true;
$showSidebarMenu = isset($_SESSION['user_id']) && ($_SESSION['logged_in'] ?? false) === true;
$dashboardShell = $showSidebarMenu;
$showNav = false;
require_once __DIR__ . '/includes/ui_simple.php';

$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$currentRole = strtolower(trim($_SESSION['role'] ?? ''));

$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

/* ---------- filters ---------- */
$countyFilter = (string)($_GET['county'] ?? '');
$subCountyFilter = (string)($_GET['sub_county'] ?? '');
$wardFilter = (string)($_GET['ward'] ?? '');
$search = (string)($_GET['search'] ?? '');

/* ---------- counties ---------- */
$countiesStatic = vayuma_kenya_counties_static();

/* ---------- sub-counties / wards for the selected county (catalogue) ---------- */
$subCounties = [];
$wards = [];
if ($countyFilter !== '') {
    try {
        $stmt = $conn->prepare(
            'SELECT id, name, unit_type, parent_id FROM administrative_units
             WHERE unit_type IN ("sub_county","ward") AND is_active=1
             ORDER BY name ASC'
        );
        if ($stmt) {
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                if ((string)$r['unit_type'] === 'sub_county') {
                    $subCounties[] = $r;
                } else {
                    $wards[] = $r;
                }
            }
            $stmt->close();
        }
    } catch (Throwable $e) {
        error_log('VAYUMA map location catalogue unavailable: ' . $e->getMessage());
    }
}

/* ---------- listings query ---------- */
$sql = "
    SELECT pl.id, pl.farmer_id, pl.produce_name, pl.category, pl.quantity,
           pl.unit, pl.price_per_unit, pl.location, pl.harvest_date,
           pl.image, pl.status, pl.created_at,
           u.full_name AS farmer_name, sp.verification_status AS farmer_verification
    FROM produce_listings pl
    LEFT JOIN users u ON pl.farmer_id = u.id
    LEFT JOIN stakeholder_profiles sp ON sp.user_id = pl.farmer_id
    WHERE pl.status = 'available'
";
$params = [];
$types = '';

if ($countyFilter !== '') {
    $sql .= ' AND pl.location LIKE ?';
    $st = '%' . $countyFilter . '%';
    $params[] = $st; $types .= 's';
}
if ($subCountyFilter !== '') {
    $sql .= ' AND pl.location LIKE ?';
    $st = '%' . $subCountyFilter . '%';
    $params[] = $st; $types .= 's';
}
if ($wardFilter !== '') {
    $sql .= ' AND pl.location LIKE ?';
    $st = '%' . $wardFilter . '%';
    $params[] = $st; $types .= 's';
}
if ($search !== '') {
    $sql .= ' AND (pl.produce_name LIKE ? OR pl.category LIKE ?)';
    $st = '%' . $search . '%';
    $params[] = $st; $params[] = $st; $types .= 'ss';
}
$sql .= ' ORDER BY pl.created_at DESC LIMIT 60';

$listings = [];
try {
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        if ($params) $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) $listings[] = $row;
        $stmt->close();
    }
} catch (Throwable $e) {
    error_log('VAYUMA map listings unavailable: ' . $e->getMessage());
}

$arrowSvg = '<svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';
$starSvg = '<svg class="vy-rating__star vy-rating__star--filled" viewBox="0 0 24 24" width="16" height="16" fill="currentColor" aria-hidden="true"><path d="M12 .587l3.668 7.568 8.332 1.151-6.064 5.828 1.48 8.279-7.416-3.967-7.416 3.967 1.48-8.279-6.064-5.828 8.332-1.151z"/></svg>';

?>
<!DOCTYPE html>
<html lang="<?= $h(vayuma_html_lang() ?? 'en') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <title><?= $h(t('market_map_title', 'Market Map')) ?> | VAYUMA TRIX</title>
    <?php require __DIR__ . '/includes/pwa.php'; ?>
    <style>
        .mm-page { max-width: 480px; margin: 0 auto; padding: 0 16px 96px; min-width: 0; }
        .mm-header { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin: 0 0 24px; }
        .mm-brand { display: inline-flex; align-items: center; gap: 8px; text-decoration: none; color: var(--text-primary); font-weight: 800; font-size: 1.125rem; }
        .mm-brand svg { width: 24px; height: 24px; flex: none; color: var(--accent-emerald); }
        .mm-exit { color: var(--text-secondary); text-decoration: none; font-size: 0.875rem; }
        .mm-exit:hover { color: var(--text-primary); text-decoration: underline; text-underline-offset: 3px; }
        .mm-card { display: grid; gap: 16px; min-width: 0; padding: 20px; background: var(--bg-surface); border: 1px solid var(--edge); border-top-color: var(--edge-top); border-left-color: var(--edge-left); border-radius: var(--radius-outer); color: var(--text-primary); }
        .mm-card h1 { margin: 0 0 8px; font-size: 1.25rem; font-weight: 800; letter-spacing: -0.01em; color: var(--text-primary); }
        .mm-lead { margin: 0; font-size: 0.875rem; line-height: 1.5; color: var(--text-secondary); }
        .mm-actions { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 4px; }
        .mm-btn-back { flex: 1 1 0; min-height: 44px; padding: 0 16px; border-radius: var(--radius-control); border: 1px solid var(--edge-strong); background: var(--bg-surface-elevated); color: var(--text-primary); font-family: inherit; font-weight: 700; font-size: 0.875rem; text-decoration: none; text-align: center; cursor: pointer; }
        .mm-btn-back:hover { border-color: var(--accent-emerald); }
        .mm-btn-next { flex: 1 1 0; min-height: 44px; padding: 0 24px; border-radius: var(--radius-control); border: 1px solid transparent; background: var(--accent-emerald); color: var(--accent-emerald-ink); font-family: inherit; font-weight: 700; font-size: 0.875rem; text-decoration: none; text-align: center; cursor: pointer; box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.25); }
        .mm-btn-next:hover { background: #34D399; }
        @media (max-width: 420px) {
            .mm-page { padding: 0 12px 80px; }
            .mm-card { padding: 16px; }
            .mm-actions { flex-direction: column; }
            .mm-btn-back, .mm-btn-next { flex: none; width: 100%; }
        }
    </style>
<body class="va-page">
    <div class="mm-page">
        <header class="mm-header">
            <a class="mm-brand" href="market_connect.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/><path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/></svg>
                <span>VAYUMA TRIX</span>
            </a>
            <a class="mm-exit" href="market_connect.php">Listings <?= $arrowSvg ?></a>
        </header>

        <section class="mm-card">
            <h1><?= $h(t('market_map_heading', 'Find produce near you')) ?></h1>
            <p class="mm-lead"><?= $h(t('market_map_lead', 'Browse available produce by county, sub-county and ward.')) ?></p>

            <!-- Filters -->
            <form method="GET" action="market_map.php" class="vy-map-controls">
                <div class="vy-map-control">
                    <label for="mapCounty"><?= $h(t('market_map_county', 'County')) ?></label>
                    <select id="mapCounty" name="county">
                        <option value=""><?= $h(t('market_map_all_counties', 'All counties')) ?></option>
                        <?php foreach ($countiesStatic as $c): ?>
                        <option value="<?= $h($c) ?>" <?= $countyFilter === $c ? 'selected' : '' ?>><?= $h($c) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="vy-map-control">
                    <label for="mapSubCounty"><?= $h(t('market_map_sub_county', 'Sub-county')) ?></label>
                    <select id="mapSubCounty" name="sub_county">
                        <option value=""><?= $h(t('market_map_any_sub_county', 'Any sub-county')) ?></option>
                        <?php foreach ($subCounties as $sc): ?>
                        <option value="<?= $h($sc['name']) ?>" <?= $subCountyFilter === $sc['name'] ? 'selected' : '' ?>><?= $h($sc['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="vy-map-control">
                    <label for="mapWard"><?= $h(t('market_map_ward', 'Ward')) ?></label>
                    <select id="mapWard" name="ward">
                        <option value=""><?= $h(t('market_map_any_ward', 'Any ward')) ?></option>
                        <?php foreach ($wards as $w): ?>
                        <option value="<?= $h($w['name']) ?>" <?= $wardFilter === $w['name'] ? 'selected' : '' ?>><?= $h($w['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="vy-map-control">
                    <label for="mapSearch"><?= $h(t('market_map_search', 'Search produce')) ?></label>
                    <input id="mapSearch" name="search" type="text" placeholder="<?= $h(t('market_map_search_placeholder', 'maize, beans, tomatoes...')) ?>" value="<?= $h($search) ?>">
                </div>
                <div class="mm-actions" style="margin-top:8px;">
                    <button type="submit" class="mm-btn-next"><?= $h(t('market_map_browse', 'Browse')) ?> <?= $arrowSvg ?></button>
                    <?php if ($countyFilter !== '' || $subCountyFilter !== '' || $wardFilter !== '' || $search !== ''): ?>
                    <a class="mm-btn-back" href="market_map.php"><?= $h(t('market_map_clear', 'Clear')) ?></a>
                    <?php endif; ?>
                </div>
            </form>

            <!-- County quick-pick grid (the "map") -->
            <div class="vy-map-viewport" role="region" aria-label="<?= $h(t('market_map_counties', 'Counties')) ?>">
                <ul class="vy-county-grid">
                    <?php foreach ($countiesStatic as $c): ?>
                    <?php $isActive = $countyFilter === $c; ?>
                    <li>
                        <a class="vy-county-card <?= $isActive ? 'vy-county-card--active' : '' ?>"
                           href="market_map.php?county=<?= urlencode($c) ?><?= $search !== '' ? '&search=' . urlencode($search) : '' ?>">
                            <span><?= $h($c) ?></span>
                            <span class="vy-county-card__count"><?= count(array_filter($listings, static fn($l) => stripos((string)($l['location'] ?? ''), $c) !== false)) ?></span>
                        </a>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </div>

            <!-- Results -->
            <div class="vy-map-results-head">
                <div>
                    <h2><?= $h(t('market_map_available', 'Available produce')) ?></h2>
                    <p><?= number_format(count($listings)) ?> <?= $h(t('market_map_listing', 'listing(s)')) ?></p>
                </div>
                <?php if ($currentUserId > 0 && in_array($currentRole, ['farmer','buyer','consumer','cooperative','manufacturer','retailer','agribusiness','input_supplier'], true)): ?>
                <a class="mm-btn-next" href="market_connect.php"><?= $h(t('market_map_all_listings', 'All listings')) ?> <?= $arrowSvg ?></a>
                <?php endif; ?>
            </div>

            <?php if (count($listings) > 0): ?>
            <div class="va-d-grid va-gap-4" style="grid-template-columns:repeat(auto-fill,minmax(min(100%,280px),1fr));">
                <?php foreach ($listings as $p): ?>
                <article class="fd-card" style="cursor:pointer;" onclick="window.location.href='produce_details.php?id=<?= (int)$p['id'] ?>'">
                    <?php if (!empty($p['image'])): ?>
                    <img src="<?= $h($p['image']) ?>" alt="<?= $h($p['produce_name']) ?>" loading="lazy" decoding="async" style="width:100%;height:160px;object-fit:cover;border-radius:var(--radius-inner);margin-bottom:10px;background:#edf4ed;">
                    <?php else: ?>
                    <div style="width:100%;height:160px;border-radius:var(--radius-inner);background:#edf4ed;display:flex;align-items:center;justify-content:center;font-size:2rem;margin-bottom:10px;">🌾</div>
                    <?php endif; ?>
                    <div class="fd-row" style="margin-bottom:6px;">
                        <span class="va-badge va-badge--paid va-text-xs">Available</span>
                    </div>
                    <h3 class="fd-wrap" style="margin:0 0 6px;font-size:1rem;font-weight:800;"><?= $h($p['produce_name']) ?></h3>
                    <p class="fd-wrap" style="margin:0 0 8px;font-size:0.8125rem;color:var(--fd-text-2);line-height:1.4;"><?= $h($p['description'] ?? 'Fresh agricultural produce from a VAYUMA farmer.') ?></p>
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                        <div>
                            <div style="font-size:0.75rem;color:var(--fd-text-2);text-transform:uppercase;letter-spacing:0.05em;">Quantity</div>
                            <div style="font-size:0.9375rem;font-weight:700;"><?= $h($p['quantity']) ?> <?= $h($p['unit']) ?></div>
                        </div>
                        <div>
                            <div style="font-size:0.75rem;color:var(--fd-text-2);text-transform:uppercase;letter-spacing:0.05em;">Price</div>
                            <div style="font-size:0.9375rem;font-weight:700;color:var(--fd-emerald);">KSh <?= number_format((float)$p['price_per_unit'], 2) ?></div>
                        </div>
                        <div>
                            <div style="font-size:0.75rem;color:var(--fd-text-2);text-transform:uppercase;letter-spacing:0.05em;">Farmer</div>
                            <div style="font-size:0.875rem;font-weight:700;"><?= $h($p['farmer_name'] ?? 'VAYUMA Farmer') ?></div>
                            <?php if (!empty($p['farmer_verification'])): ?>
                            <?php
                                $mmTrust = (string)$p['farmer_verification'];
                                $mmTrustLabel = $mmTrust === 'verified' ? 'Verified' : ($mmTrust === 'pending' ? 'Verification pending' : 'Verification not started');
                                $trust_status = $mmTrust;
                                $trust_label = $mmTrustLabel;
                                require __DIR__ . '/includes/trust_badge.php';
                            ?>
                            <?php
                                $farmerId = (int)($p['farmer_id'] ?? 0);
                                if ($farmerId > 0):
                                  $mapRating = vayuma_rating_get_average($conn, $farmerId);
                            ?>
                            <div class="vy-rating" style="margin-top:4px;">
                              <?php for ($s = 1; $s <= 5; $s++): ?>
                              <span class="vy-rating__star vy-rating__star<?= $s <= round($mapRating['avg']) ? '--filled' : '--empty' ?>" aria-hidden="true"></span>
                              <?php endfor; ?>
                              <span class="va-text-xs va-text-muted"><?= number_format($mapRating['avg'], 1) ?></span>
                            </div>
                            <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                    <a href="produce_details.php?id=<?= (int)$p['id'] ?>" class="va-btn va-btn--primary va-btn--sm va-w-full va-mt-3">View Produce</a>
                </article>
                <?php endforeach; ?>
            </div>
            <?php elseif ($countyFilter !== '' || $subCountyFilter !== '' || $wardFilter !== '' || $search !== ''): ?>
            <div class="vy-empty vy-empty--compact" role="status">
                <span class="vy-empty__icon" aria-hidden="true">🌾</span>
                <h2 class="vy-empty__title"><?= $h(t('market_map_none_found', 'No produce found')) ?></h2>
                <p class="vy-empty__body"><?= $h(t('market_map_none_body', 'Try adjusting your county, sub-county or search.')) ?></p>
                <a class="mm-btn-next" href="market_map.php"><?= $h(t('market_map_clear_filters', 'Clear filters')) ?> <?= $arrowSvg ?></a>
            </div>
            <?php else: ?>
            <div class="vy-empty vy-empty--compact" role="status">
                <span class="vy-empty__icon" aria-hidden="true">🌾</span>
                <h2 class="vy-empty__title"><?= $h(t('market_map_no_listings', 'No produce listed yet')) ?></h2>
                <p class="vy-empty__body"><?= $h(t('market_map_no_listings_body', 'Farmers in your county haven’t listed any produce. Check back soon.')) ?></p>
            </div>
            <?php endif; ?>
        </section>
    </div>
</body>
</html>
