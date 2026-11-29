<?php
/**
 * VAYUMA — Contextual AI agricultural advisor (Step 4).
 * Grounded RAG: answers only from the farmer's own records, the verified
 * knowledge base and the farm weather service. Replies are validated, stored
 * as AI-generated material with cited sources, and never execute or alter
 * anything. Requires recorded agronomic consent.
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
require_once __DIR__ . '/lib/agronomy_knowledge.php';
require_once __DIR__ . '/lib/ai_advisor.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: login.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'farmer') { header('Location: dashboard.php'); exit; }

if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

$userId = (int)$_SESSION['user_id'];
$activePage = basename($_SERVER['PHP_SELF']);

$navLinks = [
    'Overview' => 'farmer_dashboard.php',
    'My Farms' => 'my_farms.php',
    'Farm Calendar' => 'calendar.php',
    'Crops & Enterprises' => 'crops_enterprises.php',
    'Farm Profile' => 'farm.php',
    'Agricultural Services' => 'services.php',
    'Help & Support' => 'help_support.php',
    'Profile & Settings' => 'profile.php?return_to=farm_ai_advisor.php',
];

$farms = vayuma_farmer_farms($conn, $userId);
$dbFailed = $farms === null;
$farms = $farms ?? [];

/* Consent is required before farm information can be used for recommendations. */
$consentAt = null;
$stmt = $conn->prepare('SELECT agronomic_consent_at FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1');
if ($stmt) {
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $consentAt = $stmt->get_result()->fetch_assoc()['agronomic_consent_at'] ?? null;
    $stmt->close();
}
$aiConfigured = getenv('VAYUMA_AI_EXTERNAL_ENABLED') === '1';

$flashError = '';
$result = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$dbFailed) {
    if (!vayuma_csrf_valid()) {
        $flashError = 'Your session expired. Please try again.';
    } elseif (!$consentAt) {
        $flashError = 'VAYUMA needs your recorded permission before using your farm information for recommendations. You can give it during farm setup.';
    } else {
        $farmId = (int)($_POST['farm_id'] ?? 0);
        $cropId = (int)($_POST['crop_id'] ?? 0) ?: null;
        $question = (string)($_POST['question'] ?? '');
        $language = ($_POST['language'] ?? 'en') === 'sw' ? 'sw' : 'en';
        $result = vayuma_ai_recommendation($conn, $userId, $farmId, $cropId, $question, $language);
        if (!$result['ok']) $flashError = $result['message'];
    }
}

