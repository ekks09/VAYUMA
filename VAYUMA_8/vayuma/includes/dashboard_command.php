<?php
/**
 * VAYUMA — Farmer command deck (dashboard v2).
require_once __DIR__ . '/svg_glyphs.php';
 *
 * Crop-centric tiles with Quick-Start Playbooks, Smart Daily Digest, live
 * task feed with 24h Remind Me + Done (GPS + field photo capture), the
 * 3-second quick-entry sheet, AI pattern suggestion and Season Summary
 * export. Required from farmer_dashboard.php inside the page body, so the
 * page's locals ($conn, $userId, $farmId, $crops, $fdLang, ...) are in scope.
 *
 * Every query fails soft: a missing table or empty farm must never break the
 * dashboard. All writes go to api/fd_*.php endpoints (CSRF + session auth).
 */

$dckH = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$dckTr = static fn(string $en, string $sw): string => (($fdLang ?? 'en') === 'sw') ? $sw : $en;
$dckUserId = (int)($userId ?? 0);
$dckFarmId = (int)($farmId ?? 0);
$dckCsrf = (string)($_SESSION['vayuma_csrf_token'] ?? '');

/* ------------------------------------------------------ crop tiles data */
$dckCrops = [];
foreach (array_slice(is_array($crops ?? null) ? $crops : [], 0, 6) as $dckC) {
    if (!is_array($dckC)) continue;
    $dckCrops[] = [
        'id' => (int)($dckC['id'] ?? 0),
        'name' => (string)($dckC['crop_name'] ?? $dckC['name'] ?? 'crop'),
        'category' => (string)($dckC['crop_category'] ?? $dckC['category'] ?? 'crop'),
        'stage' => (string)($dckC['current_stage'] ?? ''),
        'area' => (is_numeric($dckC['planted_area'] ?? null) ? (float)$dckC['planted_area'] : (is_numeric($dckC['farm_size'] ?? null) ? (float)$dckC['farm_size'] : null)),
        'unit' => (string)($dckC['area_unit'] ?? 'ac'),
    ];
}

/* ---------------------------------------------- live local price badges */
$dckPrices = [];
try {
    $dckPS = $conn->query("SELECT produce_name, ROUND(AVG(price_per_unit), 1) AS avg_price, MAX(unit) AS unit FROM produce_listings WHERE status = 'available' GROUP BY produce_name LIMIT 60");
    if ($dckPS) { while ($dckR = $dckPS->fetch_assoc()) { $dckPrices[strtolower(trim((string)$dckR['produce_name']))] = $dckR; } $dckPS->close(); }
} catch (Throwable $e) { $dckPrices = []; }

/* ------------------------------------------------------------- playbooks */
$dckPlaybooks = [
    'beans' => ['Seed rate 25–30 kg/acre', 'Spacing 45cm × 15cm', 'First manual weeding 14 days after emergence', 'Top-dress at 4–6 weeks'],
    'maize' => ['Seed rate 10–12 kg/acre', 'Spacing 75cm × 25cm', 'First weeding 2 weeks after emergence', 'Top-dress (CAN) at 4–6 weeks'],
    'wheat' => ['Seed rate 45–60 kg/acre', 'Spacing 20cm rows', 'Weed before tillering', 'Top-dress at tillering'],
    'tomato' => ['Transplant at 4–6 weeks', 'Spacing 60cm × 45cm', 'Stake early', 'Weekly pest scout'],
];
$dckPlaybookFor = static function (string $name, string $cat) use ($dckPlaybooks): array {
    $k = strtolower(trim($name));
    foreach ($dckPlaybooks as $key => $items) { if (str_contains($k, $key)) return $items; }
    return ['Record planting date for stage guidance', 'Scout weekly for pests', 'Weed on schedule', 'Log every field visit'];
};

/* --------------------------------------------------------- task feed data */
$dckTasks = [];
$dckHasTaskCols = true;
try {
    $dckTS = $conn->prepare("SELECT id, title, task_date, priority, guidance_note, is_completed, remind_24h FROM farmer_daily_tasks WHERE user_id = ? AND task_date >= CURDATE() AND task_date <= DATE_ADD(CURDATE(), INTERVAL 14 DAY) ORDER BY FIELD(priority,'high','normal','low'), task_date ASC LIMIT 8");
    if (!$dckTS) throw new RuntimeException('tasks unavailable');
    $dckTS->bind_param('i', $dckUserId);
    $dckTS->execute();
    $dckTRes = $dckTS->get_result();
    while ($dckRow = $dckTRes->fetch_assoc()) $dckTasks[] = $dckRow;
    $dckTS->close();
} catch (Throwable $e) { $dckHasTaskCols = false; $dckTasks = []; }

