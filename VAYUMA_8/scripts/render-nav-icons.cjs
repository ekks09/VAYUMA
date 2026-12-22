#!/usr/bin/env node
/*
 * Render the farmer sidebar icons so a human can judge them at the size they are
 * actually used at.
 *
 *   node scripts/render-nav-icons.cjs [outputDir]
 *
 * Writes two sheets:
 *   <out>/nav-icons-sprite.png   every symbol in frontend/images/nav-icons.svg
 *   <out>/nav-icons-sidebar.png  the real sidebar rows, real tints, 1:1 (20px glyph
 *                                inside the 32px tile, active row in the accent)
 *
 * Not part of the test suite. tests/farmer_sidebar_icons.test.cjs pins the markup
 * rules (one grid, one stroke weight, element budget, optical box, silhouette
 * collisions); this script exists for the judgement it cannot make — whether two
 * glyphs read as different things. Review the sheet before committing a glyph change.
 *
 * Needs @resvg/resvg-js, which is a tooling dependency on purpose and therefore not
 * in package.json:  npm install --no-save @resvg/resvg-js
 */
'use strict';

const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '..');
const APP = path.join(ROOT, 'vayuma');
const SPRITE = 'frontend/images/nav-icons.svg';
const CSS = 'frontend/css/dashboard-sidebar-icons.css';
const PAGE = 'farmer_dashboard.php';

let Resvg;
try {
  ({ Resvg } = require('@resvg/resvg-js'));
} catch (_) {
  console.error('This is a preview tool, so its renderer is not a shipped dependency.');
  console.error('Install it once:  npm install --no-save @resvg/resvg-js');
  process.exit(2);
}

const read = (rel) => fs.readFileSync(path.join(APP, rel), 'utf8');
const outDir = path.resolve(process.argv[2] || path.join(ROOT, 'design'));
fs.mkdirSync(outDir, { recursive: true });

/* ── sprite ─────────────────────────────────────────────────────────────────────── */

const src = read(SPRITE);
const symbols = [...src.matchAll(/<symbol id="va-nav-([a-z-]+)"[^>]*>([\s\S]*?)<\/symbol>/g)]
  .map((m) => ({ id: m[1], body: m[2].replace(/\s+/g, ' ').trim() }));
const byId = Object.fromEntries(symbols.map((s) => [s.id, s.body]));
const glyph = (id, size, x, y, color) =>
  `<g transform="translate(${x} ${y}) scale(${size / 24})" fill="none" stroke="${color}" ` +
  `stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">${byId[id] || ''}</g>`;

/* ── sprite sheet ───────────────────────────────────────────────────────────────── */

(function spriteSheet() {
  const COLS = 7, CELL = 96, PAD = 26;
  const rows = Math.ceil(symbols.length / COLS);
  const W = COLS * (CELL + PAD) + PAD, H = rows * (CELL + 22 + PAD) + PAD;
  let art = `<rect width="${W}" height="${H}" fill="#FFFFFF"/>`;
  symbols.forEach((s, i) => {
    const x = PAD + (i % COLS) * (CELL + PAD);
    const y = PAD + Math.floor(i / COLS) * (CELL + 22 + PAD);
    // The first tile is drawn active so the accent treatment is visible in the sheet.
    art += `<rect x="${x}" y="${y}" width="${CELL}" height="${CELL}" rx="16" ` +
      `fill="${i === 0 ? '#e4f4e9' : '#F1F5F4'}" stroke="${i === 0 ? '#087443' : '#D7E2DD'}"/>`;
    art += glyph(s.id, 44, x + 26, y + 26, i === 0 ? '#087443' : '#0F3D33');
    art += glyph(s.id, 20, x + CELL - 30, y + 8, '#0F3D33');
    art += `<text x="${x + CELL / 2}" y="${y + CELL + 15}" font-family="DejaVu Sans" font-size="12" ` +
      `text-anchor="middle" fill="#5B6B66">${s.id}</text>`;
  });
  save(art, W, H, 'nav-icons-sprite.png');
  console.log(`nav-icons-sprite.png  ${symbols.length} symbols`);
})();

/* ── the real sidebar ───────────────────────────────────────────────────────────── */

/** href -> glyph key, from includes/dashboard_farmer_icon.php (the single source). */
function loadIconMap() {
  const php = read('includes/dashboard_farmer_icon.php');
  const slice = (name, stop) => {
    const at = php.indexOf(name);
    if (at < 0) return '';
    const end = php.indexOf(stop, at);
    return php.slice(at, end > at ? end : at + 4000);
  };
  const map = {};
  for (const m of slice('$navIcons = [', '$navFeatureIcons').matchAll(/'([a-z0-9_.]+)'\s*=>\s*'([a-z-]+)'/g)) {
    map[m[1]] = m[2];
  }
  const feature = {};
  for (const m of slice('$navFeatureIcons = [', ';').matchAll(/'([a-z-]+)'\s*=>\s*'([a-z-]+)'/g)) {
    feature[m[1]] = m[2];
  }
  return { map, feature };
}

