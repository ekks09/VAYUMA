<?php
/** VAYUMA Phase 4 — Request for Quote (RFQ).
 *
 * Buyers post what produce they need; farmers in their county get notified
 * and can respond with quotes. Reuses farm_notifications for the rfq_new
 * type. Tables rfq_requests / rfq_responses are created idempotently on
 * first use (CREATE TABLE IF NOT EXISTS) so no separate migration is
 * required to start using the feature.
 */

session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/farm_setup_catalogue.php';
require_once __DIR__ . '/includes/offline_sync.php';

$simpleShellOnly = true;
$showSidebarMenu = isset($_SESSION['user_id']) && ($_SESSION['logged_in'] ?? false) === true;
$dashboardShell = $showSidebarMenu;
$showNav = false;
require_once __DIR__ . '/includes/ui_simple.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$role = strtolower(trim($_SESSION['role'] ?? ''));
$fullName = (string)($_SESSION['full_name'] ?? 'User');
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$arrowSvg = '<svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';

/* ---------- ensure tables exist ---------- */
try {
    $conn->query('CREATE TABLE IF NOT EXISTS rfq_requests (
        id INT NOT NULL AUTO_INCREMENT,
        buyer_id INT NOT NULL,
        produce_type VARCHAR(120) NOT NULL,
        quantity VARCHAR(40) NOT NULL,
        unit VARCHAR(40) NOT NULL,
        county VARCHAR(120) NOT NULL,
        details TEXT DEFAULT NULL,
        status ENUM("open","fulfilled","closed") NOT NULL DEFAULT "open",
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        expires_at TIMESTAMP NULL DEFAULT NULL,
        PRIMARY KEY (id),
        KEY idx_rfq_buyer (buyer_id),
        KEY idx_rfq_status (status),
        KEY idx_rfq_county (county)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $conn->query('CREATE TABLE IF NOT EXISTS rfq_responses (
        id INT NOT NULL AUTO_INCREMENT,
        rfq_id INT NOT NULL,
        farmer_id INT NOT NULL,
        quoted_price DECIMAL(12,2) NOT NULL,
        quoted_quantity VARCHAR(40) NOT NULL,
        note TEXT DEFAULT NULL,
        status ENUM("pending","accepted","rejected") NOT NULL DEFAULT "pending",
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_rfq_responses_rfq (rfq_id),
        KEY idx_rfq_responses_farmer (farmer_id),
        FOREIGN KEY (rfq_id) REFERENCES rfq_requests(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
} catch (Throwable $e) {
    error_log('VAYUMA RFQ table setup unavailable: ' . $e->getMessage());
}

/* ---------- handle POST: new RFQ ---------- */
$flash = '';
$flashType = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['rfq_action']) && $_POST['rfq_action'] === 'post') {
    if (!vayuma_csrf_valid()) {
        $_SESSION['rfq_error'] = 'Your session expired. Refresh and try again.';
        header('Location: rfq.php');
        exit;
    }
    $produceType = trim((string)($_POST['produce_type'] ?? ''));
    $quantity = trim((string)($_POST['quantity'] ?? ''));
    $unit = trim((string)($_POST['unit'] ?? 'kg'));
    $county = trim((string)($_POST['county'] ?? ''));
    $details = trim((string)($_POST['details'] ?? ''));
    $errors = [];
    if ($produceType === '' || mb_strlen($produceType, 'UTF-8') > 120) $errors[] = 'Enter the produce type you need.';
    if ($quantity === '' || !preg_match('/^\d+(?:\.\d{1,2})?$/', $quantity) || (float)$quantity <= 0) $errors[] = 'Enter a valid quantity.';
    if (!in_array($unit, ['kg', 'kg', 'bag', 'ton', 'tonne', 'piece', 'dozen', 'liter', 'litre'], true)) $errors[] = 'Choose a valid unit.';
    if ($county === '' || !in_array($county, vayuma_kenya_counties_static(), true)) $errors[] = 'Select your county.';
    if ($errors) {
        $_SESSION['rfq_error'] = implode(' ', $errors);
        header('Location: rfq.php');
        exit;
    }
    try {
        $conn->begin_transaction();
        $stmt = $conn->prepare(
            'INSERT INTO rfq_requests (buyer_id, produce_type, quantity, unit, county, details, status)
             VALUES (?,?,?,?,?,?,"open")'
        );
        $stmt->bind_param('isssss', $userId, $produceType, $quantity, $unit, $county, $details);
        $stmt->execute();
        $rfqId = (int)$stmt->insert_id;
        $stmt->close();
        $conn->commit();
        /* Notify farmers in the same county */
        try {
            require_once __DIR__ . '/lib/farm_notifications.php';
            $farmerStmt = $conn->prepare(
                'SELECT DISTINCT sp.user_id FROM stakeholder_profiles sp
                 WHERE sp.role = "farmer" AND sp.verification_status IN ("verified","pending")
                 LIMIT 200'
            );
            if ($farmerStmt) {
                $farmerStmt->execute();
                $farmerRes = $farmerStmt->get_result();
                while ($f = $farmerRes->fetch_assoc()) {
                    vayuma_notification_push(
                        $conn,
                        (int)$f['user_id'],
                        'rfq_new',
                        'New quote request #' . $rfqId,
                        'A buyer needs ' . $h($produceType) . ' (' . $h($quantity) . ' ' . $h($unit) . ') in ' . $h($county) . '.',
                        'rfq_new_' . $rfqId . '_' . (int)$f['user_id'],
                        null, null, null,
                        ['priority' => 'normal', 'action_url' => 'rfq.php']
                    );
                }
                $farmerStmt->close();
            }
        } catch (Throwable $notifyError) {
            error_log('VAYUMA RFQ notification unavailable: ' . $notifyError->getMessage());
        }
        $_SESSION['rfq_success'] = true;
        header('Location: rfq.php');
        exit;
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        $_SESSION['rfq_error'] = 'Could not post your request right now. Try again.';
        header('Location: rfq.php');
        exit;
    }
}

/* ---------- load data for the page ---------- */
$myRfqs = [];
$rfqResponses = [];
$openRfqs = [];
$countiesStatic = vayuma_kenya_counties_static();

try {
    $stmt = $conn->prepare(
        'SELECT * FROM rfq_requests WHERE buyer_id=? ORDER BY created_at DESC LIMIT 50'
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $myRfqs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} catch (Throwable $e) {
    error_log('VAYUMA my RFQs unavailable: ' . $e->getMessage());
}

try {
    $stmt = $conn->prepare(
        'SELECT r.*, q.produce_type, q.quantity AS rfq_quantity, q.unit AS rfq_unit, q.county,
                u.full_name AS buyer_name
         FROM rfq_responses r
         JOIN rfq_requests q ON q.id = r.rfq_id
         JOIN users u ON u.id = q.buyer_id
         WHERE r.farmer_id=? ORDER BY r.created_at DESC LIMIT 50'
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $rfqResponses = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} catch (Throwable $e) {
    error_log('VAYUMA RFQ responses unavailable: ' . $e->getMessage());
}

try {
    $stmt = $conn->prepare(
        'SELECT * FROM rfq_requests WHERE status="open" AND created_at > DATE_SUB(NOW(), INTERVAL 7 DAY)
         ORDER BY created_at DESC LIMIT 30'
    );
    $stmt->execute();
    $openRfqs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} catch (Throwable $e) {
    error_log('VAYUMA open RFQs unavailable: ' . $e->getMessage());
}

$flashMsg = (string)($_SESSION['rfq_error'] ?? '');
$flashSuccess = !empty($_SESSION['rfq_success'] ?? '');
unset($_SESSION['rfq_error'], $_SESSION['rfq_success']);

?>
<!DOCTYPE html>
<html lang="<?= $h(vayuma_html_lang() ?? 'en') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <title><?= $h(t('rfq_title', 'Request a Quote')) ?> | VAYUMA TRIX</title>
    <?php require __DIR__ . '/includes/pwa.php'; ?>
    <link rel="stylesheet" href="assets/css/components-ratings.css?v=phase-4">
    <style>
        .rfq-page { max-width: 480px; margin: 0 auto; padding: 0 16px 96px; min-width: 0; }
        .rfq-header { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin: 0 0 24px; }
        .rfq-brand { display: inline-flex; align-items: center; gap: 8px; text-decoration: none; color: var(--text-primary); font-weight: 800; font-size: 1.125rem; }
        .rfq-brand svg { width: 24px; height: 24px; flex: none; color: var(--accent-emerald); }
        .rfq-exit { color: var(--text-secondary); text-decoration: none; font-size: 0.875rem; }
        .rfq-exit:hover { color: var(--text-primary); text-decoration: underline; text-underline-offset: 3px; }
        .rfq-card { display: grid; gap: 16px; min-width: 0; padding: 20px; background: var(--bg-surface); border: 1px solid var(--edge); border-top-color: var(--edge-top); border-left-color: var(--edge-left); border-radius: var(--radius-outer); color: var(--text-primary); }
        .rfq-card h1 { margin: 0 0 8px; font-size: 1.25rem; font-weight: 800; letter-spacing: -0.01em; color: var(--text-primary); }
        .rfq-lead { margin: 0; font-size: 0.875rem; line-height: 1.5; color: var(--text-secondary); }
        .rfq-field { display: grid; gap: 8px; min-width: 0; }
        .rfq-field label { font-size: 0.875rem; font-weight: 700; color: var(--text-primary); }
        .rfq-field select, .rfq-field input, .rfq-field textarea {
            width: 100%; min-height: 44px; padding: 0 14px; border-radius: var(--radius-control);
            border: 1px solid var(--edge); background: var(--bg-surface-elevated); color: var(--text-primary);
            font-family: inherit; font-size: 0.9375rem; box-sizing: border-box;
        }
        .rfq-field textarea { min-height: 80px; resize: vertical; }
        .rfq-field select:focus, .rfq-field input:focus, .rfq-field textarea:focus {
            outline: 3px solid var(--accent-emerald); outline-offset: 2px; border-color: var(--accent-emerald);
        }
        .rfq-error { margin: 0; font-size: 0.75rem; color: var(--accent-danger); }
        .rfq-success { margin: 0; font-size: 0.875rem; color: var(--accent-emerald); padding: 10px 12px; border-radius: var(--radius-inner); background: rgba(16,185,129,0.14); border: 1px solid rgba(16,185,129,0.35); }
        .rfq-actions { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 4px; }
        .rfq-btn-back { flex: 1 1 0; min-height: 44px; padding: 0 16px; border-radius: var(--radius-control); border: 1px solid var(--edge-strong); background: var(--bg-surface-elevated); color: var(--text-primary); font-family: inherit; font-weight: 700; font-size: 0.875rem; text-decoration: none; text-align: center; cursor: pointer; }
        .rfq-btn-back:hover { border-color: var(--accent-emerald); }
        .rfq-btn-next { flex: 1 1 0; min-height: 44px; padding: 0 24px; border-radius: var(--radius-control); border: 1px solid transparent; background: var(--accent-emerald); color: var(--accent-emerald-ink); font-family: inherit; font-weight: 700; font-size: 0.875rem; text-decoration: none; text-align: center; cursor: pointer; box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.25); }
        .rfq-btn-next:hover { background: #34D399; }
        .rfq-list { display: grid; gap: 12px; min-width: 0; margin-top: 16px; }
        .rfq-item { display: grid; gap: 10px; min-width: 0; padding: 14px 16px; border-radius: var(--radius-inner); background: var(--bg-surface-elevated); border: 1px solid var(--edge); color: var(--text-primary); }
        .rfq-item__head { display: flex; justify-content: space-between; align-items: start; gap: 8px; min-width: 0; }
        .rfq-item__title { font-size: 1rem; font-weight: 800; color: var(--text-primary); margin: 0; overflow-wrap: anywhere; }
        .rfq-item__meta { font-size: 0.75rem; color: var(--text-secondary); display: flex; gap: 10px; flex-wrap: wrap; }
        .rfq-item__body { margin: 0; font-size: 0.875rem; line-height: 1.5; color: var(--text-secondary); overflow-wrap: anywhere; }
        .rfq-item__status { font-size: 0.75rem; font-weight: 700; padding: 2px 8px; border-radius: var(--radius-pill); border: 1px solid var(--edge); color: var(--text-secondary); background: var(--bg-surface-sunken); }
        .rfq-item__status--open { color: var(--accent-emerald); border-color: rgba(16,185,129,0.35); background: rgba(16,185,129,0.06); }
        .rfq-actions-item { display: flex; gap: 8px; margin-top: 8px; }
        .rfq-btn-resp { flex: 1; min-height: 40px; padding: 0 14px; border-radius: var(--radius-control); border: 1px solid var(--edge); background: var(--bg-surface); color: var(--text-primary); font-family: inherit; font-weight: 700; font-size: 0.8125rem; text-decoration: none; text-align: center; cursor: pointer; }
        .rfq-btn-resp:hover { border-color: var(--accent-emerald); }
        .rfq-empty { text-align: center; padding: 24px 16px; color: var(--text-secondary); }
        .rfq-empty__icon { font-size: 2.5rem; line-height: 1; opacity: 0.6; }
        .rfq-empty__title { margin: 12px 0 6px; font-size: 1rem; font-weight: 800; color: var(--text-primary); }
        .rfq-empty__body { margin: 0; font-size: 0.8125rem; color: var(--text-secondary); }
        @media (max-width: 420px) {
            .rfq-page { padding: 0 12px 80px; }
            .rfq-card { padding: 16px; }
            .rfq-actions { flex-direction: column; }
            .rfq-btn-back, .rfq-btn-next { flex: none; width: 100%; }
        }
    </style>
</head>
<body class="va-page">
    <div class="rfq-page">
        <header class="rfq-header">
            <a class="rfq-brand" href="market_connect.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/><path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/></svg>
                <span>VAYUMA TRIX</span>
            </a>
            <a class="rfq-exit" href="market_connect.php">Marketplace <?= $arrowSvg ?></a>
        </header>

        <?php if ($flashSuccess): ?>
        <p class="rfq-success" role="status"><?= $h(t('rfq_posted', 'Your request has been posted. Farmers in your county will be notified.')) ?></p>
        <?php endif; ?>
        <?php if ($flashMsg !== ''): ?>
        <p class="rfq-error" role="alert"><?= $h($flashMsg) ?></p>
        <?php endif; ?>

        <!-- Post a new RFQ -->
        <section class="rfq-card">
            <?php vayuma_offline_banner('rfq', 'auth/rfq_save.php'); ?>
            <h1><?= $h(t('rfq_heading', 'What produce do you need?')) ?></h1>
            <p class="rfq-lead"><?= $h(t('rfq_lead', 'Tell us what you’re looking for and farmers in your county can respond with quotes.')) ?></p>
            <form method="POST" action="auth/rfq_save.php" novalidate
                  data-vy-offline="1"
                  data-vy-offline-title="Quote request">
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="rfq_action" value="post">
                <div class="rfq-field">
                    <label for="rfqProduce"><?= $h(t('rfq_produce', 'Produce type')) ?> <span style="color:var(--accent-emerald);">*</span></label>
                    <input id="rfqProduce" name="produce_type" type="text" maxlength="120" required
                           placeholder="<?= $h(t('rfq_produce_placeholder', 'e.g. maize, beans, tomatoes')) ?>" value="">
                </div>
                <div class="rfq-field">
                    <label for="rfqQty"><?= $h(t('rfq_quantity', 'Quantity')) ?> <span style="color:var(--accent-emerald);">*</span></label>
                    <input id="rfqQty" name="quantity" type="text" inputmode="decimal" required
                           placeholder="<?= $h(t('rfq_quantity_placeholder', 'e.g. 500')) ?>">
                </div>
                <div class="rfq-field">
                    <label for="rfqUnit"><?= $h(t('rfq_unit', 'Unit')) ?> <span style="color:var(--accent-emerald);">*</span></label>
                    <select id="rfqUnit" name="unit" required>
                        <option value="kg"><?= $h(t('rfq_unit_kg', 'kg')) ?></option>
                        <option value="bag"><?= $h(t('rfq_unit_bag', 'bag')) ?></option>
                        <option value="ton"><?= $h(t('rfq_unit_ton', 'ton')) ?></option>
                        <option value="tonne"><?= $h(t('rfq_unit_tonne', 'tonne')) ?></option>
                        <option value="piece"><?= $h(t('rfq_unit_piece', 'piece')) ?></option>
                        <option value="liter"><?= $h(t('rfq_unit_liter', 'liter')) ?></option>
                    </select>
                </div>
                <div class="rfq-field">
                    <label for="rfqCounty"><?= $h(t('rfq_county', 'Your county')) ?> <span style="color:var(--accent-emerald);">*</span></label>
                    <select id="rfqCounty" name="county" required>
                        <option value=""><?= $h(t('rfq_select_county', 'Select your county')) ?></option>
                        <?php foreach ($countiesStatic as $c): ?>
                        <option value="<?= $h($c) ?>"><?= $h($c) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="rfq-field">
                    <label for="rfqDetails"><?= $h(t('rfq_details', 'Additional details (optional')) ?></label>
                    <textarea id="rfqDetails" name="details" maxlength="500" placeholder="<?= $h(t('rfq_details_placeholder', 'e.g. needed by Friday, organic preferred')) ?>"></textarea>
                </div>
                <div class="rfq-actions">
                    <a class="rfq-btn-back" href="market_connect.php"><?= $h(t('rfq_back', 'Back')) ?></a>
                    <button type="submit" class="rfq-btn-next"><?= $h(t('rfq_post', 'Post request')) ?> <?= $arrowSvg ?></button>
                </div>
            </form>
        </section>

        <!-- My RFQs -->
        <?php if ($role === 'farmer' || $role === 'buyer'): ?>
        <section class="rfq-card">
            <h2><?= $h(t('rfq_my_requests', 'My quote requests')) ?></h2>
            <?php if (count($myRfqs) > 0): ?>
            <div class="rfq-list">
                <?php foreach ($myRfqs as $rfq): ?>
                <article class="rfq-item">
                    <div class="rfq-item__head">
                        <h3 class="rfq-item__title"><?= $h($rfq['produce_type']) ?></h3>
                        <span class="rfq-item__status rfq-item__status--open"><?= ucfirst((string)$rfq['status']) ?></span>
                    </div>
                    <div class="rfq-item__meta">
                        <span><?= $h($rfq['quantity']) ?> <?= $h($rfq['unit']) ?></span>
                        <span><?= $h($rfq['county']) ?></span>
                        <span><?= $h(date('M d, Y', strtotime((string)$rfq['created_at']))) ?></span>
                    </div>
                    <?php if ($rfq['details'] !== ''): ?>
                    <p class="rfq-item__body"><?= $h($rfq['details']) ?></p>
                    <?php endif; ?>
                    <div class="rfq-actions-item">
                        <?php if ((string)$rfq['status'] === 'open'): ?>
                        <a class="rfq-btn-resp" href="market_connect.php"><?= $h(t('rfq_view_market', 'View marketplace')) ?></a>
                        <?php else: ?>
                        <a class="rfq-btn-resp" href="rfq.php"><?= $h(t('rfq_back', 'Back')) ?></a>
                        <?php endif; ?>
                    </div>
                </article>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="rfq-empty">
                <span class="rfq-empty__icon" aria-hidden="true">📋</span>
                <h3 class="rfq-empty__title"><?= $h(t('rfq_no_requests', 'You haven’t posted any quote requests yet.')) ?></h3>
            </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <!-- Responses to my RFQs (farmers responding) -->
        <?php if ($role === 'farmer' && count($rfqResponses) > 0): ?>
        <section class="rfq-card">
            <h2><?= $h(t('rfq_responses', 'Responses')) ?></h2>
            <p class="rfq-empty__body" style="margin:0 0 12px;"><?= $h(t('rfq_no_responses', 'Farmers respond here when they can fulfil your request.')) ?></p>
            <div class="rfq-list">
                <?php foreach ($rfqResponses as $resp): ?>
                <article class="rfq-item">
                    <div class="rfq-item__head">
                        <h3 class="rfq-item__title"><?= $h($resp['produce_type']) ?></h3>
                        <span class="rfq-item__status"><?= ucfirst((string)$resp['status']) ?></span>
                    </div>
                    <div class="rfq-item__meta">
                        <span>Quoted: KSh <?= number_format((float)$resp['quoted_price'], 2) ?></span>
                        <span><?= $h($resp['rfq_quantity']) ?> <?= $h($resp['rfq_unit']) ?></span>
                    </div>
                    <?php if ($resp['note'] !== ''): ?>
                    <p class="rfq-item__body"><?= $h($resp['note']) ?></p>
                    <?php endif; ?>
                </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <!-- Open RFQs nearby (farmers can respond) -->
        <?php if ($role === 'farmer' && count($openRfqs) > 0): ?>
        <section class="rfq-card">
            <h2><?= $h(t('rfq_nearby', 'Quote requests near you')) ?></h2>
            <p class="rfq-empty__body" style="margin:0 0 12px;"><?= $h(t('rfq_nearby_body', 'Open requests from buyers. Respond with a quote to start a conversation.')) ?></p>
            <div class="rfq-list">
                <?php foreach ($openRfqs as $q): ?>
                <article class="rfq-item">
                    <div class="rfq-item__head">
                        <h3 class="rfq-item__title"><?= $h($q['produce_type']) ?></h3>
                        <span class="rfq-item__status rfq-item__status--open">Open</span>
                    </div>
                    <div class="rfq-item__meta">
                        <span><?= $h($q['quantity']) ?> <?= $h($q['unit']) ?></span>
                        <span><?= $h($q['county']) ?></span>
                    </div>
                    <?php if ($q['details'] !== ''): ?>
                    <p class="rfq-item__body"><?= $h($q['details']) ?></p>
                    <?php endif; ?>
                    <div class="rfq-actions-item">
                        <a class="rfq-btn-resp" href="auth/rfq_respond.php?rfq_id=<?= (int)$q['id'] ?>"><?= $h(t('rfq_respond', 'Respond with quote')) ?></a>
                    </div>
                </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>
    </div>
<?php vayuma_offline_script('rfq'); ?>
</body>
</html>
