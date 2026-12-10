#!/usr/bin/env node
/*
 * Log-page + auth-screen rescue pins (bugfix pass 2026-12-10).
 *
 * Locks the fixes for the field-reported defects: dock hidden under open
 * drawers/sheets, chips labeled + first + visibly selected, badge SVG
 * fallbacks, readable receipts, even drawer form rhythm, the "Ask me
          anything" sparkles icon, stream-local AI scrolling, and the sign-in /
 * claim-account layout corrections (stacked claim card, full-width verify,
 * unboxed back link, autofill contrast, header never clipped).
 */
const fs = require('fs');
const path = require('path');
const { test } = require('node:test');
const assert = require('node:assert');

const ROOT = path.join(__dirname, '..', 'vayuma');
const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');

test('dock never floats over an open log drawer or bottom sheet', () => {
  const css = read('assets/css/log-sheets.css');
  assert.match(css, /body:has\(\.vy-drawer:not\(\[hidden\]\)\) \.m-nav/, 'dock hidden while drawer open');
  assert.match(css, /visibility:\s*hidden/, 'hidden, not just dimmed');
  assert.match(css, /\.m-nav > \.m-sheet\[open\] > summary::before/, 'sheet overlay guaranteed');
  assert.ok(css.includes('html body .vy-drawer:not([hidden]) { z-index: 20050; }'), 'drawer outranks dock');
  // pinned base rule intact
  const fd = read('assets/css/farmer-dashboard.css');
  assert.ok(fd.includes('.vy-drawer { position: fixed; inset: 0; z-index: 120; height: 100vh; height: 100dvh; }'));
});

test('activity type is first, labeled, and visibly selected', () => {
  const d = read('includes/quick_drawers.php');
  const js = read('assets/js/quick-drawers.js');
  const css = read('assets/css/log-sheets.css');

  // Chips sit ABOVE the Task field (the old order buried them under Short note).
  assert.ok(d.indexOf("$chips('#vyActTitle'") < d.indexOf('for="vyActTitle"'), 'activity chips before task field');
  assert.ok(d.indexOf("$chips('#vyMoneyName'") < d.indexOf('for="vyMoneyName"'), 'money chips before name');
  assert.ok(d.indexOf("$chips('#vyScoutAct'") < d.indexOf('for="vyScoutAct"'), 'scout chips before action');
  // Section labels make the pills unambiguous.
  for (const lbl of ["'Activity type *'", "'Common items *'", "'Quick actions *'"]) {
    assert.ok(d.includes(lbl), 'missing chip label ' + lbl);
  }
  assert.match(d, /class="vy-chip" aria-pressed="false"/, 'chips announce toggle state');
  assert.match(js, /setAttribute\('aria-pressed'/, 'js mirrors the toggle');
  assert.match(css, /\.vy-chip\.is-picked/, 'picked state styled');
  assert.match(css, /\.vy-chips__label/, 'label styled');
});

test('drawer badges render icons with or without lucide', () => {
  const d = read('includes/quick_drawers.php');
  assert.match(d, /\$iconSvg = \[/, 'fallback map exists');
  for (const name of ['calendar-days', 'wallet', 'package', 'search', 'egg', 'target', 'clipboard-list', 'shield-check']) {
    assert.ok(d.includes("'" + name + "'"), 'fallback missing ' + name);
  }
  assert.match(d, /\(\$iconSvg\[\$icon\] \?\? ''\)/, 'badge uses fallback');
  assert.ok(d.includes('data-lucide='), 'lucide attrs kept');
  const css = read('assets/css/log-sheets.css');
  assert.match(css, /\.vy-drawer__badge svg/, 'fallback svg sized');
});

test('receipt reads clearly and forms keep an even rhythm', () => {
  const css = read('assets/css/log-sheets.css');
  assert.ok(css.includes('#143321'), 'dark receipt text');
  assert.match(css, /\.vy-drawer__form\s*\{[^}]*display:\s*grid/s, 'grid rhythm');
  assert.ok(css.includes('Saved to your farm records with your name') === false, 'copy stays in PHP');
});

test('AI chatbot: sparkles icon exists and scrolling is stream-local', () => {
  const chat = read('frontend/js/ai-chat.js');
  assert.match(chat, /sparkles:\s*'<path/, 'Ask me anything icon path defined');
  assert.doesNotMatch(chat, /turnEl\.scrollIntoView/, 'no page-jumping scrollIntoView');
  assert.match(chat, /stream\.scrollTo\(\{/, 'scrolls the stream only');
  // pinned chat copy intact
  assert.match(chat, /Ask me anything', sub: 'General knowledge/);
});

test('sign-in page: stacked claim card, safe header, uniform buttons', () => {
  const css = read('assets/css/signin.css');
  assert.match(css, /\.login-create-account\s*\{[^}]*flex-direction:\s*column/s, 'claim card stacks');
  assert.match(css, /\.login-create-account__link\s*\{[^}]*width:\s*100%/s, 'full-width CTA');
  assert.match(css, /align-items:\s*safe center/, 'header never clipped');
  assert.match(css, /min-height:\s*100dvh/, 'no bottom chrome gap');
  assert.match(css, /\.login-button\s*\{[^}]*color:\s*#fff/s, 'white text on primary');
  assert.match(css, /-webkit-text-fill-color:\s*#ffffff/, 'autofill stays readable');
});

test('claim page: full-width verify, unboxed back link, autofill contrast', () => {
  const css = read('assets/css/flow.css');
  assert.match(css, /\.onboard-card form > button\s*\{[^}]*width:\s*100%/s, 'verify button full width');
  assert.match(css, /p\.onboard-note:has\(> a\[href="login\.php"\]\)\s*\{[^}]*border:\s*0/s, 'back link unboxed');
  assert.match(css, /\.onboard-grid \+ p\s*\{[^}]*margin:\s*14px 0 0/s, 'warning breathing room');
  assert.match(css, /\.onboard input:-webkit-autofill/, 'claim autofill override');
  assert.match(css, /html:has\(\.onboard\)/, 'page-level gap fix');
  // claim contract pins survive
  const claim = read('claim_account.php');
  assert.ok(claim.includes('id="claim-phone"'));
});
