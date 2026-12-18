// UI/PWA Discipline Standards audit (docs/ui_pwa_discipline.md):
//  1. Base CSS tokens are READ-ONLY — fingerprint every custom-property
//     declaration in the base stylesheets; any change fails here and must
//     be a deliberate, reviewed token change (update the fingerprint).
//  2. Geometry: >=44px tap targets, dvh shells, safe-area clearance,
//     no fixed widths that overflow a 360px viewport.
//  3. Feature preservation manifest: AI launcher, logout, forms, CSRF.
//  4. PWA: valid manifest, SW never caches authenticated HTML, offline
//     queue idempotency, aria labels on icon-only controls.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');
const exists = (rel) => fs.existsSync(path.join(root, rel));

// sha256 over the sorted, whitespace-normalized list of ALL custom-property
// declarations in the file (duplicates included). Computed 2026-12-07 from
// the shipped base stylesheets; verified identical to base commit c7e7554.
// Fingerprint update 2026-12-18 (TRIX responsive layout): deliberate additions
// for responsive breakpoints, container tiers, and shared dock geometry.
const TOKEN_FINGERPRINTS = {
  // 2026-12-12 master-spec D04 (deliberate token change): --font-sans and
  // --font-mono now alias the single UI family (Inter stack).
  'assets/css/vayuma-tokens.css': ['8c906869b2d1abe10bcaac5484d7a5950bb0018cb224fec71a8a3f27a1e98ffe', 141],
  'assets/css/farmer-dashboard.css': ['302470caf265ffdd57f7ac07a5d2efcf96a90a63828d8d22f83a24397bc186ae', 52],
  'frontend/css/mobile-app.css': ['2a6182cd2f156d73881f4eadc5d3938c9940b2e89d1a54a19d96c4265fdaf586', 6],
  'assets/css/today-hub.css': ['479e30acd29f2a10e80867498324cd4730100db291062e7fe6e9b5e4293803c4', 20],
  'frontend/css/ai-chat.css': ['332fccf598a247f18f85f1310829156c511f65d3750af362372c6ec6923570da', 19],
  'frontend/css/brand-system.css': ['e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855', 0],
};

function tokenFingerprint(css) {
  const decls = [];
  const re = /(--[\w-]+)\s*:\s*([^;{}]+);/g;
  let m;
  while ((m = re.exec(css)) !== null) {
    decls.push(m[1].trim() + '=' + m[2].trim().replace(/\s+/g, ' '));
  }
  decls.sort();
  return [crypto.createHash('sha256').update(decls.join('\n')).digest('hex'), decls.length];
}

test('Standard 1: base CSS tokens are untouched (fingerprints locked)', () => {
  for (const [rel, [hash, count]] of Object.entries(TOKEN_FINGERPRINTS)) {
    const [actualHash, actualCount] = tokenFingerprint(read(rel));
    assert.equal(actualCount, count, `${rel}: declaration count changed (${count} -> ${actualCount}) — tokens are read-only, update deliberately`);
    assert.equal(actualHash, hash, `${rel}: token values changed — base tokens must not be renamed, removed or altered`);
  }
});

test('Standard 1: new styles live in the dedicated stylesheet, loaded after base', () => {
  const dash = read('farmer_dashboard.php');
  const baseCss = read('assets/css/farmer-dashboard.css');
  const zoneCss = read('assets/css/four-zone-overview.css');
  assert.doesNotMatch(baseCss, /\.fd-zone-/, 'zone rules must not be appended to the base dashboard stylesheet');
  assert.ok(zoneCss.includes('.fd-zone-wx'), 'zone rules live in four-zone-overview.css');
  assert.doesNotMatch(zoneCss, /(--[\w-]+)\s*:/, 'dedicated stylesheet must reference tokens, never redefine them');
  const baseAt = dash.indexOf('assets/css/farmer-dashboard.css?v=');
  const zoneAt = dash.indexOf('assets/css/four-zone-overview.css?v=');
  assert.ok(baseAt !== -1 && zoneAt > baseAt, 'four-zone stylesheet loads after the base dashboard CSS');
});

