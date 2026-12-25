<?php
/**
 * VAYUMA — Admin marketplace console (Phase 7 UX tranche).
 * Administrators/staff curate market bulletins: what produce is available,
 * quantity, price guide, region. Publishing a bulletin alerts farmers through
 * the ONE notification writer (dedupe-keyed per bulletin). Contact details
 * are never stored; the bulletin points to the marketplace page.
 */
session_start();
header('Cache-Control: no-store');
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/payment_gate.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/lib/farm_notifications.php';
require_once __DIR__ . '/config/admin.php';
require_once __DIR__ . '/includes/account_admin.php';
require_once __DIR__ . '/includes/schema_guard.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true || !vayuma_admin_panel_access()) {
    header('Location: login.php');
    exit;
}
$userId = (int)$_SESSION['user_id'];
$schemaMissing = [];
foreach (['mp_seller_profiles', 'mp_seller_paystack_audit', 'produce_listings', 'community_posts'] as $t) {
    if (!vayuma_schema_has_table($conn, $t)) {
        $schemaMissing[] = $t;
    }
}

$flash = (string)($_SESSION['market_flash'] ?? '');
$flashError = (string)($_SESSION['market_flash_error'] ?? '');
unset($_SESSION['market_flash'], $_SESSION['market_flash_error']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!vayuma_csrf_valid()) {
        $_SESSION['market_flash_error'] = 'Your session expired. Please try again.';
        header('Location: admin_marketplace.php');
        exit;
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'paystack_seller_account') {
        $sellerId = filter_var($_POST['seller_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $subaccount = strtoupper(trim((string)($_POST['subaccount_code'] ?? '')));
        $accountStatus = (string)($_POST['subaccount_status'] ?? 'unconfigured');
        if ($sellerId === false || !in_array($accountStatus, ['pending', 'verified', 'disabled', 'unconfigured'], true)
            || ($subaccount !== '' && !preg_match('/^ACCT_[A-Z0-9]+$/', $subaccount))
            || ($accountStatus === 'verified' && $subaccount === '')) {
            $_SESSION['market_flash_error'] = 'Enter a valid Paystack subaccount code and review status.';
        } else {
            try {
                $conn->begin_transaction();
                $existsStmt = $conn->prepare('SELECT user_id, paystack_subaccount_code, paystack_subaccount_status FROM mp_seller_profiles WHERE user_id=? LIMIT 1 FOR UPDATE');
                if (!$existsStmt) throw new RuntimeException('seller payment setup unavailable');
                $existsStmt->bind_param('i', $sellerId);
                $existsStmt->execute();
                $sellerBefore = $existsStmt->get_result()->fetch_assoc();
                $existsStmt->close();
                if (!$sellerBefore) throw new DomainException('Seller profile not found.');
                $oldCode = (string)($sellerBefore['paystack_subaccount_code'] ?? '');
                $oldStatus = (string)($sellerBefore['paystack_subaccount_status'] ?? 'unconfigured');
                $stmt = $conn->prepare('UPDATE mp_seller_profiles SET paystack_subaccount_code=NULLIF(?, \'\'), paystack_subaccount_status=? WHERE user_id=?');
                if (!$stmt) throw new RuntimeException('seller payment setup unavailable');
                $stmt->bind_param('ssi', $subaccount, $accountStatus, $sellerId);
                $stmt->execute();
                $stmt->close();
                $audit = $conn->prepare('INSERT INTO mp_seller_paystack_audit(seller_id,actor_id,old_subaccount_code,new_subaccount_code,old_status,new_status) VALUES(?,?,?,?,?,?)');
                if (!$audit) throw new RuntimeException('seller payment audit unavailable');
                $audit->bind_param('iissss', $sellerId, $userId, $oldCode, $subaccount, $oldStatus, $accountStatus);
                $audit->execute();
                $audit->close();
                $conn->commit();
                $_SESSION['market_flash'] = 'Seller Paystack settlement details saved. Verify the account in Paystack before marking it verified.';
            } catch (Throwable $e) {
                try { $conn->rollback(); } catch (Throwable $ignored) {}
                error_log('VAYUMA seller Paystack account update unavailable.');
                $_SESSION['market_flash_error'] = 'Seller Paystack setup is unavailable; check that the marketplace payment migration is applied.';
            }
        }
        header('Location: admin_marketplace.php');
        exit;
    }

    if ($action === 'bulletin_create') {
        $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 160);
        $produce = mb_substr(trim((string)($_POST['produce_name'] ?? '')), 0, 120);
        if ($title === '' || $produce === '') {
            $_SESSION['market_flash_error'] = 'A title and the produce name are required.';
        } else {
            try {
                $publishNow = isset($_POST['publish_now']) ? 1 : 0;
                $stmt = $conn->prepare('INSERT INTO marketplace_bulletins (title, produce_name, category, quantity_available, unit, price_range, region, notes, is_active, created_by, published_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
                if (!$stmt) throw new RuntimeException('prepare failed');
                $category = mb_substr(trim((string)($_POST['category'] ?? '')), 0, 60) ?: null;
                $quantity = mb_substr(trim((string)($_POST['quantity_available'] ?? '')), 0, 120) ?: null;
                $unit = mb_substr(trim((string)($_POST['unit'] ?? '')), 0, 30) ?: null;
                $price = mb_substr(trim((string)($_POST['price_range'] ?? '')), 0, 120) ?: null;
                $region = mb_substr(trim((string)($_POST['region'] ?? '')), 0, 120) ?: null;
                $notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 500) ?: null;
                $publishedAt = $publishNow ? date('Y-m-d H:i:s') : null;
                $stmt->bind_param('sssssssssiss', $title, $produce, $category, $quantity, $unit, $price, $region, $notes, $publishNow, $userId, $publishedAt);
                $ok = $stmt->execute();
                $bulletinId = $ok ? (int)$stmt->insert_id : 0;
                $stmt->close();
                if ($ok && $publishNow && $bulletinId > 0) {
                    $_SESSION['market_flash'] = vayuma_marketplace_broadcast($conn, $bulletinId, $produce);
                } elseif ($ok) {
                    $_SESSION['market_flash'] = 'Bulletin saved as draft. Publish it when ready to alert farmers.';
                } else {
                    $_SESSION['market_flash_error'] = 'The bulletin could not be saved (is the marketplace_bulletins migration applied?).';
                }
            } catch (Throwable $e) {
                error_log('Bulletin create unavailable: ' . $e->getMessage());
                $_SESSION['market_flash_error'] = 'Bulletins are not available yet — the marketplace_bulletins migration has not been applied on this server.';
            }
        }
        header('Location: admin_marketplace.php');
        exit;
    }

    if ($action === 'listing_pause' || $action === 'listing_release') {
        // 2026-12-13: the LIVE enum is (available|sold|removed) — the old
        // 'paused' writes silently failed, so pause = soft-delete 'removed'
        // and release restores 'available'.
        $listingId = (int)($_POST['listing_id'] ?? 0);
        try {
            if ($action === 'listing_pause') {
                $stmt = $conn->prepare("UPDATE produce_listings SET status = 'removed' WHERE id = ? AND status = 'available'");
            } else {
                $stmt = $conn->prepare("UPDATE produce_listings SET status = 'available' WHERE id = ? AND status = 'removed' AND quantity > 0");
            }
            if (!$stmt) throw new RuntimeException('prepare failed');
            $stmt->bind_param('i', $listingId);
            $stmt->execute();
            $changed = $stmt->affected_rows === 1;
            $stmt->close();
            $_SESSION[$changed ? 'market_flash' : 'market_flash_error'] = $changed
                ? ($action === 'listing_pause'
                    ? 'Listing removed from the market — buyers can no longer request it. The farmer can see and restore it from My Produce.'
                    : 'Listing released back to the marketplace (only possible while stock remains).')
                : ($action === 'listing_pause'
                    ? 'Only available listings can be removed.'
                    : 'Only removed listings with remaining stock can be restored.');
        } catch (Throwable $e) {
            error_log('Listing moderation unavailable: ' . $e->getMessage());
            $_SESSION['market_flash_error'] = 'The moderation change could not be saved.';
        }
        header('Location: admin_marketplace.php');
        exit;
    }

    if ($action === 'bulletin_publish' || $action === 'bulletin_retire') {
        $bulletinId = (int)($_POST['bulletin_id'] ?? 0);
        try {
            if ($action === 'bulletin_publish') {
                $stmt = $conn->prepare('UPDATE marketplace_bulletins SET is_active = 1, published_at = COALESCE(published_at, NOW()) WHERE id = ?');
                $stmt->bind_param('i', $bulletinId);
                $stmt->execute();
                $stmt->close();
                $produceStmt = $conn->prepare('SELECT produce_name FROM marketplace_bulletins WHERE id = ?');
                $produceStmt->bind_param('i', $bulletinId);
                $produceStmt->execute();
                $produceRow = $produceStmt->get_result()->fetch_assoc();
                $produceStmt->close();
                $_SESSION['market_flash'] = ($produceRow && vayuma_marketplace_broadcast($conn, $bulletinId, (string)$produceRow['produce_name']));
            } else {
                $stmt = $conn->prepare('UPDATE marketplace_bulletins SET is_active = 0 WHERE id = ?');
                $stmt->bind_param('i', $bulletinId);
                $stmt->execute();
                $stmt->close();
                $_SESSION['market_flash'] = 'Bulletin retired — it no longer shows on the marketplace.';
            }
        } catch (Throwable $e) {
            error_log('Bulletin state change unavailable: ' . $e->getMessage());
            $_SESSION['market_flash_error'] = 'The change could not be saved.';
        }
        header('Location: admin_marketplace.php');
        exit;
    }
    header('Location: admin_marketplace.php');
    exit;
}

