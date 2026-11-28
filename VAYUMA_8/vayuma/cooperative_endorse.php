<?php
/**
 * VAYUMA TRIX — Cooperative Endorsement Workflow (Pillar 3).
 * Cooperatives endorse verified members; endorsements render as trust badges
 * on profiles and marketplace listings.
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
$pageTitle = 'Endorsements';
require_once __DIR__ . '/includes/ui_simple.php';
require_once __DIR__ . '/config/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php?return_to=cooperative_endorse.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$role = (string)($_SESSION['role'] ?? '');
if ($role !== 'cooperative') {
    header('Location: ' . (vayuma_role_route($role, 'dashboard') ?? 'dashboard.php'));
    exit;
}

$notice = (string)($_SESSION['endorse_notice'] ?? '');
$noticeType = (string)($_SESSION['endorse_notice_type'] ?? 'success');
unset($_SESSION['endorse_notice'], $_SESSION['endorse_notice_type']);

// Endorsement types offered.
$types = ['trusted_partner', 'reliable_supplier', 'community_champion'];

// Verified members eligible for endorsement (farmers/buyers/suppliers).
$candidates = [];
try {
    $stmt = $conn->prepare(
        "SELECT u.id, u.full_name, u.role, sp.verification_status,
                (SELECT overall_score FROM stakeholder_reputation r WHERE r.user_id=u.id) AS reputation
         FROM users u
         LEFT JOIN stakeholder_profiles sp ON sp.user_id=u.id
         WHERE u.id<>? AND u.role IN ('farmer','buyer','input_supplier','cooperative','transport_provider')
         ORDER BY sp.verification_status='verified' DESC, u.full_name ASC
         LIMIT 100"
    );
    $stmt->bind_param('i', $userId); $stmt->execute();
    while ($row = $stmt->get_result()->fetch_assoc()) {
        $row['already_endorsed'] = [];
        $row['endorsement_type'] = '';
        $candidates[] = $row;
    }
    $stmt->close();
} catch (Throwable $e) { error_log('VAYUMA endorse candidates failed: ' . $e->getMessage()); }

// Attach existing active endorsements for this cooperative.
$myEndorsements = [];
try {
    $stmt = $conn->prepare('SELECT endorsed_user_id, endorsement_type FROM cooperative_endorsements WHERE cooperative_id=? AND status=?active');
    $stmt->bind_param('is', $userId, 'active'); $stmt->execute();
    while ($row = $stmt->get_result()->fetch_assoc()) {
        $myEndorsements[$row['endorsed_user_id']][] = $row['endorsement_type'];
    }
    $stmt->close();
} catch (Throwable $e) { error_log('VAYUMA endorse list failed: ' . $e->getMessage()); }
foreach ($candidates as &$c) {
    $c['already_endorsed'] = $myEndorsements[$c['id']] ?? [];
}
unset($c);

$e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
?>

<div class="va-section va-mb-6">
  <h1 class="va-section--title va-text-2xl">Cooperative Endorsements</h1>
  <p class="va-section--sub va-mb-0">Endorse verified members to build the VAYUMA trust network. Endorsements appear as badges on profiles and marketplace listings.</p>
</div>

<?php if ($notice !== ''): ?>
  <div class="va-alert va-alert--<?= $e($noticeType === 'error' ? 'error' : 'success') ?>" role="status"><?= $e($notice) ?></div>
<?php endif; ?>

<section class="va-dash-panel">
  <h2>Verified members (<?= count($candidates) ?>)</h2>
  <?php if ($candidates === []): ?>
    <p class="va-text-sm va-text-muted">No verified members to endorse yet. Endorsement badges appear here once members are verified.</p>
  <?php else: ?>
    <div class="va-d-grid va-gap-4 va-grid-min">
      <?php foreach ($candidates as $c): ?>
        <?php $verified = ($c['verification_status'] ?? '') === 'verified'; ?>
        <div class="va-card va-card--p va-mb-4">
          <div class="va-d-flex va-justify-between va-items-center va-mb-2 va-wrap va-gap-2">
            <div>
              <div class="va-font-bold va-text-primary"><?= $e($c['full_name']) ?></div>
              <div class="va-text-xs va-text-muted"><?= $e(str_replace('_', ' ', (string)$c['role'])) ?></div>
            </div>
            <div class="va-d-flex va-gap-2 va-items-center">
              <?php if ($verified): ?>
                <span class="va-badge va-badge--paid va-text-xs">Verified</span>
              <?php else: ?>
                <span class="va-badge va-badge--warning va-text-xs">Pending</span>
              <?php endif; ?>
              <?php if (!empty($c['reputation'])): ?>
                <span class="va-badge va-badge--negotiated va-text-xs">Score <?= (int)$c['reputation'] ?></span>
              <?php endif; ?>
            </div>
          </div>
          <?php if (!empty($c['already_endorsed'])): ?>
            <div class="va-d-flex va-gap-2 va-mb-2 va-flex-wrap">
              <?php foreach ($c['already_endorsed'] as $et): ?>
                <span class="va-badge va-badge--paid va-text-xs"><?= $e(ucfirst(str_replace('_', ' ', $et))) ?></span>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
          <div class="va-d-flex va-gap-2 va-flex-wrap">
            <?php if ($verified && empty($c['already_endorsed'])): ?>
              <form method="post" action="cooperative_endorse_save.php" class="va-d-flex va-gap-2 va-items-center">
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="action" value="endorse">
                <input type="hidden" name="user_id" value="<?= (int)$c['id'] ?>">
                <select class="va-input va-mk-qty-input" name="endorsement_type" style="min-width:140px;">
                  <?php foreach ($types as $t): ?><option value="<?= $e($t) ?>"><?= $e(ucfirst(str_replace('_', ' ', $t))) ?></option><?php endforeach; ?>
                </select>
                <button type="submit" class="va-btn va-btn--primary va-btn--sm">Endorse</button>
              </form>
            <?php elseif ($verified && !empty($c['already_endorsed'])): ?>
              <form method="post" action="cooperative_endorse_save.php">
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="action" value="revoke">
                <input type="hidden" name="user_id" value="<?= (int)$c['id'] ?>">
                <button type="submit" class="va-text-sm va-font-semibold va-text-danger va-cursor-pointer">Revoke endorsement</button>
              </form>
            <?php else: ?>
              <span class="va-text-xs va-text-muted">Endorsements are available after verification.</span>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
