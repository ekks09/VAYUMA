<?php
/**
 * VAYUMA TRIX — Verified Produce Records / Provenance (Pillar 3).
 * Farmers create traceable batch records tied to their farms; buyers can look
 * up any batch code to verify origin. Each record has a verifiable hash.
 */
session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/role_routes.php';
require_once __DIR__ . '/includes/trust_engine.php';
require_once __DIR__ . '/includes/csrf.php';
$simpleShellOnly = true;
$showSidebarMenu = isset($_SESSION['user_id']) && ($_SESSION['logged_in'] ?? false) === true;
$dashboardShell = $showSidebarMenu;
$showNav = false;
$pageTitle = 'Produce Passport';
require_once __DIR__ . '/includes/ui_simple.php';
require_once __DIR__ . '/config/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php?return_to=produce_passport.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$notice = (string)($_SESSION['passport_notice'] ?? '');
$noticeType = (string)($_SESSION['passport_notice_type'] ?? 'success');
unset($_SESSION['passport_notice'], $_SESSION['passport_notice_type']);

// Optional lookup mode (buyers / anyone with a batch code).
$lookupCode = trim((string)($_GET['batch'] ?? ''));
$lookupRecord = null;
if ($lookupCode !== '') {
    $lookupRecord = vayuma_trust_provenance_lookup($conn, $lookupCode);
}

// Farmer's active farm (for defaults).
$farmLocation = ''; $county = '';
try {
    $stmt = $conn->prepare("SELECT farm_location, county FROM farms WHERE user_id=? AND is_active=1 ORDER BY id DESC LIMIT 1");
    $stmt->bind_param('i', $userId); $stmt->execute();
    $farm = $stmt->get_result()->fetch_assoc(); $stmt->close();
    $farmLocation = $farm['farm_location'] ?? '';
    $county = $farm['county'] ?? '';
} catch (Throwable $e) { /* no farm yet */ }

$records = vayuma_trust_provenance_for_farmer($conn, $userId, 25);

$e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
?>

<div class="va-section va-mb-6">
  <h1 class="va-section--title va-text-2xl">Produce Passport</h1>
  <p class="va-section--sub va-mb-0">Create traceable, verifiable records for your produce. Buyers can confirm any batch's origin with its code.</p>
</div>

<?php if ($notice !== ''): ?>
  <div class="va-alert va-alert--<?= $e($noticeType === 'error' ? 'error' : 'success') ?>" role="status"><?= $e($notice) ?></div>
<?php endif; ?>

<!-- Lookup by batch code -->
<section class="va-card va-card--p va-mb-6">
  <h2 class="va-section--title va-mb-3">Verify a batch code</h2>
  <p class="va-text-sm va-text-secondary va-mb-3">Enter a batch code to check its verified origin and input logs.</p>
  <form method="get" action="produce_passport.php" class="va-d-flex va-gap-2 va-flex-wrap">
    <input class="va-input" name="batch" maxlength="40" placeholder="e.g. VP-1A2B3C4D" value="<?= $e($lookupCode) ?>" style="flex:1;min-width:200px;">
    <button type="submit" class="va-btn va-btn--primary va-btn--sm">Verify</button>
  </form>
  <?php if ($lookupRecord): ?>
    <div class="va-mk-feat-item va-mt-3">
      <div class="va-d-flex va-justify-between va-items-center va-mb-2 va-wrap va-gap-2">
        <div><div class="va-font-bold va-text-primary"><?= $e($lookupRecord['batch_code']) ?></div><div class="va-text-xs va-text-muted"><?= $e($lookupRecord['crop_type']) ?></div></div>
        <span class="va-badge <?= $lookupRecord['status'] === 'verified' ? 'va-badge--paid' : 'va-badge--warning' ?> va-text-xs"><?= $e(ucfirst((string)$lookupRecord['status'])) ?></span>
      </div>
      <div class="va-d-grid va-gap-3 va-grid-2col va-text-sm">
        <div><div class="va-text-xs va-text-muted">Farmer</div><div class="va-font-semibold"><?= $e($lookupRecord['farmer_name'] ?? '—') ?></div></div>
        <div><div class="va-text-xs va-text-muted">Harvest date</div><div class="va-font-semibold"><?= $lookupRecord['harvest_date'] ? $e((string)$lookupRecord['harvest_date']) : '—' ?></div></div>
        <div class="va-grid-full"><div class="va-text-xs va-text-muted">Farm location</div><div class="va-font-semibold"><?= $e($lookupRecord['farm_location'] ?? '—') ?></div></div>
        <div class="va-grid-full"><div class="va-text-xs va-text-muted">Verification hash</div><div class="va-font-semibold va-font-mono"><?= $e($lookupRecord['verification_hash'] ?? '—') ?></div></div>
      </div>
    </div>
  <?php elseif ($lookupCode !== ''): ?>
    <p class="va-text-sm va-text-muted va-mt-3 va-mb-0">No record found for that batch code.</p>
  <?php endif; ?>
