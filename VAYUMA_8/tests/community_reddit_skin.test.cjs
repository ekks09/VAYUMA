// Pin rewrite 2026-12-12: the user ordered the community rebuilt from scratch —
// "drop existing design and create a new Community (Social) Feed first service
// with multiple feed managing algorithms" (docs/COMMUNITY_SPEC.md). The old
// screen pins in this file are retired; these gates pin the new service.
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '..');
function read(p) { return fs.readFileSync(path.join(ROOT, p), 'utf8'); }

test('new community skin: design tokens + class contract (spec §4/§13.1)', () => {
  // 2026-12-12 user order: the community must follow the VAYUMA CSS system —
  // tokens derive from vayuma-tokens.css (brand surfaces/font/radii), the spec
  // §3 raw hex palette is superseded; spec geometry (52/44/44) is kept.
  const css = read('vayuma/assets/css/community.css');
  for (const token of ['--bg:var(--bg-base)', '--surface:var(--bg-surface)', '--accent:var(--accent-emerald)', '--hdr-h:52px', '--strip-h:44px', '--font:var(--font-sans)']) {
    assert.ok(css.includes(token), 'token ' + token);
  }
  for (const cls of ['.cm-header', '.cm-strip', '.cm-pill', '.cm-toolbar', '.cm-card', '.cm-actions', '.cm-vote', '.cm-sheet', '.cm-skeleton', '.cm-fab-hidden']) {
    assert.ok(css.includes(cls), 'contract class ' + cls);
  }
  assert.ok(css.includes('body.community-route .vayuma-ai-fab'), 'AI shield hidden on community routes');
  // PIN OVERRIDE 2026-12-13 (user: feed "overlaps with the posting UI"): the
  // old --nav-h reserve (88px) sat UNDER the floating dock (66 + 14 gap +
  // safe). The reserve is now the true dock height.
  // Pin update 2026-12-14 (master prompt: 92px floor on every scroll
  // container) — the scroll still clears the dock, now with a 92px minimum.
  assert.ok(css.includes('max(92px,calc(var(--dock-height, 66px) + var(--dock-gap, 14px) + var(--safe-b) + 28px))'), 'scroll clears the real bottom nav');
});

test('new community skin: page shell + exact geometry hooks (spec §4)', () => {
  const page = read('vayuma/community.php');
  for (const id of ['cmHeader', 'cmStrip', 'cmToolbar', 'cm-feed', 'cmHandleSheet', 'cmComposer', 'cmDetail', 'cmLightbox', 'boot']) {
    assert.ok(page.includes('id="' + id + '"'), 'shell #' + id);
  }
  assert.ok(page.includes('aria-modal="true"'), 'dialogs are modal');
  assert.ok(page.includes('Content-Security-Policy'), 'CSP on the community route');
  assert.ok(page.includes('viewport-fit=cover'), 'safe areas');
});
