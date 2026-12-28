<?php
/**
 * VAYUMA — Agricultural Intelligence (Step 5 mobile screen).
 * VAYUMA's signature capability in one place: contextual recommendations with
 * provenance (Keep / Dismiss / Convert to calendar activity), the grounded AI
 * advisor conversation, and the agronomic knowledge base reading experience.
 * Deterministic rules and verified knowledge are authoritative; AI output is
 * always labelled unverified and never auto-applied.
 */
session_start();
require_once __DIR__ . '/includes/language.php';
$simpleShellOnly = true;
$showSidebarMenu = true;
$dashboardShell = true;
$showNav = false;
$mobileNav = true;
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/subscription_guard.php';
require_once __DIR__ . '/includes/subscription_banner.php';
require_once __DIR__ . '/includes/farm_workspace.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/lib/agronomy_scheduler.php';
require_once __DIR__ . '/lib/agronomy_knowledge.php';
require_once __DIR__ . '/lib/weather_service.php';
require_once __DIR__ . '/lib/farm_notifications.php';
require_once __DIR__ . '/lib/farm_intelligence.php';
require_once __DIR__ . '/lib/farm_weather_live.php';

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
$farms = vayuma_farmer_farms($conn, $userId);
$dbFailed = $farms === null;
$farms = $farms ?? [];
$selectedFarmId = isset($_GET['farm']) ? (int)$_GET['farm'] : null;
if ($selectedFarmId !== null && $selectedFarmId < 1) $selectedFarmId = null;
if ($selectedFarmId === null && $farms) $selectedFarmId = (int)$farms[0]['id'];
$selectedFarm = null;
foreach ($farms as $farmItem) if ($selectedFarmId !== null && (int)$farmItem['id'] === $selectedFarmId) $selectedFarm = $farmItem;
$crops = ($selectedFarm && !$dbFailed) ? (vayuma_farm_crops($conn, $selectedFarmId) ?? []) : [];
$selectedCropId = isset($_GET['crop']) ? (int)$_GET['crop'] : null;
if ($selectedCropId !== null && $selectedCropId < 1) $selectedCropId = null;
$selectedCrop = null;
foreach ($crops as $cropItem) if ($selectedCropId !== null && (int)$cropItem['id'] === $selectedCropId) $selectedCrop = $cropItem;

/* Live weather + follow-up steps for the selected farm. Failures degrade to an
   honest empty state rather than breaking the page. */
$intelLive = ['wx' => null, 'coords' => ['lat' => null, 'lon' => null, 'label' => '', 'mode' => 'none', 'approximate' => false]];
$intelTodos = [];
$intelProfile = ['experience_level' => 'beginner'];
if ($selectedFarm && !$dbFailed) {
    $intelLive = vayuma_livewx_farm_payload($conn, $userId, (int)$selectedFarmId, $selectedFarm);
    try {
        $intelProfile = vayuma_intel_profile($conn, $userId);
        $intelDate = vayuma_intel_today();
        $intelWx = vayuma_intel_weather_day($conn, $selectedFarm, $intelDate);
        $intelTodoState = vayuma_intel_ensure_todos($conn, $userId, (int)$selectedFarmId, [
            'farm' => $selectedFarm, 'crops' => $crops, 'weather' => $intelWx,
            'date' => $intelDate, 'profile' => $intelProfile,
            'plan_keys' => [], 'lang' => $current_language ?? null,
        ]);
        if (!empty($intelTodoState['ok'])) {
            $intelTodos = (array)($intelTodoState['todos'] ?? []);
            vayuma_intel_push_daily($conn, $userId, (int)$selectedFarmId, [], $intelTodos, $intelDate);
        }
    } catch (Throwable $intelError) {
        error_log('VAYUMA recommendation steps unavailable: ' . get_class($intelError));
    }
}

