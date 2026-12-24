<?php
/**
 * VAYUMA Control Room — console panels (2026-12-22), included by admin_dashboard.php.
 *
 * Five tabs that can act, not only report. Every form posts to an api/admin/*.php endpoint
 * with next=admin_dashboard.php?tab=X, so the action also works with JavaScript disabled and
 * the operator always lands back on the tab they acted from with a plain-language result.
 *
 * Expected variables: $conn (mysqli), $console (array from admin_dashboard.php), $h (escape
 * closure), $activeTab (string), $roleOptions (array), $produceCategories (array),
 * $communityHeart (array), $communityHeartLast (string), $adminTab (string).
 */
if (!isset($conn, $console, $h)) { http_response_code(500); exit('Console panels included without context.'); }
$csrf = function_exists('vayuma_csrf_field') ? vayuma_csrf_field() : '';
$canAct = !empty($console['ready']);
$ago = static function ($value): string {
    $ts = $value ? (int)strtotime((string)$value . ' UTC') : 0;
    if ($ts <= 0) return 'never';
    $mins = (int)floor((time() - $ts) / 60);
    if ($mins < 1) return 'just now';
    if ($mins < 60) return $mins . ' min ago';
    if ($mins < 1440) return (int)floor($mins / 60) . ' h ago';
    return (int)floor($mins / 1440) . ' d ago';
};
?>
</section><!-- /.ac-tab-panel[overview] -->

