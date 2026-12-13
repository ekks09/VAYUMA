<?php
/**
 * VAYUMA — Admin: agronomic knowledge management (Step 4).
 * Authorised staff only (config/admin.php allow-list). Create, version,
 * approve, archive and search knowledge records; ingest structured sections
 * from approved sources as pending_review material. Verification labels are
 * mandatory provenance; AI-generated material can never be marked verified.
 */
session_start();
require_once __DIR__ . '/includes/language.php';
$simpleShellOnly = true;
$showSidebarMenu = true;
$dashboardShell = true;
$showNav = false;
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/admin.php';
require_once __DIR__ . '/includes/account_admin.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/lib/agronomy_knowledge.php';

if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: login.php'); exit; }
if (!(is_vayuma_admin((int)$_SESSION['user_id']) || vayuma_staff_admin_active((int)$_SESSION['user_id']))) { http_response_code(403); exit('Access denied.'); }

$userId = (int)$_SESSION['user_id'];
$activePage = basename($_SERVER['PHP_SELF']);
$navLinks = [
    'Dashboard' => 'dashboard.php',
    'Verification' => 'admin_verification.php',
    'Subscriptions' => 'admin_subscriptions.php',
    'Knowledge' => 'admin_agro_knowledge.php',
    'Scheduling rules' => 'admin_agro_rules.php',
];

$flash = (string)($_SESSION['agro_admin_flash'] ?? '');
$flashError = (string)($_SESSION['agro_admin_flash_error'] ?? '');
unset($_SESSION['agro_admin_flash'], $_SESSION['agro_admin_flash_error']);