/** Alert farmers about a published bulletin. Honest count, capped batch. */
function vayuma_marketplace_broadcast($conn, int $bulletinId, string $produce): string
{
    try {
        $farmerStmt = $conn->prepare("SELECT id FROM users WHERE role = 'farmer' ORDER BY id DESC LIMIT 500");
        if (!$farmerStmt) return 'Bulletin published, but the farmer alert could not be sent (farmer lookup unavailable).';
        $farmerStmt->execute();
        $farmerIds = array_map('intval', array_column($farmerStmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id'));
        $farmerStmt->close();
        $sent = 0;
        foreach ($farmerIds as $farmerId) {
            $ok = vayuma_notification_push(
                $conn,
                $farmerId,
                'marketplace_bulletin',
                'New on the marketplace: ' . mb_substr($produce, 0, 80),
                'The VAYUMA team announced availability of ' . $produce . '. Open the marketplace to see the details and take action yourself.',
                'bulletin:' . $bulletinId . ':' . $farmerId,
                null,
                null,
                null,
                ['priority' => 'normal']
            );
            if ($ok) $sent++;
        }
        return 'Bulletin published. ' . $sent . ' farmer notification(s) queued (deduplicated per farmer).';
    } catch (Throwable $e) {
        error_log('Bulletin broadcast unavailable: ' . $e->getMessage());
        return 'Bulletin published, but the farmer alert could not be sent.';
    }
}

// Listing data + bulletins for the console view
$bulletins = [];
try {
    $stmt = $conn->query('SELECT id, title, produce_name, quantity_available, unit, price_range, region, is_active, published_at, created_at FROM marketplace_bulletins ORDER BY is_active DESC, id DESC LIMIT 30');
    if ($stmt) $bulletins = $stmt->fetch_all(MYSQLI_ASSOC);
} catch (Throwable $e) {
    $bulletins = null; // migration not applied
}
$paystackSellers = [];
$paystackSellerSetupAvailable = true;
try {
    $stmt = $conn->query('SELECT user_id, shop_name, county, paystack_subaccount_code, paystack_subaccount_status FROM mp_seller_profiles ORDER BY shop_name LIMIT 100');
    if ($stmt) $paystackSellers = $stmt->fetch_all(MYSQLI_ASSOC);
} catch (Throwable $e) {
    $paystackSellerSetupAvailable = false;
}
$listings = [];
try {
    $stmt = $conn->query("SELECT id, produce_name, quantity, unit, price_per_unit, location, status, created_at FROM produce_listings ORDER BY created_at DESC LIMIT 20");
    if ($stmt) $listings = $stmt->fetch_all(MYSQLI_ASSOC);
} catch (Throwable $e) {
    $listings = [];
}

$navLinks = [
    'Admin Dashboard' => 'admin_dashboard.php',
    'Verification centre' => 'admin.php',
    'Verification queue' => 'admin_verification.php',
    'Subscriptions & pricing' => 'admin_subscriptions.php',
    'Marketplace console' => 'admin_marketplace.php',
    'Categories' => 'admin_categories.php',
    'AI dashboard' => 'admin_ai_dashboard.php',
    'Knowledge base' => 'admin_agro_knowledge.php',
    'Scheduling rules' => 'admin_agro_rules.php',
];
$showNav = false;
$hideWorkspaceBack = false;
require_once __DIR__ . '/includes/ui_simple.php';
?>
<?php if ($schemaMissing): ?><div class="va-toast va-toast--warn" role="status" aria-live="polite"><strong>Database schema incomplete.</strong> Run <a href="admin_setup.php">Admin &rarr; Database Setup</a>: <?= h(implode(', ', $schemaMissing)) ?>.</div><?php endif; ?>
<main class="va-page-main">
  <div class="va-container">
    <nav class="fw-subnav" aria-label="Admin sections">
      <?php foreach ($navLinks as $label => $href): ?><a href="<?= h($href) ?>"<?= basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === $href ? ' class="is-active" aria-current="page"' : '' ?>><?= h($label) ?></a><?php endforeach; ?>
    </nav>
    <h1 class="va-section--title" style="margin:0 0 4px;">Marketplace console</h1>
    <p class="va-text-sm va-text-muted" style="margin:0 0 18px;">Curate market availability bulletins and keep an eye on live listings. Publishing alerts farmers in-app only — no SMS is ever claimed.</p>

    <?php if ($flash !== ''): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg"><?= h($flash) ?></div></div><?php endif; ?>
    <?php if ($flashError !== ''): ?><div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg"><?= h($flashError) ?></div></div><?php endif; ?>

    <section class="fc-panel" style="margin-bottom:18px;">
      <h2 class="va-section--title">Seller Paystack settlement accounts</h2>
      <p class="va-text-sm va-text-muted">Payments stay locked until reconciliation review. Add a seller's Paystack subaccount code only after verifying the seller and account in Paystack. VAYUMA's platform fee is <?= h(vayuma_marketplace_fee_label()) ?> of the order total; provider fees are separate.</p>
      <?php if (!$paystackSellerSetupAvailable): ?>
        <p class="va-text-sm va-text-muted">Apply <code>database/migrations/paystack_marketplace_split.sql</code> after the marketplace-store migration to manage seller settlement codes.</p>
      <?php elseif (!$paystackSellers): ?>
        <p class="va-text-sm va-text-muted">No seller profiles are available yet.</p>
      <?php else: ?>
        <div class="va-table-scroll" tabindex="0" role="region" aria-label="Seller settlement accounts"><table class="va-table">
          <thead><tr><th>Seller</th><th>Paystack subaccount</th><th>Status</th><th>Save</th></tr></thead>
          <tbody><?php foreach ($paystackSellers as $seller): $sellerFormId = 'paystack-seller-' . (int)$seller['user_id']; ?>
            <tr>
              <td><?= h($seller['shop_name']) ?> · <?= h($seller['county']) ?></td>
              <td><input form="<?= h($sellerFormId) ?>" name="subaccount_code" maxlength="100" pattern="ACCT_[A-Za-z0-9]+" value="<?= h($seller['paystack_subaccount_code'] ?? '') ?>" aria-label="Paystack subaccount code for <?= h($seller['shop_name']) ?>"></td>
              <td><select form="<?= h($sellerFormId) ?>" name="subaccount_status" aria-label="Settlement status for <?= h($seller['shop_name']) ?>">
                <?php foreach (['unconfigured' => 'Unconfigured', 'pending' => 'Pending verification', 'verified' => 'Verified', 'disabled' => 'Disabled'] as $key => $label): ?>
                  <option value="<?= h($key) ?>" <?= ($seller['paystack_subaccount_status'] ?? 'unconfigured') === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
              </select></td>
              <td><form id="<?= h($sellerFormId) ?>" method="post"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="paystack_seller_account"><input type="hidden" name="seller_id" value="<?= (int)$seller['user_id'] ?>"><button type="submit" class="va-btn va-btn--outline va-btn--sm">Save</button></form></td>
            </tr>
          <?php endforeach; ?></tbody>
        </table></div>
      <?php endif; ?>
    </section>

    <section class="fc-panel" style="margin-bottom:18px;">
      <h2 class="va-section--title">Add a market bulletin</h2>
      <form method="post" style="display:grid;gap:10px;max-width:640px;">
        <?= vayuma_csrf_field() ?>
        <input type="hidden" name="action" value="bulletin_create">
        <label class="va-text-sm">Headline <input type="text" name="title" maxlength="160" required placeholder="e.g. Maize stocks ready in Nakuru"></label>
        <label class="va-text-sm">Produce name <input type="text" name="produce_name" maxlength="120" required placeholder="e.g. Maize"></label>
        <label class="va-text-sm">Category <input type="text" name="category" maxlength="60" placeholder="optional, e.g. grains"></label>
        <label class="va-text-sm">Quantity available <input type="text" name="quantity_available" maxlength="120" placeholder="e.g. 200 bags (90 kg)"></label>
        <label class="va-text-sm">Unit <input type="text" name="unit" maxlength="30" placeholder="e.g. bags"></label>
        <label class="va-text-sm">Price guide <input type="text" name="price_range" maxlength="120" placeholder="e.g. KES 55–60 per kg"></label>
        <label class="va-text-sm">Region <input type="text" name="region" maxlength="120" placeholder="e.g. Nakuru"></label>
        <label class="va-text-sm">Notes <textarea name="notes" rows="2" maxlength="500" placeholder="optional context for farmers"></textarea></label>
        <label class="fc-confirm"><input type="checkbox" name="publish_now" checked> Publish now and alert farmers</label>
        <button type="submit" class="va-btn va-btn--primary va-btn--sm" data-busy-label="Saving…">Save bulletin</button>
      </form>
    </section>

    <section class="fc-panel" style="margin-bottom:18px;">
      <h2 class="va-section--title">Bulletins</h2>
      <?php if ($bulletins === null): ?>
        <p class="va-text-sm va-text-muted">The marketplace_bulletins migration has not been applied on this server yet — bulletins are unavailable (honest state, not an error).</p>
      <?php elseif (!$bulletins): ?>
        <p class="va-text-sm va-text-muted">No bulletins yet.</p>
      <?php else: ?>
        <div class="va-table-scroll" tabindex="0" role="region" aria-label="Market bulletins"><table class="va-table">
          <thead><tr><th>Produce</th><th>Headline</th><th>Quantity</th><th>Region</th><th>State</th><th></th></tr></thead>
          <tbody>
            <?php foreach ($bulletins as $bulletin): ?>
              <tr>
                <td><strong><?= h((string)$bulletin['produce_name']) ?></strong></td>
                <td><?= h((string)$bulletin['title']) ?></td>
                <td><?= h(trim((string)$bulletin['quantity_available'] . (($bulletin['quantity_available'] ?? '') !== '' && ($bulletin['unit'] ?? '') !== '' ? ' ' . $bulletin['unit'] : ''))) ?></td>
                <td><?= h((string)($bulletin['region'] ?? '—')) ?></td>
                <td><?= (int)$bulletin['is_active'] === 1 ? '<span class="fc-chip fc-status--completed">Live</span>' : '<span class="fc-chip">Draft/retired</span>' ?></td>
                <td>
                  <form method="post" style="display:inline;"><?= vayuma_csrf_field() ?>
                    <input type="hidden" name="bulletin_id" value="<?= (int)$bulletin['id'] ?>">
                    <?php if ((int)$bulletin['is_active'] === 1): ?>
                      <input type="hidden" name="action" value="bulletin_retire">
                      <button type="submit" class="va-btn va-btn--outline va-btn--sm">Retire</button>
                    <?php else: ?>
                      <input type="hidden" name="action" value="bulletin_publish">
                      <button type="submit" class="va-btn va-btn--primary va-btn--sm">Publish &amp; alert</button>
                    <?php endif; ?>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    </section>

    <section class="fc-panel">
      <h2 class="va-section--title">Latest farmer listings</h2>
      <p class="va-text-sm va-text-muted" style="margin:0 0 10px;">Moderation: remove an available listing from the market or restore a removed one (stock permitting). The farmer keeps full control of their listing content.</p>
      <?php if (!$listings): ?>
        <p class="va-text-sm va-text-muted">No listings yet.</p>
      <?php else: ?>
        <div class="va-table-scroll" tabindex="0" role="region" aria-label="Latest listings"><table class="va-table">
          <thead><tr><th>Produce</th><th>Quantity</th><th>Price</th><th>Location</th><th>Status</th><th>Added</th><th>Moderation</th></tr></thead>
          <tbody>
            <?php foreach ($listings as $listing): ?>
              <tr>
                <td><strong><?= h((string)$listing['produce_name']) ?></strong></td>
                <td><?= h((string)$listing['quantity']) ?> <?= h((string)$listing['unit']) ?></td>
                <td><?= h((string)$listing['price_per_unit']) ?>/<?= h((string)$listing['unit']) ?></td>
                <td><?= h((string)$listing['location']) ?></td>
                <td><?= h((string)$listing['status']) ?></td>
                <td><?= h(substr((string)$listing['created_at'], 0, 10)) ?></td>
                <td>
                  <form method="post" style="display:inline;"><?= vayuma_csrf_field() ?>
                    <input type="hidden" name="listing_id" value="<?= (int)$listing['id'] ?>">
                    <?php if ((string)$listing['status'] === 'available'): ?>
                      <input type="hidden" name="action" value="listing_pause">
                      <button type="submit" class="va-btn va-btn--outline va-btn--sm">Pause</button>
                    <?php elseif ((string)$listing['status'] === 'removed'): ?>
                      <input type="hidden" name="action" value="listing_release">
                      <button type="submit" class="va-btn va-btn--primary va-btn--sm">Release</button>
                    <?php endif; ?>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    </section>
  </div>
</main>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
