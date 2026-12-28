<?php
/**
 * VAYUMA — Suggestions drawer (Step 4).
 * A workspace-wide way to open AI suggestions & recommendations after any
 * dashboard action: badge-indicated trigger + accessible dialog panel with
 * provenance, Keep/Dismiss and a contextual ask box. Replaces the standalone
 * advisor page. Expects $conn and $userId (farmer pages). No-JS fallback:
 * the trigger links to the calendar's server-rendered suggestions section.
 */
require_once __DIR__ . '/escape.php';
if (!isset($conn, $userId) || (int)$userId < 1) return;
if (empty($_SESSION['vayuma_csrf_token'])) $_SESSION['vayuma_csrf_token'] = bin2hex(random_bytes(32));

$recsPendingCount = 0;
$recsPending = [];
/* Milestone 7.5: expired and snoozed recommendations stay out of the drawer
   and urgent/high rows surface first. Falls back to the plain query when the
   lifecycle migration has not been applied yet. */
try {
    $stmt = $conn->prepare('SELECT * FROM farm_recommendations WHERE user_id=? AND status="pending" AND (expires_at IS NULL OR expires_at > NOW()) AND (snoozed_until IS NULL OR snoozed_until <= NOW()) ORDER BY FIELD(priority,"urgent","high","normal","low"), created_at DESC LIMIT 10');
} catch (Throwable $recsPrepareError) {
    $stmt = false;
}
if (!$stmt) {
    try {
        $stmt = $conn->prepare('SELECT * FROM farm_recommendations WHERE user_id=? AND status="pending" ORDER BY created_at DESC LIMIT 10');
    } catch (Throwable $recsPrepareError) {
        $stmt = false;
    }
}
if ($stmt) {
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $recsPending = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}
try {
    $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM farm_recommendations WHERE user_id=? AND status="pending" AND (expires_at IS NULL OR expires_at > NOW()) AND (snoozed_until IS NULL OR snoozed_until <= NOW())');
} catch (Throwable $recsPrepareError) {
    $stmt = false;
}
if (!$stmt) {
    try {
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM farm_recommendations WHERE user_id=? AND status="pending"');
    } catch (Throwable $recsPrepareError) {
        $stmt = false;
    }
}
if ($stmt) {
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $recsPendingCount = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
    $stmt->close();
}

$recsFarms = function_exists('vayuma_farmer_farms') ? (vayuma_farmer_farms($conn, (int)$userId) ?? []) : [];
$recsCropsByFarm = [];
foreach ($recsFarms as $recsFarm) {
    $recsCropsByFarm[(int)$recsFarm['id']] = function_exists('vayuma_farm_crops') ? (vayuma_farm_crops($conn, (int)$recsFarm['id']) ?? []) : [];
}
require_once __DIR__ . '/../lib/ai/enabled.php';
$recsAiEnabled = vayuma_ai_external_enabled();
$isCropAdvisorPage = basename((string)($_SERVER['PHP_SELF'] ?? '')) === 'crops_enterprises.php';
$recsReturn = basename($_SERVER['PHP_SELF']) . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');
?>
<?php if (empty($hideRecsFab)): ?>
<a href="calendar.php?recs=1#va-recs-section" class="va-recs-fab" data-recs-open
   aria-label="<?= $isCropAdvisorPage ? 'Ask the crop advisor' : 'Open suggestions' ?><?= $recsPendingCount ? ', ' . $recsPendingCount . ' pending' : '' ?>">
  <svg class="va-icon" width="18" height="18" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261218#va-icon-ai"/></svg>
  <span class="va-recs-fab--label"><?= $isCropAdvisorPage ? 'Ask Crop Advisor' : 'Suggestions' ?></span>
  <?php if ($recsPendingCount): ?><span class="va-recs-badge"><?= (int)$recsPendingCount ?></span><?php endif; ?>
</a>
<?php endif; ?>

