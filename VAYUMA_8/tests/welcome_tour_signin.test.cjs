#!/usr/bin/env node
/*
 * Welcome tour trailer + sign-in modernization pins.
 *
 * Locks: the narrated tour video served on welcome.php and help_support.php,
 * the help quick-links, and the login.php focus behaviour + claim CTA card
 * (claim anchor attributes are contract-pinned elsewhere — kept identical).
 */
const fs = require('fs');
const path = require('path');
const { test } = require('node:test');
const assert = require('node:assert');

const VAYUMA = path.join(__dirname, '..', 'vayuma');
const read = (p) => fs.readFileSync(path.join(VAYUMA, p), 'utf8');

test('trailer artifacts ship under the web root', () => {
  for (const f of [
    'assets/media/welcome/welcome_trailer.mp4',
    'assets/media/welcome/welcome_trailer_poster.jpg',
    'assets/media/welcome/title_card.png',
    ...[1, 2, 3, 4, 5, 6, 7].map((n) => `assets/media/welcome/narration_s${n}.mp3`),
  ]) {
    assert.ok(fs.existsSync(path.join(VAYUMA, f)), `${f} missing`);
  }
  const mp4 = fs.statSync(path.join(VAYUMA, 'assets/media/welcome/welcome_trailer.mp4'));
  assert.ok(mp4.size > 500000, 'trailer should carry real video weight');
  assert.ok(mp4.size < 25 * 1024 * 1024, 'trailer must stay streaming-friendly');
});

test('welcome.php plays the tour for first-time visitors and keeps install options', () => {
  const w = read('welcome.php');
  assert.match(w, /id="tour"/, 'tour section for first-timers');
  assert.match(w, /src="assets\/media\/welcome\/welcome_trailer\.mp4" type="video\/mp4"/);
  assert.match(w, /poster="assets\/media\/welcome\/welcome_trailer_poster\.jpg"/);
  assert.ok(w.includes('login.php') && w.includes('claim_account.php'));
  assert.ok(w.includes('data-pwa-install'), 'install options stay on welcome');
});

test('help_support.php keeps the tour in the help section', () => {
  const h = read('help_support.php');
  assert.match(h, /<h2>Getting started<\/h2>[\s\S]*welcome_trailer\.mp4/, 'tour sits in Getting started');
  assert.match(h, /vy-help-links/, 'quick links to backend strengths');
  for (const p of ['climate.php', 'calendar.php', 'farmer_community.php', 'category.php', 'ai_advisor.php', 'budget_planner.php']) {
    assert.ok(h.includes(`href="${p}"`), `help links to ${p}`);
  }
});

test('login.php opens scroll-focused on the inputs with a prominent claim CTA', () => {
  const l = read('login.php');
  assert.match(l, /assets\/css\/signin\.css/, 'polish stylesheet linked');
  assert.match(l, /id="loginIdentifier"[\s\S]{0,120}autofocus/, 'identifier autofocused');
  assert.match(l, /window\.scrollTo\(\{/, 'scrolls only when the card is below the fold');
  assert.doesNotMatch(l, /scrollIntoView\(\{\s*block:\s*'center'/, 'centre-scroll clips the header');
  // contract pins — byte-identical to the onboarding/entry-billing tests
  assert.match(l, /class="login-create-account__link"[^>]*href="claim_account\.php"/);
  assert.ok(l.includes('data-claim-source="loginIdentifier" href="claim_account.php"'));
  assert.match(l, /class="login-create-account"/, 'claim block is a card, not a bare link');
});

test('signin.css dresses the claim CTA as a proper destination card', () => {
  const c = read('assets/css/signin.css');
  assert.match(c, /\.login-create-account\s*\{[^}]*border-radius: 16px/, 'claim card radius');
  assert.match(c, /\.login-create-account__link\s*\{[^}]*min-height: 52px/, 'prominent tap target');
});
