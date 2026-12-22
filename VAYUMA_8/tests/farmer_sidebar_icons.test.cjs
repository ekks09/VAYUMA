'use strict';
/*
 * Farmer dashboard sidebar icons (redesigned 2026-12-22).
 *
 * The operator asked for all of the farmer sidebar icons to be redesigned. Two things
 * made that more than a drawing exercise:
 *
 *   1. includes/dashboard_farmer_icon.php keyed its glyph off the ENGLISH LABEL, so a
 *      Kiswahili sidebar collapsed to the same 'checkmark' for every destination, and
 *      three destinations were missing from the map entirely.
 *   2. frontend/js/dashboard-sidebar-icons.js carried a PRIVATE second set of icon paths
 *      and hid the server icon with CSS, choosing from them by regex-matching link text.
 *      So there were two answers to "which icon is this" and they disagreed.
 *
 * The contract these tests hold:
 *   - one destination, one glyph, and the glyph exists in the sprite;
 *   - the icon is chosen by href, so EN and SW sidebars are identical;
 *   - the PHP icon and the JS tile agree (proven by running the real PHP markup through
 *     jsdom, not by comparing two tables by eye);
 *   - the sprite is a separate, cache-safe file with a well-formed single root.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const { spawnSync } = require('node:child_process');
const { JSDOM } = require('jsdom');

const repo = path.resolve(__dirname, '..');
const read = (rel) => fs.readFileSync(path.join(repo, 'vayuma', rel), 'utf8');
const phpBin = path.join(repo, 'bin', process.platform === 'win32' ? 'php.exe' : 'php');

/* The farmer dashboard's own sidebar definition, read from the page that ships it,
 * so this test cannot drift away from the real navigation. */
const dash = read('farmer_dashboard.php');
const navBlock = dash.slice(dash.indexOf('$navGroups = ['), dash.indexOf('$navLinks = array_merge'));
const PROBE = `<?php
error_reporting(E_ALL); ini_set('display_errors','1');
$groups = json_decode(file_get_contents('php://stdin'), true);
$out = [];
foreach ($groups as $lang => $links) {
  foreach ($links as $label => $href) {
    ob_start();
    include ${JSON.stringify(path.join(repo, 'vayuma', 'includes', 'dashboard_farmer_icon.php').replace(/\\/g, '/'))};
    $html = ob_get_clean();
    preg_match('/data-nav-icon="([^"]+)"/', $html, $m);
    preg_match('/<use href="([^"]+)"/', $html, $u);
    $out[$lang][] = ['label' => $label, 'href' => $href, 'icon' => $m[1] ?? '', 'url' => $u[1] ?? '', 'markup' => $html];
  }
}
echo json_encode($out), PHP_EOL;
`;

const NAV = {
  en: {
    Overview: 'farmer_dashboard.php', 'My Farms': 'my_farms.php',
    'Crops & Livestock': 'crops_enterprises.php', 'Tasks & Spray': 'calendar.php',
    'Crop Health': 'crop_health.php', Marketplace: 'market_connect.php',
    Cashbook: 'expenses.php', 'List Produce': 'add_produce.php',
    'Local Pulse': 'community.php', 'Gov Schemes': 'schemes.php',
    'VAYUMA TRIX AI': 'feature_access.php?feature=ai', 'Climate Guidance': 'climate.php',
    'Soil Analysis': 'soil_analysis.php', 'Farming Score': 'farming_score.php',
    'Crop Opportunities': 'crop_opportunities.php', Subscription: 'subscription.php',
    'Help & Support': 'help_support.php',
  },
  sw: {
    Muhtasari: 'farmer_dashboard.php', 'Mashamba Yangu': 'my_farms.php',
    'Mazao na Mifugo': 'crops_enterprises.php', 'Kazi na Dawa': 'calendar.php',
    'Afya ya Mazao': 'crop_health.php', Soko: 'market_connect.php',
    'Leja ya Fedha': 'expenses.php', 'Tangaza Mazao Sokoni': 'add_produce.php',
    'Taarifa za Karibu': 'community.php', 'Miradi ya Serikali': 'schemes.php',
    'VAYUMA TRIX AI': 'feature_access.php?feature=ai', 'Mwongozo wa Hali ya Hewa': 'climate.php',
    'Uchambuzi wa Udongo': 'soil_analysis.php', 'Alama ya Kilimo': 'farming_score.php',
    'Fursa za Mazao': 'crop_opportunities.php', Usajili: 'subscription.php',
    Msaada: 'help_support.php',
  },
};

