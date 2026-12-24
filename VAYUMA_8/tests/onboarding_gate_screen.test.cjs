'use strict';
// 2026-12-22: Staff Access is now offered to every signed-in account, so two things had
// to be true of the portal's own gates: a member who guesses nothing gets a real screen
// with a way back, and the allowlist refusal (passphrase correct, account not listed)
// explains the deployment setting instead of dead-ending in a bare exit() sentence.
const test = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const path = require('path');
const root = path.resolve(__dirname, '..', 'vayuma');
const onb = fs.readFileSync(path.join(root, 'onboarding.php'), 'utf8');

const block = (start) => {
  const i = onb.indexOf(start);
  assert.notEqual(i, -1, start + ' found');
  return onb.slice(i, onb.indexOf('\n}', i));
};

test('the allowlist refusal is a styled screen, not a bare exit() string', () => {
  const b = block('if (!vayuma_onboarding_staff_authorized($conn, $staffId))');
  assert.match(b, /http_response_code\(403\)/, 'still a 403');
  assert.match(b, /<!doctype html>/, 'renders a document');
  assert.match(b, /frontend\/css\/onboarding\.css/, 'in the portal stylesheet, like the unlock card');
  assert.ok(b.includes('This account is not authorized for staff onboarding.'),
    'the operator-known sentence is kept verbatim');
  assert.match(b, /VAYUMA_ONBOARDING_PHONES/, 'names the setting to fix');
  assert.match(b, /VAYUMA_ADMIN_USER_IDS/, 'names the alternative grant');
  assert.match(b, /Your own account, farm records and subscription are unchanged/, 'reassures the member');
  assert.match(b, /vayuma_dashboard_return_route\(\)\) \? vayuma_dashboard_return_route\(\) : 'dashboard\.php'|function_exists\('vayuma_dashboard_return_route'\)/, 'a way back even without role_routes loaded');
  assert.match(b, /Akaunti hiihairuhusiwi/, 'Swahili copy present, not English-only');
});

test('every inline escaper used by the refusal is defined on that path', () => {
  const b = block('if (!vayuma_onboarding_staff_authorized($conn, $staffId))');
  const firstUse = b.indexOf('$h(');
  const defined = b.indexOf('$h = static fn');
  assert.notEqual(firstUse, -1, 'the block escapes output');
  assert.ok(defined !== -1 && defined < firstUse,
    '$h is defined inside this branch — the unlock branch above defines it but exits, so inheriting it is not possible');
  assert.ok(b.includes('$vySwNow'), 'language chosen through the helper available before $tr exists');
  assert.ok(!b.includes('$tr(') && !b.includes('$tr('), 'does not use $tr, which is defined further down the page');
});

test('the single portal row still offers Admin to site admins, not only admin-unlocked sessions', () => {
  // 2026-12-22: the Account menu now emits ONE admin destination (user: "reduce these
  // redundancies"), so this asserts the permission rule behind it rather than a markup
  // line. The historical bug stays fixed: a VAYUMA_ADMIN_USER_IDS admin with no staff-admin
  // passphrase must still be routed onward, because admin_dashboard.php accepts either.
  assert.match(onb, /\$vayMenuCanAdmin = \$vayMenuStaffId > 0 && \(vayuma_account_is_site_admin\(\$vayMenuStaffId\)/,
    'site admins are linked onward (they pass the admin_dashboard gate)');
  assert.match(onb, /vayuma_staff_admin_active\(\$vayMenuStaffId\)\)\);/, 'session admin unlocks are linked too');
  assert.ok(onb.includes("$vayMenuCanAdmin ? 'admin_dashboard.php' : 'staff_accounts.php'"),
    'one row, selected by permission');
  const rows = (onb.match(/class="onboard-accounts-link"/g) || []).length;
  assert.equal(rows, 1, 'the dropdown offers exactly one admin-style row (was two)');
});

test('the unlock card tells a member this workspace is not for them', () => {
  assert.match(onb, /Not part of the VAYUMA team\?/, 'plain-language steer on the passphrase screen');
  assert.match(onb, /Five incorrect passes lock it for 15 minutes/, 'states the attempt limit before they hit it');
});