<?php /* ─────────────────────────────── PEOPLE ─────────────────────────────── */ ?>
<section class="ac-tab-panel<?= $activeTab === 'people' ? ' is-active' : '' ?>" data-ac-panel="people" role="tabpanel" aria-label="People">
  <div class="ac-console-head">
    <div><p class="ac-eyebrow">PEOPLE</p><h2>Every account on the platform</h2>
      <p>Search by name, phone, email or user id. Edit the person, change their category, grant or revoke Staff, deactivate, merge duplicates, or delete a test account.</p></div>
    <form class="ac-search" method="get" action="admin_dashboard.php">
      <input type="hidden" name="tab" value="people">
      <input type="search" name="q" value="<?= $h((string)($console['query'] ?? '')) ?>" placeholder="Search accounts…" maxlength="80" aria-label="Search accounts">
      <button class="ac-button ac-button--soft" type="submit">Search</button>
    </form>
  </div>

  <?php if (!$canAct): ?>
    <p class="ac-console-notice">People controls need the console migration. Run <code>database/migrations/2026_12_22_admin_console.sql</code> in TiDB, then reload.</p>
  <?php endif; ?>

  <?php $person = $console['person'] ?? null; ?>
  <?php if ($person): ?>
    <article class="ac-sheet">
      <header class="ac-sheet-head">
        <div>
          <h3><?= $h($person['name'] !== '' ? $person['name'] : 'Account #' . $person['id']) ?> <span class="ac-sheet-id">#<?= (int)$person['id'] ?></span></h3>
          <p><?= $h($person['phone'] ?: 'no phone') ?> · <?= $h($person['email'] ?: 'no email') ?> · joined <?= $h(substr($person['created_at'], 0, 10) ?: 'unknown') ?>
            <?php if (!empty($person['is_site_admin'])): ?><span class="ac-chip ac-chip--gold">site administrator</span><?php endif; ?>
            <?php if ((int)$person['is_staff'] === 1): ?><span class="ac-chip ac-chip--green">staff</span><?php endif; ?>
            <?php if ((int)$person['is_test'] === 1): ?><span class="ac-chip">test account</span><?php endif; ?>
            <?php if ($person['deactivated_reason'] !== ''): ?><span class="ac-chip ac-chip--red">deactivated: <?= $h($person['deactivated_reason']) ?></span><?php endif; ?>
          </p>
        </div>
        <a class="ac-button ac-button--outline" href="admin_dashboard.php?tab=people">Back to the list</a>
      </header>

      <div class="ac-sheet-grid">
        <div class="ac-sheet-col">
          <h4>Edit account</h4>
          <form class="ac-form" method="post" action="api/admin/people.php">
            <?= $csrf ?><input type="hidden" name="action" value="edit"><input type="hidden" name="id" value="<?= (int)$person['id'] ?>">
            <input type="hidden" name="next" value="<?= $h('admin_dashboard.php?tab=people&account=' . (int)$person['id']) ?>">
            <label>Full name<input name="full_name" maxlength="100" value="<?= $h($person['name']) ?>" required></label>
            <label>Phone<input name="phone" maxlength="20" value="<?= $h($person['phone']) ?>" inputmode="tel"></label>
            <label>Email<input name="email" type="email" maxlength="100" value="<?= $h($person['email']) ?>"></label>
            <label>Category / role
              <select name="role">
                <option value="">— no category —</option>
                <?php foreach ($roleOptions as $roleKey): ?>
                  <option value="<?= $h($roleKey) ?>"<?= $person['role'] === $roleKey ? ' selected' : '' ?>><?= $h(ucwords(str_replace('_', ' ', $roleKey))) ?></option>
                <?php endforeach; ?>
                <?php if ($person['role'] !== '' && !in_array($person['role'], $roleOptions, true)): ?>
                  <option value="<?= $h($person['role']) ?>" selected><?= $h(ucwords(str_replace('_', ' ', $person['role']))) ?> (current)</option>
                <?php endif; ?>
              </select>
            </label>
            <button class="ac-button" type="submit">Save account</button>
          </form>

          <h4>Staff access</h4>
          <form class="ac-form" method="post" action="api/admin/people.php">
            <?= $csrf ?><input type="hidden" name="action" value="staff"><input type="hidden" name="id" value="<?= (int)$person['id'] ?>">
            <input type="hidden" name="next" value="<?= $h('admin_dashboard.php?tab=people&account=' . (int)$person['id']) ?>">
            <label>Note for the record<input name="staff_note" maxlength="160" value="<?= $h($person['staff_note']) ?>" placeholder="e.g. Covers Kirinyaga, Tuesdays only"></label>
            <?php if ((int)$person['is_staff'] === 1): ?>
              <input type="hidden" name="is_staff" value="0">
              <button class="ac-button ac-button--outline" type="submit">Revoke Staff access</button>
            <?php else: ?>
              <input type="hidden" name="is_staff" value="1">
              <button class="ac-button" type="submit">Grant Staff access</button>
            <?php endif; ?>
            <p class="ac-form-note">Staff can enrol farmers. Reaching Admin still needs the separate admin passphrase.</p>
          </form>

          <h4>Admin note &amp; access</h4>
          <form class="ac-form" method="post" action="api/admin/people.php">
            <?= $csrf ?><input type="hidden" name="action" value="note"><input type="hidden" name="id" value="<?= (int)$person['id'] ?>">
            <input type="hidden" name="next" value="<?= $h('admin_dashboard.php?tab=people&account=' . (int)$person['id']) ?>">
            <label>Internal note<input name="admin_note" maxlength="255" value="<?= $h($person['admin_note']) ?>" placeholder="Only staff can see this"></label>
            <button class="ac-button ac-button--soft" type="submit">Save note</button>
          </form>
          <form class="ac-form ac-form--inline" method="post" action="api/admin/people.php">
            <?= $csrf ?><input type="hidden" name="id" value="<?= (int)$person['id'] ?>">
            <input type="hidden" name="next" value="<?= $h('admin_dashboard.php?tab=people&account=' . (int)$person['id']) ?>">
            <?php if ($person['deactivated_reason'] !== ''): ?>
              <input type="hidden" name="action" value="reactivate">
              <button class="ac-button ac-button--soft" type="submit">Reactivate sign-in</button>
            <?php else: ?>
              <input type="hidden" name="action" value="deactivate">
              <input type="text" name="reason" maxlength="255" placeholder="Reason (required, audited)" required aria-label="Deactivation reason">
              <button class="ac-button ac-button--danger" type="submit" data-ac-confirm="Deactivate this account? Sign-in is blocked and open sessions end.">Deactivate</button>
            <?php endif; ?>
          </form>
        </div>

        <div class="ac-sheet-col">
          <h4>Subscription</h4>
          <table class="ac-table"><tbody>
            <tr><th>Plan</th><td><?= $h($person['subscription']['plan'] ?: 'none') ?><?= $person['subscription']['plan_type'] ? ' (' . $h($person['subscription']['plan_type']) . ')' : '' ?></td></tr>
            <tr><th>Status</th><td><?= $h($person['subscription']['status'] ?: 'none') ?></td></tr>
            <tr><th>Expires</th><td><?= $h((string)($person['subscription']['expires_at'] ?? '—')) ?></td></tr>
          </tbody></table>
          <?php if ($canAct): ?>
            <form class="ac-form ac-form--inline" method="post" action="api/admin/subscriptions.php">
              <?= $csrf ?><input type="hidden" name="action" value="activate"><input type="hidden" name="user_id" value="<?= (int)$person['id'] ?>">
              <input type="hidden" name="next" value="<?= $h('admin_dashboard.php?tab=people&account=' . (int)$person['id']) ?>">
              <label>Days<input type="number" name="days" value="30" min="1" max="730" required></label>
              <label class="ac-grow">Reason<input name="reason" maxlength="300" placeholder="e.g. M-Pesa receipt SVX7… arrived, callback never came" required></label>
              <button class="ac-button" type="submit">Activate now</button>
            </form>
          <?php endif; ?>

          <h4>Payments (last 8)</h4>
          <?php if (!$person['payments']): ?><p class="ac-empty">No payment attempts recorded.</p><?php else: ?>
            <table class="ac-table"><thead><tr><th>When</th><th>Amount</th><th>Status</th><th>Receipt</th></tr></thead><tbody>
            <?php foreach ($person['payments'] as $pay): ?>
              <tr><td><?= $h(substr((string)($pay['paid_at'] ?? $pay['id']), 0, 16)) ?></td><td><?= $h((string)($pay['amount'] ?? '')) ?></td>
                  <td><span class="ac-chip<?= $pay['status'] === 'paid' ? ' ac-chip--green' : ($pay['status'] === 'failed' ? ' ac-chip--red' : '') ?>"><?= $h((string)$pay['status']) ?></span></td>
                  <td><?= $h((string)($pay['mpesa_receipt_number'] ?? '')) ?><?= !empty($pay['result_description']) ? ' · ' . $h((string)$pay['result_description']) : '' ?></td></tr>
            <?php endforeach; ?></tbody></table>
          <?php endif; ?>

          <h4>Other records</h4>
          <ul class="ac-facts">
            <li>Stakeholder profile: <?= !empty($person['stakeholder']) ? $h($person['stakeholder']['organization_name'] . ' · ' . $person['stakeholder']['county'] . ' · ' . $person['stakeholder']['verification_status']) : 'none' ?></li>
            <li>Market listings: <?= number_format(count($person['listings'])) ?><?php if ($person['listings']): ?> — <?= $h(implode(', ', array_slice(array_column($person['listings'], 'produce_name'), 0, 4))) ?><?php endif; ?></li>
            <li>Enrolled as staff: <?= number_format((int)($person['onboarding_made']['total'] ?? 0)) ?> farmers, <?= number_format((int)($person['onboarding_made']['claimed'] ?? 0)) ?> claimed<?= !empty($person['onboarding_made']['last_at']) ? ', last ' . $h($ago($person['onboarding_made']['last_at'])) : '' ?></li>
            <li>Community profile: <?= !empty($person['community']) ? '@' . $h((string)$person['community']['handle']) . ((int)$person['community']['is_official'] === 1 ? ' (official)' : '') . ', karma ' . (int)$person['community']['post_karma'] : 'none' ?></li>
            <li>Onboarding record claimed by them: <?php if (empty($person['onboarding_claimed'])): ?>none<?php else: ?><?= $h((string)$person['onboarding_claimed'][0]['full_name']) ?><?= count($person['onboarding_claimed']) > 1 ? ' +' . (count($person['onboarding_claimed']) - 1) . ' more' : '' ?><?php endif; ?></li>
          </ul>

          <h4>Danger zone</h4>
          <?php if (!empty($person['blockers'])): ?>
            <p class="ac-console-notice">Deleting is blocked by: <?= $h(implode(', ', $person['blockers'])) ?>. Merge instead, or flag as a test account in Staff Access.</p>
          <?php endif; ?>
          <form class="ac-form" method="post" action="api/admin/people.php">
            <?= $csrf ?><input type="hidden" name="action" value="merge">
            <input type="hidden" name="next" value="<?= $h('admin_dashboard.php?tab=people&account=' . (int)$person['id']) ?>">
            <label>Merge this account INTO (keeper id)<input type="number" name="to_id" min="1" placeholder="keeper user id" required></label>
            <input type="hidden" name="from_id" value="<?= (int)$person['id'] ?>">
            <label>Type <b><?= (int)$person['id'] ?></b> to confirm<input name="confirm" autocomplete="off" required></label>
            <button class="ac-button ac-button--outline" type="submit" data-ac-confirm="Merge #<?= (int)$person['id'] ?> into the keeper account? Listings, profile and onboarding move across; this account is deactivated.">Merge duplicates</button>
          </form>
          <form class="ac-form" method="post" action="api/admin/people.php">
            <?= $csrf ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$person['id'] ?>">
            <input type="hidden" name="next" value="<?= $h('admin_dashboard.php?tab=people') ?>">
            <label>Type <b><?= (int)$person['id'] ?></b> to confirm permanent deletion<input name="confirm" autocomplete="off" required></label>
            <label class="ac-check"><input type="checkbox" name="delete_record" value="1"> also remove the onboarding record they claimed</label>
            <button class="ac-button ac-button--danger" type="submit" data-ac-confirm="Permanently delete account #<?= (int)$person['id'] ?>? This cannot be undone.">Delete account</button>
          </form>
          <?php if ($person['audit']): ?>
            <h4>Console history for this account</h4>
            <table class="ac-table"><tbody>
            <?php foreach ($person['audit'] as $aud): ?>
              <tr><td><?= $h((string)$aud['created_at']) ?></td><td><?= $h((string)$aud['action']) ?></td><td><?= $h((string)$aud['summary']) ?></td></tr>
            <?php endforeach; ?></tbody></table>
          <?php endif; ?>
        </div>
      </div>
    </article>
  <?php endif; ?>

  <h3 class="ac-sub-head">Accounts<?= ($console['query'] ?? '') !== '' ? ' matching “' . $h($console['query']) . '”' : '' ?> · <?= number_format(count($console['people'])) ?> shown · <?= number_format((int)$console['presence']['online']) ?> online in the last 5 minutes</h3>
  <?php if (!$console['people']): ?>
    <p class="ac-empty">No accounts matched. Clear the search to browse the newest sign-ups.</p>
  <?php else: ?>
    <table class="ac-table ac-table--rows">
      <thead><tr><th>Account</th><th>Contact</th><th>Category</th><th>Subscription</th><th>Staff</th><th>Presence</th><th>Actions</th></tr></thead>
      <tbody>
      <?php foreach ($console['people'] as $personRow): ?>
        <tr>
          <td><a href="admin_dashboard.php?tab=people&amp;account=<?= (int)$personRow['id'] ?>"><strong><?= $h($personRow['name'] !== '' ? $personRow['name'] : 'Unnamed') ?></strong></a> <span class="ac-sheet-id">#<?= (int)$personRow['id'] ?></span><?= $personRow['deactivated'] ? ' <span class="ac-chip ac-chip--red">deactivated</span>' : '' ?><?= $personRow['is_test'] ? ' <span class="ac-chip">test</span>' : '' ?></td>
          <td><?= $h($personRow['phone'] ?: '—') ?><br><small><?= $h($personRow['email'] ?: '—') ?></small></td>
          <td><?= $h($personRow['role_label']) ?></td>
          <td><?= $h($personRow['subscription']) ?><?= $personRow['expires_at'] ? '<br><small>to ' . $h(substr((string)$personRow['expires_at'], 0, 10)) : '' ?><?= $personRow['expires_at'] ? '</small>' : '' ?></td>
          <td><?= (int)$personRow['is_staff'] === 1 ? '<span class="ac-chip ac-chip--green">staff</span>' : '—' ?></td>
          <td><?= $personRow['online'] ? '<span class="ac-dot ac-dot--on"></span>online' : '<span class="ac-dot"></span>' . $h($ago($personRow['last_seen'])) ?></td>
          <td class="ac-row-actions">
            <form method="post" action="api/admin/people.php"><?= $csrf ?><input type="hidden" name="action" value="staff"><input type="hidden" name="id" value="<?= (int)$personRow['id'] ?>"><input type="hidden" name="next" value="<?= $h('admin_dashboard.php?tab=people') ?>">
              <input type="hidden" name="is_staff" value="<?= (int)$personRow['is_staff'] === 1 ? '0' : '1' ?>">
              <button class="ac-mini-action" type="submit"><?= (int)$personRow['is_staff'] === 1 ? 'Revoke staff' : 'Make staff' ?></button>
            </form>
            <?php if ((int)$personRow['is_staff'] !== 1): ?>
              <form method="post" action="api/admin/people.php"><?= $csrf ?><input type="hidden" name="action" value="staff"><input type="hidden" name="id" value="<?= (int)$personRow['id'] ?>"><input type="hidden" name="next" value="<?= $h('admin_dashboard.php?tab=people') ?>">
                <input type="hidden" name="is_staff" value="1"><input type="hidden" name="staff_note" value="Granted from the People list">
                <button class="ac-mini-action" type="submit">+ staff note</button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</section>

