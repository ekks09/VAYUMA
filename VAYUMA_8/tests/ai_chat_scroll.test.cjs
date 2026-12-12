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
  // 2026-12-12 T21 r2: the stream now ENFORCES `scroll-behavior: auto !important`
  // (instant jumps, immune to later stylesheets). Only `smooth` is forbidden.
  assert.ok(streamRule && !/scroll-behavior:\s*smooth/.test(streamRule[0]), 'no CSS smooth scroll on the stream');
  assert.ok(/scroll-behavior:\s*auto\s*!important/.test(streamRule[0]), 'instant scroll enforced');
  const js = read('frontend/js/ai-chat.js');
  assert.ok(js.includes('function scheduleFollow()'), 'frame-throttled follow exists');
  assert.ok(js.includes('followQueued'), 'follow coalesces to one per frame');
  const pin = js.match(/function pinTurn[\s\S]{0,900}?\n  \}/);
  assert.ok(pin && !/behavior:\s*'smooth'/.test(pin[0]) && !/behavior: reducedMotion\(\) \? 'auto' : 'smooth'/.test(pin[0]), 'pinTurn jumps instantly');
});

test('T21 r2: widget collapse root cause stays fixed (user char-stacking defect)', () => {
  const redesign = read('assets/css/farmer-dashboard-redesign.css');
  // overflow-wrap:anywhere collapses min-content to 1 char -> 20px slivers and
  // one-letter-per-line text (user screenshots 2026-12-12). break-word only.
  assert.ok(!/fd-overview\s+:is\(h1[^}]*overflow-wrap:\s*anywhere/.test(redesign),
    'no anywhere on fd-overview text (min-content collapse)');
  assert.ok(/fd-overview\s+:is\(h1[^}]*overflow-wrap:\s*break-word/.test(redesign),
    'word-safe wrapping on dashboard text');
  // Every .fd-overview-stream child spans the 12-col grid (deck + export row
  // used to auto-place into one ~25px column).
  assert.ok(/fd-overview-stream\s*>\s*\*\s*\{[^}]*grid-column:\s*1\s*\/\s*-1/.test(redesign),
    'all stream children full-span');
  const dash = read('assets/css/dashboard.css');
  assert.ok(/\.dck-ai__line \{[^}]*min-width:\s*0/.test(dash) && /\.dck-ai__line \{[^}]*word-break:\s*normal/.test(dash),
    'AI sentence wraps by word, never letter');
  const zones = read('assets/css/four-zone-overview.css');
  assert.ok(/\.fd-export-row \{[^}]*flex-direction:\s*row/.test(zones) && /\.fd-export-row__actions \{[^}]*flex-shrink:\s*0/.test(zones),
    'season summary is one horizontal row with a fixed button pair');
});

test('T21 r2: answer pinning + scroll hardening + launcher wiring', () => {
  const js = read('frontend/js/ai-chat.js');
  assert.ok(js.includes('if (!isUserScrolledUp) pinTurn(turn); else onStreamScroll();'),
    'finalize pins the answer turn (live + previous sessions)');
  const css = read('frontend/css/ai-chat.css');
  assert.ok(/\.vy-chat-stream \{[\s\S]*?touch-action:\s*pan-y/.test(css), 'native touch scrolling on the stream');
  assert.ok(/scroll-behavior:\s*auto\s*!important/.test(css), 'programmatic jumps always instant');
  assert.ok(/body:has\(\.vy-plan__add\) \.vayuma-ai-fab \{[^}]*bottom:\s*170px/.test(css),
    'launcher rides above the plan quick-add row');
  const dash = read('farmer_dashboard.php');
  assert.ok(!dash.includes("document.body.dataset.noAiFab"), 'dashboard keeps the floating launcher');
  const header = read('includes/header_user_menu.php');
  assert.ok(!header.includes('vy-ai-entry'), 'no AI button in the header (launcher-only entry)');
});

test('T23: stream scroll root cause sealed (global main-wrapper rule + tag)', () => {
  const brand = read('frontend/css/brand-system.css');
  // The dock-page content wrapper rule must exclude the chat stream: it is a
  // class-list :is(main, ...) rule and used to force overflow: visible !important
  // onto the stream, killing scrolling on every phone screen.
  assert.ok(/:is\(main[^)]*\):not\(\.vy-chat-stream\)/.test(brand), 'wrapper rule excludes the chat stream');
  const js = read('frontend/js/ai-chat.js');
  assert.ok(js.includes('<section id="vy-chat-stream"'), 'stream is a section, never a bare main');
  assert.ok(!js.includes('<main id="vy-chat-stream"'), 'no bare main stream');
  const css = read('frontend/css/ai-chat.css');
  assert.ok(/#vy-chat-stream \{[^}]*overflow-y:\s*auto/.test(css), 'ID-level scroll contract');
  assert.ok(/html body\.vy-chat-open \{[^}]*overflow:\s*hidden\s*!important/.test(css), 'body lock beats dock-page body rule');
});

test('T23: env URL fallback + markdown unwrap (recovery/email killer)', () => {
  const loader = read('includes/env_loader.php');
  assert.ok(loader.includes('preg_match'), 'markdown-link values are unwrapped at the loader');
  for (const f of ['includes/password_recovery.php', 'includes/otp.php']) {
    const s = read(f);
    assert.ok(s.includes('RENDER_EXTERNAL_URL'), f + ' keeps the fallback');
    assert.ok(!/VAYUMA_PUBLIC_URL'\) \?: vayuma_env\('RENDER_EXTERNAL_URL/.test(s),
      f + ' no longer lets a broken VAYUMA_PUBLIC_URL shadow the fallback');
    assert.ok(s.includes('FILTER_VALIDATE_URL'), f + ' validates each URL candidate');
  }
});

test('T23: install entries reach v2-shell menus; login scrolls to inputs; location feedback', () => {
  const pwa = read('frontend/js/pwa.js');
  assert.ok(pwa.includes('details.vy-user-menu'), 'install entry into the farmer account menu');
  assert.ok(pwa.includes('moreSheetTarget'), 'install entry into the dock More sheet');
  const login = read('login.php');
  assert.ok(login.includes('scrollToInputs'), 'sign-in scrolls onto the identifier input');
  assert.ok(login.includes("addEventListener('load', scrollToInputs"), 're-checks after full load');
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.includes('fd_farm_location_gps_pinned'), 'GPS-pinned tier on the farm badge');
  const lang = read('includes/lang_dashboard.php');
  assert.ok(lang.includes('fd_farm_location_gps_pinned'), 'gps_pinned strings present');
});