$consentAt = null;
try {
    $stmt = $conn->prepare('SELECT agronomic_consent_at FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $consentAt = $stmt->get_result()->fetch_assoc()['agronomic_consent_at'] ?? null;
    $stmt->close();
} catch (Throwable $e) {
    error_log('VAYUMA agronomic consent lookup unavailable: ' . $e->getMessage());
}
require_once __DIR__ . '/lib/ai/enabled.php';
$aiEnabled = vayuma_ai_external_enabled();

$flash = (string)($_SESSION['intel_flash'] ?? '');
$flashError = (string)($_SESSION['intel_flash_error'] ?? '');
unset($_SESSION['intel_flash'], $_SESSION['intel_flash_error']);

/* Ask flow (no-JS safe POST → redirect; the drawer uses the fetch API). */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ask' && !$dbFailed) {
    if (!vayuma_csrf_valid()) {
        $_SESSION['intel_flash_error'] = 'Your session expired. Please try again.';
    } elseif (!$consentAt) {
        $_SESSION['intel_flash_error'] = 'VAYUMA needs your recorded permission before using your farm information for recommendations (Farm setup, consent step).';
    } else {
        require_once __DIR__ . '/lib/ai_advisor.php';
        $now = time();
        $_SESSION['farm_ai_requests'] = array_values(array_filter($_SESSION['farm_ai_requests'] ?? [], static fn($t) => is_int($t) && $t > $now - 3600));
        if (count($_SESSION['farm_ai_requests']) >= 10) {
            $_SESSION['intel_flash_error'] = 'You have asked several questions recently. Please wait a little before asking again.';
        } else {
            $_SESSION['farm_ai_requests'][] = $now;
            $result = vayuma_ai_recommendation($conn, $userId, (int)($_POST['farm_id'] ?? 0), (int)($_POST['crop_id'] ?? 0) ?: null, (string)($_POST['question'] ?? ''), ($_POST['language'] ?? 'en') === 'sw' ? 'sw' : 'en');
            $_SESSION[$result['ok'] ? 'intel_flash' : 'intel_flash_error'] = $result['message'];
        }
    }
    header('Location: intelligence.php?farm=' . $selectedFarmId . ($selectedCropId ? '&crop=' . $selectedCropId : '') . '#insights');
    exit;
}