$categories = ['crop_profile', 'land_preparation', 'planting', 'spacing_population', 'soil_fertility', 'fertilisation', 'irrigation', 'weed_management', 'pest_management', 'disease_management', 'ipm', 'maintenance', 'harvest', 'post_harvest', 'storage', 'safety', 'general'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!vayuma_csrf_valid()) {
        $_SESSION['agro_admin_flash_error'] = 'Your session expired. Please try again.';
        header('Location: admin_agro_knowledge.php');
        exit;
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'record_create') {
        $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 200);
        $slug = mb_substr(preg_replace('/[^a-z0-9]+/', '-', strtolower(trim((string)($_POST['slug'] ?? '')))), 0, 120) ?: ('record-' . date('ymdHis'));
        $content = trim((string)($_POST['content'] ?? ''));
        $status = (string)($_POST['verification_status'] ?? 'pending_review');
        if ($title === '' || $content === '' || !in_array($status, VAYUMA_KNOWLEDGE_STATUSES, true)) {
            $_SESSION['agro_admin_flash_error'] = 'A title, structured content and a valid verification status are required.';
        } else {
            $stmt = $conn->prepare('INSERT INTO agro_knowledge_records (slug, title, category, crop_name, crop_category, growth_stage, content, recommendation, prerequisites, warnings, source_institution, source_document, source_url, source_date, source_publication_date, geographic_scope, verification_status, version, created_by, updated_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        if ($stmt) {
            $category = (string)($_POST['category'] ?? 'general');
                $cropName = trim((string)($_POST['crop_name'] ?? '')) ?: null;
                $cropCategory = trim((string)($_POST['crop_category'] ?? '')) ?: null;
                $growthStage = trim((string)($_POST['growth_stage'] ?? '')) ?: null;
                $recommendation = trim((string)($_POST['recommendation'] ?? '')) ?: null;
                $prerequisites = trim((string)($_POST['prerequisites'] ?? '')) ?: null;
                $warnings = trim((string)($_POST['warnings'] ?? '')) ?: null;
                $institution = trim((string)($_POST['source_institution'] ?? '')) ?: 'VAYUMA';
                $document = trim((string)($_POST['source_document'] ?? '')) ?: null;
                $url = trim((string)($_POST['source_url'] ?? '')) ?: null;
                $date = trim((string)($_POST['source_date'] ?? '')) ?: null;
                // Milestone 7.4 provenance metadata (optional, validated shape).
                $publicationDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)($_POST['source_publication_date'] ?? ''))) ? trim((string)$_POST['source_publication_date']) : null;
                $geographicScope = mb_substr(trim((string)($_POST['geographic_scope'] ?? '')), 0, 120) ?: null;
                $one = 1;
                $stmt->bind_param('ssssssssssssssssiiii', $slug, $title, $category, $cropName, $cropCategory, $growthStage, $content, $recommendation, $prerequisites, $warnings, $institution, $document, $url, $date, $publicationDate, $geographicScope, $status, $one, $userId, $userId);
                $created = $stmt->execute();
                $_SESSION[$created ? 'agro_admin_flash' : 'agro_admin_flash_error'] = $created ? 'Knowledge record created.' : 'The record could not be saved (duplicate slug?).';
                $stmt->close();
            } else {
                $_SESSION['agro_admin_flash_error'] = 'Database unavailable.';
            }
        }
        header('Location: admin_agro_knowledge.php');
        exit;
    }

    if ($action === 'record_update') {
        $recordId = (int)($_POST['record_id'] ?? 0);
        $status = (string)($_POST['verification_status'] ?? '');
        $current = vayuma_knowledge_get($conn, $recordId);
        if (!$current) {
            $_SESSION['agro_admin_flash_error'] = 'Record not found.';
        } elseif (!in_array($status, VAYUMA_KNOWLEDGE_STATUSES, true)) {
            $_SESSION['agro_admin_flash_error'] = 'Invalid verification status.';
        } elseif ($current['verification_status'] === 'ai_generated' && in_array($status, ['verified_institutional'], true)) {
            $_SESSION['agro_admin_flash_error'] = 'AI-generated material can never be relabelled as verified institutional guidance.';
        } else {
            $fields = [
                'title' => mb_substr(trim((string)($_POST['title'] ?? $current['title'])), 0, 200),
                'category' => (string)($_POST['category'] ?? $current['category']),
                'content' => trim((string)($_POST['content'] ?? $current['content'])),
                'recommendation' => trim((string)($_POST['recommendation'] ?? '')) ?: null,
                'warnings' => trim((string)($_POST['warnings'] ?? '')) ?: null,
                'verification_status' => $status,
                'is_active' => isset($_POST['is_active']) ? 1 : 0,
                'source_publication_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)($_POST['source_publication_date'] ?? ''))) ? trim((string)$_POST['source_publication_date']) : null,
                'geographic_scope' => mb_substr(trim((string)($_POST['geographic_scope'] ?? '')), 0, 120) ?: null,
            ];
            $ok = vayuma_knowledge_update($conn, $recordId, $fields, $userId, 'Admin edit from knowledge console.');
            $_SESSION[$ok ? 'agro_admin_flash' : 'agro_admin_flash_error'] = $ok ? 'Record updated; previous version archived in history.' : 'The update could not be saved.';
        }
        header('Location: admin_agro_knowledge.php?record=' . $recordId);
        exit;
    }

    if ($action === 'ingest_sections') {
        $sections = [];
        for ($i = 1; $i <= 5; $i++) {
            $sectionTitle = trim((string)($_POST['section_title_' . $i] ?? ''));
            $sectionContent = trim((string)($_POST['section_content_' . $i] ?? ''));
            if ($sectionTitle !== '' && $sectionContent !== '') {
                $sections[] = ['title' => $sectionTitle, 'content' => $sectionContent, 'recommendation' => trim((string)($_POST['section_recommendation_' . $i] ?? ''))];
            }
        }
        $meta = [
            'source_institution' => trim((string)($_POST['source_institution'] ?? '')) ?: 'Imported document',
            'source_document' => trim((string)($_POST['source_document'] ?? '')),
            'source_url' => trim((string)($_POST['source_url'] ?? '')) ?: null,
            'source_date' => trim((string)($_POST['source_date'] ?? '')) ?: null,
            'source_publication_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)($_POST['source_publication_date'] ?? ''))) ? trim((string)$_POST['source_publication_date']) : null,
            'geographic_scope' => mb_substr(trim((string)($_POST['geographic_scope'] ?? '')), 0, 120) ?: null,
            'crop_name' => trim((string)($_POST['crop_name'] ?? '')) ?: null,
            'category' => (string)($_POST['category'] ?? 'general'),
        ];
        if (!$sections || $meta['source_document'] === '') {
            $_SESSION['agro_admin_flash_error'] = 'Ingestion needs a source document name and at least one titled section. Only ingest material you have permission to use.';
        } else {
            $outcome = vayuma_knowledge_ingest_sections($conn, $sections, $meta, $userId);
            $_SESSION['agro_admin_flash'] = $outcome['created'] . ' section(s) ingested as pending review.';
        }
        header('Location: admin_agro_knowledge.php');
        exit;
    }
    header('Location: admin_agro_knowledge.php');
    exit;
}