test('Standard 2: tap targets >= 44px on every new control', () => {
  const css = read('assets/css/four-zone-overview.css');
  const redesign = read('assets/css/farmer-dashboard-redesign.css');
  const block = (sel) => {
    const m = css.match(new RegExp(sel.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*\\{([^}]*)\\}'));
    assert.ok(m, `${sel} rule missing`);
    return m[1];
  };
  for (const sel of ['.fd-zone-cash__action', '.fd-zone-cash__icon-action',
    '.fd-farm-progress__icon', '.fd-farm-progress__actions a',
    '.fd-farm-progress__actions button', '.fd-zone-task__ai', '.fd-zone-task__title']) {
    assert.match(block(sel), /min-height:\s*(44|48)px/, `${sel} must be >= 44px`);
  }
  assert.match(redesign, /\.fd-bento-page \.fd-zone-wx__action\s*\{[^}]*min-height:\s*44px/s);
  assert.match(redesign, /\.fd-zone-cash__section-link\s*\{[^}]*min-height:\s*44px/s);
  assert.match(redesign, /\.fd-activity__farm\s*\{[^}]*min-height:\s*44px/s);
  assert.match(redesign, /\.fd-zone-focus__calendar,[\s\S]*?\{[^}]*min-height:\s*44px/s);
  const taskCheckRule = redesign.slice(redesign.lastIndexOf('.fd-bento-page .fd-zone-task__check {'));
  assert.match(taskCheckRule, /min-height:\s*44px/, 'task toggle final tap target must be >= 44px');
  assert.match(css, /\.fd-bento-page \.va-btn--sm \{[^}]*min-height:\s*44px/, 'dashboard small buttons raised to 44px');
  assert.match(css, /\.m-nav > a[^}]*min-height:\s*44px/, 'dock links >= 44px');
  assert.match(css, /\.vy-drawer__close \{[^}]*min-height:\s*44px/, 'drawer close >= 44px');
});

