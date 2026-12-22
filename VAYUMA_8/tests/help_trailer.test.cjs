'use strict';
/*
 * Floating help launcher + welcome trailer (2026-12-22).
 *
 * User request: "i need a floating transparent question mark help button for help
 * that contains the trailer video".
 *
 * Pins:
 *   - the video resolves env → local assets/video file → nothing (never a broken
 *     player), and only over https / privacy-first embeds
 *   - the tile is bottom-LEFT, transparent glass, clear of the mobile dock, and
 *     yields to the AI launcher, the toast stack, sheets and the fatal-error card
 *   - accessibility: real button, aria-haspopup, role=dialog, labelled, Esc closes,
 *     focus returns, video pauses, reduced motion respected
 *   - first-run auto-open is once per device and refuses to fire on a dead page
 *   - it is mounted from the shared head as a <template> so no <div> lands in <head>
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const ROOT = path.resolve(__dirname, '..', '..');
const APP = path.join(ROOT, 'VAYUMA_8', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(APP, rel), 'utf8');

const phpBinary = (() => {
  for (const candidate of [process.env.VAYUMA_PHP, 'php', path.join(ROOT, 'VAYUMA_8', 'bin', 'php')].filter(Boolean)) {
    if (spawnSync(candidate, ['-v'], { encoding: 'utf8' }).status === 0) return candidate;
  }
  return null;
})();

const helper = read('includes/help_trailer.php');
const css = read('assets/css/help-trailer.css');
const js = read('assets/js/help-trailer.js');

test('the trailer source resolves in a strict order and never invents a player', () => {
  assert.match(helper, /VAYUMA_TRAILER_URL/, 'environment override first');
  assert.ok(helper.includes("preg_match('#^https://#i', \$external)"), 'insecure URLs are refused');
  assert.match(helper, /assets\/video\/vayuma-welcome-trailer\.mp4/, 'then the repository file');
  assert.match(helper, /vayuma-welcome-trailer\.webm/, 'webm accepted as a fallback');
  assert.match(helper, /-poster\.jpg/, 'an optional poster is picked up by name');
  assert.match(helper, /youtube-nocookie\.com\/embed/, 'YouTube becomes a privacy embed');
  assert.match(helper, /player\.vimeo\.com\/video/, 'a Vimeo watch page becomes the player URL');
  assert.match(helper, /return \$none;/, 'with no video at all the panel renders links only');
});

test('the local video URL is content-fingerprinted like every other asset', () => {
  const app = read('includes/app_version.php');
  assert.ok(app.includes("'mp4'") && app.includes("'webm'"), 'video extensions are fingerprintable');
  assert.ok(helper.includes('vayuma_asset_url($relative)'), 'trailer URL goes through the fingerprinter');
  const ht = read('.htaccess');
  assert.ok(ht.includes('|mp4|webm|m4v)$">'), 'the cache rules cover media too (immutable only with a content hash)');
});

test('the tile is bottom-left, transparent and clears the dock', () => {
  assert.match(css, /\.vy-help-fab \{[\s\S]*?left: max\(16px, env\(safe-area-inset-left\)\);[\s\S]*?\}/,
    'pinned to the left edge, safe-area aware — bottom-right belongs to the AI launcher');
  assert.match(css, /\.vy-help-fab \{[^}]*position: fixed;[^}]*z-index: 40;/s, 'launcher sits at the AI launcher tier, not above modals');
  assert.ok(!/z-index: 40[\s\S]{0,80}right:/.test(css), 'the launcher declares no right offset');
  assert.ok(css.includes('background: var(--bg-glass') && css.includes('-webkit-backdrop-filter'),
    'transparent glass surface, blurred like the dock and toasts');
  assert.match(css, /@media \(max-width: 1024px\) \{\s*\.vy-help-fab \{ bottom: var\(--dock-float-bottom/, 'dock clearance reuses the shared token');
  assert.match(css, /body:has\(#vy-page-fatal\) \.vy-help \{ display: none; \}/, 'a dead page keeps its screen');
  assert.match(css, /body:has\(\.vy-chat-overlay\) \.vy-help-fab \{ opacity: 0/, 'never floats above the open assistant drawer');
  assert.ok(!/!important/.test(css.replace(/\/\*[\s\S]*?\*\//g, '')), 'no !important in any rule (the header comment aside)');
  assert.match(css, /@media \(prefers-reduced-motion: reduce\)/, 'motion optional');
});

test('panel is a card layout, not a vertical text list (2026-12-22 polish pass)', () => {
  assert.match(css, /\.vy-help__links \{[^}]*display: grid;[^}]*\}/, 'quick-start items are a grid');
  assert.match(css, /@media \(min-width: 560px\) \{ \.vy-help__links \{ grid-template-columns: 1fr 1fr; \} \}/,
    'two columns on a wide sheet so rows do not stretch across dead space');
  assert.match(css, /\.vy-help__links a \{[\s\S]*?grid-template-columns: 40px 1fr 18px;[\s\S]*?min-height: 66px/,
    'each card is icon tile + copy + chevron with a real height');
  assert.match(css, /\.vy-help__ico \{[\s\S]*?background: rgba\(16, 185, 129, \.12\)/, 'icon tiles are visible, not bare glyphs');
  assert.match(css, /\.vy-help__empty \{[\s\S]*?border: 1px dashed/, 'a missing film gets an empty-state card, not a bare sentence');
  assert.match(css, /\.vy-help__copy \{[^}]*min-width: 0;[^}]*overflow-wrap: break-word/, 'long words cannot push a card wider than the sheet');
  assert.match(css, /\.vy-help__links a:active/, 'press feedback on touch, where :hover never fires');
  assert.match(css, /\.vy-help__media \{[\s\S]*?border-radius: 16px;[\s\S]*?aspect-ratio: 16 \/ 9/, 'the film sits in a framed 16:9 card');
  assert.match(css, /@media \(hover: none\) \{ \.vy-help-fab__tip \{ display: none; \} \}/, 'no hover label on touch, no overflow risk');
  assert.match(css, /\.vy-help-panel\[hidden\], \.vy-help-backdrop\[hidden\] \{ display: none; \}/,
    'a closed panel leaves the layout and the accessibility tree, not just the paint');
  assert.ok(!/font:[^;]*\binherit\b/.test(css.replace(/\/\*[\s\S]*?\*\//g, '')),
    'no invalid font shorthand (it silently dropped the declaration before)');
  for (const cls of ['vy-help__ico', 'vy-help__copy', 'vy-help__go', 'vy-help__empty', 'vy-help__caption', 'vy-help__sub']) {
    assert.ok(helper.includes(cls), `markup carries ${cls}`);
  }
  assert.match(helper, /vy-help__section-label/, 'the links block is labelled');
  assert.match(helper, /data-first-run=/, 'first-run attribute still rendered (no undefined-variable notice)');
});

test('accessibility: dialog semantics, Esc, focus return, video paused', () => {
  assert.match(helper, /role="dialog" aria-modal="true"/, 'panel is a dialog');
  assert.match(helper, /aria-labelledby="vy-help-title"/, 'and is named');
  assert.match(helper, /aria-haspopup="dialog"/, 'the tile announces a dialog');
  assert.match(helper, /data-vy-help-close[^>]*aria-label=|aria-label="[^"]*"[^>]*data-vy-help-close/, 'every close control is labelled');
  assert.match(js, /event\.key === 'Escape'[\s\S]*close\(\)/, 'Esc closes');
  assert.match(js, /lastFocus[\s\S]*focus\(\)/, 'focus returns to the button');
  assert.match(js, /video\.pause\(\)/, 'playback stops on close');
  assert.match(js, /event\.key !== 'Tab'\) return;[\s\S]*shiftKey/, 'Tab is trapped inside the dialog');
});

test('first-run auto-open is once per device and refuses to interrupt', () => {
  assert.match(js, /SEEN_KEY = 'vayuma_help_trailer_seen'/, 'seen flag persisted');
  assert.match(js, /AUTO_KEY = 'vayuma_help_autopened'/, 'never twice per session');
  assert.match(js, /getBoundingClientRect|visibilityState === 'visible'/, 'never on a background tab');
  assert.match(js, /getElementById\('vy-page-fatal'\)/, 'never over a dead page');
  assert.match(js, /params\.get\('help'\) === 'trailer'/, 'deep link works from any page');
  assert.match(js, /vayuma_help_button_hidden/, 'a member can hide the button for their device');
});

test('mounted from the shared head without putting a div in <head>', () => {
  const head = read('includes/pwa.php');
  assert.ok(head.includes("require_once __DIR__ . '/help_trailer.php';"), 'head include loads the helper');
  assert.ok(head.includes('vayuma_help_head();'), 'rendered through the head helper');
  assert.match(helper, /<template id="vy-help-tpl">/, 'markup rides in a template');
  assert.match(js, /getElementById\('vy-help-tpl'\)[\s\S]*document\.body\.appendChild/, 'JS mounts it into the body');
  assert.ok(head.includes('vayuma_asset("assets/css/help-trailer.css")') || head.includes("vayuma_asset('assets/css/help-trailer.css')") || helper.includes("vayuma_asset($prefix . 'assets/css/help-trailer.css')"),
    'its assets are fingerprinted too');
});

test('the docs answer the storage question for Render Free + GitHub + TiDB', () => {
  const howto = fs.readFileSync(path.join(ROOT, 'VAYUMA_8/docs/VIDEO_TRAILER_HOWTO.md'), 'utf8');
  assert.ok(howto.includes('VAYUMA_8/vayuma/assets/video/vayuma-welcome-trailer.mp4'), 'drop path stated');
  assert.ok(howto.includes('VAYUMA_TRAILER_URL'), 'external hosting documented');
  assert.ok(howto.includes('+faststart'), 'streaming-safe export documented');
  assert.match(howto, /Where to save the video \(Render Free \+ GitHub \+ TiDB\)/, 'named for the real stack');
  assert.match(howto, /git push origin main/, 'push step spelled out');
  assert.match(howto, /ephemeral filesystem/, 'says why the running Render box is not the home');
  assert.match(howto, /cannot.*attach a persistent disk/, 'no false hope about free-tier disks');
  assert.match(howto, /spin-down after 15 idle minutes/, 'the exact reason a runtime upload disappears');
  assert.match(howto, /Store the bytes in TiDB[\s\S]{0,80}❌/, 'TiDB ruled out for video bytes');
  assert.match(howto, /Content-Disposition: attachment/, 'raw/release-asset URLs ruled out, with the reason');
  assert.match(howto, /≤ ~15 MB/, 'a size rule justified by the deploy pipeline');
  assert.match(howto, /accept-ranges: bytes/, 'a way to prove the server actually streams it');
  assert.ok(!/free instances[^\n]*can attach/i.test(howto), 'never claims a free disk');
  const brief = fs.readFileSync(path.join(ROOT, 'VAYUMA_8/docs/vayuma-welcome-trailer-prompt.md'), 'utf8');
  assert.ok(brief.includes('Maize · Dairy · Poultry'), 'circle names come from the real seed');
});

// ── functional: render the real PHP markup and drive it in jsdom ──────────────
test('rendered markup opens, closes and remembers, in a real DOM', { skip: phpBinary ? false : 'no PHP runtime' }, async () => {
  let { JSDOM } = require('jsdom');
  const script = path.join(ROOT, 'tmp-help-probe.php');
  fs.writeFileSync(script, `<?php
session_start();
require_once '${APP}/includes/help_trailer.php';
echo vayuma_help_launcher();
`);
  let markup;
  try {
    const run = spawnSync(phpBinary, [script], { encoding: 'utf8' });
    assert.equal(run.status, 0, run.stderr);
    markup = run.stdout;
  } finally {
    fs.rmSync(script, { force: true });
  }
  assert.ok(markup.includes('vy-help-fab'), 'launcher rendered');
  assert.ok(markup.includes('data-video="0"'), 'with no video present the panel declares it');
  assert.ok(!markup.includes('<video'), 'and emits no broken player');

  const dom = new JSDOM(`<!doctype html><html><body><template id="vy-help-tpl">${markup}</template></body></html>`,
    { runScripts: 'outside-only', pretendToBeVisual: true, url: 'https://vayuma.test/farmer_dashboard.php' });
  const { window } = dom;
  window.eval(fs.readFileSync(path.join(APP, 'assets/js/help-trailer.js'), 'utf8'));
  window.document.dispatchEvent(new window.Event('DOMContentLoaded'));
  await new Promise((resolve) => setTimeout(resolve, 20));

  const root = window.document.querySelector('[data-vy-help]');
  const panel = window.document.querySelector('.vy-help-panel');
  const fab = window.document.querySelector('[data-vy-help-open]');
  assert.ok(root && root.parentElement.tagName === 'BODY', 'template content was mounted into <body>');
  assert.equal(panel.hidden, true, 'starts hidden');

  fab.focus(); // jsdom does not focus on synthetic clicks, a browser does
  fab.dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
  await new Promise((resolve) => setTimeout(resolve, 20));
  assert.equal(panel.hidden, false, 'click reveals the panel');
  assert.equal(root.classList.contains('is-open'), true, 'open class applied');
  assert.equal(window.document.body.classList.contains('vy-help-scroll-lock'), true, 'page scroll locked behind it');
  assert.equal(window.localStorage.getItem('vayuma_help_trailer_seen'), '1', 'seen flag written on first open');

  window.document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
  await new Promise((resolve) => setTimeout(resolve, 300));
  assert.equal(root.classList.contains('is-open'), false, 'Esc closes');
  assert.equal(panel.hidden, true, 'panel hidden again');
  assert.equal(window.document.body.classList.contains('vy-help-scroll-lock'), false, 'scroll unlocked');
  assert.equal(window.document.activeElement, fab, 'focus returned to the launcher');
  assert.match(js, /target = \(lastFocus && lastFocus !== document\.body/, 'and self-opened panels hand focus to the tile');

  // hide-for-this-device
  fab.dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
  await new Promise((resolve) => setTimeout(resolve, 20));
  window.document.querySelector('[data-vy-help-video-off]').dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
  assert.equal(root.hidden, true, 'Hide help button removes the layer');
  assert.equal(window.localStorage.getItem('vayuma_help_button_hidden'), '1', 'and remembers it per device');

  // fresh load with the hide flag set → nothing mounts visibly
  const dom2 = new JSDOM(`<!doctype html><html><body><template id="vy-help-tpl">${markup}</template></body></html>`,
    { runScripts: 'outside-only', pretendToBeVisual: true, url: 'https://vayuma.test/community.php' });
  dom2.window.localStorage.setItem('vayuma_help_button_hidden', '1');
  dom2.window.eval(fs.readFileSync(path.join(APP, 'assets/js/help-trailer.js'), 'utf8'));
  dom2.window.document.dispatchEvent(new dom2.window.Event('DOMContentLoaded'));
  await new Promise((resolve) => setTimeout(resolve, 20));
  assert.equal(dom2.window.document.querySelector('[data-vy-help]').hidden, true, 'the preference survives a reload');
});

test('a rendered panel with a video carries a usable player', { skip: phpBinary ? false : 'no PHP runtime' }, () => {
  const videoPath = path.join(APP, 'assets/video/vayuma-welcome-trailer.mp4');
  const created = !fs.existsSync(videoPath);
  if (created) fs.writeFileSync(videoPath, String('ftypmp42').padEnd(64, '.'));
  const script = path.join(ROOT, 'tmp-help-probe2.php');
  fs.writeFileSync(script, `<?php
session_start();
require_once '${APP}/includes/help_trailer.php';
echo vayuma_help_launcher();
`);
  try {
    const run = spawnSync(phpBinary, [script], { encoding: 'utf8' });
    assert.equal(run.status, 0, run.stderr);
    assert.match(run.stdout, /data-video="1"/, 'the layer announces a video');
    assert.match(run.stdout, /<video id="vy-help-video" controls playsinline/, 'native player, no autoplay');
    assert.match(run.stdout, /assets\/video\/vayuma-welcome-trailer\.mp4\?v=[^"]*-[0-9a-f]{10}/, 'fingerprinted source URL');
    assert.match(run.stdout, /preload="metadata"/, 'does not download a 20 MB file unprompted');
    assert.match(run.stdout, /aria-label="Filamu ya karibu|aria-label="VAYUMA welcome film/, 'player is labelled');
  } finally {
    fs.rmSync(script, { force: true });
    if (created) fs.rmSync(videoPath, { force: true });
  }
});