/* Recent AI advisories for this farmer (with provenance). */
$past = [];
if (!$dbFailed) {
    $stmt = $conn->prepare('SELECT r.*, f.farm_name FROM farm_recommendations r INNER JOIN farms f ON f.id=r.farm_id WHERE r.user_id=? AND r.basis="ai_rag" ORDER BY r.created_at DESC LIMIT 10');
    if ($stmt) {
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $past = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
}
$cropsByFarm = [];
if (!$dbFailed) foreach ($farms as $farmItem) $cropsByFarm[(int)$farmItem['id']] = vayuma_farm_crops($conn, (int)$farmItem['id']) ?? [];

require_once __DIR__ . '/includes/ui_simple.php';
?>
<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>

    <div class="va-main--content" style="min-width:0;">
      <link rel="stylesheet" href="frontend/css/farm-calendar.css?v=1">

      <nav class="fw-subnav" aria-label="Workspace sections">
        <?php foreach ($navLinks as $label => $href): ?>
          <a href="<?= h($href) ?>" class="<?= $activePage === strtok((string)$href, '?') ? 'is-active' : '' ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
      </nav>

      <header class="fc-head">
        <div>
          <h1 class="va-text-xl va-font-semibold">Farm Advisor</h1>
          <p class="va-text-muted va-text-sm">Ask about your crops using your own farm records, VAYUMA's knowledge base and the latest weather context. Answers cite their sources and are never treated as verified institutional guidance.</p>
        </div>
      </header>

      <?php if ($flashError !== ''): ?>
        <div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg"><?= h($flashError) ?></div></div>
      <?php endif; ?>

      <?php if (!$aiConfigured): ?>
        <div class="va-toast va-toast--success" role="status"><div class="va-toast--msg">The AI advisor is not enabled in this environment. Your calendar, knowledge base and weather checks keep working normally.</div></div>
      <?php endif; ?>

      <?php if ($dbFailed): ?>
        <div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg">The advisor could not be loaded. Please try again shortly.</div></div>
      <?php elseif (!$farms): ?>
        <section class="fc-panel">
          <h2 class="va-text-base va-font-semibold">Create a farm first</h2>
          <p class="va-text-sm va-text-muted">The advisor works from your farm records. <a href="my_farms.php">Create a farm</a> to begin.</p>
        </section>
      <?php else: ?>
        <section class="fc-panel">
          <form method="post"><?= vayuma_csrf_field() ?>
            <div class="fc-form-grid">
              <label for="fa-farm">Farm
                <select id="fa-farm" name="farm_id" required>
                  <?php foreach ($farms as $farmItem): ?>
                    <option value="<?= (int)$farmItem['id'] ?>"><?= h((string)$farmItem['farm_name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <label for="fa-crop">Focus enterprise (optional)
                <select id="fa-crop" name="crop_id">
                  <option value="">—</option>
                  <?php foreach (($cropsByFarm[(int)($farms[0]['id'] ?? 0)] ?? []) as $farmCrop): ?>
                    <option value="<?= (int)$farmCrop['id'] ?>"><?= h((string)$farmCrop['crop_name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <label for="fa-lang">Language
                <select id="fa-lang" name="language">
                  <option value="en">English</option>
                  <option value="sw">Kiswahili</option>
                </select>
              </label>
            </div>
            <label for="fa-question" class="va-text-sm">Your question</label>
            <textarea id="fa-question" name="question" rows="3" maxlength="800" required class="va-input" style="width:100%;margin:6px 0 12px;" placeholder="e.g. My maize was planted three weeks ago — what should I be checking now, and is the coming weather a concern?"></textarea>
            <button type="submit" class="va-btn va-btn--primary">Ask the advisor</button>
            <p class="va-text-xs va-text-muted" style="margin-top:8px;">Deterministic rules and the knowledge base are authoritative. The AI explains; it never changes your records, schedules or activities automatically.</p>
          </form>
        </section>

        <?php if ($result !== null && $result['ok']): $rec = $result['recommendation']; ?>
          <section class="fc-panel" aria-live="polite">
            <h2 class="va-text-base va-font-semibold"><span class="fc-chip fc-chip--ai">AI advisory (unverified)</span> <?= h((string)$rec['title']) ?></h2>
            <div class="va-text-sm"><?= nl2br(h((string)$rec['body'])) ?></div>
            <?php if ($rec['suggested_action']): ?><p class="va-text-sm" style="margin-top:8px;"><strong>Suggested next step:</strong> <?= h((string)$rec['suggested_action']) ?></p><?php endif; ?>
            <p class="va-text-xs va-text-muted" style="margin-top:8px;">Confidence: <?= h((string)$rec['confidence']) ?></p>
            <?php if ($result['knowledge_used']): ?>
              <div class="fc-why">
                <h4 class="va-text-xs va-font-semibold">Sources used</h4>
                <?php foreach ($result['knowledge_used'] as $sourceLine): ?>
                  <p class="va-text-xs"><?= h((string)$sourceLine) ?></p>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
            <p class="va-text-xs va-text-muted">Saved to your farm's recommendations in the <a href="calendar.php">Farm Calendar</a>.</p>
          </section>
        <?php endif; ?>

        <?php if ($past): ?>
          <section class="fc-panel">
            <h2 class="va-text-base va-font-semibold">Previous advisories</h2>
            <ul class="fc-list">
              <?php foreach ($past as $item): ?>
                <li class="fc-recommendation">
                  <div>
                    <span class="fc-chip <?= $item['status'] === 'dismissed' ? 'fc-status--skipped' : 'fc-chip--ai' ?>"><?= h(ucfirst((string)$item['status'])) ?></span>
                    <strong><?= h((string)$item['title']) ?></strong>
                    <p class="va-text-sm"><?= nl2br(h(mb_substr((string)$item['body'], 0, 400))) ?></p>
                    <p class="va-text-xs va-text-muted"><?= h((string)$item['farm_name']) ?> · <?= h(substr((string)$item['created_at'], 0, 16)) ?><?= $item['source_labels'] ? ' · Sources: ' . h((string)$item['source_labels']) : '' ?></p>
                  </div>
                </li>
              <?php endforeach; ?>
            </ul>
          </section>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
</main>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