/* Pending recommendations (with convert-to-activity support via the API). */
$recommendations = [];
$history = [];
if (!$dbFailed) {
    $stmt = $conn->prepare('SELECT r.*, f.farm_name, c.crop_name FROM farm_recommendations r INNER JOIN farms f ON f.id=r.farm_id LEFT JOIN farm_crops c ON c.id=r.crop_id WHERE r.user_id=? AND r.status="pending" ORDER BY r.created_at DESC LIMIT 15');
    if ($stmt) {
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $recommendations = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
    $stmt = $conn->prepare('SELECT r.id, r.title, r.body, r.status, r.confidence, r.source_labels, r.created_at, f.farm_name FROM farm_recommendations r INNER JOIN farms f ON f.id=r.farm_id WHERE r.user_id=? AND r.basis="ai_rag" AND r.status!="pending" ORDER BY r.created_at DESC LIMIT 8');
    if ($stmt) {
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $history = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
}

/* Knowledge base reading experience. */
$knowledgeQuery = trim((string)($_GET['kq'] ?? ''));
$knowledgeCategory = trim((string)($_GET['kcat'] ?? ''));
$openArticle = null;
if (isset($_GET['article'])) {
    $openArticle = vayuma_knowledge_get($conn, (int)$_GET['article']);
    if ($openArticle && (int)$openArticle['is_active'] !== 1) $openArticle = null;
}
$knowledgeRecords = [];
if (!$dbFailed) {
    if ($selectedCrop && $knowledgeQuery === '' && $knowledgeCategory === '') {
        $knowledgeRecords = vayuma_knowledge_for_crop($conn, (string)$selectedCrop['crop_name'], 6);
    } else {
        $knowledgeRecords = vayuma_knowledge_search($conn, $knowledgeQuery, 12, $knowledgeCategory !== '' ? $knowledgeCategory : null);
    }
}

function vayuma_intel_verify_class(string $status): string
{
    return match ($status) {
        'verified_institutional' => 'is-verified',
        'reviewed_extension' => 'is-extension',
        'vayuma_authored' => 'is-authored',
        'ai_generated' => 'is-ai',
        default => 'is-pending',
    };
}

require_once __DIR__ . '/includes/ui_simple.php';
?>
<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>

    <div class="va-main--content" style="min-width:0;">
      <link rel="stylesheet" href="frontend/css/farm-calendar.css?v=1">

      <?php /* No in-content subnav: the sidebar + mobile dock already link every workspace section. */ ?>

      <?php if ($openArticle): ?>
        <?php /* ---- Article reading view: solid, readable surface (never glass) ---- */ ?>
        <p style="margin:14px 0 0;"><a class="m-back" href="<?= h('intelligence.php?farm=' . $selectedFarmId . ($knowledgeQuery !== '' ? '&kq=' . urlencode($knowledgeQuery) : '')) ?>"><svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>Back to Intelligence</a></p>
        <article class="m-article">
          <span class="m-verify <?= h(vayuma_intel_verify_class((string)$openArticle['verification_status'])) ?>"><?= h(vayuma_knowledge_status_label((string)$openArticle['verification_status'])) ?></span>
          <h1><?= h((string)$openArticle['title']) ?></h1>
          <?php foreach (preg_split('/\n{2,}/', trim((string)$openArticle['content'])) as $paragraph): ?>
            <p><?= nl2br(h((string)$paragraph)) ?></p>
          <?php endforeach; ?>
          <?php if (!empty($openArticle['recommendation'])): ?>
            <h2>Practical recommendation</h2>
            <p><?= nl2br(h((string)$openArticle['recommendation'])) ?></p>
          <?php endif; ?>
          <?php if (!empty($openArticle['warnings'])): ?>
            <h2>Warnings and exceptions</h2>
            <p><?= nl2br(h((string)$openArticle['warnings'])) ?></p>
          <?php endif; ?>
          <div class="m-article--source">
            <strong>Source:</strong> <?= h((string)$openArticle['source_institution']) ?><?= $openArticle['source_document'] ? ' — ' . h((string)$openArticle['source_document']) : '' ?>
            <?php if ($openArticle['source_url']): ?><br><a href="<?= h((string)$openArticle['source_url']) ?>" rel="noopener noreferrer" target="_blank">Reference material</a><?php endif; ?>
            <?php if ($openArticle['source_date']): ?><br>Document date: <?= h((string)$openArticle['source_date']) ?><?php endif; ?>
            <br>Status: <?= h(vayuma_knowledge_status_label((string)$openArticle['verification_status'])) ?> · Version <?= (int)$openArticle['version'] ?>
          </div>
        </article>
      <?php else: ?>
        <?php if ($flash !== ''): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg"><?= h($flash) ?></div></div><?php endif; ?>
        <?php if ($flashError !== ''): ?><div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg"><?= h($flashError) ?></div></div><?php endif; ?>
        <?php if ($dbFailed): ?>
          <div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg">Intelligence could not be loaded. Please try again shortly.</div></div>
        <?php else: ?>
          <header class="fc-head">
            <div>
              <h1 class="va-text-xl va-font-semibold">Agricultural Intelligence</h1>
              <p class="va-text-muted va-text-sm">Insights from your own farm records, verified agronomic knowledge and the latest weather — with sources always visible.</p>
            </div>
          </header>

          <?php /* ---- Context chips: farm + focus enterprise ---- */ ?>
          <form method="get" action="intelligence.php" class="m-glassbar" aria-label="Farm and enterprise context">
            <label class="sr-only" for="intel-farm">Farm</label>
            <select id="intel-farm" name="farm" data-autosubmit style="max-width:46%;">
              <?php foreach ($farms as $farmItem): ?>
                <option value="<?= (int)$farmItem['id'] ?>" <?= $selectedFarmId === (int)$farmItem['id'] ? 'selected' : '' ?>><?= h((string)$farmItem['farm_name']) ?></option>
              <?php endforeach; ?>
            </select>
            <label class="sr-only" for="intel-crop">Focus enterprise</label>
            <select id="intel-crop" name="crop" data-autosubmit style="max-width:38%;">
              <option value="">All enterprises</option>
              <?php foreach ($crops as $cropItem): ?>
                <option value="<?= (int)$cropItem['id'] ?>" <?= $selectedCropId === (int)$cropItem['id'] ? 'selected' : '' ?>><?= h((string)$cropItem['crop_name']) ?></option>
              <?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="va-btn va-btn--outline va-btn--sm">Apply</button></noscript>
          </form>

          <?php /* ---- Live weather + follow-up steps (Done per step) ---- */ ?>
          <?php if ($selectedFarm && !$dbFailed): ?>
            <div class="m-sec" id="live-weather"><h2>Live weather</h2></div>
            <div class="m-intel-card">
              <?= vayuma_livewx_render_card($intelLive['wx'], $intelLive['coords'], $current_language ?? null) ?>
            </div>
            <?= vayuma_intel_render_todos($intelTodos, [
                'force' => true,
                'persisted' => true,
                'farm_id' => (int)$selectedFarmId,
                'csrf' => (string)($_SESSION['vayuma_csrf_token'] ?? ''),
                'experience' => (string)($intelProfile['experience_level'] ?? 'beginner'),
                'lang' => $current_language ?? null,
            ]) ?>
          <?php endif; ?>

          <?php /* ---- Insights & recommendations ---- */ ?>
          <div class="m-sec" id="insights"><h2>Insights &amp; recommendations</h2></div>
          <?php if (!$recommendations): ?>
            <div class="m-intel-card"><p class="va-text-sm va-text-muted" style="margin:0;">No pending recommendations. Weather checks appear here when your forecast affects a planned activity; ask a question below for a contextual advisory.</p></div>
          <?php else: ?>
            <div style="display:grid;gap:10px;">
              <?php foreach ($recommendations as $recommendation): ?>
                <article class="m-intel-card">
                  <span class="fc-chip <?= $recommendation['basis'] === 'ai_rag' ? 'fc-chip--ai' : 'fc-chip--weather' ?>"><?= $recommendation['basis'] === 'ai_rag' ? 'AI advisory (unverified)' : 'Weather check' ?></span>
                  <strong class="va-text-sm"><?= h((string)$recommendation['title']) ?></strong>
                  <p class="va-text-sm" style="margin:0;"><?= nl2br(h(mb_substr((string)$recommendation['body'], 0, 500))) ?></p>
                  <?php if ($recommendation['suggested_action']): ?><p class="va-text-sm" style="margin:0;"><strong>Suggested next step:</strong> <?= h((string)$recommendation['suggested_action']) ?></p><?php endif; ?>
                  <p class="va-text-xs va-text-muted" style="margin:0;">
                    <?= h((string)$recommendation['farm_name']) ?><?= $recommendation['crop_name'] ? ' · ' . h((string)$recommendation['crop_name']) : '' ?>
                    <?php if ($recommendation['trigger_condition']): ?> · Trigger: <?= h((string)$recommendation['trigger_condition']) ?><?php endif; ?>
                    <?php if ($recommendation['confidence']): ?> · Confidence: <?= h((string)$recommendation['confidence']) ?><?php endif; ?>
                    <?php if ($recommendation['data_freshness']): ?> · <?= h((string)$recommendation['data_freshness']) ?><?php endif; ?>
                  </p>
                  <?php if ($recommendation['source_labels']): ?><p class="va-text-xs va-text-muted" style="margin:0;">Sources: <?= h((string)$recommendation['source_labels']) ?></p><?php endif; ?>
                  <div class="m-intel-card--actions">
                    <form method="post" action="ai_recommendation_api.php"><?= vayuma_csrf_field() ?>
                      <input type="hidden" name="action" value="accept">
                      <input type="hidden" name="recommendation_id" value="<?= (int)$recommendation['id'] ?>">
                      <input type="hidden" name="return_to" value="<?= h('intelligence.php?farm=' . $selectedFarmId . ($selectedCropId ? '&crop=' . $selectedCropId : '') . '#insights') ?>">
                      <button type="submit" class="va-btn va-btn--primary va-btn--sm">Keep</button>
                    </form>
                    <form method="post" action="ai_recommendation_api.php"><?= vayuma_csrf_field() ?>
                      <input type="hidden" name="action" value="dismiss">
                      <input type="hidden" name="recommendation_id" value="<?= (int)$recommendation['id'] ?>">
                      <input type="hidden" name="return_to" value="<?= h('intelligence.php?farm=' . $selectedFarmId . ($selectedCropId ? '&crop=' . $selectedCropId : '') . '#insights') ?>">
                      <button type="submit" class="va-btn va-btn--outline va-btn--sm">Dismiss</button>
                    </form>
                    <form method="post" action="ai_recommendation_api.php"><?= vayuma_csrf_field() ?>
                      <input type="hidden" name="action" value="to_activity">
                      <input type="hidden" name="recommendation_id" value="<?= (int)$recommendation['id'] ?>">
                      <input type="hidden" name="return_to" value="<?= h('intelligence.php?farm=' . $selectedFarmId . ($selectedCropId ? '&crop=' . $selectedCropId : '') . '#insights') ?>">
                      <button type="submit" class="va-btn va-btn--outline va-btn--sm">Add to calendar</button>
                    </form>
                  </div>
                </article>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>

          <?php /* ---- AI conversation (grounded; consent-gated) ---- */ ?>
          <div class="m-sec"><h2>Ask the farm advisor</h2></div>
          <?php if (!$aiEnabled): ?>
            <div class="m-intel-card"><p class="va-text-sm va-text-muted" style="margin:0;">The AI advisor is not enabled in this environment. Recommendations and the knowledge base below keep working normally.</p></div>
          <?php elseif (!$consentAt): ?>
            <div class="m-intel-card"><p class="va-text-sm va-text-muted" style="margin:0;">VAYUMA needs your recorded permission before using your farm information for recommendations. You gave (or can give) it during <a href="farm_setup.php">farm setup</a>.</p></div>
          <?php else: ?>
            <div class="m-intel-card">
              <form method="post" action="intelligence.php" style="display:grid;gap:8px;"><?= vayuma_csrf_field() ?>
                <input type="hidden" name="action" value="ask">
                <input type="hidden" name="farm_id" value="<?= (int)$selectedFarmId ?>">
                <input type="hidden" name="crop_id" value="<?= $selectedCropId ?: '' ?>">
                <label class="va-text-xs" for="intel-question">Your question (answers cite their sources and are never verified institutional guidance)</label>
                <textarea id="intel-question" name="question" rows="2" maxlength="800" required placeholder="e.g. Is the coming week suitable for top-dressing?"></textarea>
                <div style="display:flex;gap:8px;align-items:center;">
                  <button type="submit" class="va-btn va-btn--primary va-btn--sm">Ask</button>
                  <label class="sr-only" for="intel-lang">Language</label>
                  <select id="intel-lang" name="language" style="min-height:36px;"><option value="en">English</option><option value="sw">Kiswahili</option></select>
                </div>
              </form>
              <?php if ($history): ?>
                <details>
                  <summary class="va-text-sm" style="cursor:pointer;font-weight:600;">Recent advisories (<?= count($history) ?>)</summary>
                  <ul class="fc-list">
                    <?php foreach ($history as $item): ?>
                      <li class="fc-recommendation">
                        <div>
                          <span class="fc-chip <?= $item['status'] === 'dismissed' ? 'fc-status--skipped' : 'fc-chip--ai' ?>"><?= h(ucfirst((string)$item['status'])) ?></span>
                          <strong class="va-text-sm"><?= h((string)$item['title']) ?></strong>
                          <p class="va-text-xs va-text-muted"><?= h((string)$item['farm_name']) ?> · <?= h(substr((string)$item['created_at'], 0, 16)) ?><?= $item['source_labels'] ? ' · Sources: ' . h((string)$item['source_labels']) : '' ?></p>
                        </div>
                      </li>
                    <?php endforeach; ?>
                  </ul>
                </details>
              <?php endif; ?>
            </div>
          <?php endif; ?>

          <?php /* ---- Knowledge base ---- */ ?>
          <div class="m-sec"><h2>Agronomic knowledge</h2></div>
          <form method="get" action="intelligence.php" class="m-glassbar" role="search" aria-label="Search knowledge">
            <input type="hidden" name="farm" value="<?= (int)$selectedFarmId ?>">
            <label class="sr-only" for="intel-kq">Search knowledge</label>
            <input id="intel-kq" type="search" name="kq" value="<?= h($knowledgeQuery) ?>" placeholder="Search topics, crops, practices…" maxlength="80" style="flex:1;min-width:140px;">
            <button type="submit" class="va-btn va-btn--primary va-btn--sm">Search</button>
          </form>
          <div class="m-context-chips" style="margin-top:10px;">
            <a class="m-chip <?= $knowledgeCategory === '' ? 'is-active' : '' ?>" href="<?= h('intelligence.php?farm=' . $selectedFarmId . ($selectedCropId ? '&crop=' . $selectedCropId : '')) ?>">All topics</a>
            <?php foreach (['crop_profile' => 'Crop profiles', 'soil' => 'Soil', 'practice' => 'Daily practice', 'fertilisation' => 'Fertiliser', 'pest_management' => 'Pests', 'disease_management' => 'Diseases', 'harvest' => 'Harvest', 'livestock' => 'Livestock', 'general' => 'General'] as $kcatKey => $kcatLabel): ?>
              <a class="m-chip <?= $knowledgeCategory === $kcatKey ? 'is-active' : '' ?>" href="<?= h('intelligence.php?farm=' . $selectedFarmId . '&kcat=' . $kcatKey) ?>"><?= h($kcatLabel) ?></a>
            <?php endforeach; ?>
          </div>
          <?php if (!$knowledgeRecords): ?>
            <div class="m-intel-card" style="margin-top:10px;"><p class="va-text-sm va-text-muted" style="margin:0;">No knowledge records match yet. Verified content is added by administrators as it is reviewed.</p></div>
          <?php else: ?>
            <div style="display:grid;gap:10px;margin-top:10px;">
              <?php foreach ($knowledgeRecords as $knowledgeRecord): ?>
                <a class="m-intel-card" style="text-decoration:none;color:inherit;" href="<?= h('intelligence.php?article=' . (int)$knowledgeRecord['id']) ?>">
                  <span class="m-verify <?= vayuma_intel_verify_class((string)$knowledgeRecord['verification_status']) ?>"><?= h(vayuma_knowledge_status_label((string)$knowledgeRecord['verification_status'])) ?></span>
                  <strong class="va-text-sm"><?= h((string)$knowledgeRecord['title']) ?></strong>
                  <p class="va-text-sm" style="margin:0;"><?= h(mb_substr((string)$knowledgeRecord['content'], 0, 140)) ?>…</p>
                  <p class="va-text-xs va-text-muted" style="margin:0;">Source: <?= h((string)$knowledgeRecord['source_institution']) ?><?= $knowledgeRecord['source_date'] ? ' · ' . h((string)$knowledgeRecord['source_date']) : '' ?></p>
                </a>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
</main>
<?php require __DIR__ . '/includes/recommendations_drawer.php'; ?>
<script src="assets/js/farm-intelligence.js?v=2" defer></script>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