</section>

<div class="va-dash-content-grid va-mk-split-360">
  <!-- Create form -->
  <section class="va-dash-panel">
    <h2>New produce record</h2>
    <form method="post" action="produce_passport_save.php" class="va-d-flex va-col va-gap-3">
      <?= vayuma_csrf_field() ?>
      <input type="hidden" name="action" value="create">
      <div class="va-field">
        <label class="va-field-label" for="p-crop">Crop *</label>
        <input id="p-crop" class="va-input" name="crop" required maxlength="80" placeholder="e.g. Maize" value="">
      </div>
      <div class="va-d-grid va-gap-3 va-grid-2col">
        <div class="va-field">
          <label class="va-field-label" for="p-harvest">Harvest date</label>
          <input id="p-harvest" class="va-input" type="date" name="harvest_date" value="<?= date('Y-m-d') ?>">
        </div>
        <div class="va-field">
          <label class="va-field-label" for="p-county">County</label>
          <input id="p-county" class="va-input" name="county" maxlength="120" value="<?= $e($county) ?>">
        </div>
      </div>
      <div class="va-field">
        <label class="va-field-label" for="p-location">Farm location *</label>
        <input id="p-location" class="va-input" name="farm_location" required maxlength="150" value="<?= $e($farmLocation) ?>">
      </div>
      <div class="va-field">
        <label class="va-field-label" for="p-inputs">Input logs (seed, fertilizer, pesticide — one per line)</label>
        <textarea id="p-inputs" class="va-input" name="input_logs" rows="4" maxlength="2000" placeholder="Certified maize seed&#10;Basal fertilizer 20kg/acre"></textarea>
      </div>
      <button type="submit" class="va-btn va-btn--primary">Create record</button>
    </form>
  </section>

  <!-- Farmer's records -->
  <section class="va-dash-panel">
    <h2>Your records (<?= count($records) ?>)</h2>
    <?php if ($records === []): ?>
      <p class="va-text-sm va-text-muted">No produce records yet. Create your first traceable batch using the form.</p>
    <?php else: ?>
      <div class="va-d-flex va-col va-gap-3">
        <?php foreach ($records as $r): ?>
          <div class="va-card va-card--p va-mb-4">
            <div class="va-d-flex va-justify-between va-items-center va-mb-2 va-wrap va-gap-2">
              <div>
                <div class="va-font-bold va-text-primary"><?= $e($r['batch_code']) ?></div>
                <div class="va-text-xs va-text-muted"><?= $e($r['crop_type']) ?> · <?= $r['harvest_date'] ? $e((string)$r['harvest_date']) : 'No date' ?></div>
              </div>
              <span class="va-badge <?= $r['status'] === 'verified' ? 'va-badge--paid' : 'va-badge--warning' ?> va-text-xs"><?= $e(ucfirst((string)$r['status'])) ?></span>
            </div>
            <div class="va-text-xs va-text-muted va-mb-2"><?= $e($r['farm_location'] ?? '—') ?></div>
            <?php if ($r['status'] !== 'verified'): ?>
              <form method="post" action="produce_passport_save.php">
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="action" value="verify">
                <input type="hidden" name="record_id" value="<?= (int)$r['id'] ?>">
                <button type="submit" class="va-btn va-btn--outline va-btn--sm">Mark verified</button>
              </form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</div>

<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