/* ------------------------------------- AI pattern suggestion (3-5 events) */
$dckAiSuggestion = null;
try {
    $dckAC = $conn->prepare('SELECT COUNT(*) AS n FROM farm_activities WHERE user_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 45 DAY)');
    if ($dckAC) {
        $dckAC->bind_param('i', $dckUserId);
        $dckAC->execute();
        $dckN = (int)($dckAC->get_result()->fetch_assoc()['n'] ?? 0);
        $dckAC->close();
        if ($dckN >= 3) {
            $dckLW = $conn->prepare("SELECT MAX(activity_date) AS last_weed FROM farm_activities WHERE user_id = ? AND (activity_type LIKE '%weed%' OR description LIKE '%weed%')");
            $dckLastWeed = null;
            if ($dckLW) {
                $dckLW->bind_param('i', $dckUserId);
                $dckLW->execute();
                $dckLastWeed = $dckLW->get_result()->fetch_assoc()['last_weed'] ?? null;
                $dckLW->close();
            }
            $dckBase = $dckLastWeed ? strtotime((string)$dckLastWeed) : time();
            $dckAiSuggestion = [
                'events' => $dckN,
                'next_date' => date('Y-m-d', $dckBase + 14 * 86400),
                'title' => 'Based on your last weeding date, schedule your next manual weeding on ' . date('Y-m-d', $dckBase + 14 * 86400),
            ];
        }
    }
} catch (Throwable $e) { $dckAiSuggestion = null; }