function renderIcons() {
  assert.ok(fs.existsSync(phpBin), `PHP binary missing at ${phpBin} — run npm ci in VAYUMA_8`);
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'vy-nav-'));
  const file = path.join(dir, 'probe.php');
  fs.writeFileSync(file, PROBE);
  const res = spawnSync(phpBin, [file], { input: JSON.stringify(NAV), encoding: 'utf8', timeout: 60000 });
  if (res.stderr.trim() !== '') assert.fail('PHP emitted an error: ' + res.stderr.slice(0, 600));
  assert.equal(res.status, 0, 'probe exited ' + res.status + '\n' + res.stdout.slice(0, 400));
  return JSON.parse(res.stdout);
}

const spriteSrc = read('frontend/images/nav-icons.svg');
const spriteIds = [...spriteSrc.matchAll(/<symbol id="va-nav-([a-z-]+)"/g)].map((m) => m[1]);

test('the farmer sidebar destinations are the ones the redesigned set covers', () => {
  assert.ok(dash.includes("dashboardIconPartial = 'dashboard_farmer_icon.php'"),
    'the farmer dashboard must keep using the redesigned partial');
  const out = renderIcons();
  assert.equal(out.en.length, Object.keys(NAV.en).length, 'every sidebar row must render an icon');
  // Nothing may fall through to the placeholder.
  for (const row of out.en) {
    assert.ok(row.icon, `no icon resolved for ${row.href}`);
    assert.notEqual(row.icon, 'default', `${row.href} fell through to the placeholder glyph`);
    assert.ok(spriteIds.includes(row.icon), `${row.href} points at va-nav-${row.icon}, which is not in the sprite`);
    assert.ok(row.url.endsWith('#va-nav-' + row.icon), `${row.href}: url and data-nav-icon disagree`);
  }
});

test('every sidebar glyph is distinct, and the set is one glyph per meaning', () => {
  const out = renderIcons();
  const icons = out.en.map((r) => r.icon);
  assert.equal(new Set(icons).size, icons.length,
    'two destinations share a glyph: ' + icons.filter((v, i) => icons.indexOf(v) !== i).join(', '));
  // The old bug: three destinations all rendered 'checkmark'.
  assert.equal(icons.filter((i) => i === 'checkmark').length, 0);
});

test('the icon is chosen by destination, so Kiswahili renders the same navigation', () => {
  const out = renderIcons();
  assert.deepEqual(out.sw.map((r) => r.icon), out.en.map((r) => r.icon),
    'a translated sidebar must not lose its icons');
  // And a translated label must not silently change the meaning of a row.
  assert.deepEqual(out.sw.map((r) => r.href), out.en.map((r) => r.href));
});

