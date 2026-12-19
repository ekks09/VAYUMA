'use strict';
/**
 * Official SVG symbols — no emoji or unicode glyph characters in rendered UI.
 *
 * Every UI symbol is drawn from frontend/images/icons.svg (va-icon-*) via
 * vayuma_svg_glyph() / the JS vaGlyph() helper. This suite keeps the sprite
 * sound (unique ids, one root, supply present) and keeps the surfaces this
 * branch shipped glyph-free.
 */
const { test } = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');

const RANGES = [[0x2190, 0x21ff], [0x2300, 0x23ff], [0x2460, 0x24ff], [0x25a0, 0x25ff],
  [0x2600, 0x27bf], [0x2b00, 0x2bff], [0x1f300, 0x1faff], [0xfe00, 0xfe0f], [0xff00, 0xffef]];
const isGlyph = (o) => RANGES.some(([a, b]) => o >= a && o <= b);

test('sprite holds the official symbols with unique ids and one root', () => {
  const sprite = read('frontend/images/icons.svg');
  assert.equal((sprite.match(/<\/svg>/g) || []).length, 1, 'single closing tag');
  const ids = [...sprite.matchAll(/<symbol id="([^"]+)"/g)].map((m) => m[1]);
  assert.equal(new Set(ids).size, ids.length, 'symbol ids unique');
  for (const id of ['va-icon-checkmark', 'va-icon-lock', 'va-icon-ai', 'va-icon-money',
    'va-icon-arrow-right', 'va-icon-arrow-left', 'va-icon-arrow-down', 'va-icon-close',
    'va-icon-trend-up', 'va-icon-trend-down', 'va-icon-fire', 'va-icon-spark',
    'va-icon-trophy', 'va-icon-star', 'va-icon-download', 'va-icon-heart',
    'va-icon-support', 'va-icon-search']) {
    assert.ok(ids.includes(id), `sprite supplies ${id}`);
  }
  for (const tag of sprite.match(/<[^>]+>/g)) {
    assert.ok((tag.match(/\sfill=/g) || []).length <= 1, 'no repeated fill attribute');
  }
});

test('both SVG symbol sprites use accessible 24x24 symbols and normalized roots', () => {
  for (const file of ['frontend/images/icons.svg', 'assets/icons.svg']) {
    const sprite = read(file);
    const root = sprite.match(/<svg\b([^>]*)>/);
    assert.ok(root, `${file} has one SVG root`);
    assert.match(root[1], /aria-hidden="true"/, `${file} sprite root is hidden from assistive technology`);
    assert.match(root[1], /focusable="false"/, `${file} sprite root cannot take focus`);
    const symbols = [...sprite.matchAll(/<symbol\b([^>]*)>/g)];
    assert.ok(symbols.length > 0, `${file} has symbols`);
    for (const [, attrs] of symbols) {
      assert.match(attrs, /viewBox="0 0 24 24"/, `${file} symbol uses a normalized viewBox`);
      assert.doesNotMatch(attrs, /\s(?:width|height)=/, 'symbols use CSS-controlled size');
    }
  }
  const tokens = read('assets/css/vayuma-tokens.css');
  assert.match(tokens, /html body \.va-icon\s*\{[^}]*display:\s*inline-block;[^}]*max-width:\s*100%;/s);
});

test('php and js helper render sprite symbols, never emoji', () => {
  const helper = read('includes/svg_glyphs.php');
  assert.ok(helper.includes('function vayuma_svg_glyph'), 'helper defined');
  assert.ok(helper.includes('#va-icon-'), 'sprite fragment target');
  assert.ok(helper.includes('icons.svg?v=20261218'), 'cache-busted sprite url');
  const js = read('assets/js/dashboard.js');
  assert.ok(js.includes('function vaGlyph'), 'js glyph helper');
  assert.ok(js.includes("#va-icon-"), 'js targets the sprite');
});

test('shipped surfaces are glyph-free end to end', () => {
  const files = ['includes/ledger_strip.php', 'includes/dashboard_command.php',
    'includes/flow_steps.php', 'farmer_dashboard.php', 'farm_expenses.php',
    'farm_sales.php', 'community.php', 'farm_edit.php', 'season_report.php',
    'login.php', 'onboarding.php', 'assets/js/dashboard.js'];
  for (const file of files) {
    const src = read(file);
    for (const ch of src) {
      const o = ch.codePointAt(0);
      assert.ok(!isGlyph(o), `${file} contains glyph ${JSON.stringify(ch)}`);
    }
    if (file.endsWith('.php')) {
      assert.ok(src.includes('svg_glyphs.php') || file.includes('svg_glyphs'),
        `${file} loads the glyph helper`);
    }
  }
});
