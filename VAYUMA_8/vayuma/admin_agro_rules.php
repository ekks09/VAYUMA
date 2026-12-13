<?php
/**
 * VAYUMA — Admin: deterministic scheduling rules + weather rules (Step 4).
 * Authorised staff only. Toggle, edit and create structured rules. The
 * scheduler executes exactly what is configured here — nothing is hardcoded
 * in page files, and AI never writes rules.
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
require_once __DIR__ . '/lib/agronomy_scheduler.php';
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!vayuma_csrf_valid()) {
        $_SESSION['agro_admin_flash_error'] = 'Your session expired. Please try again.';
        header('Location: admin_agro_rules.php');
        exit;
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'rule_toggle') {
        $ruleId = (int)($_POST['rule_id'] ?? 0);
        $stmt = $conn->prepare('UPDATE agro_scheduling_rules SET is_active = 1 - is_active, rule_version = rule_version + 1 WHERE id=?');
        $stmt->bind_param('i', $ruleId);
        $ok = $stmt->execute() && $stmt->affected_rows === 1;
        $stmt->close();
        $_SESSION[$ok ? 'agro_admin_flash' : 'agro_admin_flash_error'] = $ok ? 'Rule state changed.' : 'Rule not found.';
        header('Location: admin_agro_rules.php');
        exit;
    }

    if ($action === 'rule_update') {
        $ruleId = (int)($_POST['rule_id'] ?? 0);
        $offset = filter_var($_POST['offset_days'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => -400, 'max_range' => 400]]);
        $first = filter_var($_POST['first_offset_days'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 400]]);
        $interval = filter_var($_POST['interval_days'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
        $horizon = filter_var($_POST['horizon_days'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 730]]);
        $maxInstances = filter_var($_POST['max_instances'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 60]]);
        $titleTemplate = mb_substr(trim((string)($_POST['title_template'] ?? '')), 0, 160);
        $description = mb_substr(trim((string)($_POST['description_template'] ?? '')), 0, 400);
        if ($ruleId < 1 || $titleTemplate === '') {
            $_SESSION['agro_admin_flash_error'] = 'A rule needs its title text.';
        } else {
            $offsetVal = $offset === false ? null : $offset;
            $firstVal = $first === false ? null : $first;
            $intervalVal = $interval === false ? null : $interval;
            $horizonVal = $horizon === false ? null : $horizon;
            $maxVal = $maxInstances === false ? null : $maxInstances;
            $priority = in_array($_POST['priority'] ?? '', ['low', 'normal', 'high'], true) ? (string)$_POST['priority'] : 'normal';
            $stmt = $conn->prepare('UPDATE agro_scheduling_rules SET title_template=?, description_template=?, offset_days=?, first_offset_days=?, interval_days=?, horizon_days=?, max_instances=?, priority=? WHERE id=? AND rule_version=rule_version+1');
            if ($stmt) {
                $stmt->bind_param('ssiiiiisi', $titleTemplate, $description, $offsetVal, $firstVal, $intervalVal, $horizonVal, $maxVal, $priority, $ruleId);
                $ok = $stmt->execute();
                $stmt->close();
                $_SESSION[$ok ? 'agro_admin_flash' : 'agro_admin_flash_error'] = $ok ? 'Rule updated.' : 'The update could not be saved.';
            }
        }
        header('Location: admin_agro_rules.php');
        exit;
    }

    if ($action === 'weather_rule_toggle') {
        $ruleId = (int)($_POST['rule_id'] ?? 0);
        $stmt = $conn->prepare('UPDATE agro_weather_rules SET is_active = 1 - is_active WHERE id=?');
        $stmt->bind_param('i', $ruleId);
        $ok = $stmt->execute() && $stmt->affected_rows === 1;
        $stmt->close();
        $_SESSION[$ok ? 'agro_admin_flash' : 'agro_admin_flash_error'] = $ok ? 'Weather rule state changed.' : 'Rule not found.';
        header('Location: admin_agro_rules.php');
        exit;
    }

    if ($action === 'rule_create') {
        $ruleKey = mb_substr(preg_replace('/[^a-z0-9]+/', '-', strtolower(trim((string)($_POST['rule_key'] ?? '')))), 0, 120);
        $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 200);
        $cropName = trim((string)($_POST['crop_name'] ?? '')) ?: null;
        $category = (string)($_POST['activity_category'] ?? 'general');
        $triggerType = (string)($_POST['trigger_type'] ?? 'anchor_offset');
        $offset = filter_var($_POST['offset_days'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => -400, 'max_range' => 400]]);
        $titleTemplate = mb_substr(trim((string)($_POST['title_template'] ?? '')), 0, 160);
        $validCategories = ['land_preparation', 'planting', 'establishment', 'weed_management', 'fertilisation', 'irrigation', 'pest_disease', 'pruning_maintenance', 'harvest', 'post_harvest', 'general'];
        if ($ruleKey === '' || $title === '' || $titleTemplate === '' || !in_array($category, $validCategories, true) || !in_array($triggerType, ['anchor_offset', 'recurring_interval', 'seasonal_date'], true)) {
            $_SESSION['agro_admin_flash_error'] = 'Check the rule key, title, activity category and trigger type.';
        } else {
            $stmt = $conn->prepare('INSERT INTO agro_scheduling_rules (rule_key, title, crop_name, lifecycle_kind, activity_type, activity_category, title_template, description_template, trigger_type, offset_days, window_before_days, window_after_days, priority, source_note, rule_version) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,1)');
            if ($stmt) {
                $lifecycle = ($_POST['lifecycle_kind'] ?? 'any') === 'perennial' ? 'perennial' : (($_POST['lifecycle_kind'] ?? '') === 'annual' ? 'annual' : 'any');
                $activityType = mb_substr(trim((string)($_POST['activity_type'] ?? $category)), 0, 60);
                $description = mb_substr(trim((string)($_POST['description_template'] ?? '')), 0, 400) ?: null;
                $before = max(0, (int)($_POST['window_before_days'] ?? 2));
                $after = max(0, (int)($_POST['window_after_days'] ?? 3));
                $priority = in_array($_POST['priority'] ?? '', ['low', 'normal', 'high'], true) ? (string)$_POST['priority'] : 'normal';
                $sourceNote = mb_substr(trim((string)($_POST['source_note'] ?? '')), 0, 300) ?: null;
                $offsetVal = $offset === false ? null : $offset;
                $stmt->bind_param('sssssssssiiiss', $ruleKey, $title, $cropName, $lifecycle, $activityType, $category, $titleTemplate, $description, $triggerType, $offsetVal, $before, $after, $priority, $sourceNote);
                $created = $stmt->execute();
                $_SESSION[$created ? 'agro_admin_flash' : 'agro_admin_flash_error'] = $created ? 'Rule created.' : 'The rule could not be saved (duplicate key?).';
                $stmt->close();
            }
        }
        header('Location: admin_agro_rules.php');
        exit;
    }
    header('Location: admin_agro_rules.php');
    exit;
}

$rules = $conn->query('SELECT * FROM agro_scheduling_rules ORDER BY is_active DESC, crop_name, title')->fetch_all(MYSQLI_ASSOC);
$weatherRules = $conn->query('SELECT * FROM agro_weather_rules ORDER BY is_active DESC, rule_key')->fetch_all(MYSQLI_ASSOC);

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
          <h1 class="va-text-xl va-font-semibold">Deterministic scheduling rules</h1>
          <p class="va-text-muted va-text-sm">The calendar engine executes exactly these rules. Offsets are relative to the farmer's planting or establishment date. Only keep a rule active when its source guidance is reliable.</p>
        </div>
      </header>

      <?php if ($flash !== ''): ?><div class="va-toast va-toast--success" role="status"><div class="va-toast--msg"><?= h($flash) ?></div></div><?php endif; ?>
      <?php if ($flashError !== ''): ?><div class="va-toast va-toast--error" role="alert"><div class="va-toast--msg"><?= h($flashError) ?></div></div><?php endif; ?>

      <section class="fc-panel">
        <div class="va-table-scroll" tabindex="0" role="region" aria-label="Scheduling rules, scroll horizontally"><table class="va-table">
          <thead><tr><th>Rule</th><th>Crop</th><th>Trigger</th><th>Timing (days)</th><th>Priority</th><th>Source</th><th>State</th></tr></thead>
          <tbody>
            <?php foreach ($rules as $rule): ?>
              <tr>
                <td><details>
                  <summary><strong><?= h((string)$rule['title_template']) ?></strong> <span class="va-text-xs va-text-muted">(v<?= (int)$rule['rule_version'] ?><?= $rule['is_active'] ? '' : ' · off' ?>)</span></summary>
                  <form method="post" class="fc-form-grid" style="margin-top:10px;"><?= vayuma_csrf_field() ?>
                    <input type="hidden" name="action" value="rule_update">
                    <input type="hidden" name="rule_id" value="<?= (int)$rule['id'] ?>">
                    <label>Title template <input type="text" name="title_template" maxlength="160" value="<?= h((string)$rule['title_template']) ?>" required></label>
                    <label class="fc-form-full">Description <input type="text" name="description_template" maxlength="400" value="<?= h((string)($rule['description_template'] ?? '')) ?>"></label>
                    <label>Offset (anchor_offset) <input type="number" name="offset_days" min="-400" max="400" value="<?= $rule['offset_days'] !== null ? (int)$rule['offset_days'] : '' ?>"></label>
                    <label>First offset (recurring) <input type="number" name="first_offset_days" min="0" max="400" value="<?= $rule['first_offset_days'] !== null ? (int)$rule['first_offset_days'] : '' ?>"></label>
                    <label>Interval (recurring) <input type="number" name="interval_days" min="1" max="365" value="<?= $rule['interval_days'] !== null ? (int)$rule['interval_days'] : '' ?>"></label>
                    <label>Horizon (recurring) <input type="number" name="horizon_days" min="1" max="730" value="<?= $rule['horizon_days'] !== null ? (int)$rule['horizon_days'] : '' ?>"></label>
                    <label>Max instances <input type="number" name="max_instances" min="1" max="60" value="<?= $rule['max_instances'] !== null ? (int)$rule['max_instances'] : '' ?>"></label>
                    <label>Priority
                      <select name="priority">
                        <?php foreach (['low', 'normal', 'high'] as $p): ?><option value="<?= $p ?>" <?= $rule['priority'] === $p ? 'selected' : '' ?>><?= ucfirst($p) ?></option><?php endforeach; ?>
                      </select>
                    </label>
                    <button type="submit" class="va-btn va-btn--primary va-btn--sm fc-form-full">Save rule version</button>
                  </form>
                  <p class="va-text-xs va-text-muted">Key: <?= h((string)$rule['rule_key']) ?> · Trigger: <?= h((string)$rule['trigger_type']) ?> · Source: <?= h((string)($rule['source_note'] ?? '—')) ?></p>
                </details></td>
                <td><?= h((string)($rule['crop_name'] ?? 'Category-wide')) ?></td>
                <td><?= h(str_replace('_', ' ', (string)$rule['trigger_type'])) ?></td>
                <td><?php
                  if ($rule['trigger_type'] === 'anchor_offset') echo 'offset ' . (int)$rule['offset_days'] . ' (window −' . (int)$rule['window_before_days'] . '…+' . (int)$rule['window_after_days'] . ')';
                  elseif ($rule['trigger_type'] === 'recurring_interval') echo 'every ' . (int)$rule['interval_days'] . 'd from +' . (int)$rule['first_offset_days'] . ', horizon ' . (int)$rule['horizon_days'] . 'd';
                  else echo 'seasonal ' . sprintf('%02d-%02d', (int)$rule['season_month'], (int)$rule['season_day']);
                ?></td>
                <td><?= h(ucfirst((string)$rule['priority'])) ?></td>
                <td class="va-text-xs"><?= h((string)($rule['source_note'] ?? '—')) ?></td>
                <td>
                  <form method="post"><?= vayuma_csrf_field() ?>
                    <input type="hidden" name="action" value="rule_toggle">
                    <input type="hidden" name="rule_id" value="<?= (int)$rule['id'] ?>">
                    <button type="submit" class="va-btn va-btn--<?= $rule['is_active'] ? 'outline' : 'primary' ?> va-btn--sm"><?= $rule['is_active'] ? 'Deactivate' : 'Activate' ?></button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
      </section>

      <section class="fc-panel" aria-labelledby="ar-create-h">
        <h2 id="ar-create-h" class="va-text-base va-font-semibold">Add a scheduling rule</h2>
        <form method="post"><?= vayuma_csrf_field() ?>
          <input type="hidden" name="action" value="rule_create">
          <div class="fc-form-grid">
            <label>Rule key (unique) <input type="text" name="rule_key" maxlength="120" pattern="[a-z0-9\-]+" required placeholder="crop-activity"></label>
            <label>Title <input type="text" name="title" maxlength="200" required></label>
            <label>Crop name (exact, blank = category-wide) <input type="text" name="crop_name" maxlength="120" placeholder="e.g. Maize"></label>
            <label>Lifecycle
              <select name="lifecycle_kind"><option value="any">Any</option><option value="annual">Annual</option><option value="perennial">Perennial</option></select>
            </label>
            <label>Activity category
              <select name="activity_category">
                <?php foreach (['land_preparation', 'planting', 'establishment', 'weed_management', 'fertilisation', 'irrigation', 'pest_disease', 'pruning_maintenance', 'harvest', 'post_harvest', 'general'] as $catKey): ?>
                  <option value="<?= $catKey ?>"><?= h(vayuma_activity_category_label($catKey)) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label>Activity type <input type="text" name="activity_type" maxlength="60" placeholder="e.g. fertiliser_application"></label>
            <label>Trigger
              <select name="trigger_type"><option value="anchor_offset">Anchor offset</option><option value="recurring_interval">Recurring interval</option><option value="seasonal_date">Seasonal date</option></select>
            </label>
            <label>Offset days (anchor offset) <input type="number" name="offset_days" min="-400" max="400"></label>
            <label>Window before <input type="number" name="window_before_days" min="0" max="60" value="2"></label>
            <label>Window after <input type="number" name="window_after_days" min="0" max="60" value="3"></label>
            <label>Priority
              <select name="priority"><option value="normal">Normal</option><option value="high">High</option><option value="low">Low</option></select>
            </label>
            <label>Title template (use #n for round number) <input type="text" name="title_template" maxlength="160" required></label>
            <label class="fc-form-full">Description <input type="text" name="description_template" maxlength="400"></label>
            <label class="fc-form-full">Source note (why this rule is reliable) <input type="text" name="source_note" maxlength="300"></label>
          </div>
          <button type="submit" class="va-btn va-btn--primary">Create rule</button>
        </form>
      </section>

      <section class="fc-panel" aria-labelledby="ar-weather-h">
        <h2 id="ar-weather-h" class="va-text-base va-font-semibold">Weather-aware activity checks</h2>
        <p class="va-text-muted va-text-sm">Configurable triggers evaluated against each farm's forecast. These are advisory flags with explicit confidence notes — never universal agronomic law.</p>
        <div class="va-table-scroll" tabindex="0" role="region" aria-label="Weather rules, scroll horizontally"><table class="va-table">
          <thead><tr><th>Rule</th><th>Applies to</th><th>Condition</th><th>State</th></tr></thead>
          <tbody>
            <?php foreach ($weatherRules as $rule): ?>
              <tr>
                <td><strong><?= h((string)$rule['alert_title']) ?></strong><br><small class="va-text-muted"><?= h((string)$rule['rule_key']) ?></small></td>
                <td><?= h(vayuma_activity_category_label((string)$rule['applies_category'])) ?></td>
                <td class="va-text-sm"><?= h((string)$rule['metric']) ?> <?= $rule['operator'] === 'gte' ? '≥' : '≤' ?> <?= h((string)$rule['threshold']) ?> <?= h(['precipitation_sum' => 'mm', 'precipitation_probability' => '%', 'wind_max' => 'km/h', 'temp_max' => '°C', 'temp_min' => '°C', 'humidity' => '%'][$rule['metric']] ?? '') ?> within <?= (int)$rule['window_days'] ?> day(s)</td>
                <td>
                  <form method="post"><?= vayuma_csrf_field() ?>
                    <input type="hidden" name="action" value="weather_rule_toggle">
                    <input type="hidden" name="rule_id" value="<?= (int)$rule['id'] ?>">
                    <button type="submit" class="va-btn va-btn--<?= $rule['is_active'] ? 'outline' : 'primary' ?> va-btn--sm"><?= $rule['is_active'] ? 'Deactivate' : 'Activate' ?></button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
      </section>
    </div>
  </div>
</main>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