<?php /* ─────────────────────────── SUBSCRIPTIONS ──────────────────────────── */ ?>
<section class="ac-tab-panel<?= $activeTab === 'subs' ? ' is-active' : '' ?>" data-ac-panel="subs" role="tabpanel" aria-label="Subscriptions">
  <div class="ac-console-head">
    <div><p class="ac-eyebrow">REVENUE</p><h2>Subscriptions that need a decision</h2>
      <p>Payment failed but the farmer paid, a callback never arrived, a negotiated plan awaits approval — activate the member by hand. Every activation writes your reason into the audit log.</p></div>
    <div class="ac-kpi-strip">
      <?php foreach (($console['counts'] ?? []) as $subStatus => $subCount): ?>
        <div class="ac-kpi"><span><?= $h(ucfirst(str_replace('_', ' ', (string)$subStatus))) ?></span><strong><?= number_format((int)$subCount) ?></strong><small>members</small></div>
      <?php endforeach; ?>
      <div class="ac-kpi ac-kpi--warn"><span>Payments needing attention</span><strong><?= number_format((int)$console['paymentsAttention']) ?></strong><small>failed or pending, 7 days</small></div>
    </div>
  </div>
  <?php
  /*
   * Payments readiness (2026-12-24). 22 call sites gate checkout on the Paystack
   * configuration, so one unset variable silently removes every pay button and the
   * member-facing screens say only "temporarily unavailable". The Control Room states
   * which named checks failed and whether the PAYMENTS_ENABLED kill switch is on.
   *
   * Identifiers and descriptions only: no key, key prefix, URL or fee amount is ever
   * rendered, logged or put in the page — this markup is cached by the browser and
   * screenshotted into support threads.
   */
  $pay = is_array($console['payments'] ?? null) ? $console['payments'] : null;
  ?>
  <section class="ac-pay-readiness" aria-label="Payments readiness">
    <?php if ($pay === null || empty($pay['available'])): ?>
      <h3 class="ac-subhead">Payments readiness</h3>
      <p class="ac-empty">Readiness could not be evaluated on this host<?php
        echo !empty($pay['error']) ? ' — ' . $h((string)$pay['error']) : '';
      ?>. Check includes/payment_gate.php and the server error log.</p>
    <?php else: ?>
      <h3 class="ac-subhead">Payments readiness</h3>
      <p class="ac-pay-state">
        <?php if ($pay['processing']): ?>
          <span class="ac-chip ac-chip--green">Payment processing enabled</span>
        <?php elseif ($pay['ready']): ?>
          <span class="ac-chip ac-chip--gold">Configuration complete, processing switched off</span>
        <?php else: ?>
          <span class="ac-chip ac-chip--red">Payment processing blocked</span>
        <?php endif; ?>
        <span class="ac-chip<?= $pay['enabled'] ? ' ac-chip--green' : '' ?>" data-pay-gate="PAYMENTS_ENABLED">
          PAYMENTS_ENABLED: <?= $pay['enabled'] ? '1' : 'not 1' ?>
        </span>
        <span class="ac-pay-count"><?= count($pay['failing']) ?> of <?= count($pay['checks']) ?> checks failing</span>
      </p>
      <?php if ($pay['failing'] === []): ?>
        <p class="ac-empty">Every configuration check passes. If a member still cannot pay, the
          failure is outside configuration — inspect the Paystack account state.</p>
      <?php else: ?>
        <ul class="ac-pay-checks">
          <?php foreach ($pay['checks'] as $check): if ($check['passed']) continue; ?>
            <li data-pay-check="<?= $h((string)$check['key']) ?>">
              <strong><?= $h((string)$check['key']) ?></strong>
              <span><?= $h((string)$check['label']) ?></span>
              <code><?= $h((string)$check['env']) ?></code>
            </li>
          <?php endforeach; ?>
        </ul>
        <p class="ac-form-note">Names of failing checks only — this screen never prints a key, a
          callback URL or a fee value. Set the variable in Render and reload; the gate opens on the
          next request, no redeploy needed. Machine-readable report: <code>health.php?check=payments</code>.</p>
      <?php endif; ?>
    <?php endif; ?>
  </section>
  <p class="ac-form-note">Plan prices, intervals and approvals live in <a href="admin_subscriptions.php">Plans &amp; payments</a>. This tab is for acting on a member.</p>
  <?php if (!$console['queue']): ?>
    <p class="ac-empty">Nothing is waiting: every subscription is active or free.</p>
  <?php else: ?>
    <table class="ac-table ac-table--rows">
      <thead><tr><th>Member</th><th>Plan</th><th>Status</th><th>Expired</th><th>Last payment</th><th>Activate</th></tr></thead>
      <tbody>
      <?php foreach ($console['queue'] as $q): ?>
        <tr>
          <td><a href="admin_dashboard.php?tab=people&amp;account=<?= (int)$q['user_id'] ?>"><strong><?= $h((string)$q['full_name']) ?></strong></a> <span class="ac-sheet-id">#<?= (int)$q['user_id'] ?></span><br><small><?= $h((string)($q['phone'] ?? '')) ?></small></td>
          <td><?= $h((string)($q['stakeholder_name'] ?? '—')) ?><?= !empty($q['plan_type']) ? ' (' . $h((string)$q['plan_type']) . ')' : '' ?></td>
          <td><span class="ac-chip<?= $q['status'] === 'active' ? ' ac-chip--green' : ' ac-chip--red' ?>"><?= $h((string)$q['status']) ?></span><?= (int)($q['negotiated_approved'] ?? 0) === 1 ? ' <span class="ac-chip">approved</span>' : '' ?></td>
          <td><?= $h(substr((string)($q['expires_at'] ?? '—'), 0, 10)) ?></td>
          <td><?= $h((string)($q['last_payment'] ?? 'none')) ?><?= !empty($q['last_payment_note']) ? '<br><small>' . $h(mb_substr((string)$q['last_payment_note'], 0, 60)) . '</small>' : '' ?></td>
          <td>
            <form class="ac-form ac-form--inline" method="post" action="api/admin/subscriptions.php">
              <?= $csrf ?><input type="hidden" name="action" value="activate"><input type="hidden" name="user_id" value="<?= (int)$q['user_id'] ?>">
              <input type="hidden" name="next" value="admin_dashboard.php?tab=subs">
              <label>Days<input type="number" name="days" value="30" min="1" max="730" required></label>
              <label class="ac-grow">Reason<input name="reason" maxlength="300" required placeholder="M-Pesa receipt / office approval"></label>
              <button class="ac-button ac-button--soft" type="submit">Activate</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</section>