/* ------------------------------------- prefs: cadence + selected crop */
$dckCadence = 'all';
$dckSelectedCrop = 0;
try {
    $dckKS = $conn->prepare('SELECT notification_cadence, selected_crop_id FROM user_karma WHERE user_id = ? LIMIT 1');
    if ($dckKS) {
        $dckKS->bind_param('i', $dckUserId);
        $dckKS->execute();
        $dckK = $dckKS->get_result()->fetch_assoc();
        $dckKS->close();
        if (is_array($dckK)) {
            $dckCadence = ((string)($dckK['notification_cadence'] ?? 'all')) === 'high_only' ? 'high_only' : 'all';
            $dckSelectedCrop = (int)($dckK['selected_crop_id'] ?? 0);
        }
    }
} catch (Throwable $e) { /* table optional until the sync runs */ }
?>
<section class="dck" id="dck-deck" data-dck data-csrf-token="<?= $dckH($dckCsrf) ?>" data-dck-cadence="<?= $dckH($dckCadence) ?>">

  <!-- ============================ 1. Bold active crop selector tiles -->
  <div class="dck-tiles" role="tablist" aria-label="<?= $dckH($dckTr('Active crops', 'Mazao hai')) ?>">
    <?php foreach ($dckCrops as $dckCrop): $dckKey = strtolower(trim($dckCrop['name'])); $dckPrice = $dckPrices[$dckKey] ?? null; ?>
      <button type="button" class="dck-tile<?= ($dckSelectedCrop === $dckCrop['id'] && $dckSelectedCrop > 0) ? ' is-active' : '' ?>" role="tab"
              data-dck-crop="<?= (int)$dckCrop['id'] ?>" data-dck-crop-name="<?= $dckH($dckCrop['name']) ?>"
              aria-selected="<?= ($dckSelectedCrop === $dckCrop['id'] && $dckSelectedCrop > 0) ? 'true' : 'false' ?>">
        <span class="dck-tile__name"><?= $dckH(ucfirst($dckCrop['name'])) ?></span>
        <span class="dck-tile__meta"><?= $dckCrop['area'] !== null ? $dckH(rtrim(rtrim(number_format($dckCrop['area'], 2, '.', ''), '0'), '.') . ' ' . $dckCrop['unit']) : $dckH(ucfirst($dckCrop['category'])) ?><?= $dckCrop['stage'] !== '' ? ' · ' . $dckH($dckCrop['stage']) : '' ?></span>
        <span class="dck-tile__price tnum"><?= $dckPrice ? 'KES ' . $dckH((string)$dckPrice['avg_price']) . '/' . $dckH((string)($dckPrice['unit'] ?? 'kg')) . ' ' . vayuma_svg_glyph('trend-up') : $dckH($dckTr('No price yet', 'Bei bado')) ?></span>
        <span class="dck-tile__row">
          <span class="dck-pill dck-pill--sell" data-dck-sell="<?= $dckH($dckCrop['name']) ?>"><?= $dckH($dckTr('Sell', 'Uza')) ?></span>
          <span class="dck-pill dck-pill--play"><?= $dckH($dckTr('Playbook', 'Mwongozo')) ?></span>
        </span>
      </button>
    <?php endforeach; ?>
    <?php if (!$dckCrops): ?>
      <p class="dck-empty"><?= $dckH($dckTr('Add a crop on your farm to unlock playbooks and quick logging.', 'Ongeza shamba ili kupata mwongozo na kuingiza kazi haraka.')) ?></p>
    <?php endif; ?>
  </div>

  <!-- ============================ 2. Quick-Start Playbook drawer -->
  <div class="dck-playbook" data-dck-playbook hidden>
    <div class="dck-playbook__head">
      <strong data-dck-playbook-title><?= $dckH($dckTr('Quick-Start Playbook', 'Mwongozo wa Haraka')) ?></strong>
      <button type="button" class="dck-icon-btn" data-dck-playbook-close aria-label="<?= $dckH($dckTr('Close', 'Funga')) ?>">×</button>
    </div>
    <ul class="dck-playbook__list" data-dck-playbook-list>
      <?php foreach (($dckCrops ? $dckPlaybookFor($dckCrops[0]['name'], $dckCrops[0]['category']) : []) as $dckStep): ?>
        <li><?= $dckH($dckStep) ?></li>
      <?php endforeach; ?>
    </ul>
    <p class="dck-playbook__foot"><?= $dckH($dckTr('Tap a crop tile to filter tasks and pre-fill quick entry.', 'Gusa kadi ya mazao kuchuja kazi na kujaza kuingiza.')) ?></p>
    <script type="application/json" data-dck-playbooks><?= json_encode(array_map(static fn($dckC) => ['id' => $dckC['id'], 'name' => $dckC['name'], 'steps' => $dckPlaybookFor($dckC['name'], $dckC['category'])], $dckCrops), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>
  </div>

  <!-- ============================ 3. Smart Daily Digest -->
  <details class="fd-fold">
  <summary class="fd-fold__bar"><?= $dckH($dckTr('Smart Daily Digest', 'Muhtasari wa Leo')) ?></summary>
  <section class="dck-card dck-digest" aria-labelledby="dck-digest-title">
    <div class="dck-card__head">
      <h2 id="dck-digest-title" class="dck-card__title"><?= $dckH($dckTr('Smart Daily Digest', 'Muhtasari wa Leo')) ?></h2>
      <div class="dck-cadence" role="group" aria-label="<?= $dckH($dckTr('Notification cadence', 'Ratiba ya arifa')) ?>">
        <button type="button" class="dck-chip<?= $dckCadence === 'all' ? ' is-on' : '' ?>" data-dck-cadence-set="all" aria-pressed="<?= $dckCadence === 'all' ? 'true' : 'false' ?>"><?= $dckH($dckTr('All Tasks', 'Kazi Zote')) ?></button>
        <button type="button" class="dck-chip<?= $dckCadence === 'high_only' ? ' is-on' : '' ?>" data-dck-cadence-set="high_only" aria-pressed="<?= $dckCadence === 'high_only' ? 'true' : 'false' ?>"><?= $dckH($dckTr('High-Priority Only', 'Muhimu Pekee')) ?></button>
      </div>
    </div>
    <ul class="dck-digest__list">
      <?php /* Next-Action Analyzer: deterministic interval rules over recent logs. */ ?>
      <?php try { require_once __DIR__ . '/agronomy_rules.php'; if (isset($conn, $userId)) { $dckNextActions = vayuma_agro_next_actions($conn, (int)$userId, 1); if (!empty($dckNextActions)) { $dckNa = $dckNextActions[0]; ?>
      <li><strong><?= $dckH($dckTr('Next best action', 'Hatua inayofuata')) ?>:</strong> <?= $dckH((string)$dckNa['note']) ?> <a class="dck-link" href="calendar.php#fc-add-h"><?= $dckH($dckTr('Schedule it', 'Panga')) ?> <?= vayuma_svg_glyph('arrow-right') ?></a></li>
      <?php } } } catch (Throwable $dckNaErr) { error_log('VAYUMA next-action chip skipped.'); } ?>
      <li><?= $dckH($dckTr('Weather and spray-window checks run with your farm forecast.', 'Hali ya hewa na dirisha la dawa hukaguliwa na utabiri wa shamba lako.')) ?></li>
      <li><?= $dckH($dckTr('Pest risk advisories arrive here first, before they hit the feed.', 'Tahadhari za wadudu hufika hapa kwanza.')) ?></li>
      <li><?= $dckH($dckTr('Local price shifts for your crops are bundled once a day.', 'Mabadiliko ya bei ya mazao yako hukusanywa mara moja kwa siku.')) ?></li>
    </ul>
    <a class="dck-link" href="market_connect.php"><?= $dckH($dckTr('View market prices', 'Angalia bei za soko')) ?> <?= vayuma_svg_glyph('arrow-right') ?></a>
  </section>
  </details>

  <!-- ============================ 4. Next high-priority tasks -->
  <details class="fd-fold">
  <summary class="fd-fold__bar"><?= $dckH($dckTr('Next Field Actions', 'Zinazofuata Shambani')) ?></summary>
  <section class="dck-card dck-feed" aria-labelledby="dck-feed-title">
    <div class="dck-card__head">
      <h2 id="dck-feed-title" class="dck-card__title"><?= $dckH($dckTr('Next Field Actions', 'Zinazofuata Shambani')) ?></h2>
      <span class="dck-note" data-dck-feed-note></span>
    </div>
    <div data-dck-feed>
      <?php if (!$dckTasks): ?>
        <p class="dck-empty"><?= $dckH($dckTr('No tasks in the next two weeks. Log an activity to build your plan.', 'Hakuna kazi wiki mbili zijazo. Andika shughuli kujenga mpango.')) ?></p>
      <?php endif; ?>
      <?php foreach ($dckTasks as $dckTask): ?>
        <article class="dck-task" data-dck-task="<?= (int)$dckTask['id'] ?>" data-dck-priority="<?= $dckH((string)$dckTask['priority']) ?>">
          <div class="dck-task__top">
            <h3 class="dck-task__title"><?= $dckH((string)$dckTask['title']) ?></h3>
            <span class="dck-badge dck-badge--<?= $dckH((string)$dckTask['priority']) ?>"><?= $dckH(ucfirst((string)$dckTask['priority'])) ?></span>
          </div>
          <p class="dck-task__due tnum"><?= $dckH($dckTr('Due', 'Mwisho')) ?> <?= $dckH((string)$dckTask['task_date']) ?></p>
          <?php if (!empty($dckTask['guidance_note'])): ?><p class="dck-task__tip"><?= $dckH((string)$dckTask['guidance_note']) ?></p><?php endif; ?>
          <div class="dck-task__actions">
            <button type="button" class="dck-btn dck-btn--ghost" data-dck-remind="<?= (int)$dckTask['id'] ?>" aria-pressed="<?= !empty($dckTask['remind_24h']) ? 'true' : 'false' ?>"><?= $dckH($dckTr('Remind me', 'Nikumbushe')) ?></button>
            <button type="button" class="dck-btn dck-btn--go" data-dck-done="<?= (int)$dckTask['id'] ?>"><?= $dckH($dckTr('Done', 'Imekamilika')) ?></button>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  </section>
  </details>

  <!-- ============================ 5. AI pattern suggestion -->
  <?php if ($dckAiSuggestion !== null): ?>
    <section class="dck-card dck-ai" aria-live="polite">
      <div class="dck-ai__mark" aria-hidden="true"><?= vayuma_svg_glyph('ai') ?></div>
      <div>
        <h2 class="dck-card__title"><?= $dckH($dckTr('VAYUMA suggests', 'VAYUMA inapendekeza')) ?></h2>
        <p class="dck-ai__line"><?= $dckH($dckAiSuggestion['title']) ?></p>
        <button type="button" class="dck-btn dck-btn--go" data-dck-schedule="<?= $dckH($dckAiSuggestion['next_date']) ?>"><?= $dckH($dckTr('Schedule', 'Panga')) ?></button>
      </div>
    </section>
  <?php endif; ?>

  <!-- ============================ 6. Season summary export -->
  <div class="dck-export">
    <a class="dck-btn dck-btn--ghost" href="season_report.php?format=csv"><?= $dckH($dckTr('My Season Summary (CSV)', 'Muhtasari wa Msimu (CSV)')) ?></a>
    <a class="dck-btn dck-btn--ghost" href="season_report.php?format=print" target="_blank" rel="noopener"><?= $dckH($dckTr('My Season Summary (PDF)', 'Muhtasari wa Msimu (PDF)')) ?></a>
    <a class="dck-link" href="crop_calendar.php"><?= $dckH($dckTr('View all farms & fields', 'Angalia mashamba yote')) ?> <?= vayuma_svg_glyph('arrow-right') ?></a>
  </div>
</section>

<!-- ============================ 7. One-Tap Entry FAB + bottom sheet -->
<button type="button" class="dck-fab" data-dck-open-modal aria-label="<?= $dckH($dckTr('Log activity', 'Andika shughuli')) ?>">
  <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
</button>

<div class="dck-modal" data-dck-modal hidden>
  <div class="dck-modal__scrim" data-dck-close-modal></div>
  <form class="dck-sheet" data-dck-quick-form enctype="multipart/form-data">
    <div class="dck-sheet__grab" aria-hidden="true"></div>
    <h2 class="dck-card__title"><?= $dckH($dckTr('Log field activity', 'Andika shughuli')) ?></h2>
    <p class="dck-note"><?= $dckH($dckTr('Crop and date are pre-filled — pick the activity and save.', 'Mazao na tarehe tayari — chagua shughuli na uhifadhi.')) ?></p>
    <label class="dck-field"><?= $dckH($dckTr('Crop', 'Mazao')) ?>
      <select name="crop_id" data-dck-quick-crop class="dck-input">
        <?php foreach ($dckCrops as $dckCrop): ?><option value="<?= (int)$dckCrop['id'] ?>"><?= $dckH(ucfirst($dckCrop['name'])) ?></option><?php endforeach; ?>
        <option value="0"><?= $dckH($dckTr('General / farm-wide', 'Jumla')) ?></option>
      </select>
    </label>
    <div class="dck-field"><?= $dckH($dckTr('Activity', 'Shughuli')) ?>
      <div class="dck-chips" role="radiogroup">
        <?php foreach (['Weeding' => 'Kupalilia', 'Planting' => 'Kupanda', 'Fertilizer' => 'Mbolea', 'Harvest' => 'Kuvuna', 'Note' => 'Dokezo'] as $dckEn => $dckSw): ?>
          <label class="dck-chip dck-chip--pick"><input type="radio" name="activity_type" value="<?= $dckH($dckEn) ?>"<?= $dckEn === 'Weeding' ? ' checked' : '' ?>> <?= $dckH($dckTr($dckEn, $dckSw)) ?></label>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="dck-field"><?= $dckH($dckTr('Priority', 'Kipaumbele')) ?>
      <div class="dck-chips" role="radiogroup">
        <?php foreach (['high' => 'Juu', 'normal' => 'Wastani', 'low' => 'Chini'] as $dckEn => $dckSw): ?>
          <label class="dck-chip dck-chip--pick"><input type="radio" name="priority" value="<?= $dckH($dckEn) ?>"<?= $dckEn === 'normal' ? ' checked' : '' ?>> <?= $dckH($dckTr(ucfirst($dckEn), $dckSw)) ?></label>
        <?php endforeach; ?>
      </div>
    </div>
    <label class="dck-field"><?= $dckH($dckTr('Note (optional)', 'Dokezo (hiari)')) ?>
      <textarea name="note" rows="2" maxlength="255" class="dck-input" placeholder="<?= $dckH($dckTr('What did you do?', 'Umefanya nini?')) ?>"></textarea>
    </label>
    <label class="dck-field"><?= $dckH($dckTr('Field photo (optional)', 'Picha ya shamba (hiari)')) ?>
      <input type="file" name="photo" accept="image/*" capture="environment" class="dck-input">
    </label>
    <input type="hidden" name="gps_lat" data-dck-gps-lat value="">
    <input type="hidden" name="gps_lng" data-dck-gps-lng value="">
    <div class="dck-sheet__actions">
      <button type="button" class="dck-btn dck-btn--ghost" data-dck-close-modal><?= $dckH($dckTr('Cancel', 'Ghairi')) ?></button>
      <button type="submit" class="dck-btn dck-btn--go"><?= $dckH($dckTr('Save', 'Hifadhi')) ?></button>
    </div>
    <p class="dck-note dck-form-note" data-dck-quick-note role="status"></p>
  </form>
</div>
