'use strict';
// 2026-12-19 Phase 2 (VAYUMA TRIX master stabilisation): Stakeholder
// Verification Centre rebuild. Pins the single decision engine (transition
// matrix, eligibility, locking, dual audit, applicant notification), the
// legacy endpoint hardening, the rebuilt centre UI, and resubmission.
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('one decision engine owns approve/reject with a strict transition matrix', () => {
  const engine = read('includes/verification_decision.php');
  assert.ok(engine.includes('function vayuma_verification_decide('), 'single decision function');
  assert.ok(engine.includes("'pending' => ['verified', 'rejected']"), 'approve/reject only from pending');
  assert.ok(engine.includes("'verified' => ['pending']"), 'verified can only be revoked to pending');
  assert.ok(engine.includes("'rejected' => ['pending']"), 'rejected returns to pending for reconsideration');
  assert.ok(engine.includes('must return to Pending first'), 'cross-status jumps explained, not silent');
  assert.ok(engine.includes("if ($newStatus === 'rejected' && $note === '')"), 'reject requires a written reason');
  assert.ok(engine.includes('FOR UPDATE'), 'concurrent reviews serialize on a row lock');
  assert.ok(engine.includes('function vayuma_verification_eligibility('), 'eligibility validation before approve');
  assert.ok(engine.includes("return $fail(422, 'This application is not eligible for approval yet.'"), 'ineligible approve is refused');
  assert.ok(engine.includes('stakeholder_verification_logs'), 'primary audit trail written in-transaction');
  assert.ok(engine.includes('vayuma_account_audit('), 'platform account audit written in-transaction');
  assert.ok(engine.includes("oldStatus === $newStatus"), 'duplicate review is an idempotent no-op');
  assert.ok(engine.includes("['priority' => 'urgent']"), 'decision notification bypasses quiet hours');
});

test('applicant notification uses the existing notification centre writer', () => {
  const notif = read('lib/farm_notifications.php');
  assert.ok(notif.includes("'verification_approved', 'verification_rejected'"), 'decision types allowed');
  const engine = read('includes/verification_decision.php');
  assert.ok(engine.includes('vayuma_notification_push('), 'push through the one writer');
  assert.ok(engine.includes('Best-effort applicant notification'), 'notification never gates the saved decision');
  const nc = read('lib/notification_center.php');
  assert.ok(nc.includes("return $map[$type] ?? 'general';"), 'unknown types fall back to the general category');
});

test('both endpoints funnel through the engine behind gate + CSRF', () => {
  for (const f of ['auth/admin_update_verification.php', 'auth/admin_verify.php']) {
    const s = read(f);
    assert.ok(s.includes('vayuma_admin_panel_access()'), f + ' keeps the shared admin gate');
    assert.ok(s.includes('account_admin.php'), f + ' loads the gate helper');
    assert.ok(s.includes('vayuma_csrf_valid()'), f + ' requires CSRF');
    assert.ok(s.includes("require_once __DIR__ . '/../includes/verification_decision.php'"), f + ' uses the engine');
    assert.ok(!s.includes('INSERT INTO stakeholder_profiles SET verification_status'), f + ' owns no direct status writes');
  }
  const legacy = read('auth/admin_verify.php');
  assert.ok(legacy.includes('vayuma_verification_decide('), 'legacy path cannot bypass the matrix');
});

test('Verification Centre: tabs, counts, server-reported outcomes, contrast', () => {
  const page = read('admin_verification.php');
  assert.ok(page.includes("$tabs=['pending'=>'Pending','verified'=>'Approved','rejected'=>'Rejected']"), 'Pending/Approved/Rejected tabs');
  assert.ok(page.includes('GROUP BY sp.verification_status'), 'per-tab counts computed server-side');
  assert.ok(page.includes('aria-current="page"'), 'active tab marked');
  assert.ok(page.includes('vf-banner'), 'server outcome banner');
  assert.ok(page.includes("$_GET['err']"), 'failure codes rendered from the redirect, never fabricated');
  assert.ok(page.includes('vayuma_csrf_field()'), 'decision forms carry CSRF');
  assert.ok(page.includes('Review history'), 'per-application review history');
  assert.ok(page.includes('Submitted documents'), 'submitted documents block');
  assert.ok(page.includes('vf-elig'), 'eligibility state visible before approve');
  assert.ok(page.includes('Return to pending (reconsideration)'), 'reconsideration action present');
  // Contrast: the old low-opacity grays are gone; disabled stays visible.
  assert.ok(!page.includes('#68786e'), 'low-contrast gray removed');
  assert.ok(!page.includes('#56685d'), 'low-contrast gray removed');
  assert.ok(page.includes('.vf-btn[disabled]'), 'disabled controls keep a visible treatment');
  assert.ok(page.includes('--vf-muted:#46554c'), 'muted text meets AA on white');
  assert.ok(page.includes('vayuma_admin_panel_access()'), 'admin gate kept');
});

test('resubmission: applicant edits return rejected applications to pending', () => {
  for (const f of ['auth/save_stakeholder_profile.php', 'auth/save_extension.php', 'auth/save_veterinary_profile.php', 'auth/save_farm_step.php']) {
    const s = read(f);
    assert.ok(/verification_status\s*=\s*IF\(verification_status\s*=\s*'verified'\s*,\s*'verified'\s*,\s*'pending'\s*\)/.test(s), f + ' resubmission rule');
    const withoutGuard = s.replace(/IF\([^)]*\)/g, '');
    assert.ok(!/verification_status\s*=\s*'verified'/.test(withoutGuard), f + ' can never self-grant verified');
  }
});

test('verified privileges stay server-gated on the stored status', () => {
  const gate = read('government_programme_create.php');
  assert.ok(/\(\$profile\['verification_status'\]\s*\?\?\s*'pending'\)\s*!==\s*'verified'/.test(gate), 'programme publishing reads stored status');
  assert.ok(!gate.includes("$_POST['verification_status']") && !gate.includes('$_REQUEST'), 'no client-supplied status path');
});