<?php /* ──────────────────────────── MARKETPLACE ───────────────────────────── */ ?>
<section class="ac-tab-panel<?= $activeTab === 'market' ? ' is-active' : '' ?>" data-ac-panel="market" role="tabpanel" aria-label="Marketplace">
  <div class="ac-console-head">
    <div><p class="ac-eyebrow">COMMERCE</p><h2>Add produce to the market</h2>
      <p>Create a listing on a farmer's behalf with a real photo. The image is stored in the database, not on the host's disk, so it survives every restart.</p></div>
    <a class="ac-button ac-button--outline" href="admin_marketplace.php">Payout accounts &amp; bulletins ↗</a>
  </div>
  <?php if (!$canAct): ?>
    <p class="ac-console-notice">Adding produce needs the console migration. Run <code>database/migrations/2026_12_22_admin_console.sql</code> in TiDB, then reload.</p>
  <?php else: ?>
    <div class="ac-sheet-grid">
      <form class="ac-form ac-sheet-col" method="post" action="api/admin/marketplace.php" enctype="multipart/form-data">
        <?= $csrf ?><input type="hidden" name="action" value="create_listing"><input type="hidden" name="next" value="admin_dashboard.php?tab=market">
        <label>Produce name<input name="produce_name" maxlength="100" required placeholder="e.g. Irish potatoes – Shangi"></label>
        <label>Category
          <select name="category" required>
            <?php foreach ($produceCategories as $cat): ?><option value="<?= $h((string)$cat) ?>"><?= $h((string)$cat) ?></option><?php endforeach; ?>
          </select>
        </label>
        <div class="ac-form-row">
          <label>Quantity<input type="number" name="quantity" step="0.01" min="0.01" required placeholder="500"></label>
          <label>Unit<input name="unit" maxlength="30" value="kg"></label>
          <label>Price per unit (KES)<input type="number" name="price_per_unit" step="0.01" min="0.01" required placeholder="65"></label>
        </div>
        <label>Location / county<input name="location" maxlength="150" required placeholder="Nairobi – Marikiti"></label>
        <label>Harvest date<input type="date" name="harvest_date"></label>
        <label>Farmer's account id (optional)<input type="number" name="farmer_user_id" min="1" placeholder="defaults to you"></label>
        <label>Description<textarea name="description" rows="3" maxlength="2000" placeholder="Grade, moisture, packaging, delivery days."></textarea></label>
        <label>Photo (JPEG, PNG or WebP, up to 5 MB)<input type="file" name="fileImage" accept="image/jpeg,image/png,image/webp"></label>
        <label>Photo caption<input name="alt_text" maxlength="160" placeholder="What the buyer is looking at"></label>
        <button class="ac-button" type="submit">Publish listing</button>
      </form>
      <div class="ac-sheet-col">
        <h4>Categories in the market</h4>
        <?php if (!$console['market']['categories']): ?><p class="ac-empty">No available listings yet.</p><?php else: ?>
          <table class="ac-table"><tbody>
            <?php foreach ($console['market']['categories'] as $catRow): ?>
              <tr><th><?= $h((string)$catRow['category']) ?></th><td><?= number_format((int)$catRow['listings']) ?> available</td></tr>
            <?php endforeach; ?>
          </tbody></table>
        <?php endif; ?>
        <h4>Most recent listings</h4>
        <table class="ac-table ac-table--rows"><thead><tr><th>Produce</th><th>Category</th><th>Price</th><th>Farmer</th><th>Photo</th><th></th></tr></thead><tbody>
          <?php foreach ($console['market']['recent'] as $lst): ?>
            <tr>
              <td><strong><?= $h((string)$lst['produce_name']) ?></strong><br><small><?= $h((string)$lst['location']) ?> · <?= $h((string)$lst['status']) ?></small></td>
              <td><?= $h((string)$lst['category']) ?></td>
              <td><?= $h(number_format((float)$lst['price_per_unit'], 2)) ?> / <?= $h((string)$lst['unit']) ?></td>
              <td><?= $h((string)($lst['farmer'] ?? '—')) ?></td>
              <td><?= $h((string)($lst['image'] ?? '')) !== '' ? 'stored' : '—' ?></td>
              <td><?php if (($lst['status'] ?? '') !== 'removed'): ?>
                <form method="post" action="api/admin/marketplace.php"><?= $csrf ?><input type="hidden" name="action" value="remove_listing"><input type="hidden" name="id" value="<?= (int)$lst['id'] ?>"><input type="hidden" name="next" value="admin_dashboard.php?tab=market">
                  <button class="ac-mini-action ac-mini-action--danger" type="submit" data-ac-confirm="Remove “<?= $h((string)$lst['produce_name']) ?>” from the market?">Remove</button>
                </form>
              <?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody></table>
      </div>
    </div>
  <?php endif; ?>