test('Standard 2: dvh shells, safe-area clearance, no 360px overflow risks', () => {
  const zoneCss = read('assets/css/four-zone-overview.css');
  const dashCss = read('assets/css/farmer-dashboard.css');
  const brandCss = read('frontend/css/brand-system.css');
  assert.match(zoneCss, /max-height:\s*min\(70dvh/, 'sheet panel uses dvh');
  assert.match(zoneCss, /calc\(96px \+ env\(safe-area-inset-bottom/, 'bottom clearance + safe area');
  assert.match(dashCss, /\.vy-drawer \{[^}]*100vh[^}]*100dvh/, 'drawer vh->dvh pair');
  assert.match(dashCss, /\.fd-bento-page \{[^}]*overflow-x:\s*clip/, 'horizontal clip on dashboard shell');
  assert.match(brandCss, /safe-area-inset-bottom|safe-bottom/, 'dock safe-area handling present');
  // No fixed pixel widths above a 360px viewport in the new stylesheet.
  for (const m of zoneCss.matchAll(/(?:^|[^-])width:\s*(\d+)px/g)) {
    assert.ok(Number(m[1]) <= 360, `fixed width ${m[1]}px overflows 360px viewport`);
  }
  const declarations = zoneCss.replace(/@media\s*\(min-width:\s*\d+px\)/g, '');
  for (const m of declarations.matchAll(/min-width:\s*(\d+)px/g)) {
    assert.ok(Number(m[1]) <= 360, `fixed min-width ${m[1]}px overflows 360px viewport`);
  }
});

test('Standard 3: feature preservation manifest — AI, auth, forms intact', () => {
  const ai = read('frontend/js/ai-chat.js');
  assert.ok(ai.includes("document.createElement('button')") && ai.includes('vayuma-ai-fab'), 'floating AI launcher still created');
  assert.ok(ai.includes("setAttribute('aria-label'"), 'AI launcher has an aria-label');
  assert.ok(ai.includes('vy-ai-input-open'), 'shield hide-on-field-focus preserved');
  assert.ok(ai.includes('[data-ai-open]'), 'Ask AI trigger handler present');
  for (const rel of ['includes/header_user_menu.php', 'includes/dashboard_sidebar.php']) {
    assert.ok(read(rel).includes('auth/logout.php'), `${rel}: sign-out control preserved`);
  }
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.includes("hash_equals") && dash.includes("'advance_stage'"), 'advance_stage handler + CSRF check preserved');
  assert.ok(dash.includes('id="fwFarmSelect"'), 'farm switch form preserved');
  assert.ok(dash.includes('vayuma_quick_drawers_render('), 'quick drawer forms still rendered');
  assert.ok(dash.includes('fd-zone-focus') && dash.includes('fd-zone-crop'), 'Focus and farm progress remain on the overview');
  assert.doesNotMatch(dash, /vayuma_td_render_hub\(|vayuma_fd_render_pulse\(|vayuma_fd_render_enterprises_bento\(|vayuma_fh_render_community_preview\(/,
    'secondary workflows are not folded into the overview');
  assert.match(dash, /api\/calendar_task\.php|data-fd-task-complete/,
    'Focus completion uses the server-backed task action');
  const drawers = read('includes/quick_drawers.php');
  for (const id of ["'activity'", "'money'", "'produce'", "'scout'"]) {
    assert.ok(drawers.includes(`$shell(${id}`), `drawer ${id} exists`);
  }
});

test('Standard 3b: zone data is computed BEFORE the markup that prints it', () => {
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.indexOf("$liveWxPayload = ['wx'") < dash.indexOf('class="fd-zone-wx'),
    'live weather fetched before the Zone 1 bar renders');
  assert.ok(dash.indexOf('$cashSummary = vayuma_expense_season_summary') < dash.indexOf('class="fd-zone-cash"') && dash.indexOf('$fdLedgerSum = vayuma_ledger_summary') < dash.indexOf('class="fd-zone-cash"'),
    'cash summary computed before the Zone 2 grid renders');
});

test('Standard 4: manifest valid, icons real PNGs at declared sizes', () => {
  const manifest = JSON.parse(read('manifest.json'));
  for (const key of ['name', 'short_name', 'start_url', 'display', 'theme_color', 'background_color', 'icons']) {
    assert.ok(manifest[key], `manifest.${key} present`);
  }
  assert.equal(manifest.display, 'standalone');
  assert.ok(exists(manifest.start_url.replace(/^\.\//, '')), 'start_url target exists');
  assert.ok(Array.isArray(manifest.icons) && manifest.icons.length >= 2, 'at least two icons');
  for (const icon of manifest.icons) {
    const rel = icon.src.split('?')[0].replace(/^\.\//, '');
    assert.ok(exists(rel), `icon ${rel} exists`);
    const buf = fs.readFileSync(path.join(root, rel));
    assert.equal(buf.subarray(0, 8).toString('hex'), '89504e470d0a1a0a', `${rel} is a PNG`);
    const w = buf.readUInt32BE(16); const h = buf.readUInt32BE(20);
    assert.equal(`${w}x${h}`, icon.sizes, `${rel} pixel size matches declared ${icon.sizes}`);
  }
});

test('Standard 4: service worker caches public shell only, never authenticated HTML', () => {
  const sw = read('sw.js');
  // 2026-12-13 PWA finish (pin override): cache bumped to v54 with the new
// marketplace precache set — version pins track the current CACHE name.
assert.match(sw, /const CACHE = 'vayuma-public-v54'/, 'cache rotated to v54');
  const filesBlock = sw.slice(sw.indexOf('PUBLIC_FILES'), sw.indexOf('self.addEventListener(\'install\''));
  assert.doesNotMatch(filesBlock, /\.php/, 'no PHP pages in the precache list');
  assert.ok(filesBlock.includes('assets/css/farmer-dashboard.css'), 'dashboard CSS precached');
  assert.ok(filesBlock.includes('assets/css/four-zone-overview.css'), 'zone CSS precached');
  assert.match(sw, /request\.mode === 'navigate'/, 'navigations intercepted network-first');
  assert.ok(sw.includes('match(OFFLINE)'), 'offline fallback for navigations');
  assert.match(sw, /private\|no-store\|no-cache/, 'private/no-store responses never cached');
  assert.ok(sw.includes("request.method !== 'GET'"), 'non-GET requests never intercepted');
});

test('Standard 4: offline queue is idempotent end-to-end', () => {
  const queue = read('assets/js/vayuma-offline-queue.js');
  assert.ok(queue.includes('idempotency_key'), 'client sends an idempotency key');
  assert.ok(queue.includes('randomUUID'), 'key is a UUID');
  const server = read('includes/sync_idempotency.php');
  assert.ok(server.includes('synced_mutations'), 'server dedupes via synced_mutations');
  assert.ok(server.includes('INSERT IGNORE'), 'server insert is idempotent');
});

test('Standard 4: icon-only controls carry aria-label + title', () => {
  const dock = read('includes/components/floating_nav.php');
  assert.ok((dock.match(/aria-label=/g) || []).length >= 3, 'dock aria-labels present');
  assert.ok((dock.match(/title=/g) || []).length >= 3, 'dock titles present');
  assert.ok(dock.includes('vy-dock__logsheet'), 'centre Log sheet present');
  const bell = read('includes/notification_bell.php');
  assert.ok(bell.includes('aria-label='), 'notification bell labelled');
  assert.ok(bell.includes('data-vy-bell-badge'), 'unread badge present');
});
