/**
 * VAYUMA — AI chat scroll contract (2026-12-12 user fix).
 * The chat lost scrolling after every change: a flex child only scrolls when
 * min-height:0 + overflow-y:auto survive, and sizeLatestTurn reballooned
 * finished/history turns with a screen of blank min-height on every resize.
 * These gates pin both fixes across every mount and every session.
 */
const { test } = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const read = (p) => fs.readFileSync(path.join(root, 'vayuma', p), 'utf8');

test('scroll contract: stream, sheet body and history list always scroll', () => {
  const css = read('frontend/css/ai-chat.css');
  const streamRule = css.match(/\.vy-chat-shell \.vy-chat-stream \{[^}]*\}/);
  assert.ok(streamRule, 'compound stream rule');
  assert.ok(/min-height:\s*0\s*!important/.test(streamRule[0]), 'min-height:0 held');
  assert.ok(/overflow-y:\s*auto\s*!important/.test(streamRule[0]), 'overflow-y:auto held');
  const sheetRule = css.match(/\.vy-sheet \.vy-sheet-body \{[^}]*\}/);
  assert.ok(sheetRule && /min-height:\s*0\s*!important/.test(sheetRule[0]) && /overflow-y:\s*auto\s*!important/.test(sheetRule[0]), 'sheet body scrolls');
  const histRule = css.match(/\.vy-sheet \.vy-history-list \{[^}]*\}/);
  assert.ok(histRule && /overflow-y:\s*auto\s*!important/.test(histRule[0]), 'previous-sessions list scrolls');
});

test('sizeLatestTurn reserves room only while the newest answer streams', () => {
  const js = read('frontend/js/ai-chat.js');
  const fn = js.match(/function sizeLatestTurn\(\) \{[\s\S]*?\n  \}/);
  assert.ok(fn, 'sizeLatestTurn exists');
  assert.ok(/latest\.inHistory \|\| !shell\.classList\.contains\('is-generating'\)/.test(fn[0]), 'history/finished turns are never ballooned');
  assert.ok(/latest\.assistant\.style\.minHeight = ''/.test(fn[0]), 'reserve cleared outside streaming');
});

test('turns clear the reserve when finalized; session jumps never latch', () => {
  const js = read('frontend/js/ai-chat.js');
  const fin = js.match(/function finalizeAssistantTurn\([^)]*\) \{[\s\S]{0,220}/);
  assert.ok(fin && /turn\.style\.minHeight = ''/.test(fin[0]), 'finalize clears min-height');
  assert.ok(js.includes('programmaticScroll'), 'programmatic scroll guard exists');
  const load = js.match(/function loadConversation[\s\S]*?\n  \}/);
  assert.ok(load && /programmaticScroll = true/.test(load[0]) && /scrollBehavior = 'auto'/.test(load[0]), 'history load jumps instantly without latching');
});

test('chat assets version-bump together (no stale-cache scroll mix)', () => {
  const advisor = read('ai_advisor.php');
  const pwa = read('includes/pwa.php');
  const cssV = (advisor.match(/ai-chat\.css\?v=([\w-]+)/) || [])[1];
  const jsV = (advisor.match(/ai-chat\.js\?v=([\w-]+)/) || [])[1];
  assert.ok(cssV && cssV === jsV, 'advisor css/js versions match');
  assert.ok(pwa.includes(`ai-chat.css?v=${cssV}`) && pwa.includes(`ai-chat.js?v=${jsV}`), 'pwa.php pins the same versions');
});

test('dashboard fixes: export row on dark canvas, balanced duo, drawer saves restored', () => {
  const zones = read('assets/css/four-zone-overview.css');
  assert.ok(/\.fd-export-row \{[^}]*background:\s*var\(--bg-card/.test(zones), 'My Season Summary re-skinned for the dark canvas');
  assert.ok(/\.fd-export-row \{[^}]*color:\s*var\(--text-1/.test(zones), 'label readable');
  const deck = read('assets/css/dashboard.css');
  assert.ok(deck.includes('.dck-duo'), 'suggested/digest balanced row');
  const cmd = read('includes/dashboard_command.php');
  assert.ok(cmd.includes('class="dck-duo"'), 'duo wrapper present');
  const ex = read('expenses.php');
  assert.ok(ex.includes("isset(\$_POST['expense_action'])") && ex.includes("isset(\$_POST['sale_action'])"), 'dock money drawer saves land in the ledger report');
  assert.ok(ex.includes('vayuma_expense_save(') && ex.includes('vayuma_sale_save('), 'saved through the existing libs');
});

test('2026-12-12 redo: programmatic scrolls never animate, follow is frame-throttled', () => {
  const css = read('frontend/css/ai-chat.css');
  const streamRule = css.match(/\.vy-chat-shell \.vy-chat-stream \{[^}]*\}/);
  assert.ok(streamRule && !/scroll-behavior\s*:/.test(streamRule[0]), 'no CSS smooth scroll on the stream');
  const js = read('frontend/js/ai-chat.js');
  assert.ok(js.includes('function scheduleFollow()'), 'frame-throttled follow exists');
  assert.ok(js.includes('followQueued'), 'follow coalesces to one per frame');
  const pin = js.match(/function pinTurn[\s\S]{0,900}?\n  \}/);
  assert.ok(pin && !/behavior:\s*'smooth'/.test(pin[0]) && !/behavior: reducedMotion\(\) \? 'auto' : 'smooth'/.test(pin[0]), 'pinTurn jumps instantly');
});