<dialog class="va-recs-drawer" id="vaRecsDrawer" aria-labelledby="va-recs-title">
  <div class="va-recs-drawer--head">
    <h2 id="va-recs-title" class="va-text-base va-font-semibold">
      <svg class="va-icon" width="18" height="18" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261218#va-icon-ai"/></svg>
      <?= $isCropAdvisorPage ? 'Ask Crop Advisor' : 'Suggestions &amp; recommendations' ?>
      <?php if ($recsPendingCount): ?><span class="va-recs-badge"><?= (int)$recsPendingCount ?> pending</span><?php endif; ?>
    </h2>
    <button type="button" class="va-btn va-btn--outline va-btn--sm" data-recs-close aria-label="Close suggestions">Close</button>
  </div>

  <div class="va-recs-drawer--body">
    <?php if ($recsAiEnabled && $recsFarms): ?>
      <section class="va-recs-ask" aria-label="Ask the farm advisor">
        <h3 class="va-text-sm va-font-semibold"><?= $isCropAdvisorPage ? 'Get practical crop advice' : 'Ask about your farm' ?></h3>
        <form method="post" action="ai_recommendation_api.php" data-recs-ask>
          <input type="hidden" name="action" value="ask">
          <input type="hidden" name="csrf_token" value="<?= h($_SESSION['vayuma_csrf_token']) ?>">
          <div class="va-recs-ask--row">
            <label class="sr-only" for="va-recs-farm">Farm</label>
            <select id="va-recs-farm" name="farm_id" required>
              <?php foreach ($recsFarms as $i => $recsFarm): ?>
                <option value="<?= (int)$recsFarm['id'] ?>" data-crops="<?= h(json_encode(array_map(static fn($c) => ['id' => (int)$c['id'], 'name' => (string)$c['crop_name']], $recsCropsByFarm[(int)$recsFarm['id']] ?? []), JSON_UNESCAPED_UNICODE)) ?>"><?= h((string)$recsFarm['farm_name']) ?></option>
              <?php endforeach; ?>
            </select>
            <label class="sr-only" for="va-recs-crop">Focus enterprise</label>
            <select id="va-recs-crop" name="crop_id"><option value="">Whole farm</option></select>
            <label class="sr-only" for="va-recs-lang">Language</label>
            <select id="va-recs-lang" name="language"><option value="en">EN</option><option value="sw">SW</option></select>
          </div>
          <label class="sr-only" for="va-recs-question">Your question</label>
          <textarea id="va-recs-question" name="question" rows="<?= $isCropAdvisorPage ? '3' : '2' ?>" maxlength="800" required placeholder="<?= $isCropAdvisorPage ? 'Ask a question (e.g. When should I top-dress my maize?)' : 'e.g. What should I check on my crop this week?' ?>"></textarea>
          <?php if ($isCropAdvisorPage): ?>
          <div class="va-recs-prompts" aria-label="Quick questions">
            <button type="button" data-recs-prompt="What pest and disease signs should I check on this crop?">Check pests &amp; diseases</button>
            <button type="button" data-recs-prompt="When should I apply fertilizer to this crop?">When to apply fertilizer</button>
            <button type="button" data-recs-prompt="What signs show that this crop is ready to harvest?">Signs ready for harvest</button>
          </div>
          <?php endif; ?>
          <button type="submit" class="va-btn va-btn--primary va-btn--sm" data-recs-ask-btn><?= $isCropAdvisorPage ? 'Get Advice' : 'Ask the advisor' ?></button>
          <p class="va-recs-inline-error" data-recs-error role="alert" hidden></p>
        </form>
      </section>
    <?php elseif ($recsFarms): ?>
      <p class="va-text-xs va-text-muted">The AI advisor is not enabled in this environment. Weather checks and knowledge-based suggestions still appear here.</p>
    <?php endif; ?>

    <section class="va-recs-list" aria-label="Pending suggestions" data-recs-list>
      <?php if (!$recsPending): ?>
        <p class="va-recs-empty va-text-sm va-text-muted" data-recs-empty>Nothing pending right now. Ask a question above, or plan an enterprise schedule and check back — weather checks and advisories will appear here.</p>
      <?php endif; ?>
      <?php foreach ($recsPending as $recsItem): ?>
        <article class="va-recs-card" data-recs-id="<?= (int)$recsItem['id'] ?>">
          <div>
            <span class="fc-chip <?= $recsItem['basis'] === 'ai_rag' ? 'fc-chip--ai' : 'fc-chip--weather' ?>"><?= $recsItem['basis'] === 'ai_rag' ? 'AI advisory (unverified)' : 'Weather check' ?></span>
            <strong class="va-text-sm"><?= h((string)$recsItem['title']) ?></strong>
            <p class="va-text-sm"><?= nl2br(h(mb_substr((string)$recsItem['body'], 0, 600))) ?></p>
            <?php if ($recsItem['suggested_action']): ?><p class="va-text-sm"><strong>Suggested next step:</strong> <?= h((string)$recsItem['suggested_action']) ?></p><?php endif; ?>
            <p class="va-text-xs va-text-muted">
              <?php if ($recsItem['trigger_condition']): ?>Trigger: <?= h((string)$recsItem['trigger_condition']) ?> · <?php endif; ?>
              <?= $recsItem['forecast_period'] ? 'Period: ' . h((string)$recsItem['forecast_period']) . ' · ' : '' ?>
              <?= $recsItem['confidence'] ? 'Confidence: ' . h((string)$recsItem['confidence']) . ' · ' : '' ?>
              <?= $recsItem['data_freshness'] ? h((string)$recsItem['data_freshness']) . ' · ' : '' ?>
              <?= h(substr((string)$recsItem['created_at'], 0, 16)) ?>
            </p>
            <?php if ($recsItem['source_labels']): ?><p class="va-text-xs va-text-muted">Sources: <?= h((string)$recsItem['source_labels']) ?></p><?php endif; ?>
          </div>
          <div class="va-recs-card--actions">
            <form method="post" action="ai_recommendation_api.php" data-recs-decide>
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['vayuma_csrf_token']) ?>">
              <input type="hidden" name="action" value="accept">
              <input type="hidden" name="recommendation_id" value="<?= (int)$recsItem['id'] ?>">
              <input type="hidden" name="return_to" value="<?= h($recsReturn) ?>">
              <button type="submit" class="va-btn va-btn--primary va-btn--sm">Keep</button>
            </form>
            <form method="post" action="ai_recommendation_api.php" data-recs-decide>
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['vayuma_csrf_token']) ?>">
              <input type="hidden" name="action" value="dismiss">
              <input type="hidden" name="recommendation_id" value="<?= (int)$recsItem['id'] ?>">
              <input type="hidden" name="return_to" value="<?= h($recsReturn) ?>">
              <button type="submit" class="va-btn va-btn--outline va-btn--sm">Dismiss</button>
            </form>
          </div>
        </article>
      <?php endforeach; ?>
    </section>
  </div>

  <footer class="va-recs-drawer--foot">
    <p class="va-text-xs va-text-muted">AI advisories are generated from your own records and cited sources and are never verified institutional guidance. Weather checks are model estimates, not guarantees. Nothing is applied to your farm without your action. <a href="calendar.php">Full history on the calendar</a>.</p>
  </footer>
