#!/usr/bin/env node
/**
 * VAYUMA — notification type parity (Phase D, 2026-12-22).
 *
 * farm_notifications.type is an ENUM and every writer uses INSERT IGNORE, so a type
 * the schema does not declare is not an error — the row simply never appears. That is
 * how a farmer's approval, a buyer's RFQ and a price digest all vanished without a
 * trace. The three sets below must agree, and they must still agree after the whole
 * migration chain has been replayed in the order scripts/auto_migrate.php uses.
 *
 *   1. $allowed in lib/farm_notifications.php          — what PHP will write
 *   2. the effective ENUM after all migrations run     — what the schema keeps
 *   3. the type keys routed by lib/notification_center.php — what a member can open
 *
 * Runs offline: this reads and parses source, it never touches a database.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '../vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

/* --------------------------------------------------- the three declarations */

const lib = read('lib/farm_notifications.php');
const allowBlock = lib.slice(lib.indexOf('$allowed = ['), lib.indexOf('];', lib.indexOf('$allowed = [')));
const allowed = [...allowBlock.matchAll(/'([a-z_]+)'/g)].map((m) => m[1]);

test('the allow-list is a real list, not a silent regex miss', () => {
  assert.ok(allowed.length >= 26, `expected the full allow-list, parsed ${allowed.length}`);
  assert.equal(new Set(allowed).size, allowed.length, 'no duplicate type in $allowed');
});

/** Every `MODIFY COLUMN type ENUM(...)` / CREATE-TABLE enum that names the column. */
function declaredEnums(file) {
  const sql = read(path.join('database/migrations', file));
  const out = [];
  for (const m of sql.matchAll(/MODIFY COLUMN type ENUM\((.*?)\)\s*(?:NOT NULL)?/gs)) {
    out.push([...m[1].matchAll(/''([a-z_]+)''|'([a-z_]+)'/g)].map((v) => v[1] || v[2]));
  }
  for (const m of sql.matchAll(/CREATE TABLE[^;]*?farm_notifications[\s\S]*?`?type`?\s+ENUM\(([^)]*)\)/gi)) {
    out.push([...m[1].matchAll(/'([a-z_]+)'/g)].map((v) => v[1]));
  }
  return out;
}

test('allow-listed types exist in the schema (no INSERT IGNORE silent drop)', () => {
  const declared = new Set();
  for (const file of fs.readdirSync(path.join(root, 'database/migrations')).filter((f) => f.endsWith('.sql'))) {
    for (const list of declaredEnums(file)) for (const t of list) declared.add(t);
  }
  assert.ok(declared.size >= 28, 'parsed the schema enums: ' + declared.size);
  assert.deepEqual(allowed.filter((t) => !declared.has(t)), [],
    'these PHP types have no ENUM declaration anywhere and would be dropped silently');
});

test('the migration chain ENDS with a schema that holds every allow-listed type', () => {
  // scripts/auto_migrate.php: sort($sqlFiles) then apply. A MODIFY replaces the whole
  // column definition, so the LAST declaration in that order is the one that survives —
  // an earlier widening is undone by a later narrower MODIFY (2026-12-22: this is exactly
  // why the parity migration is named zz_…).
  const files = fs.readdirSync(path.join(root, 'database/migrations'))
    .filter((f) => f.endsWith('.sql')).sort();
  let effective = null, declaredBy = null;
  for (const file of files) for (const list of declaredEnums(file)) { effective = list; declaredBy = file; }
  assert.ok(effective, 'no farm_notifications.type declaration found at all');
  const missing = allowed.filter((t) => !effective.includes(t));
  assert.deepEqual(missing, [],
    `after ${declaredBy} (last in application order) the ENUM is missing: ${missing.join(', ')}`);
});

/* ------------------------------------------------------- writer ↔ allow-list */