/** group heading + rows, read from the ternaries in farmer_dashboard.php. */
function loadSidebarRows() {
  const php = read(PAGE);
  const block = php.slice(php.indexOf('$navGroups = ['), php.indexOf('$navLinks = array_merge'));
  const groups = [];
  for (const g of block.matchAll(/'((?:[^'\\]|\\.)*)'\s*=>\s*\[([\s\S]*?)\],/g)) {
    const rows = [...g[2].matchAll(/'(?:[^']*(?:\\'[^']*)*)'\s*=>\s*'([a-z0-9_.]+(?:\?[a-z0-9=&_-]+)?)'/g)]
      .map((r) => r[1]);
    if (rows.length) groups.push({ heading: g[1].replace(/\\'/g, "'"), rows });
  }
  return groups;
}

/** glyph key -> tile colours, read from the stylesheet instead of restated here. */
function loadTints() {
  const css = read(CSS);
  const tints = {};
  const re = /\.va-action-symbol--([a-z-]+)(?:[^{]*)\{background:(#[0-9a-f]{3,6});color:(#[0-9a-f]{3,6})/gi;
  let m;
  while ((m = re.exec(css))) if (!tints[m[1]]) tints[m[1]] = { bg: m[2], fg: m[3] };
  return tints;
}

/** The English label of a row, read off the same ternary the sidebar uses. */
function labelOf(href) {
  const php = read(PAGE);
  const block = php.slice(php.indexOf('$navGroups = ['), php.indexOf('$navLinks = array_merge'));
  const at = block.indexOf(`=> '${href}'`);
  if (at < 0) return href;
  const quoted = block.slice(0, at + 2).match(/'([^']*)'\s*=>\s*$/);
  if (!quoted) return href;
  // English is the last literal of `$fdNavSw ? 'Kiswahili' : 'English'` — both languages
  // resolve to the same glyph, so either one labels the sheet honestly.
  return quoted[1].split("' : ").pop().replace(/\\'/g, "'");
}

(function sidebarMock() {
  const { map, feature } = loadIconMap();
  const tints = loadTints();
  const groups = loadSidebarRows();
  const rows = [];
  groups.forEach((g, gi) => {
    rows.push({ heading: g.heading });
    g.rows.forEach((href) => {
      const file = href.split('?')[0];
      const feat = (href.match(/feature=([a-z-]+)/) || [])[1];
      const key = (feat && feature[feat]) || map[file] || 'default';
      rows.push({ href, key, label: labelOf(href) });
    });
  });
  rows.push({ href: 'auth/logout.php', key: 'exit', label: 'Sign out' });

  const W = 300, RH = 44, HEAD = 30, PAD = 14;
  const H = PAD + 14 + rows.filter((r) => r.heading).length * HEAD + rows.filter((r) => !r.heading).length * RH;
  let art = `<rect width="${W}" height="${H}" rx="18" fill="#FFFFFF" stroke="#E3EAE7"/>`;
  let y = PAD + 14;
  for (const r of rows) {
    if (r.heading) {
      art += `<text x="${PAD + 4}" y="${y + 12}" font-family="DejaVu Sans" font-size="10.5" ` +
        `letter-spacing="0.8" fill="#8A9993">${esc(r.heading.toUpperCase())}</text>`;
      y += 26;
      continue;
    }
    const active = r.href === 'farmer_dashboard.php';
    const tint = tints[r.key] || { bg: '#eef7f1', fg: '#087443' };
    const bg = active ? '#087443' : tint.bg, fg = active ? '#FFFFFF' : tint.fg;
    if (active) art += `<rect x="6" y="${y - 5}" width="${W - 12}" height="42" rx="12" fill="#F2FBF6"/>`;
    art += `<rect x="${PAD}" y="${y}" width="32" height="32" rx="10" fill="${bg}"/>`;
    if (!byId[r.key]) art += `<text x="${PAD + 16}" y="${y + 20}" font-size="9" text-anchor="middle" fill="#c00">?</text>`;
    else art += glyph(r.key, 20, PAD + 6, y + 6, fg);
    art += `<text x="${PAD + 44}" y="${y + 21}" font-family="DejaVu Sans" font-size="13.5" ` +
      `font-weight="${active ? 'bold' : 'normal'}" fill="${active ? '#087443' : '#26332F'}">${esc(r.label)}</text>`;
    y += RH;
  }
  save(art, W, H, 'nav-icons-sidebar.png');
  const missing = rows.filter((r) => r.key && !byId[r.key]).map((r) => r.href);
  console.log(`nav-icons-sidebar.png  ${rows.filter((r) => !r.heading).length} rows`
    + (missing.length ? `  MISSING GLYPHS: ${missing.join(', ')}` : ''));
})();

function esc(s) { return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
function save(art, W, H, name) {
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${W}" height="${H}" viewBox="0 0 ${W} ${H}">${art}</svg>`;
  fs.writeFileSync(path.join(outDir, name),
    new Resvg(svg, { fitTo: { mode: 'width', value: W * 3 }, background: 'white' }).render().asPng());
}
console.log('-> ' + outDir);