</dialog>

<script>
(function () {
  var drawer = document.getElementById('vaRecsDrawer');
  var trigger = document.querySelector('[data-recs-open]');
  if (!drawer || !trigger) return;
  var csrf = (drawer.querySelector('input[name="csrf_token"]') || {}).value || '';
  var list = drawer.querySelector('[data-recs-list]');
  var emptyNote = drawer.querySelector('[data-recs-empty]');
  var fab = trigger;
  var farmSelect = document.getElementById('va-recs-farm');
  var cropSelect = document.getElementById('va-recs-crop');

  function badge(count) {
    var b = fab.querySelector('.va-recs-badge');
    var head = drawer.querySelector('.va-recs-drawer--head .va-recs-badge');
    if (count > 0) {
      if (!b) { b = document.createElement('span'); b.className = 'va-recs-badge'; fab.appendChild(b); }
      b.textContent = String(count);
      if (head) head.textContent = count + ' pending';
    } else {
      if (b) b.remove();
      if (head) head.remove();
    }
  }
  function pendingCount() { return drawer.querySelectorAll('.va-recs-card').length; }

  function openDrawer(e) { if (e) e.preventDefault(); if (typeof drawer.showModal === 'function') drawer.showModal(); }
  trigger.addEventListener('click', openDrawer);
  drawer.querySelector('[data-recs-close]').addEventListener('click', function () { drawer.close(); });
  drawer.addEventListener('click', function (e) { if (e.target === drawer) drawer.close(); });
  if (new URLSearchParams(location.search).get('recs') === '1') openDrawer();

  // Farm → crop focus swap
  function fillCrops() {
    if (!farmSelect || !cropSelect) return;
    var opt = farmSelect.options[farmSelect.selectedIndex];
    var crops = [];
    try { crops = JSON.parse((opt && opt.getAttribute('data-crops')) || '[]'); } catch (err) { crops = []; }
    cropSelect.innerHTML = '<option value="">Whole farm</option>';
    crops.forEach(function (c) {
      var o = document.createElement('option'); o.value = c.id; o.textContent = c.name; cropSelect.appendChild(o);
    });
  }
  if (farmSelect) { fillCrops(); farmSelect.addEventListener('change', fillCrops); }
  drawer.querySelectorAll('[data-recs-prompt]').forEach(function (prompt) {
    prompt.addEventListener('click', function () {
      var question = drawer.querySelector('#va-recs-question');
      if (!question) return;
      question.value = prompt.getAttribute('data-recs-prompt') || '';
      question.focus();
    });
  });

  // Ask the advisor (fetch; falls back to normal POST when fetch unavailable)
  var askForm = drawer.querySelector('[data-recs-ask]');
  if (askForm && window.fetch) {
    askForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var btn = askForm.querySelector('[data-recs-ask-btn]');
      var error = askForm.querySelector('[data-recs-error]');
      error.hidden = true;
      btn.disabled = true; btn.textContent = 'Preparing advisory…';
      var body = new URLSearchParams(new FormData(askForm)).toString();
      fetch('ai_recommendation_api.php', {
        method: 'POST', headers: { 'X-Requested-With': 'fetch', 'X-CSRF-Token': csrf,
          'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: body
      }).then(function (r) { return r.json(); }).then(function (data) {
        btn.disabled = false; btn.textContent = 'Ask the advisor';
        if (!data.success) { error.textContent = data.message || 'The advisor is unavailable right now.'; error.hidden = false; return; }
        askForm.querySelector('textarea').value = '';
        var rec = data.recommendation || {};
        var card = document.createElement('article');
        card.className = 'va-recs-card is-new';
        card.setAttribute('data-recs-id', data.id || '');
        var html = '<div><span class="fc-chip fc-chip--ai">AI advisory (unverified)</span>' +
          '<strong class="va-text-sm"></strong><p class="va-text-sm"></p>' +
          (rec.suggested_action ? '<p class="va-text-sm"><strong>Suggested next step:</strong> </p>' : '') +
          '<p class="va-text-xs va-text-muted">Confidence: ' + (rec.confidence || 'medium') + '</p>' +
          ((data.sources && data.sources.length) ? '<p class="va-text-xs va-text-muted">Sources: </p>' : '') + '</div>' +
          '<div class="va-recs-card--actions">' + decideButtons(data.id) + '</div>';
        card.innerHTML = html;
        card.querySelector('strong').textContent = rec.title || 'Advisory';
        card.querySelector('p.va-text-sm').textContent = rec.body || '';
        var steps = card.querySelectorAll('p.va-text-sm');
        for (var i = 0; i < steps.length; i++) {
          if (steps[i].textContent.indexOf('Suggested next step:') === 0) steps[i].append(rec.suggested_action || '');
        }
        var srcP = card.querySelector('p.va-text-xs:last-of-type');
        if (data.sources && data.sources.length && srcP) srcP.append(data.sources.join(' | '));
        if (emptyNote) emptyNote.hidden = true;
        list.insertBefore(card, list.firstChild);
        bindDecide(card);
        badge(pendingCount());
      }).catch(function () {
        btn.disabled = false; btn.textContent = 'Ask the advisor';
        error.textContent = 'The advisor could not be reached. Please try again.';
        error.hidden = false;
      });
    });
  }

  function decideButtons(id) {
    return '<form method="post" action="ai_recommendation_api.php" data-recs-decide>' +
      '<input type="hidden" name="csrf_token" value="' + csrf + '">' +
      '<input type="hidden" name="action" value="accept"><input type="hidden" name="recommendation_id" value="' + id + '">' +
      '<button type="submit" class="va-btn va-btn--primary va-btn--sm">Keep</button></form>' +
      '<form method="post" action="ai_recommendation_api.php" data-recs-decide>' +
      '<input type="hidden" name="csrf_token" value="' + csrf + '">' +
      '<input type="hidden" name="action" value="dismiss"><input type="hidden" name="recommendation_id" value="' + id + '">' +
      '<button type="submit" class="va-btn va-btn--outline va-btn--sm">Dismiss</button></form>';
  }

  function bindDecide(scope) {
    (scope || drawer).querySelectorAll('form[data-recs-decide]').forEach(function (form) {
      form.addEventListener('submit', function (e) {
        if (!window.fetch) return; // no-JS fallback: normal POST + redirect
        e.preventDefault();
        var body = new URLSearchParams(new FormData(form)).toString();
        fetch('ai_recommendation_api.php', {
          method: 'POST', headers: { 'X-Requested-With': 'fetch', 'X-CSRF-Token': csrf,
            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: body
        }).then(function (r) { return r.json(); }).then(function (data) {
          var card = form.closest('.va-recs-card');
          if (card) card.remove();
          if (!pendingCount() && emptyNote) emptyNote.hidden = false;
          badge(data.pending_count !== undefined ? data.pending_count : pendingCount());
        }).catch(function () { form.submit(); });
      });
    });
  }
  bindDecide();
})();
</script>
