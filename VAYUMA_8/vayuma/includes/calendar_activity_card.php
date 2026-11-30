<?php
/**
 * VAYUMA — Activity detail + actions card (included inside <details> on
 * calendar.php views). Expects: $activity (row), $explain (vayuma_activity_explain),
 * $userId. Renders description, provenance ("why"), and the farmer actions
 * with required confirmations for consequential ones.
 */
require_once __DIR__ . '/escape.php';
$isPending = in_array($activity['status'], ['scheduled', 'due_soon', 'due_today', 'overdue', 'rescheduled'], true);
?>
<div class="fc-activity-card">
  <?php if (!empty($activity['description'])): ?>
    <p class="va-text-sm"><?= nl2br(h((string)$activity['description'])) ?></p>
  <?php endif; ?>
  <p class="va-text-xs va-text-muted">
    <?= h(vayuma_activity_category_label((string)$activity['activity_category'])) ?>
    · Priority: <?= h(ucfirst((string)$activity['priority'])) ?>
    · Planned <?= h(date('j M Y', strtotime((string)$activity['scheduled_date']))) ?>
    <?php if ($activity['earliest_date'] && $activity['latest_date']): ?> (window <?= h(date('j M', strtotime((string)$activity['earliest_date']))) ?> – <?= h(date('j M', strtotime((string)$activity['latest_date']))) ?>)<?php endif; ?>
    · Farm: <?= h((string)$activity['farm_name']) ?><?= $activity['crop_name'] ? ' · ' . h((string)$activity['crop_name']) : '' ?>
    <?php if ($activity['weather_dependency']): ?> · Weather-sensitive<?php endif; ?>
  </p>

  <div class="fc-why">
    <h4 class="va-text-xs va-font-semibold">Why this was planned</h4>
    <?php if ($explain['reason']): ?><p class="va-text-xs"><?= h((string)$explain['reason']) ?></p><?php endif; ?>
    <?php if ($explain['rule_title']): ?>
      <p class="va-text-xs">Rule: <?= h((string)$explain['rule_title']) ?><?= $explain['rule_source'] ? ' — ' . h((string)$explain['rule_source']) : '' ?></p>
    <?php endif; ?>
    <?php if ($explain['knowledge']): ?>
      <p class="va-text-xs">
        Source: <?= h((string)$explain['knowledge']['title']) ?> — <?= h((string)$explain['knowledge']['institution']) ?>
        (<?= h(vayuma_knowledge_status_label((string)$explain['knowledge']['status'])) ?>)
        <?php if (!empty($explain['knowledge']['url'])): ?><a href="<?= h((string)$explain['knowledge']['url']) ?>" rel="noopener noreferrer" target="_blank">Reference</a><?php endif; ?>
      </p>
    <?php endif; ?>
  </div>

  <?php if ($activity['status'] === 'completed'): ?>
    <p class="va-text-xs va-text-muted">Completed <?= h(substr((string)$activity['completed_at'], 0, 16)) ?><?= $activity['completion_notes'] ? ' — notes: ' . h((string)$activity['completion_notes']) : '' ?></p>
  <?php elseif ($activity['status'] === 'skipped'): ?>
    <p class="va-text-xs va-text-muted">Skipped — reason: <?= h((string)$activity['skipped_reason']) ?></p>
  <?php elseif ($activity['status'] === 'cancelled'): ?>
    <p class="va-text-xs va-text-muted">Cancelled.</p>
  <?php elseif ($isPending): ?>
    <div class="fc-actions">
      <form method="post" class="fc-action"><?= vayuma_csrf_field() ?>
        <input type="hidden" name="action" value="activity_complete">
        <input type="hidden" name="activity_id" value="<?= (int)$activity['id'] ?>">
        <label class="va-text-xs" for="fc-notes-<?= (int)$activity['id'] ?>">Completion notes (optional)</label>
        <input id="fc-notes-<?= (int)$activity['id'] ?>" type="text" name="notes" maxlength="500">
        <button type="submit" class="va-btn va-btn--primary va-btn--sm">Mark completed</button>
      </form>
      <form method="post" class="fc-action"><?= vayuma_csrf_field() ?>
        <input type="hidden" name="action" value="activity_reschedule">
        <input type="hidden" name="activity_id" value="<?= (int)$activity['id'] ?>">
        <label class="va-text-xs" for="fc-move-<?= (int)$activity['id'] ?>">Reschedule to</label>
        <input id="fc-move-<?= (int)$activity['id'] ?>" type="date" name="new_date" value="<?= h($activity['scheduled_date']) ?>" required>
        <button type="submit" class="va-btn va-btn--outline va-btn--sm">Move</button>
      </form>
      <form method="post" class="fc-action"><?= vayuma_csrf_field() ?>
        <input type="hidden" name="action" value="activity_skip">
        <input type="hidden" name="activity_id" value="<?= (int)$activity['id'] ?>">
        <label class="va-text-xs" for="fc-skip-<?= (int)$activity['id'] ?>">Skip with reason (required)</label>
        <input id="fc-skip-<?= (int)$activity['id'] ?>" type="text" name="reason" maxlength="300" required placeholder="Why is it being skipped?">
        <button type="submit" class="va-btn va-btn--outline va-btn--sm">Skip</button>
      </form>
      <form method="post" class="fc-action"><?= vayuma_csrf_field() ?>
        <input type="hidden" name="action" value="activity_cancel">
        <input type="hidden" name="activity_id" value="<?= (int)$activity['id'] ?>">
        <label class="va-text-xs fc-confirm"><input type="checkbox" name="confirm" value="1" required> I want to cancel this activity permanently</label>
        <button type="submit" class="va-btn va-btn--outline va-btn--sm">Cancel activity</button>
      </form>
    </div>
    <p class="va-text-xs va-text-muted">Completed and skipped activities stay in your farm history. Cancelled activities are kept for the record but no longer appear in the calendar.</p>
  <?php endif; ?>
</div>