</section>

<?php /* ───────────────────────────── COMMUNITY ────────────────────────────── */ ?>
<section class="ac-tab-panel<?= $activeTab === 'community' ? ' is-active' : '' ?>" data-ac-panel="community" role="tabpanel" aria-label="Community">
  <div class="ac-console-head">
    <div><p class="ac-eyebrow">MEMBERS</p><h2>Community right now</h2>
      <p>Who is on, who has posted, and what the feed engine has published. The engine needs no external source, no cron and no CI secret.</p></div>
    <a class="ac-button ac-button--outline" href="community.php">Moderation queue ↗</a>
  </div>
  <div class="ac-kpi-strip">
    <div class="ac-kpi"><span>Members online</span><strong><?= number_format((int)$console['presence']['online']) ?></strong><small>active in the last 5 minutes</small></div>
    <div class="ac-kpi"><span>Feed-visible posts</span><strong><?= number_format((int)($communityHeart['visible'] ?? 0)) ?></strong><small>what a member can load</small></div>
    <div class="ac-kpi ac-kpi--warn"><span>Pending review</span><strong><?= number_format((int)($communityHeart['pending'] ?? 0)) ?></strong><small>awaiting moderation</small></div>
    <div class="ac-kpi"><span>Desk prompts today</span><strong><?= number_format((int)($communityHeart['published_today'] ?? 0)) ?> / <?= number_format((int)($communityHeart['cap'] ?? 6)) ?></strong><small>last run <?= $h($communityHeartLast) ?></small></div>
  </div>
  <div class="ac-sheet-grid">
    <div class="ac-sheet-col">
      <h4>Online now</h4>
      <?php if (!$console['presence']['people']): ?><p class="ac-empty">Nobody is active in the last 5 minutes.</p><?php else: ?>
        <table class="ac-table"><tbody>
          <?php foreach ($console['presence']['people'] as $online): ?>
            <tr><td><span class="ac-dot ac-dot--on"></span><a href="admin_dashboard.php?tab=people&amp;account=<?= (int)$online['id'] ?>"><?= $h((string)$online['name']) ?></a></td>
                <td><?= $h((string)($online['role'] ?? '')) ?></td>
                <td><?= (int)$online['is_staff'] === 1 ? 'staff' : 'member' ?></td>
                <td><small><?= $h($ago($online['last_seen'])) ?></small></td></tr>
          <?php endforeach; ?>
        </tbody></table>
      <?php endif; ?>
      <h4>Most recent posters (14 days)</h4>
      <p class="ac-form-note">Circles with no content: <b><?= empty($communityHeart['starved_circles']) ? 'none' : $h(implode(', ', array_slice((array)$communityHeart['starved_circles'], 0, 12))) ?></b>. Quiet over 36 h: <b><?= empty($communityHeart['quiet_circles']) ? 'none' : $h(implode(', ', array_slice((array)$communityHeart['quiet_circles'], 0, 12))) ?></b>.</p>
    </div>
    <div class="ac-sheet-col">
      <h4>Feed engine</h4>
      <table class="ac-table"><tbody>
        <tr><th>Published rows</th><td><?= number_format((int)($communityHeart['published'] ?? 0)) ?></td></tr>
        <tr><th>Feed-visible</th><td><?= number_format((int)($communityHeart['visible'] ?? 0)) ?></td></tr>
        <tr><th>Example rows hidden</th><td><?= number_format((int)($communityHeart['example_rows'] ?? 0)) ?></td></tr>
        <tr><th>Expired alerts</th><td><?= number_format((int)($communityHeart['expired'] ?? 0)) ?></td></tr>
        <tr><th>Repeat risk</th><td><?= $h(ucfirst((string)($communityHeart['unseen_risk'] ?? 'unknown'))) ?></td></tr>
      </tbody></table>
      <form class="ac-form ac-heartbeat-form" method="post" action="api/admin/community/heartbeat.php">
        <?= $csrf ?><input type="hidden" name="cap" value="">
        <button class="ac-button" type="submit" data-ac-heartbeat>Publish due prompts now</button>
        <output class="ac-heartbeat-status" role="status" aria-live="polite" hidden></output>
      </form>
      <p class="ac-form-note">Leave the cap empty to let the engine choose (12/day while the community is small, 6/day once it is stocked).</p>
    </div>
  </div>
