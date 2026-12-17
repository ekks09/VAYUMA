// Funnel polish audit: money-page copy hygiene, mobile payment UX, branded
// PWA launch splash, join hero imagery, and carousel dimension discipline.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');

test('subscribe page never leaks internals; Paystack receipt email supports one-time term checkout', () => {
  const sub = read('subscribe.php');
  const customerCopy = sub.replace(/<\?(php|=).*?\?>/gs, '');
  assert.doesNotMatch(customerCopy, /has_used_trial/);
  assert.match(sub, /id="vsPaystackEmail"/);
  assert.match(sub, /type="email"[\s\S]{0,120}name="email"/);
  assert.match(sub, /autocomplete="email"/);
  assert.match(sub, /action="paystack_subscribe\.php"/);
  assert.match(sub, /Manual renewal only; no automatic charges\./);
});

test('PWA start URL shows a branded splash, keeps routing + noscript', () => {
  const start = read('start.php');
  assert.ok(start.includes('st-splash') && start.includes('shield-source.png'));
  assert.ok(start.includes('width="466" height="492"'));
  assert.ok(start.includes('prefers-reduced-motion'));
  assert.ok(start.includes('pwa_welcome.php') && start.includes("location.replace('welcome.php')"));
  assert.ok(start.includes('<noscript>') && start.includes('theme-color" content="#090D0B'));
});

test('join hero layers photography under its contrast scrim', () => {
  const join = read('join.php');
  assert.match(join, /linear-gradient\(135deg, rgba\(6, 59, 36, \.94\)[^;]*url\('assets\/images\/pwa\/slide-4-irrigation-crops\.jpg'\)/s);
  assert.ok(join.includes('shield-source.png" alt="" width="466" height="492" loading="eager" decoding="async"'));
});

test('first-launch carousel declares honest image dimensions', () => {
  const pw = read('pwa_welcome.php');
  for (const [n, dims] of [[1, '768" height="1376'], [2, '1408" height="768'], [3, '1408" height="768'], [4, '1408" height="768']]) {
    assert.match(pw, new RegExp(`slide-${n}-\\S+\\.jpg"[^>]*width="${dims}"[^>]*decoding="async"`));
  }
});