$search = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$openRecord = vayuma_knowledge_get($conn, (int)($_GET['record'] ?? 0)) ?: null;
$revisions = [];
if ($openRecord) {
    $stmt = $conn->prepare('SELECT version, change_note, created_at, changed_by FROM agro_knowledge_revisions WHERE record_id=? ORDER BY version DESC LIMIT 20');
    if ($stmt) {
        $stmt->bind_param('i', $openRecord['id']);
        $stmt->execute();
        $revisions = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
}
$records = vayuma_knowledge_search($conn, $search, 60, null, $statusFilter !== '' ? $statusFilter : null);

require_once __DIR__ . '/includes/ui_simple.php';
?>
<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php $dashboardIconPartial = null; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>

    <div class="va-main--content" style="min-width:0;">
      <link rel="stylesheet" href="frontend/css/farm-calendar.css?v=1">

      <nav class="fw-subnav" aria-label="Admin sections">
        <?php foreach ($navLinks as $label => $href): ?>
          <a href="<?= h($href) ?>" class="<?= $activePage === strtok((string)$href, '?') ? 'is-active' : '' ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
      </nav>

      <header class="fc-head">
        <div>
          <h1 class="va-text-xl va-font-semibold">Agronomic knowledge base</h1>
          <p class="va-text-muted va-text-sm">Structured, sourced, versioned agricultural knowledge. Every record carries its verification status — verified institutional guidance, reviewed extension guidance, VAYUMA education, AI-generated (unverified) or pending review.</p>
        </div>
      </header>

      <?php if ($flash !== ''): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg"><?= h($flash) ?></div></div><?php endif; ?>
      <?php if ($flashError !== ''): ?><div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg"><?= h($flashError) ?></div></div><?php endif; ?>

      <section class="fc-panel">
        <form method="get" class="fc-filters" role="search">
          <label class="sr-only" for="ak-q">Search</label>
          <input id="ak-q" type="search" name="q" value="<?= h($search) ?>" placeholder="Search knowledge…" maxlength="80">
          <label class="sr-only" for="ak-status">Status</label>
          <select id="ak-status" name="status">
            <option value="">All statuses</option>
            <?php foreach (VAYUMA_KNOWLEDGE_STATUSES as $statusKey): ?>
              <option value="<?= h($statusKey) ?>" <?= $statusFilter === $statusKey ? 'selected' : '' ?>><?= h(vayuma_knowledge_status_label($statusKey)) ?></option>
            <?php endforeach; ?>
          </select>
          <button type="submit" class="va-btn va-btn--outline va-btn--sm">Search</button>
          <a class="va-btn va-btn--outline va-btn--sm" href="admin_agro_knowledge.php">Clear</a>
        </form>

        <div class="va-toast va-toast--success" role="note" style="margin:10px 0;">
          <div class="va-toast--msg">Ingestion governance: knowledge enters VAYUMA only through manual, reviewed entry on this page — there is no automatic scraping or fetching of external sources. KALRO, FAO, KMD, CABI and WorldVeg material must have its terms checked before ingestion; see <a href="docs/ai_knowledge_ingestion_governance.md">docs/ai_knowledge_ingestion_governance.md</a>. Publication date and geographic scope are provenance metadata — record them when the source states them, never guess.</div>
        </div>

        <div class="va-table-scroll" tabindex="0" role="region" aria-label="Knowledge records, scroll horizontally"><table class="va-table">
          <thead><tr><th>Title</th><th>Crop</th><th>Category</th><th>Status</th><th>Version</th><th>Updated</th><th></th></tr></thead>
          <tbody>
            <?php foreach ($records as $record): ?>
              <tr>
                <td><strong><?= h((string)$record['title']) ?></strong><br><small class="va-text-muted"><?= h((string)$record['slug']) ?><?= $record['is_active'] ? '' : ' · inactive' ?></small></td>
                <td><?= h((string)($record['crop_name'] ?? '—')) ?></td>
                <td><?= h((string)$record['category']) ?></td>
                <td><span class="fc-chip <?= $record['verification_status'] === 'verified_institutional' ? 'fc-status--completed' : ($record['verification_status'] === 'ai_generated' ? 'fc-chip--ai' : 'fc-status--scheduled') ?>"><?= h(vayuma_knowledge_status_label((string)$record['verification_status'])) ?></span></td>
                <td>v<?= (int)$record['version'] ?></td>
                <td><?= h(substr((string)$record['updated_at'], 0, 10)) ?></td>
                <td><a class="va-btn va-btn--outline va-btn--sm" href="admin_agro_knowledge.php?record=<?= (int)$record['id'] ?>">Edit</a></td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$records): ?><tr><td colspan="7" class="va-text-muted">No records match.</td></tr><?php endif; ?>
          </tbody>
        </table></div>
      </section>

      <?php if ($openRecord): ?>
        <section class="fc-panel" aria-labelledby="ak-edit-h">
          <h2 id="ak-edit-h" class="va-text-base va-font-semibold">Edit: <?= h((string)$openRecord['title']) ?> <span class="va-text-muted va-text-sm">(v<?= (int)$openRecord['version'] ?>)</span></h2>
          <form method="post"><?= vayuma_csrf_field() ?>
            <input type="hidden" name="action" value="record_update">
            <input type="hidden" name="record_id" value="<?= (int)$openRecord['id'] ?>">
            <div class="fc-form-grid">
              <label>Title <input type="text" name="title" maxlength="200" value="<?= h((string)$openRecord['title']) ?>" required></label>
              <label>Category
                <select name="category">
                  <?php foreach ($categories as $catKey): ?>
                    <option value="<?= h($catKey) ?>" <?= $openRecord['category'] === $catKey ? 'selected' : '' ?>><?= h(str_replace('_', ' ', $catKey)) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <label>Verification status
                <select name="verification_status">
                  <?php foreach (VAYUMA_KNOWLEDGE_STATUSES as $statusKey): ?>
                    <option value="<?= h($statusKey) ?>" <?= $openRecord['verification_status'] === $statusKey ? 'selected' : '' ?>><?= h(vayuma_knowledge_status_label($statusKey)) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <label class="fc-confirm" style="align-self:end;"><input type="checkbox" name="is_active" <?= $openRecord['is_active'] ? 'checked' : '' ?>> Active (usable by scheduler and AI)</label>
              <label class="fc-form-full">Content <textarea name="content" rows="6" required style="width:100%;"><?= h((string)$openRecord['content']) ?></textarea></label>
              <label class="fc-form-full">Recommendation <textarea name="recommendation" rows="2" style="width:100%;"><?= h((string)($openRecord['recommendation'] ?? '')) ?></textarea></label>
              <label class="fc-form-full">Warnings <textarea name="warnings" rows="2" style="width:100%;"><?= h((string)($openRecord['warnings'] ?? '')) ?></textarea></label>
            <label>Publication date (source material) <input type="date" name="source_publication_date" value="<?= h((string)($openRecord['source_publication_date'] ?? '')) ?>"></label>
            <label>Geographic scope <input type="text" name="geographic_scope" maxlength="120" placeholder="e.g. Kenya — highland maize" value="<?= h((string)($openRecord['geographic_scope'] ?? '')) ?>"></label>
            </div>
            <p class="va-text-xs va-text-muted">Source: <?= h((string)$openRecord['source_institution']) ?><?= $openRecord['source_document'] ? ' · ' . h((string)$openRecord['source_document']) : '' ?><?= $openRecord['source_url'] ? ' · ' . h((string)$openRecord['source_url']) : '' ?><?= !empty($openRecord['source_publication_date']) ? ' · published ' . h((string)$openRecord['source_publication_date']) : ' · publication date not recorded' ?><?= !empty($openRecord['geographic_scope']) ? ' · applies to ' . h((string)$openRecord['geographic_scope']) : '' ?></p>
            <button type="submit" class="va-btn va-btn--primary">Save new version</button>
          </form>
          <?php if ($revisions): ?>
            <h3 class="va-text-sm va-font-semibold" style="margin-top:16px;">Revision history</h3>
            <ul class="va-text-xs va-text-muted">
              <?php foreach ($revisions as $revision): ?>
                <li>v<?= (int)$revision['version'] ?> — <?= h((string)$revision['change_note']) ?> (<?= h(substr((string)$revision['created_at'], 0, 16)) ?>)</li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </section>
      <?php endif; ?>

      <section class="fc-panel" aria-labelledby="ak-create-h">
        <h2 id="ak-create-h" class="va-text-base va-font-semibold">Create a knowledge record</h2>
        <form method="post"><?= vayuma_csrf_field() ?>
          <input type="hidden" name="action" value="record_create">
          <div class="fc-form-grid">
            <label>Title <input type="text" name="title" maxlength="200" required></label>
            <label>Slug (unique) <input type="text" name="slug" maxlength="120" pattern="[a-z0-9\-]+" placeholder="lowercase-with-dashes"></label>
            <label>Category
              <select name="category"><?php foreach ($categories as $catKey): ?><option value="<?= h($catKey) ?>"><?= h(str_replace('_', ' ', $catKey)) ?></option><?php endforeach; ?></select>
            </label>
            <label>Crop name (exact, or blank for general) <input type="text" name="crop_name" maxlength="120" placeholder="e.g. Maize"></label>
            <label>Verification status
              <select name="verification_status">
                <option value="pending_review">Pending review</option>
                <option value="vayuma_authored">VAYUMA educational material</option>
                <option value="reviewed_extension">Reviewed extension guidance</option>
                <option value="verified_institutional">Verified institutional guidance</option>
              </select>
            </label>
            <label>Source institution <input type="text" name="source_institution" maxlength="150" placeholder="e.g. KALRO"></label>
            <label>Source document <input type="text" name="source_document" maxlength="200"></label>
            <label>Source URL <input type="url" name="source_url" maxlength="300"></label>
            <label>Source date <input type="date" name="source_date"></label>
            <label>Publication date (source material) <input type="date" name="source_publication_date"></label>
            <label>Geographic scope <input type="text" name="geographic_scope" maxlength="120" placeholder="e.g. Kenya — arid and semi-arid lands"></label>
            <label class="fc-form-full">Content <textarea name="content" rows="5" required style="width:100%;"></textarea></label>
            <label class="fc-form-full">Recommendation <textarea name="recommendation" rows="2" style="width:100%;"></textarea></label>
            <label class="fc-form-full">Warnings / exceptions <textarea name="warnings" rows="2" style="width:100%;"></textarea></label>
          </div>
          <button type="submit" class="va-btn va-btn--primary">Create record</button>
        </form>
      </section>

      <section class="fc-panel" aria-labelledby="ak-ingest-h">
        <h2 id="ak-ingest-h" class="va-text-base va-font-semibold">Ingest sections from an approved source</h2>
        <p class="va-text-muted va-text-sm">Break an approved document into titled sections. Each becomes a separate <strong>pending review</strong> record with the source metadata attached. Only ingest material you have permission to republish; nothing is auto-published as verified.</p>
        <form method="post"><?= vayuma_csrf_field() ?>
          <input type="hidden" name="action" value="ingest_sections">
          <div class="fc-form-grid">
            <label>Source institution <input type="text" name="source_institution" maxlength="150"></label>
            <label>Source document * <input type="text" name="source_document" maxlength="200" required></label>
            <label>Source URL <input type="url" name="source_url" maxlength="300"></label>
            <label>Source date <input type="date" name="source_date"></label>
            <label>Publication date (source material) <input type="date" name="source_publication_date"></label>
            <label>Geographic scope <input type="text" name="geographic_scope" maxlength="120"></label>
            <label>Crop name <input type="text" name="crop_name" maxlength="120"></label>
            <label>Category
              <select name="category"><?php foreach ($categories as $catKey): ?><option value="<?= h($catKey) ?>"><?= h(str_replace('_', ' ', $catKey)) ?></option><?php endforeach; ?></select>
            </label>
          </div>
          <?php for ($i = 1; $i <= 3; $i++): ?>
            <div class="fc-form-grid">
              <label>Section <?= $i ?> title <input type="text" name="section_title_<?= $i ?>" maxlength="200"></label>
              <label class="fc-form-full">Section <?= $i ?> content <textarea name="section_content_<?= $i ?>" rows="3" style="width:100%;"></textarea></label>
              <label class="fc-form-full">Section <?= $i ?> practical recommendation <input type="text" name="section_recommendation_<?= $i ?>" maxlength="500"></label>
            </div>
          <?php endfor; ?>
          <button type="submit" class="va-btn va-btn--outline">Ingest sections</button>
        </form>
      </section>
    </div>
  </div>
</main>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
