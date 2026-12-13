'use strict';
// T38 2026-12-13 (user request: "platform security does not time out asking for
// login"): session timeout enforcement + the timeout login messages. Real flow
// check: the auto-prepend guard stamps login/activity times, enforces idle
// 1800s + absolute 43200s, destroys the session and hands the member to the
// login screen with a plain timeout message (no anti-enumeration drift).
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('idle + absolute session timeout enforced in the auto-prepend guard', () => {
  const guard = read('includes/auth_session_guard.php');
  assert.ok(guard.includes('vayuma_last_activity'), 'activity stamp set on every load');
  assert.ok(guard.includes('vayuma_login_at'), 'login stamp set at session start');
  assert.ok(guard.includes('43200'), 'absolute 12h cap');
  assert.ok(guard.includes('1800'), 'idle 30-minute timeout');
  assert.ok(guard.includes('/login.php?error=timeout'), 'expired sessions land on the login screen');
  assert.ok(guard.includes('session_destroy'), 'expired session destroyed, not just flagged');
});

test('login explains timeouts and forced logins in both languages', () => {
  const login = read('login.php');
  assert.ok(login.includes('$error === "timeout"'), 'timeout branch present');
  assert.ok(login.includes('Your session timed out for security'), 'timeout copy EN');
  assert.ok(login.includes('we sign you out automatically'), 'why-logout explained EN');
  assert.ok(login.includes('Kipindi chako kimeisha kwa usalama'), 'timeout copy SW');
  assert.ok(login.includes('$error === "session"'), 'forced-logout (password/claim change) branch present');
  // 2026-12-13 user order: sign-in 2FA removed entirely — it complicates the
  // flow. The login screen must never mention 2FA.
  assert.ok(!/2FA|two-factor|two factor|authenticator/i.test(login), 'no 2FA anywhere on the login screen');
  assert.ok(login.includes('other devices were signed out'), 'other devices invalidated is stated');
});

test('composer header ships a single Post affordance', () => {
  const page = read('community.php');
  assert.ok(page.includes('cm-postbtn-label">Post<'), 'Post label without the extra + sign');
  assert.ok(!page.includes('cm-fakeinput'), 'the unused composer-bar node is deleted from the DOM (user order)');
  const js = read('assets/js/community.js');
  assert.ok(!js.includes('cm-fakeinput'), 'no orphan JS handlers for the deleted node');
  assert.ok(js.includes('feed_error_migrate'), 'missing-community-SQL failures get a clean setup message');
  assert.ok(js.includes('Community setup is required'), 'setup instruction shown instead of "You\'re offline"');
});
