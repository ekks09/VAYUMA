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

test('recovery page confirms only provider acceptance, guides phone-only users and has a visible submit state', () => {
  const page = read('vayuma/forgot_password.php');
  const css = read('vayuma/assets/css/auth-premium.css');
  assert.ok(page.includes("'Request received'"), 'neutral result avoids account enumeration');
  assert.ok(page.includes('email provider accepts the message'), 'does not falsely promise delivery');
  assert.ok(page.includes('phone number alone cannot receive this link'), 'explains email-only recovery');
  assert.ok(page.includes('type="email" inputmode="email"'), 'browser validates email input');
  assert.ok(page.includes('recoveryWait') && page.includes('aria-busy'), 'shows progress during the protected response delay');
  assert.ok(page.includes('auth-premium.css?v=3'), 'recovery UI styles are cache-busted');
  assert.ok(css.includes('.recovery-result') && css.includes('.recovery-spinner'), 'result and sending states are styled');
});

test('account creation is email-free: no welcome or verification mail on self-register or staff claim', () => {
  const reg = read('vayuma/auth/register_process.php');
  const claim = read('vayuma/includes/claim_registration.php');
  for (const src of [reg, claim]) {
    assert.doesNotMatch(src, /vayuma_welcome_send\(/, 'no welcome email is sent during account creation');
    assert.doesNotMatch(src, /vayuma_registration_welcome\(/, 'no registration welcome helper is called');
  }
  assert.ok(reg.includes('$emailKey = $email === \'\' ? null : $email'), 'blank email is stored as NULL');
  assert.ok(claim.includes('$emailKey = $email === \'\' ? null : $email'), 'claim stores blank email as NULL');
  const welcome = read('vayuma/includes/welcome_email.php');
  assert.ok(welcome.includes("$sender === ''"), 'welcome sender still requires explicit Brevo sender');
  assert.ok(welcome.includes('CURLOPT_TIMEOUT => 15'), 'welcome send keeps a realistic HTTPS timeout');
});

test('TiDB sync creates the password recovery tables the app needs', () => {
  for (const f of ['vayuma/database/TIDB_SYNC_2026-12-10_ALL_IN_ONE.sql', 'vayuma/database/TIDB_SYNC_2026-12-10.sql']) {
    const sql = read(f);
    assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS password_reset_tokens'), f + ' tokens');
    assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS password_reset_limits'), f + ' limits');
    assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS otp_codes'), f + ' otp_codes');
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
    assert.match(read(f), /assets\/css\/auth-premium\.css\?v=[0-9]+/, f + ' cache-busted');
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

// 2026-12-12 (user order): the backend must generate OTP codes for every
// onboarding / recovery email validation — including hosts without
// ops/php-production.ini and without VAYUMA_PUBLIC_URL (Brevo-only).
test('OTP codes generate whenever Brevo is configured (2026-12-12 onboarding order)', () => {
  const { spawnSync } = require('node:child_process');
  const php = process.env.VAYUMA_PHP || 'php';
  const otpFile = path.join(ROOT, 'vayuma/includes/otp.php');
  const cfgCode = `require ${JSON.stringify(otpFile)}; echo json_encode(vayuma_otp_config());`;
  const genCode = `require ${JSON.stringify(otpFile)}; echo vayuma_otp_generate_code();`;
  const run = (code, env) => {
    const r = spawnSync(php, ['-d', 'display_errors=0', '-r', code],
      { encoding: 'utf8', env: { ...process.env, BREVO_SENDER_EMAIL: '', BREVO_FROM_EMAIL: '', BREVO_SENDER_NAME: '', BREVO_OTP_TEMPLATE_ID: '', VAYUMA_PUBLIC_URL: '', RENDER_EXTERNAL_URL: '', VAYUMA_OTP_ENABLED: '', ...env } });
    assert.equal(r.status, 0, r.stderr);
    return r.stdout.trim();
  };
  const base = { BREVO_API_KEY: 'fake-key-not-real', BREVO_SENDER_EMAIL: 'verified@example.test' };
  // Inline OTP requires an explicitly verified sender. A configured Brevo
  // template may use its own verified sender; a URL-derived no-reply is never trusted.
  const cfg = JSON.parse(run(cfgCode, base));
  assert.ok(cfg && cfg.key === 'fake-key-not-real' && cfg.url === '' && cfg.sender === 'verified@example.test', 'verified sender permits link-less codes');
  const wrappedKeyCfg = JSON.parse(run(cfgCode, { ...base, BREVO_API_KEY: '"Authorization: Bearer fake-key-not-real"' }));
  assert.ok(wrappedKeyCfg && wrappedKeyCfg.key === 'fake-key-not-real', 'matching quotes and an Authorization/Bearer prefix are normalized');
  assert.equal(JSON.parse(run(cfgCode, { BREVO_API_KEY: 'fake-key-not-real' })), null, 'no sender and no public URL fails closed');
  assert.equal(JSON.parse(run(cfgCode, { BREVO_API_KEY: 'fake-key-not-real', VAYUMA_PUBLIC_URL: 'https://app.example.test' })), null, 'public URL does not substitute for verified sender');
  const templateCfg = JSON.parse(run(cfgCode, { BREVO_API_KEY: 'fake-key-not-real', BREVO_OTP_TEMPLATE_ID: '42', VAYUMA_PUBLIC_URL: 'https://app.example.test' }));
  assert.ok(templateCfg && templateCfg.template_id === '42', 'a configured OTP template may supply its own Brevo-verified sender');
  const payloadCode = `require ${JSON.stringify(otpFile)}; $cfg=vayuma_otp_config(); echo json_encode(vayuma_otp_message_payload($cfg, 'person@example.test', '123456', 'registration'));`;
  const templatePayload = JSON.parse(run(payloadCode, { BREVO_API_KEY: 'fake-key-not-real', BREVO_OTP_TEMPLATE_ID: '42', VAYUMA_PUBLIC_URL: 'https://app.example.test' }));
  assert.equal(templatePayload.templateId, 42);
  assert.equal('sender' in templatePayload, false, 'template retains its configured Brevo sender');
  assert.match(run(genCode, base), /^[0-9]{6}$/, '6-digit numeric code');
  // Emergency stop and a configured-but-invalid URL still fail closed.
  assert.equal(JSON.parse(run(cfgCode, { ...base, VAYUMA_OTP_ENABLED: '0' })), null, 'kill switch');
  assert.equal(JSON.parse(run(cfgCode, { ...base, VAYUMA_PUBLIC_URL: 'https://evil.invalid/?x=y' })), null, 'poisoned URL fails closed');
  // The plain fallback keeps delivering the code with no verify link.
  const otp = read('vayuma/includes/otp.php');
  assert.ok(otp.includes("It expires in"), 'fallback keeps the expiry line');
  assert.ok(otp.includes("$config['template_id'] !== null && $config['url'] !== ''"), 'template only with a trusted URL');
  assert.ok(otp.includes("if ($sender !== null) $body['sender'] = $sender;"), 'never send an empty sender object');
  assert.ok(otp.includes("if ($sender !== null) $body['sender'] = $sender;"), 'sender is only emitted when explicitly configured');
  assert.ok(otp.includes("$sender === ''"), 'unverified inferred sender is rejected instead of sent');
  assert.ok(otp.includes('$transportError = curl_error($ch)'), 'authorized OTP diagnostics distinguish transport failures');
  assert.ok(otp.includes("preg_replace('/\\\\s+/'"), 'provider error snippets collapse whitespace safely');
  assert.doesNotMatch(otp, /no-reply@'\s*\.\s*\$host/, 'no-reply sender is never guessed from the public URL');
});

test('session guard loads before session_start on every OTP/recovery entry point', () => {
  for (const f of ['vayuma/forgot_password.php', 'vayuma/verify_otp.php', 'vayuma/auth/register_process.php']) {
    const src = read(f);
    const guard = src.indexOf('auth_session_guard.php');
    const start = src.indexOf('session_start()');
    assert.ok(guard >= 0 && start >= 0 && guard < start, f + ' must require the guard before session_start (guard closes its own session)');
  }
});

test('mail config loads from the environment, config/env.php or .env (2026-12-12)', () => {
  const loader = read('vayuma/includes/env_loader.php');
  assert.ok(loader.includes('function vayuma_env('), 'shared loader exists');
  assert.ok(loader.includes('getenv($key)'), 'real environment wins');
  assert.ok(loader.includes('config/env.php') && loader.includes('.env'), 'file fallbacks for hosts that drop env vars');
  for (const f of ['vayuma/includes/password_recovery.php', 'vayuma/includes/otp.php', 'vayuma/includes/welcome_email.php']) {
    const src = read(f);
    assert.ok(src.includes('env_loader.php'), f + ' uses vayuma_env');
    assert.doesNotMatch(src, /getenv\('[A-Z]/, f + ' no direct getenv left');
  }
  assert.ok(read('vayuma/config/env.example.php').includes('BREVO_API_KEY'), 'deployer example ships');
  assert.ok(read('vayuma/forgot_password.php').includes('not available yet'), 'pinned unavailable copy kept');
});
