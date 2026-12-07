<?php
/** VAYUMA Phase 8 — Government schemes.
 *
 * Plain-language eligibility for subsidised fertiliser, seed, credit and other
 * government programmes. Table `government_schemes` is seeded idempotently on
 * first use — no separate migration required.
 *
 * Farmer-only. CSRF + authenticated session.
 */

session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/farm_workspace.php';
require_once __DIR__ . '/lib/farm_expenses.php';
require_once __DIR__ . '/includes/farm_setup_catalogue.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}
if (($_SESSION['role'] ?? '') !== 'farmer') {
    header('Location: dashboard.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$fullName = (string)($_SESSION['full_name'] ?? 'Farmer');
$currentLanguage = (string)($_SESSION['vayuma_language'] ?? 'en');
$sw = $currentLanguage === 'sw';
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$arrowSvg = '<svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';

/** Seed government schemes idempotently. */
function vayuma_scheme_ensure_tables(mysqli $conn): void {
    try {
        $conn->query('CREATE TABLE IF NOT EXISTS government_schemes (
            id INT NOT NULL AUTO_INCREMENT,
            name VARCHAR(160) NOT NULL,
            slug VARCHAR(120) NOT NULL UNIQUE,
            description TEXT NULL,
            ministry VARCHAR(120) NULL,
            benefit_type ENUM("subsidy","credit","grant","input","training","insurance") NOT NULL DEFAULT "subsidy",
            min_farm_size_acres DECIMAL(10,2) NULL,
            max_farm_size_acres DECIMAL(10,2) NULL,
            target_counties TEXT NULL,
            target_crops TEXT NULL,
            target_farmer_types TEXT NULL,
            target_youth TINYINT(1) NOT NULL DEFAULT 0,
            target_women TINYINT(1) NOT NULL DEFAULT 0,
            target_disability TINYINT(1) NOT NULL DEFAULT 0,
            application_url VARCHAR(500) NULL,
            contact_phone VARCHAR(40) NULL,
            contact_email VARCHAR(160) NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        // Seed if empty
        $count = $conn->query('SELECT COUNT(*) AS n FROM government_schemes');
        $n = $count ? (int)($count->fetch_assoc()['n'] ?? 0) : 0;
        if ($n === 0) {
            $conn->query("INSERT INTO government_schemes (name, slug, description, ministry, benefit_type, min_farm_size_acres, max_farm_size_acres, target_counties, target_crops, target_farmer_types, target_youth, target_women, target_disability, application_url, contact_phone, contact_email) VALUES
                ('National Fertiliser Subsidy Program', 'national-fertiliser-subsidy', 'Subsidised fertiliser for registered smallholder farmers. Reduced-price DAP, CAN and NPK through accredited agro-dealers.', 'Ministry of Agriculture', 'subsidy', 0.5, 25, 'All', 'Maize,Beans,Wheat,Sorghum', 'Smallholder', 1, 1, 0, 'https://kilimo.go.ke/fertiliser', '0800722000', 'info@kilimo.go.ke'),
                ('Subsidised Seed Program', 'subsidised-seed', 'Certified seed at reduced cost for maize, beans and traditional crops.', 'Ministry of Agriculture', 'subsidy', 0.25, 15, 'All', 'Maize,Beans,Green Grams,Cowpeas,Sorghum,Millet', 'Smallholder', 1, 1, 0, 'https://kilimo.go.ke/seeds', '0800722000', 'info@kilimo.go.ke'),
                ('Youth in Agriculture Grant', 'youth-agriculture-grant', 'Startup grant and training for young farmers entering agribusiness.', 'Ministry of Youth', 'grant', 0.1, 10, 'All', 'All', 'Smallholder', 1, 0, 0, 'https://youth.go.ke/agri-grant', '0800722000', 'info@youth.go.ke'),
                ('Women Enterprise Fund (Agriculture)', 'women-enterprise-fund', 'Affordable credit for women-led agribusinesses and farming groups.', 'Ministry of Public Service', 'credit', 0, 50, 'All', 'All', 'Smallholder', 0, 1, 0, 'https://wef.go.ke/agriculture', '0800722000', 'info@wef.go.ke'),
                ('Agricultural Insurance Subsidy', 'agri-insurance-subsidy', 'Premium subsidy for crop and livestock insurance against weather and pest loss.', 'Ministry of Agriculture', 'insurance', 0.5, 30, 'All', 'Maize,Wheat,Coffee,Tea,Dairy Cattle', 'Smallholder', 1, 1, 0, 'https://kilimo.go.ke/insurance', '0800722000', 'info@kilimo.go.ke'),
                ('NIB Irrigation Support', 'nib-irrigation', 'Subsidised irrigation equipment and water access for smallholder plots.', 'National Irrigation Board', 'input', 0.25, 20, 'All', 'Vegetables,Fruits,Rice', 'Smallholder', 1, 1, 0, 'https://nib.go.ke/irrigation', '0800722000', 'info@nib.go.ke');
            ");
        }
    } catch (Throwable $e) {
        error_log('VAYUMA government_schemes table setup unavailable: ' . $e->getMessage());
    }
}

/** List active schemes. */
function vayuma_scheme_list(mysqli $conn): array {
    vayuma_scheme_ensure_tables($conn);
    $schemes = [];
    try {
        $stmt = $conn->prepare('SELECT * FROM government_schemes WHERE is_active=1 ORDER BY name ASC LIMIT 100');
        if (!$stmt) return $schemes;
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $row['target_counties'] = $row['target_counties'] ? explode(',', $row['target_counties']) : [];
            $row['target_crops'] = $row['target_crops'] ? explode(',', $row['target_crops']) : [];
            $row['target_farmer_types'] = $row['target_farmer_types'] ? explode(',', $row['target_farmer_types']) : [];
            $schemes[] = $row;
        }
        $stmt->close();
    } catch (Throwable $e) {
        error_log('VAYUMA scheme list unavailable: ' . $e->getMessage());
    }
    return $schemes;
}

/** Match schemes against farmer profile. Returns schemes with match score. */
function vayuma_scheme_match(mysqli $conn, array $schemes, array $profile): array {
    $matched = [];
    foreach ($schemes as $scheme) {
        $score = 0;
        $max = 0;

        // Farm size
        $max++;
        $farmSize = $profile['farm_size_acres'] ?? null;
        if ($farmSize !== null) {
            $min = $scheme['min_farm_size_acres'] !== null ? (float)$scheme['min_farm_size_acres'] : 0;
            $maxSize = $scheme['max_farm_size_acres'] !== null ? (float)$scheme['max_farm_size_acres'] : PHP_INT_MAX;
            if ($farmSize >= $min && $farmSize <= $maxSize) $score++;
        }

        // County
        $max++;
        $county = $profile['county'] ?? '';
        if ($county !== '' && (empty($scheme['target_counties']) || in_array($county, $scheme['target_counties']))) $score++;

        // Crop type
        $max++;
        $cropType = $profile['crop_type'] ?? '';
        if ($cropType !== '' && (empty($scheme['target_crops']) || in_array($cropType, $scheme['target_crops']))) $score++;

        // Farmer type
        $max++;
        $farmerType = $profile['farmer_type'] ?? '';
        if ($farmerType !== '' && (empty($scheme['target_farmer_types']) || in_array($farmerType, $scheme['target_farmer_types']))) $score++;

        // Youth
        $max++;
        if ($profile['is_youth'] && $scheme['target_youth']) $score++;

        // Women
        $max++;
        if ($profile['is_women'] && $scheme['target_women']) $score++;

        // Disability
        $max++;
        if ($profile['is_disability'] && $scheme['target_disability']) $score++;

        if ($max > 0) {
            $pct = $max > 0 ? round(($score / $max) * 100) : 0;
            $scheme['match_score'] = $pct;
            $scheme['match_score_class'] = $pct >= 75 ? 'match' : ($pct >= 40 ? 'partial' : 'gap');
            $matched[] = $scheme;
        }
    }
    usort($matched, static fn($a, $b) => ($b['match_score'] ?? 0) <=> ($a['match_score'] ?? 0));
    return $matched;
}

$schemes = vayuma_scheme_list($conn);

// Handle POST: eligibility check
$matches = [];
$profile = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['scheme_action']) && $_POST['scheme_action'] === 'check') {
    if (!vayuma_csrf_valid()) {
        $_SESSION['scheme_error'] = $sw ? 'Kipindi chako kimeisha.' : 'Your session expired.';
        header('Location: schemes.php');
        exit;
    }
    $profile = [
        'farm_size_acres' => $_POST['farm_size'] ?? null,
        'county' => trim((string)($_POST['county'] ?? '')),
        'crop_type' => trim((string)($_POST['crop_type'] ?? '')),
        'farmer_type' => (string)($_POST['farmer_type'] ?? ''),
        'is_youth' => isset($_POST['is_youth']) ? 1 : 0,
        'is_women' => isset($_POST['is_women']) ? 1 : 0,
        'is_disability' => isset($_POST['is_disability']) ? 1 : 0,
    ];
    $matches = vayuma_scheme_match($conn, $schemes, $profile);
}

$countiesStatic = vayuma_kenya_counties_static();

?>
<!DOCTYPE html>
<html lang="<?= $h(vayuma_html_lang() ?? $currentLanguage) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <title><?= $h(t('scheme_title', 'Government Schemes')) ?> | VAYUMA TRIX</title>
    <?php require __DIR__ . '/includes/pwa.php'; ?>
    <link rel="stylesheet" href="assets/css/components-phase8.css?v=phase-8">
</head>
<body class="va-page">
    <div class="ch-page">
        <header class="ch-header">
            <a class="ch-brand" href="farmer_dashboard.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/><path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/></svg>
                <span>VAYUMA TRIX</span>
            </a>
            <a class="ch-exit" href="farmer_dashboard.php"><?= $h(t('dashboard', 'Dashboard')) ?> <?= $arrowSvg ?></a>
        </header>

        <section class="ch-card">
            <h1><?= $h(t('scheme_heading', 'Government Support')) ?></h1>
            <p class="ch-lead"><?= $h(t('scheme_lead', 'Check your eligibility for subsidised fertiliser, seed, credit and other government programmes.')) ?></p>

            <!-- Eligibility checker -->
            <div class="vy-scheme-checker">
                <h2 class="vy-scheme-checker__legend"><?= $h(t('scheme_checker_heading', 'Check your eligibility')) ?></h2>
                <p style="font-size:0.875rem;color:var(--text-secondary);margin:0 0 12px;"><?= $h(t('scheme_checker_lead', 'Tell us about your farm and we match you to programmes you qualify for.')) ?></p>
                <form method="POST" action="schemes.php" novalidate>
                    <?= vayuma_csrf_field() ?>
                    <input type="hidden" name="scheme_action" value="check">

                    <div class="vy-scheme-checker__field">
                        <label for="schemeFarmSize"><?= $h(t('scheme_farm_size', 'Farm size (acres)')) ?> <span class="vy-req">*</span></label>
                        <input id="schemeFarmSize" name="farm_size" type="number" step="0.01" min="0" required
                               value="<?= $h((string)($profile['farm_size_acres'] ?? '')) ?>" placeholder="e.g. 2.5">
                    </div>

                    <div class="vy-scheme-checker__field">
                        <label for="schemeCounty"><?= $h(t('scheme_county', 'County')) ?> <span class="vy-req">*</span></label>
                        <select id="schemeCounty" name="county" required>
                            <option value=""><?= $h(t('scheme_select_county', 'Select your county')) ?></option>
                            <?php foreach ($countiesStatic as $c): ?>
                            <option value="<?= $h($c) ?>" <?= ((string)($profile['county'] ?? '') === $c) ? 'selected' : '' ?>><?= $h($c) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="vy-scheme-checker__field">
                        <label for="schemeCropType"><?= $h(t('scheme_crop_type', 'Main crop type')) ?> <span class="vy-req">*</span></label>
                        <input id="schemeCropType" name="crop_type" type="text" maxlength="80" required
                               value="<?= $h((string)($profile['crop_type'] ?? '')) ?>" placeholder="<?= $h(t('scheme_crop_type_placeholder', 'e.g. Maize, Dairy')) ?>">
                    </div>

                    <div class="vy-scheme-checker__field">
                        <label><?= $h(t('scheme_farmer_type', 'Farmer type')) ?> <span class="vy-req">*</span></label>
                        <div class="vy-scheme-checker__options">
                            <label class="vy-scheme-checker__option">
                                <input type="radio" name="farmer_type" value="smallholder" <?= ((string)($profile['farmer_type'] ?? '') === 'smallholder') ? 'checked' : '' ?>>
                                <span><?= $h(t('scheme_farmer_type_smallholder', 'Smallholder')) ?></span>
                            </label>
                            <label class="vy-scheme-checker__option">
                                <input type="radio" name="farmer_type" value="commercial" <?= ((string)($profile['farmer_type'] ?? '') === 'commercial') ? 'checked' : '' ?>>
                                <span><?= $h(t('scheme_farmer_type_commercial', 'Commercial')) ?></span>
                            </label>
                        </div>
                    </div>

                    <div class="vy-scheme-checker__field" style="grid-template-columns: 1fr;">
                        <label style="font-size:0.875rem;font-weight:700;color:var(--text-primary);margin:0 0 6px;"><?= $h(t('scheme_youth', 'Youth farmer (under 35)')) ?></label>
                        <label class="vy-scheme-checker__option" style="font-size:0.875rem;">
                            <input type="checkbox" name="is_youth" value="1" <?= $profile['is_youth'] ? 'checked' : '' ?>>
                            <span><?= $h(t('scheme_youth', 'Youth farmer (under 35)')) ?></span>
                        </label>
                    </div>
                    <div class="vy-scheme-checker__field" style="grid-template-columns: 1fr;">
                        <label style="font-size:0.875rem;font-weight:700;color:var(--text-primary);margin:0 0 6px;"><?= $h(t('scheme_women', 'Women farmer')) ?></label>
                        <label class="vy-scheme-checker__option" style="font-size:0.875rem;">
                            <input type="checkbox" name="is_women" value="1" <?= $profile['is_women'] ? 'checked' : '' ?>>
                            <span><?= $h(t('scheme_women', 'Women farmer')) ?></span>
                        </label>
                    </div>
                    <div class="vy-scheme-checker__field" style="grid-template-columns: 1fr;">
                        <label style="font-size:0.875rem;font-weight:700;color:var(--text-primary);margin:0 0 6px;"><?= $h(t('scheme_disability', 'Person with disability')) ?></label>
                        <label class="vy-scheme-checker__option" style="font-size:0.875rem;">
                            <input type="checkbox" name="is_disability" value="1" <?= $profile['is_disability'] ? 'checked' : '' ?>>
                            <span><?= $h(t('scheme_disability', 'Person with disability')) ?></span>
                        </label>
                    </div>

                    <div class="ch-actions" style="margin-top:12px;">
                        <button type="submit" class="ch-btn-next"><?= $h(t('scheme_check', 'Check matches')) ?> <?= $arrowSvg ?></button>
                    </div>
                </form>
            </div>

            <!-- Matches -->
            <?php if ($matches): ?>
            <div class="vy-scheme-result vy-scheme-result--<?= $matches[0]['match_score_class'] ?? 'gap' ?>">
                <div class="vy-scheme-result__head">
                    <h3 class="vy-scheme-result__title"><?= $h(t('scheme_match', 'Match')) ?></h3>
                    <span class="vy-scheme-result__match vy-scheme-result__match--<?= (($matches[0]['match_score'] ?? 0) >= 75) ? 'match' : ((($matches[0]['match_score'] ?? 0) >= 40) ? 'partial' : 'gap') ?>">
                        <?= (int)($matches[0]['match_score'] ?? 0) ?>% <?= $h(t('scheme_match_percent', 'match')) ?>
                    </span>
                </div>
                <p class="vy-scheme-result__desc"><?= $h(count($matches) > 1 ? t('scheme_no_match', 'We found ' . count($matches) . ' programmes for you.') : $matches[0]['description'] ?? '') ?></p>
                <div class="vy-scheme-result__actions">
                    <?php foreach (array_slice($matches, 0, 3) as $m): ?>
                    <a class="vy-btn vy-btn--primary vy-btn--sm" href="<?= $h($m['application_url'] ?? '#') ?>" target="_blank" rel="noopener"><?= $h($m['name']) ?></a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php elseif ($_SERVER['REQUEST_METHOD'] === 'POST'): ?>
            <div class="vy-empty vy-empty--compact" role="status">
                <span class="vy-empty--icon" aria-hidden="true">📋</span>
                <h2 class="vy-empty--title"><?= $h(t('scheme_no_match', 'No matches yet')) ?></h2>
                <p class="vy-empty--body"><?= $h(t('scheme_no_match_body', 'Adjust your answers to see more programmes.')) ?></p>
            </div>
            <?php endif; ?>
        </section>

        <!-- All schemes listing -->
        <?php if (count($schemes) > 0): ?>
        <section class="ch-card" style="margin-top:20px;">
            <h2 style="margin:0 0 12px;font-size:1rem;font-weight:800;color:var(--text-primary);"><?= $h(t('scheme_more_info', 'All programmes')) ?></h2>
            <div style="display:flex;flex-wrap:wrap;gap:12px;">
                <?php foreach ($schemes as $s): ?>
                <div class="vy-scheme-card">
                    <div class="vy-scheme-card__head">
                        <h3 class="vy-scheme-card__title"><?= $h($s['name']) ?></h3>
                        <span class="vy-scheme-card__badge vy-scheme-card__badge--open"><?= $h(t('scheme_match', 'Open')) ?></span>
                    </div>
                    <p class="vy-scheme-card__desc"><?= $h(mb_substr((string)$s['description'], 0, 140)) ?><?= mb_strlen((string)$s['description']) > 140 ? '…' : '' ?></p>
                    <div class="vy-scheme-card__eligibility">
                        <?php if (!empty($s['target_counties'])): ?><span class="vy-scheme-card__eligibility-chip"><?= htmlspecialchars(implode(', ', array_slice($s['target_counties'], 0, 3))) ?></span><?php endif; ?>
                        <?php if (!empty($s['target_crops'])): ?><span class="vy-scheme-card__eligibility-chip"><?= htmlspecialchars(implode(', ', array_slice($s['target_crops'], 0, 3))) ?></span><?php endif; ?>
                    </div>
                    <div class="vy-scheme-card__actions">
                        <a class="vy-btn vy-btn--primary vy-btn--sm" href="<?= $h($s['application_url'] ?? '#') ?>" target="_blank" rel="noopener"><?= $h(t('scheme_apply', 'Apply')) ?></a>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>
    </div>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
</body>
</html>
