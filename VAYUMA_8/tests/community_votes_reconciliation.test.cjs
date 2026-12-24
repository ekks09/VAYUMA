'use strict';
/*
 * Community vote-schema reconciliation: the migration chain must converge.
 *
 * 020_community_social_decoupled.sql created community_post_votes (post_key keyed);
 * community/000_drop_legacy.sql and community/2026_12_14_full_rebuild.sql then dropped it
 * and nothing recreated it, while api/community/vote.php kept writing it. This suite is the
 * guard that the chain now ends with the table present, that community/003 actually restores
 * the shape the endpoints bind, and that the diagnostics name the same identifier in the same
 * case as the SQL.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const app = path.resolve(__dirname, '../vayuma');
const migrationsDir = path.join(app, 'database/migrations');
const restoreFile = path.join(migrationsDir, 'community/003_restore_decoupled_votes.sql');

/** Strip -- comments: the header prose mentions CREATE/DROP and must not parse as DDL. */
const sqlOf = (file) => fs.readFileSync(file, 'utf8').replace(/^\s*--.*$/gm, '').replace(/--[^'\n]*$/gm, '');

/**
 * Replay every .sql under database/migrations/ in the order scripts/auto_migrate.php uses
 * (RecursiveDirectoryIterator + sort() on full paths) and return the set of tables that
 * survive. This is the only way to check convergence without a live database.
 */
function simulatedSchema() {
  const walk = (dir) => fs.readdirSync(dir, { withFileTypes: true }).flatMap((e) => (
    e.isDirectory() ? walk(path.join(dir, e.name)) : (e.name.endsWith('.sql') ? [path.join(dir, e.name)] : [])
  ));
  const files = walk(migrationsDir).sort();
  assert.ok(files.length > 50, `found ${files.length} migration files — the scan is broken`);
  const tables = new Map();
  const history = [];
  for (const file of files) {
    const sql = sqlOf(file);
    // One pass in statement order. Two separate CREATE and DROP passes would let a file's
    // drops overwrite its own later creates: 2026_12_14_full_rebuild.sql drops the tables at
    // the top and recreates them underneath, and a split scan "proved" community_posts was
    // missing from a schema that in fact has it.
    for (const m of sql.matchAll(/\b(CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|DROP\s+TABLE(?:\s+IF\s+EXISTS)?)\s+`?([a-z0-9_]+)`?/gi)) {
      const action = /drop/i.test(m[1]) ? 'drop' : 'create';
      const table = m[2].toLowerCase();
      if (action === 'create') {
        if (!tables.has(table)) tables.set(table, file);
      } else {
        tables.delete(table);
      }
      history.push([action, table, file]);
    }
  }
  return { tables, history, files };
}

const VOTES = 'community_post_votes';

test('the migration chain ends with community_post_votes present', () => {
  const { tables, history } = simulatedSchema();
  const touched = history.filter(([, t]) => t === VOTES);
  assert.ok(tables.has(VOTES), `${VOTES} is dropped by ${touched.map(([, , f]) => path.relative(app, f)).join(', ')} and never recreated`);
  const last = touched[touched.length - 1];
  assert.equal(last[0], 'create', 'the final statement touching the table must create it');
  assert.match(path.basename(last[2]), /^003_restore_decoupled_votes\.sql$/, 'restored by the reconciliation migration');
});

test('auto_migrate ordering: the legacy drop runs before the restore, the rebuild never drops again', () => {
  const { files } = simulatedSchema();
  const idx = (rel) => files.findIndex((f) => f.endsWith(path.join(...rel.split('/'))));
  const legacy = idx('database/migrations/community/000_drop_legacy.sql');
  const restore = idx('database/migrations/community/003_restore_decoupled_votes.sql');
  const rebuild = idx('database/migrations/community/2026_12_14_full_rebuild.sql');
  assert.ok(legacy >= 0 && restore >= 0 && rebuild >= 0, 'all three files are discovered');
  assert.ok(legacy < restore, '000_drop_legacy clears the post_id shape before 003 restores the post_key shape');
  assert.ok(restore < rebuild, 'the rebuild sorts after the restore, so it must not drop the table');
  assert.doesNotMatch(sqlOf(path.join(migrationsDir, 'community/2026_12_14_full_rebuild.sql')), /DROP TABLE IF EXISTS community_post_votes/,
    'the rebuild no longer undoes 003 on a fresh host');
});

test('003 is registered in the Admin Setup migration order, after 020', () => {
  const setup = fs.readFileSync(path.join(app, 'lib/setup_databases.php'), 'utf8');
  const at = setup.indexOf("'database/migrations/community/003_restore_decoupled_votes.sql'");
  assert.ok(at > 0, 'the setup path applies 003');
  assert.ok(at > setup.indexOf("'database/migrations/020_community_social_decoupled.sql'"), 'after the file whose table it restores');
  assert.ok(fs.existsSync(restoreFile), 'the file named in the list exists');
});

test('003 restores exactly the columns and keys api/community/vote.php binds', () => {
  const ddl = sqlOf(restoreFile);
  const body = ddl.slice(ddl.indexOf('CREATE TABLE IF NOT EXISTS community_post_votes'), ddl.indexOf('ENGINE=InnoDB', ddl.indexOf('CREATE TABLE IF NOT EXISTS community_post_votes')));
  const columns = [...body.matchAll(/^\s+([a-z_]+)\s+(?:BIGINT|INT|VARCHAR|TINYINT|TIMESTAMP)/gmi)].map((m) => m[1]);
  for (const needed of ['post_key', 'user_id', 'vote', 'client_mutation_id', 'created_at', 'updated_at']) {
    assert.ok(columns.includes(needed), `vote.php writes ${needed} but 003 does not create it`);
  }
  // The INSERT column list from the endpoint must be a subset of the restored shape.
  const vote = fs.readFileSync(path.join(app, 'api/community/vote.php'), 'utf8');
  const insert = vote.match(/INSERT INTO community_post_votes \(([^)]+)\)/);
  assert.ok(insert, 'vote.php still inserts into community_post_votes');
  for (const col of insert[1].split(',').map((c) => c.trim())) {
    assert.ok(columns.includes(col), `vote.php inserts ${col}, which 003 does not define`);
  }
  // Unique constraints the write path depends on: one vote per member per post, and
  // idempotency scoped to that post.
  assert.match(body, /UNIQUE KEY uq_post_user \(post_key, user_id\)/, 'one vote per member per post');
  assert.match(body, /UNIQUE KEY uq_vote_mutation \(user_id, client_mutation_id, post_key\)/,
    'idempotency key includes post_key, matching the endpoint lookup');
  assert.match(vote, /ON DUPLICATE KEY UPDATE/, 'the endpoint relies on a duplicate-key path, so the unique key is load-bearing');
  assert.match(vote, /WHERE user_id = \? AND client_mutation_id = \? AND post_key = \?/, 'and looks rows up by all three columns');
  // Re-runnable: the backfill must not abort on the keys it is restoring.
  assert.match(ddl, /INSERT IGNORE INTO community_post_votes/, 'the legacy backfill ignores rows the member already has');
  assert.match(ddl, /SELECT COUNT\(\*\) FROM community_post_votes\) AS restored_votes/, 'and ends by reporting how many rows it holds');
  assert.doesNotMatch(ddl, /DELETE FROM community_post_votes/, 'the restore never deletes votes');
});

