const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {spawnSync} = require('node:child_process');
const root = path.join(__dirname, '..', 'vayuma');
const php = process.env.VAYUMA_PHP || 'php';
const retiredRoutes = ['mpesa_stkpush.php','mpesa_stkush.php','subscription_stkpush.php','mpesa_callback.php','paystack_initialize.php','paystack_verify.php','paystack_payment.php','paystack_display.php'];
const routes = ['paystack_webhook.php','paystack_subscribe.php','paystack_subscription_return.php','paystack_subscription_webhook.php'];
const incompleteStagingEnv = {
  ...process.env,
  APP_ENV: 'staging', PAYMENTS_ENABLED: '1', PAYSTACK_ENV: 'test',
  PAYSTACK_SECRET_KEY: '', PAYSTACK_PUBLIC_KEY: '', PAYSTACK_WEBHOOK_SECRET: '',
  PAYSTACK_WEBHOOK_SECRETS: '', PAYSTACK_CALLBACK_URL: '',
  PAYSTACK_SUBSCRIPTION_CALLBACK_URL: '', PAYSTACK_MARKETPLACE_CALLBACK_URL: '', PAYSTACK_WEBHOOK_URL: '',
};
for (const route of retiredRoutes) test(`${route} cannot start a legacy direct-M-Pesa or non-split order payment`, () => {
  const r=spawnSync(php, [path.join(root, route)], {encoding:'utf8', env:{...incompleteStagingEnv, MPESA_SANDBOX_ENABLED:'1'}});
  assert.equal(r.status,0,r.stderr); assert.match(r.stdout,/retired/i);
});
for (const route of routes) test(`${route} remains unavailable without complete Paystack readiness`, () => {
  const r=spawnSync(php, [path.join(root, route)], {encoding:'utf8', env:incompleteStagingEnv});
  assert.equal(r.status,0,r.stderr); assert.match(r.stdout,/Payment (?:processing|verification) is temporarily unavailable/); assert.doesNotMatch(r.stdout,/VAYUMA is temporarily unavailable/);
});
test('new marketplace Paystack start requires complete configuration despite flags', () => {
  const r=spawnSync(php,[path.join(root,'api/market/paystack_start.php')],{encoding:'utf8',env:incompleteStagingEnv});
  assert.equal(r.status,0,r.stderr); assert.match(r.stdout,/Paystack marketplace checkout is not enabled/);
});
test('direct request-to-buy fails closed before database access when Paystack is not ready', () => {
  const r=spawnSync(php,[path.join(root,'api/market/order_create.php')],{encoding:'utf8',env:{...incompleteStagingEnv,PAYSTACK_ENV:'live'}});
  assert.equal(r.status,0,r.stderr); assert.match(r.stdout,/payments_unavailable/); assert.doesNotMatch(r.stdout,/VAYUMA is temporarily unavailable/);
});
test('marketplace cart checkout requires Paystack readiness before database access', () => {
  const r=spawnSync(php,[path.join(root,'api/market/checkout.php')],{encoding:'utf8',env:{...incompleteStagingEnv,PAYSTACK_ENV:'live'}});
  assert.equal(r.status,0,r.stderr); assert.match(r.stdout,/payments_unavailable/); assert.doesNotMatch(r.stdout,/VAYUMA is temporarily unavailable/);
});
test('saved-item parent IDs use signed integers matching the supplied schema', () => {
  const s=fs.readFileSync(path.join(root,'database/migrations/saved_items.sql'),'utf8');
  assert.match(s,/user_id INT NOT NULL/); assert.match(s,/produce_listing_id INT NOT NULL/);
});
test('AI files have no output before PHP', () => {
  for (const f of ['ai_advisor.php','ai_chat_api.php']) assert.ok(fs.readFileSync(path.join(root,f),'utf8').startsWith('<?php'));
});
test('receipt pages request private no-store caching', () => {
  for (const f of ['mpesa_receipt.php','subscription_receipt.php']) assert.match(fs.readFileSync(path.join(root,f),'utf8'),/Cache-Control: private, no-store/);
});
test('database configuration failures log only a safe stage, not credentials', () => {
  const r=spawnSync(php, [path.join(root, 'config/db.php')], {
    encoding:'utf8', env:{...process.env, APP_ENV:'invalid', DB_USER:'synthetic-user', DB_PASSWORD:'synthetic-secret'}
  });
  assert.equal(r.status, 0, r.stderr);
  const output = r.stdout + r.stderr;
  assert.match(output, /Stage: configuration/);
  assert.match(output, /VAYUMA is temporarily unavailable/);
  assert.doesNotMatch(output, /synthetic-user|synthetic-secret/);
});
test('Render Blueprint targets the free staging Docker service', () => {
  const blueprint = fs.readFileSync(path.join(__dirname, '..', '..', 'render.yaml'), 'utf8');
  assert.match(blueprint, /^\s+plan:\s*free\s*$/m);
  assert.match(blueprint, /^\s+dockerfilePath:\s*\.\/VAYUMA_8\/Dockerfile\s*$/m);
  assert.match(blueprint, /^\s+dockerContext:\s*\.\s*$/m);
  assert.doesNotMatch(blueprint, /^\s+rootDir:/m, 'rootDir stays omitted so Docker paths resolve from the repository root');
  assert.match(blueprint, /^\s+healthCheckPath:\s*\/health\.php\s*$/m);
  assert.match(blueprint, /key:\s*APP_ENV\s*\n\s*value:\s*staging/);
  assert.match(blueprint, /key:\s*PAYMENTS_ENABLED\s*\n\s*value:\s*"1"/);
  assert.match(blueprint, /key:\s*PAYSTACK_ENV\s*\n\s*value:\s*test/);
  assert.match(blueprint, /key:\s*PAYSTACK_CAPABILITIES_CONFIRMED\s*\n\s*sync:\s*false/);
  for (const key of ['PAYSTACK_SECRET_KEY', 'PAYSTACK_WEBHOOK_SECRET', 'PAYSTACK_SUBSCRIPTION_CALLBACK_URL', 'PAYSTACK_MARKETPLACE_CALLBACK_URL', 'PAYSTACK_WEBHOOK_URL']) {
    const settingAt = blueprint.indexOf(`- key: ${key}`);
    assert.notEqual(settingAt, -1, `${key} is declared`);
    assert.match(blueprint.slice(settingAt, settingAt + 100), /sync:\s*false/, `${key} stays a private deployment secret`);
  }
  assert.match(blueprint, /key:\s*VAYUMA_ONBOARDING_ENABLED\s*\n\s*value:\s*"1"/);
  assert.match(blueprint, /key:\s*VAYUMA_CLAIM_ENABLED\s*\n\s*value:\s*"1"/);
});