</section>

<?php /* ───────────────────────────── STAFF OPS ────────────────────────────── */ ?>
<section class="ac-tab-panel<?= $activeTab === 'staff' ? ' is-active' : '' ?>" data-ac-panel="staff" role="tabpanel" aria-label="Staff operations">
  <div class="ac-console-head">
    <div><p class="ac-eyebrow">FIELD TEAM</p><h2>Staff accounts and their onboarding progress</h2>
      <p>Per individual staff account: whether they are flagged Staff, whether they are online now, how many farmers they enrolled, how many of those have claimed their account, and when they last worked.</p></div>
    <a class="ac-button ac-button--outline" href="staff_accounts.php">Staff Access administration ↗</a>
  </div>
  <?php if (!$console['staff']): ?>
    <p class="ac-empty">No staff accounts found. Grant Staff on any account from the People tab, or enrol farmers through Staff Access.</p>
  <?php else: ?>
    <table class="ac-table ac-table--rows">
      <thead><tr><th>Staff account</th><th>Role</th><th>Flag</th><th>Online</th><th>Enrolled</th><th>Claimed</th><th>Progress</th><th>Last enrolment</th><th>Actions</th></tr></thead>
      <tbody>
      <?php foreach ($console['staff'] as $st): ?>
        <?php $rate = (int)$st['claim_rate']; ?>
        <tr>
          <td><a href="admin_dashboard.php?tab=people&amp;account=<?= (int)$st['id'] ?>"><strong><?= $h((string)$st['name']) ?></strong></a> <span class="ac-sheet-id">#<?= (int)$st['id'] ?></span><?= $st['is_site_admin'] ? ' <span class="ac-chip ac-chip--gold">site admin</span>' : '' ?></td>
          <td><?= $h(ucwords(str_replace('_', ' ', (string)$st['role']))) ?></td>
          <td><?= (int)$st['is_staff'] === 1 ? '<span class="ac-chip ac-chip--green">staff</span>' : '<span class="ac-chip">not staff</span>' ?></td>
          <td><?= $st['online'] ? '<span class="ac-dot ac-dot--on"></span>online' : '<span class="ac-dot"></span>' . $h($ago($st['last_seen'])) ?></td>
          <td><?= number_format((int)$st['enrolled']) ?></td>
          <td><?= number_format((int)$st['claimed']) ?></td>
          <td><span class="ac-bar" role="img" aria-label="<?= $rate ?>% claimed"><i style="width:<?= max(2, min(100, $rate)) ?>%"></i></span><small><?= $rate ?>%</small></td>
          <td><?= $h($ago($st['last_enrolment_at'])) ?></td>
          <td class="ac-row-actions">
            <?php if ($canAct): ?>
              <form method="post" action="api/admin/staffops.php"><?= $csrf ?><input type="hidden" name="action" value="staff"><input type="hidden" name="id" value="<?= (int)$st['id'] ?>"><input type="hidden" name="next" value="admin_dashboard.php?tab=staff">
                <input type="hidden" name="is_staff" value="<?= (int)$st['is_staff'] === 1 ? '0' : '1' ?>">
                <button class="ac-mini-action" type="submit"><?= (int)$st['is_staff'] === 1 ? 'Revoke staff' : 'Grant staff' ?></button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
  <h4 class="ac-sub-head">Recent Control Room actions</h4>
  <?php if (!$console['actions']): ?><p class="ac-empty">Nothing has been done from this console yet.</p><?php else: ?>
    <table class="ac-table"><thead><tr><th>When</th><th>Admin</th><th>Action</th><th>What happened</th></tr></thead><tbody>
      <?php foreach ($console['actions'] as $act): ?>
        <tr><td><?= $h((string)$act['created_at']) ?></td><td><?= $h((string)($act['actor_name'] ?? '')) ?></td><td><?= $h((string)$act['action']) ?></td><td><?= $h((string)$act['summary']) ?></td></tr>
      <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
</section>
