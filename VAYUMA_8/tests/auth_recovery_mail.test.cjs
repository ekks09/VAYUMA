#!/usr/bin/env node
/*
 * Password recovery + OTP email delivery pins (2026-12-10).
 *
 * Recovery was "not working completely" because the TiDB sync never created
 * password_reset_tokens / password_reset_limits (they lived only in
 * database/migrations/), Brevo template sends could go out with no sender,
 * and the fallback OTP email printed a literal "didn\u2019t". These pins keep
 * the fixes and the two Brevo templates' param contract intact.
 */
const fs = require('fs');
const path = require('path');
const { test } = require('node:test');
const assert = require('node:assert');

const ROOT = path.join(__dirname, '..');
const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');

test('TiDB sync creates the password recovery tables the app needs', () => {
  for (const f of ['vayuma/database/TIDB_SYNC_2026-12-10_ALL_IN_ONE.sql', 'vayuma/database/TIDB_SYNC_2026-12-10.sql']) {
    const sql = read(f);
    assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS password_reset_tokens'), f + ' tokens');
    assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS password_reset_limits'), f + ' limits');
    assert.ok(sql.includes('used_at DATETIME NULL'), f + ' single-use column');
    assert.ok(sql.includes('token_hash CHAR(64)'), f + ' hashed tokens');
    assert.ok(sql.includes('ON DELETE CASCADE'), f + ' user FK');
  }
});

test('Brevo sends carry an explicit sender and clean fallback copy', () => {
  const rec = read('vayuma/includes/password_recovery.php');
  assert.ok(rec.includes("$body['sender']=['name'=>$config['sender_name'],'email'=>$config['sender']];"), 'template send gets a sender');
  const otp = read('vayuma/includes/otp.php');
  assert.doesNotMatch(otp, /\\u2019/, 'no literal unicode escapes in the fallback email');
  assert.ok(otp.includes('It expires in'), 'fallback keeps the expiry line');
  // Param contract for the attached Brevo templates (vayuma-password-reset.html,
  // vayuma-verification-code.html): reset_url / name+action+otp+expiry_minutes+verify_url.
  assert.ok(rec.includes("'params'=>['reset_url'=>$link]"), 'reset_url param');
  assert.ok(otp.includes("'otp' => $code") && otp.includes("'expiry_minutes'") && otp.includes("'verify_url'"), 'otp params');
});

test('claim-card CTA stacks full-width in auth-premium.css and is cache-busted', () => {
  const prem = read('vayuma/assets/css/auth-premium.css');
  assert.match(prem, /\.login-create-account\s*\{[^}]*flex-direction:\s*column/s, 'claim card stacks');
  assert.match(prem, /\.login-create-account__link\s*\{[^}]*width:\s*100%/s, 'full-width CTA');
  assert.match(prem, /min-height: 52px/, 'tap target height');
  assert.ok(prem.includes('grid-template-columns: minmax(0, 0.92fr) minmax(420px, 1.08fr)'), 'hero split untouched');
  for (const f of ['vayuma/login.php', 'vayuma/register.php']) {
    assert.ok(read(f).includes('assets/css/auth-premium.css?v=2'), f + ' cache-busted');
  }
});

test('join hero keeps its pinned scrim and gains the darker text overlay', () => {
  const join = read('vayuma/join.php');
  assert.match(join, /linear-gradient\(135deg, rgba\(6, 59, 36, \.94\)[^;]*url\('assets\/images\/pwa\/slide-4-irrigation-crops\.jpg'\)/s);
  assert.ok(join.includes('linear-gradient(rgba(10, 25, 15, 0.75), rgba(10, 25, 15, 0.85))'), 'readability overlay');
});

test('join perk badges are gold-on-charcoal with matching border and tint', () => {
  const join = read('vayuma/join.php');
  assert.ok(join.includes('linear-gradient(rgba(245, 183, 0, 0.1), rgba(245, 183, 0, 0.1)), #121A14'), 'tinted dark pill');
  assert.ok(join.includes('border: 1px solid rgba(245, 183, 0, 0.3)'), 'matching border');
  assert.ok(join.includes('color: #F5B700'), 'gold labels');
  assert.ok(join.includes('.jn-perks svg { color: #F5B700; }'), 'gold checkmarks');
  assert.ok(join.includes('padding: 0 4px 24px;'), 'fineprint bottom spacing');
  assert.ok(join.includes('calc(env(safe-area-inset-top) + 10px)'), 'status-bar clearance');
});