test('every producer type the app pushes is allow-listed', () => {
  // Push sites pass the type as a string literal, often one call further down
  // (vayuma_notification_push($conn, $id, 'setup_complete', …)).
  const produced = new Set();
  const walk = (dir) => fs.readdirSync(path.join(root, dir), { withFileTypes: true }).forEach((e) => {
    const rel = path.join(dir, e.name);
    if (e.isDirectory()) { if (!['vendor', 'node_modules', '.git'].includes(e.name)) walk(rel); return; }
    if (!e.name.endsWith('.php') || e.name.startsWith('probe_')) return;
    const src = read(rel);
    if (!/vayuma_notification_push\s*\(/.test(src)) return;
    for (const m of src.matchAll(/vayuma_notification_push\s*\(\s*\$[a-zA-Z_]+\s*,[^,]+,\s*'([a-z_]+)'/g)) produced.add(m[1]);
    // helpers that receive a type and forward it: capture the literals they document
    for (const m of src.matchAll(/'type'\s*=>\s*'([a-z_]+)'/g)) produced.add(m[1]);
  });
  walk('.');
  // 'type' => is also used inside media, bulletin and payload arrays, so those
  // vocabulary words are excluded; anything else that looks like a notification type
  // must be allow-listed, because vayuma_notification_push() refuses it in silence.
  const knownNonNotification = new Set(['text', 'image', 'video', 'normal', 'high', 'urgent', 'crop', 'livestock',
    'image_url', 'audio', 'link', 'file', 'url']);
  const unallowlisted = [...produced].filter((t) => !allowed.includes(t) && !knownNonNotification.has(t));
  assert.ok(produced.size >= 12, `expected to find producer literals, found ${produced.size}`);
  assert.deepEqual(unallowlisted, [], 'these types are written against the notification API but $allowed rejects them');
});

/* ---------------------------------------------------- centre routing coverage */

test('every allow-listed type has a category and a destination in the centre', () => {
  const nc = read('lib/notification_center.php');
  const categoryBlock = nc.slice(nc.indexOf('function vayuma_nc_category'), nc.indexOf('function vayuma_nc_destination'));
  const destinationBlock = nc.slice(nc.indexOf('function vayuma_nc_destination'), nc.indexOf('function vayuma_nc_destination') + 9000);
  const orphanCategory = allowed.filter((t) => !categoryBlock.includes(`'${t}'`));
  assert.deepEqual(orphanCategory, [], 'these types would render under a default category');
  // Calendar-driven types resolve through activity_id / recommendation_id rather than a
  // type key (vayuma_nc_destination prefers the row's own ids, which is more precise);
  // the layered fallbacks below guarantee no notification can render a dead link.
  const resolvedById = ['activity_due_soon', 'activity_due_today', 'activity_overdue', 'schedule_change', 'operational_reminder'];
  const orphanDestination = allowed.filter((t) => !destinationBlock.includes(`'${t}'`) && !resolvedById.includes(t));
  assert.deepEqual(orphanDestination, [], 'these types would open a notification with no destination');
  assert.match(destinationBlock, /\$n\['activity_id'\]/, 'activity types resolve to their own activity');
  assert.ok(destinationBlock.includes("return ['notifications.php', 'nc_act_default'];"),
    'an unknown type still opens the inbox instead of nowhere');
});

test('the reminder-hour gate lists the types that may wait for the farmer\'s hour', () => {
  const gate = lib.slice(lib.indexOf('$scheduled = ['), lib.indexOf('$scheduled = [') + 600);
  for (const t of ['daily_checklist', 'agenda_reminder', 'setup_reminder', 'price_shift', 'marketplace_bulletin']) {
    assert.ok(gate.includes(`'${t}'`), `${t} is a digest-style reminder and must honour daily_reminder_time`);
  }
  assert.ok(lib.includes('Africa/Nairobi'), 'the comparison is done in the farmer\'s own day, not UTC');
});

/* -------------------------------------------------------------- migration form */

test('the parity migration is guarded, lossless and applied last', () => {
  const sql = read('database/migrations/zz_notification_type_parity.sql');
  assert.ok(sql.includes('information_schema'), 'must not fail on a host where the table is absent');
  assert.ok(/COLUMN_TYPE\s*<>/.test(sql), 'only ALTERs when the column actually differs (idempotent)');
  assert.equal(/\bDROP\b/i.test(sql), false, 'never drops a column, index or value');
  // Widening only: every value any other file declares must survive in the target.
  const target = declaredEnums('zz_notification_type_parity.sql').flat();
  for (const file of fs.readdirSync(path.join(root, 'database/migrations')).filter((f) => f.endsWith('.sql'))) {
    if (file === 'zz_notification_type_parity.sql') continue;
    for (const list of declaredEnums(file)) {
      const lost = list.filter((t) => !target.includes(t));
      assert.deepEqual(lost, [], `${file} declares types the parity target would truncate: ${lost.join(', ')}`);
    }
  }
  assert.equal(filesSortedLast(), true, 'zz_notification_type_parity.sql must sort last among .sql migrations');
});

function filesSortedLast() {
  const files = fs.readdirSync(path.join(root, 'database/migrations')).filter((f) => f.endsWith('.sql')).sort();
  return files[files.length - 1] === 'zz_notification_type_parity.sql';
}

test('the install guide lists the parity migration and states why it is last', () => {
  const guide = fs.readFileSync(path.join(root, 'VAYUMA_MASTER_INSTALL.md'), 'utf8');
  assert.ok(guide.includes('zz_notification_type_parity.sql'), 'a host that never runs it keeps dropping notifications');
  assert.match(guide, /Applied LAST on purpose/);
});