test('003 is TiDB-safe: no procedures, no delimiters, guarded conditional DDL', () => {
  const ddl = sqlOf(restoreFile);
  assert.doesNotMatch(ddl, /\bDELIMITER\b/i, 'TiDB has no DELIMITER');
  assert.doesNotMatch(ddl, /\bCREATE\s+(PROCEDURE|FUNCTION|TRIGGER|EVENT)\b/i, 'TiDB does not support stored programs');
  assert.doesNotMatch(ddl, /\bCHECK\s*\(/i, 'CHECK constraints are not relied on here');
  assert.doesNotMatch(ddl, /\bALTER TABLE[\s\S]{0,200}\bDROP COLUMN\b/i, 'the restore never destroys a column');
  const guards = [...ddl.matchAll(/SET @vayuma_sql = IF\(/g)];
  const runs = [...ddl.matchAll(/PREPARE vayuma_stmt FROM @vayuma_sql; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;/g)];
  assert.ok(guards.length >= 6, `expected several guarded statements, found ${guards.length}`);
  assert.equal(guards.length, runs.length, 'every guarded statement is prepared, executed and deallocated');
  assert.match(ddl, /INFORMATION_SCHEMA\.TABLES/, 'the legacy backfill is conditional on the source tables existing');
  assert.match(ddl, /INFORMATION_SCHEMA\.STATISTICS/, 'index changes are conditional on the current index shape');
  // Both index-shape counts must be read before any ALTER, because TiDB applies index
  // changes asynchronously and a re-read between DROP and ADD can race.
  const firstAlter = ddl.search(/ALTER TABLE community_post_votes (DROP|ADD) INDEX|ADD UNIQUE KEY uq_vote_mutation/);
  const secondRead = [...ddl.matchAll(/SELECT COUNT\(\*\) FROM \(\n?\s*SELECT INDEX_NAME FROM INFORMATION_SCHEMA\.STATISTICS/g)].length;
  assert.ok(secondRead >= 2, 'the legacy and post-scoped index shapes are both measured up front');
  assert.ok(ddl.indexOf('@vayuma_mutation_wide = (') < firstAlter, 'the wide-index check precedes the first ALTER');
});

test('table names are case-consistent across SQL, schema_guard and health', () => {
  const targets = ['community_post_votes', 'community_post_metrics', 'community_post_bookmarks', 'community_post_comments'];
  const sources = {
    sql: [restoreFile, path.join(migrationsDir, '020_community_social_decoupled.sql'), path.join(migrationsDir, 'community/000_drop_legacy.sql'), path.join(migrationsDir, 'community/2026_12_14_full_rebuild.sql')],
    guard: [path.join(app, 'includes/schema_guard.php')],
    health: [path.join(app, 'health.php')],
    endpoints: [path.join(app, 'api/community/vote.php'), path.join(app, 'api/community/feed.php'), path.join(app, 'lib/community/Feed.php')],
  };
  for (const table of targets) {
    const spellings = new Set();
    for (const group of Object.values(sources)) {
      for (const file of group) {
        for (const m of sqlOf(file).matchAll(new RegExp(`[a-z_]*${table.replace('community_', 'community_[a-z_]*')}[a-z_]*`, 'gi'))) {
          spellings.add(m[0].toLowerCase() === m[0] ? 'lower' : 'mixed:' + m[0]);
        }
      }
    }
    assert.deepEqual([...spellings], ['lower'], `${table} is spelled inconsistently: ${[...spellings].join(', ')}`);
  }
});

test('diagnostics describe the restored expectation, not the pre-drop one', () => {
  const guard = fs.readFileSync(path.join(app, 'includes/schema_guard.php'), 'utf8');
  const health = fs.readFileSync(path.join(app, 'health.php'), 'utf8');
  // Slice each requirement entry out of the map by its key.
  const entry = (key) => {
    const at = guard.indexOf("'" + key + "' => [");
    if (at < 0) return null;
    const rest = guard.slice(at + key.length + 6);
    // Entries are keyed by migration file name, so the next *.sql key ends this one.
    const next = rest.search(/'[\w.]+\.sql' => \[/);
    return next < 0 ? rest : rest.slice(0, next);
  };
  const zeroTwenty = entry('020_community_social_decoupled.sql');
  assert.ok(zeroTwenty, 'schema_guard keeps an 020 entry');
  assert.ok(!/'tables' => \[[^\]]*community_post_votes/.test(zeroTwenty),
    '020 must not demand a table the rebuild chain dropped: the guard would report a migration that was applied as missing');
  const zeroZeroThree = entry('003_restore_decoupled_votes.sql');
  assert.ok(zeroZeroThree, 'schema_guard attributes community_post_votes to 003');
  assert.match(zeroZeroThree, /'tables' => \['community_post_votes'\]/);
  assert.match(zeroZeroThree, /'columns' => \[\s*'community_post_votes' => \[[^\]]*client_mutation_id/,
    'and checks the columns the endpoints bind');
  assert.match(health, /'community_post_votes'/, 'health reports the table again');
  assert.match(health, /'community_post_votes' => \['post_key', 'client_mutation_id', 'updated_at'\]/,
    'health checks its shape, not only its existence');
  assert.match(health, /003_restore_decoupled_votes\.sql/, 'and names the file an operator has to run');
});
