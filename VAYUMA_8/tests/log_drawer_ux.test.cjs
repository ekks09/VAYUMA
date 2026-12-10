/**
 * Logging UX + TRIX general questions + TiDB sync suite.
 * Pins the drawer scroll/layering fixes, colour accents and icons, tap-to-fill
 * suggestion chips, accountability receipts, general-question chat copy, and
 * the copy-paste TiDB sync scripts.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '..', 'vayuma');
const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');

test('1. Save buttons are never hidden behind the bottom navigation', () => {
  const css = read('assets/css/log-sheets.css');
  const layout = read('frontend/css/layout.css');

  // Open drawers layer above the fixed dock; body scrolls with containment.
  assert.ok(css.includes('.vy-drawer:not([hidden]) { z-index: 20050; }'));
  assert.ok(css.includes('overscroll-behavior: contain'));
  // Sticky save action inside every drawer form.
  assert.match(css, /\.vy-drawer__save\s*\{[^}]*position:\s*sticky/s);
  assert.match(css, /\.vy-drawer__save\s*\{[^}]*min-height:\s*48px/s);
  // Full log pages keep content clear of the dock.
  assert.match(layout, /body:has\(\.m-nav\) main/);
  assert.match(layout, /dock-height, 66px/);
  // Pinned layout contract survives.
  assert.ok(layout.includes('scroll-padding-bottom: calc(var(--dock-height, 66px'));
});

test('2. Log drawers have colours and icons per type', () => {
  const drawers = read('includes/quick_drawers.php');
  const css = read('assets/css/log-sheets.css');

  for (const [icon, accent] of [
    ['calendar-days', 'green'], ['wallet', 'amber'], ['package', 'orange'],
    ['search', 'blue'], ['egg', 'purple'], ['target', 'teal'],
  ]) {
    assert.ok(drawers.includes("'" + icon + "'"), 'missing icon ' + icon);
    assert.ok(css.includes('.vy-drawer--' + accent) || css.includes('.vy-drawer__head--') || accent === 'green', 'missing accent ' + accent);
    assert.ok(css.includes('vy-drawer__badge'), 'icon badge styles');
  }
  assert.match(drawers, /vy-drawer__badge/);
  assert.match(drawers, /data-lucide=/);
  // Log sheet action links are colour-coded too.
  const dock = read('includes/components/floating_nav.php');
  assert.match(dock, /vy-logact--/);
  assert.ok(css.includes('.vy-logact--money'));
});

test('3. Log forms suggest alternatives to typing: chips + datalists', () => {
  const drawers = read('includes/quick_drawers.php');
  const js = read('assets/js/quick-drawers.js');

  // Tap-to-fill chips helper + native datalists on the free-text fields.
  assert.match(drawers, /data-vy-fill=/);
  assert.match(drawers, /vy-chip/);
  assert.ok(drawers.includes('list="vySugAct"'));
  assert.ok(drawers.includes('list="vySugMoney"'));
  assert.ok(drawers.includes('list="vySugScout"'));
  assert.ok(drawers.includes("vySugAct"));
  assert.match(drawers, /datalist/);
  // Suggested values cover common Kenyan farm practice.
  assert.ok(drawers.includes('DAP fertiliser'));
  assert.ok(drawers.includes('Weeding'));
  assert.ok(drawers.includes('Sprayed'));
  // The chip enhancer JS exists alongside the pinned drawer open/close code.
  assert.match(js, /data-vy-fill/);
  assert.ok(js.includes("getElementById('vy-drawer-'"));
  // Pinned money drawer contracts survive.
  assert.ok(drawers.includes('id="vyMoneyCrop"'));
  assert.match(drawers, /name="entry_type" value="sale"/);
  assert.ok(drawers.includes('id="vyActCrop"'));
});

test('4. Accountability: every log drawer shows an attribution receipt', () => {
  const drawers = read('includes/quick_drawers.php');
  const css = read('assets/css/log-sheets.css');

  assert.match(drawers, /vy-receipt/);
  assert.match(drawers, /Saved to your farm records with your name/);
  assert.ok(css.includes('.vy-receipt'));
  // Six drawers, six receipts (activity, money, produce, scout, livestock, objective).
  const receipts = drawers.match(/\$receipt\(/g) || [];
  assert.ok(receipts.length >= 6, 'expected a receipt in every drawer, got ' + receipts.length);
});

test('5. VAYUMA TRIX AI welcomes general questions in both languages', () => {
  const chat = read('frontend/js/ai-chat.js');

  assert.match(chat, /Ask me anything/);
  assert.match(chat, /Uliza chochote/);
  assert.match(chat, /Ask me anything', sub: 'General knowledge/);
  // Placeholder already open-ended; still present.
  assert.ok(chat.includes('Ask VAYUMA anything'));
});

test('6. TiDB sync scripts: copy-paste schema sync covering every session change', () => {
  const core = read('database/TIDB_SYNC_2026-12-10.sql');
  const seed = read('database/TIDB_SYNC_2026-12-10_admin_units_seed.sql');

  for (const tok of [
    'otp_codes', 'administrative_units', 'agro_knowledge_records',
    'farm_notifications', 'farm_calendar_events', 'farm_event_reminders',
    'soil_test_records', 'onboarding_record_events',
  ]) {
    assert.ok(core.includes(tok), 'core sync missing ' + tok);
  }
  // Session-specific changes since the claim-accounts rework.
  assert.ok(core.includes('action_url'));
  assert.ok(core.includes('agenda_reminder') || core.includes("ai_alert"));
  assert.ok(core.includes('kalro'));
  assert.ok(core.includes('61'));
  // Idempotent + verification guidance.
  assert.ok(core.includes('CREATE TABLE IF NOT EXISTS'));
  assert.ok(core.includes('VERIFICATION'));
  assert.ok(core.includes('safe to re-run'));
  // Companion ward seed carries the full location catalogue.
  assert.ok(seed.includes('Mombasa'));
  assert.ok(seed.includes('INSERT INTO administrative_units'));
});