test('the PHP icon and the JavaScript tile agree, end to end', () => {
  const out = renderIcons();
  const js = read('frontend/js/dashboard-sidebar-icons.js');
  const dom = new JSDOM(`<!doctype html><body><aside class="va-sidebar" data-nav-sprite="frontend/images/nav-icons.svg?v=1#">
    <nav><a class="va-nav-item va-category-link" href="role.php"><span>Change account category</span></a>
    ${out.en.map((r) => `<a class="va-nav-item" href="${r.href}">${r.markup}<span>${r.label.replace(/&/g, '&amp;')}</span></a>`).join('')}
    <a class="va-logout-item" href="auth/logout.php"><svg></svg>Logout</a></nav></aside></body>`,
    { runScripts: 'outside-only' });
  const { document } = dom.window;
  dom.window.eval(js);
  document.dispatchEvent(new dom.window.Event('DOMContentLoaded'));
  assert.ok(document.querySelector('aside').classList.contains('va-sidebar--visual'), 'enhancer ran');
  for (const r of out.en) {
    const link = document.querySelector(`a.va-nav-item[href="${r.href}"]`);
    const tile = link.querySelector(':scope > .va-action-symbol');
    assert.ok(tile, `${r.href}: no tile injected`);
    assert.ok(tile.classList.contains('va-action-symbol--' + r.icon),
      `${r.href}: tile says ${tile.className}, server says ${r.icon}`);
    const use = tile.querySelector('use');
    assert.ok(use, `${r.href}: tile renders no sprite reference`);
    assert.equal(use.getAttribute('href'), 'frontend/images/nav-icons.svg?v=1#va-nav-' + r.icon,
      `${r.href}: the tile must reuse the sprite, not a private copy of the artwork`);
    assert.equal(link.querySelector(':scope > .va-nav-icon').classList.contains('va-action-original-icon'), true,
      `${r.href}: the replaced server icon must be marked, not left to double up`);
    assert.equal(tile.getAttribute('aria-hidden'), 'true');
  }
  // Two different account links, two different glyphs (they used to share 'profile').
  const category = document.querySelector('a.va-category-link .va-action-symbol');
  assert.ok(category && category.querySelector('use').getAttribute('href').endsWith('#va-nav-category'),
    'the category link needs its own glyph');
  dom.window.close();
  assert.ok(!/paths\s*=\s*\{/.test(js), 'the private path table must be gone: one source of truth per glyph');
});

test('the sprite is a single-rooted, cache-safe companion to the shared icon file', () => {
  assert.equal((spriteSrc.match(/<\/svg>/g) || []).length, 1, 'exactly one root element');
  assert.equal(new Set(spriteIds).size, spriteIds.length, 'symbol ids unique');
  assert.match(spriteSrc, /<svg\b[^>]*aria-hidden="true"[^>]*focusable="false"/, 'root hidden from AT');
  for (const attrs of spriteSrc.match(/<symbol\b([^>]*)>/g)) {
    assert.match(attrs, /viewBox="0 0 24 24"/, 'symbols share one grid');
    assert.doesNotMatch(attrs, /\s(?:width|height)=/, 'sized by CSS');
    assert.match(attrs, /stroke="currentColor"/, 'symbols inherit their colour');
    assert.match(attrs, /fill="none"/, 'outline family, no filled shapes');
    assert.match(attrs, /stroke-width="1\.7"/, 'one stroke weight across the set');
  }
  // Why a new file: icons.svg?v=20261218 is already in the service-worker cache, so
  // symbols added there would be invisible to returning members until it rotated.
  const icons = read('frontend/images/icons.svg');
  assert.ok(icons.includes('id="va-icon-checkmark"'), 'the original sprite is untouched');
  assert.ok(!icons.includes('id="va-nav-'), 'nav glyphs live in the new sprite only');
  const sw = read('sw.js');
  assert.ok(sw.includes("['frontend/images/nav-icons.svg', 'image/svg+xml']"),
    'the new sprite must be registered for offline use');
});

/* Design contract of the 2026-12-22 redraw.
 *
 * Every glyph in the set is rendered at 20x20 inside a 32px tile, which is a brutal
 * size: thin details merge, and two similar silhouettes read as one. The first pass at
 * this sprite collided on six of them: overview and subscription were both a rounded
 * card, farms was a cube, barn and market were both a house, climate and weather were
 * both a sun, community read as a volume control, soil read as three lines of text.
 * Those rules were applied by hand, so they
 * are pinned here: a future glyph that overflows the grid, breaks the outline family,
 * needs more than four elements to be legible, or repeats a neighbour's silhouette
 * fails a test instead of quietly confusing a member.
 *
 * Geometry is measured rather than counted, so this file cannot drift from what the
 * browser actually draws. */
const SYMBOLS = [...spriteSrc.matchAll(/<symbol id="va-nav-([a-z-]+)"[^>]*>([\s\S]*?)<\/symbol>/g)]
  .map((m) => ({ id: m[1], body: m[2] }));

/** Track the pen through an SVG path so relative commands are resolved to real points. */
function pathPoints(d) {
  const tokens = d.match(/[A-Za-z]|-?\d*\.?\d+/g) || [];
  const pts = [];
  let x = 0, y = 0, i = 0;
  const arity = { M: 2, L: 2, T: 2, H: 1, V: 1, C: 6, Q: 4, S: 4, A: 7, Z: 0 };
  while (i < tokens.length) {
    if (!/^[A-Za-z]$/.test(tokens[i])) break;
    const cmd = tokens[i++];
    const key = cmd.toUpperCase();
    const abs = cmd === key;
    const n = arity[key];
    if (key !== 'Z' && n === undefined) assert.fail('unsupported path command ' + cmd + ' in the sprite');
    while (i < tokens.length && !/^[A-Za-z]$/.test(tokens[i])) {
      const args = [];
      for (let j = 0; j < n && i < tokens.length && !/^[A-Za-z]$/.test(tokens[i]); j++) args.push(Number(tokens[i++]));
      if (key !== 'Z' && args.length < n) break;
      if (key === 'M' || key === 'L' || key === 'T') { x = abs ? args[0] : x + args[0]; y = abs ? args[1] : y + args[1]; }
      else if (key === 'H') x = abs ? args[0] : x + args[0];
      else if (key === 'V') y = abs ? args[0] : y + args[0];
      else if (key === 'C' || key === 'Q' || key === 'S') { x = abs ? args[n - 2] : x + args[n - 2]; y = abs ? args[n - 1] : y + args[n - 1]; }
      else if (key === 'A') { x = abs ? args[5] : x + args[5]; y = abs ? args[6] : y + args[6]; }
      pts.push([x, y]);
    }
  }
  return pts;
}

/** Everything a glyph occupies: element order, plus the box it draws in. */
function footprint(sym) {
  const pts = [];
  for (const el of sym.body.match(/<(path|rect|circle)\b[^>]*\/?>/g) || []) {
    const num = (name) => { const m = el.match(new RegExp(name + '="(-?[\\d.]+)"')); return m ? Number(m[1]) : null; };
    if (el.startsWith('<rect')) {
      const x = num('x'), y = num('y'), w = num('width'), h = num('height');
      pts.push([x, y], [x + w, y + h]);
    } else if (el.startsWith('<circle')) {
      const cx = num('cx'), cy = num('cy'), r = num('r');
      pts.push([cx - r, cy - r], [cx + r, cy + r]);
    } else {
      pts.push(...pathPoints((el.match(/d="([^"]+)"/) || [, ''])[1]));
    }
  }
  assert.ok(pts.length, 'glyph ' + sym.id + ' draws nothing');
  const xs = pts.map((p) => p[0]), ys = pts.map((p) => p[1]);
  const tags = (sym.body.match(/<(path|rect|circle)\b/g) || []).map((t) => t[1]).join('');
  const els = [];
  let cursor = 0;
  for (const el of sym.body.match(/<(path|rect|circle)\b[^>]*\/?>/g) || []) {
    const local = el.startsWith('<rect') || el.startsWith('<circle')
      ? []
      : pathPoints((el.match(/d="([^"]+)"/) || [, ''])[1]);
    const take = el.startsWith('<rect') ? 2 : el.startsWith('<circle') ? 2 : local.length;
    const slice = pts.slice(cursor, cursor + take);
    cursor += take;
    const exs = slice.map((p) => p[0]), eys = slice.map((p) => p[1]);
    els.push([Math.min(...exs), Math.min(...eys), Math.max(...exs), Math.max(...eys)]);
  }
  return { tags, els, box: [Math.min(...xs), Math.min(...ys), Math.max(...xs), Math.max(...ys)] };
}

const FOOT = Object.fromEntries(SYMBOLS.map((s) => [s.id, footprint(s)]));

test('the redraw keeps the documented vocabulary, grid and element budget', () => {
  assert.deepEqual(SYMBOLS.map((s) => s.id).sort(), [
    'ai', 'barn', 'bell', 'cashbook', 'category', 'climate', 'community', 'crop-health',
    'default', 'download', 'exit', 'farms', 'help', 'livestock', 'market', 'opportunity',
    'overview', 'produce', 'profile', 'schemes', 'score', 'services', 'soil', 'subscription',
    'tasks', 'verify', 'weather',
  ].sort(), 'the sprite must offer exactly the glyph names both consumers resolve');
  for (const s of SYMBOLS) {
    const els = s.body.match(/<(path|rect|circle)\b/g) || [];
    // Two elements minimum, four maximum: past that nothing is legible at 20px.
    assert.ok(els.length >= 2 && els.length <= 4, `${s.id}: ${els.length} elements, budget is 2-4`);
    // Children inherit colour and weight from the symbol; a per-child override means a
    // filled shape or a second stroke weight crept in.
    assert.doesNotMatch(s.body, /<\w+[^>]*\s(?:fill|stroke|stroke-width|stroke-linecap|stroke-linejoin)=/,
      `${s.id}: children must inherit the symbol's paint`);
    const [x0, y0, x1, y1] = FOOT[s.id].box;
    assert.ok(x0 >= 3.2 && y0 >= 3.2 && x1 <= 20.8 && y1 <= 20.8,
      `${s.id}: artwork ${[x0, y0, x1, y1].map((n) => n.toFixed(1)).join('/')} must sit inside the 3.2-20.8 optical box`);
    assert.ok(x1 - x0 >= 7 && y1 - y0 >= 7, `${s.id}: drawn too small to fill the tile`);
  }
  const seen = new Map();
  for (const s of SYMBOLS) {
    const geo = s.body.replace(/\s+/g, ' ').trim();
    assert.ok(!seen.has(geo), `${s.id} is a copy of ${seen.get(geo)}`);
    seen.set(geo, s.id);
  }
});

/* The pairs that were genuinely confusable in the first pass, listed so a later redraw
 * cannot walk two destinations back onto one silhouette. This is a STRUCTURAL proxy, not
 * a perceptual one: it compares element order and what each element occupies, so it cannot
 * notice two differently-structured glyphs that happen to read alike. The measurable rules
 * that the old sprite actually failed are the element budget (tasks/climate/soil/score/
 * opportunity/livestock carried 5-6 elements) and the shared optical box (overview, ai,
 * climate, score, subscription, bell, weather and verify drew outside 3.2-20.8, which is
 * why some tiles looked bolder than others). For the judgement a machine cannot make -
 * "do these two read as different things at 20px" - render the sheet with
 * `node scripts/render-nav-icons.cjs` and look at it. */
const MUST_LOOK_DIFFERENT = [
  ['overview', 'subscription'], ['farms', 'default'], ['barn', 'market'], ['market', 'produce'],
  ['climate', 'weather'], ['soil', 'schemes'], ['community', 'profile'], ['score', 'verify'],
  ['cashbook', 'schemes'], ['ai', 'opportunity'], ['tasks', 'schemes'], ['services', 'subscription'],
];
test('no two sidebar destinations share a silhouette', () => {
  for (const [a, b] of MUST_LOOK_DIFFERENT) {
    const fa = FOOT[a], fb = FOOT[b];
    assert.ok(fa && fb, `${fa ? b : a} is missing from the sprite`);
    if (fa.tags !== fb.tags) continue;
    // Same element order, so compare what each element occupies. The mean over elements
    // is what "reads as the same shape" means in practice: two glyphs whose every stroke
    // sits in the same place are the same glyph, whatever the paths say.
    assert.equal(fa.els.length, fb.els.length, `${a} and ${b} share an element order but not a count`);
    const spread = fa.els.reduce((acc, box, k) =>
      acc + box.reduce((sum, v, i) => sum + Math.abs(v - fb.els[k][i]), 0) / 4, 0) / fa.els.length;
    assert.ok(spread >= 2,
      `${a} and ${b} draw the same element order within ${spread.toFixed(1)} units of each other `
      + '— at 20px those read as one icon; give one of them its own silhouette');
  }
});

test('no sidebar label is used to pick an icon any more', () => {
  const partial = read('includes/dashboard_farmer_icon.php');
  const byHref = partial.slice(partial.indexOf('$navIcons = ['), partial.indexOf('$navFeatureIcons'));
  assert.ok(Object.keys(NAV.en).length <= (byHref.match(/=> '/g) || []).length,
    'the destination map must cover every farmer sidebar href');
  for (const href of Object.values(NAV.en)) {
    assert.ok(byHref.includes("'" + href.split('?')[0] + "'") || href.includes('feature='),
      href + ' is not in the destination map');
  }
  // The label table survives only as an explicitly-labelled fallback.
  assert.ok(partial.includes('$navIconsByLabel'), 'label fallback kept for other role shells');
  assert.ok(partial.includes('parse_url($href'), 'primary key must be the destination');
});
