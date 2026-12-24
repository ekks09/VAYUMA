'use strict';
/*
 * Community feed/vote degradation when the decoupled post_key tables are absent.
 *
 * Why this exists (2026-12-24 reconciliation):
 *   - database/migrations/020_community_social_decoupled.sql created
 *     community_post_metrics / community_post_votes / community_post_bookmarks keyed by
 *     post_key. database/migrations/community/000_drop_legacy.sql and
 *     community/2026_12_14_full_rebuild.sql then DROP community_post_votes and nothing
 *     recreates it, so a host can be missing exactly that one table.
 *   - api/community/feed.php and api/community/vote.php prepared those queries and called
 *     bind_param() on the result without a null check. mysqli::prepare() returns false for a
 *     missing table, so bind_param() became "Error: Call to a member of function bind_param()
 *     on false" — an HTML 500. In feed.php the votes lookup sits inside `if ($uid > 0)`, so
 *     logged-out members got a feed while signed-in members got a blank error state; in
 *     vote.php the unguarded read ran on every vote.
 *
 * These tests execute the guarded helpers against a fake mysqli rather than grepping for
 * code shape, for both database states (table present / table absent), and assert JSON-safe
 * degradation instead of a fatal error.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const app = path.resolve(__dirname, '../vayuma');
const php = process.env.VAYUMA_PHP || path.resolve(__dirname, '../bin/php');

/** Slice one top-level function out of a PHP file, brace-balanced. */
function phpFunction(file, name) {
  const src = fs.readFileSync(path.join(app, file), 'utf8');
  const start = src.indexOf('function ' + name + '(');
  assert.ok(start >= 0, `${file} defines ${name}()`);
  let depth = 0;
  let seen = false;
  for (let i = src.indexOf('{', start); i < src.length; i++) {
    if (src[i] === '{') { depth++; seen = true; }
    else if (src[i] === '}') { depth--; }
    if (seen && depth === 0) return src.slice(start, i + 1);
  }
  throw new Error(`unterminated function ${name} in ${file}`);
}

// mysqli doubles. `tables` is what information_schema reports; `failPrepareFor` and
// `throwFor` name query substrings that misbehave, to reproduce a driver-level fault.
const DOUBLES = `
class FakeResult extends mysqli_result {
  private int $i = 0;
  public function __construct(private array $rows = []) {}
  public function fetch_assoc(): ?array { return $this->rows[$this->i++] ?? null; }
}
class FakeStmt extends mysqli_stmt {
  private array $bound = [];
  private string $types = '';
  private array $rows = [];
  public function __construct(private $handler) {}
  public function bind_param(string $types, mixed &...$vars): bool {
    $this->types = $types; $this->bound = array_values($vars); return true;
  }
  public function execute(?array $params = null): bool {
    $r = ($this->handler)($this->types, $this->bound);
    $this->rows = is_array($r) ? $r : [];
    return true;
  }
  public function get_result(): mysqli_result|false { return new FakeResult($this->rows); }
  #[\\ReturnTypeWillChange] public function close() { return true; }
}
class FakeDb extends mysqli {
  public function __construct(
    public array $tables = [],
    public array $failPrepareFor = [],
    public array $throwFor = []
  ) {}
  private function handler(string $sql): callable {
    foreach ($this->throwFor as $needle) {
      if (str_contains($sql, $needle)) {
        return static function (): never { throw new RuntimeException('simulated driver failure on ' . $needle); };
      }
    }
    return static function (string $types, array $bound) use ($sql): array {
      if (str_contains($sql, 'information_schema.tables')) {
        return in_array((string)($bound[0] ?? ''), $GLOBALS['fakeTables'], true) ? [['1' => '1']] : [];
      }
      foreach ($GLOBALS['fakeRows'] as $needle => $rows) {
        if (str_contains($sql, (string)$needle)) return $rows;
      }
      return [];
    };
  }
  public function prepare(string $query): mysqli_stmt|false {
    foreach ($this->failPrepareFor as $needle) {
      if (str_contains($query, $needle)) return false;
    }
    // Faithful to the real driver: preparing a statement that references a table the
    // schema does not have returns false. Without this the double cannot reproduce the
    // shipped fault at all, and the guard would be tested against a fake that never fails.
    $tokens = preg_split('/[^a-z_]+/i', $query) ?: [];
    $referenced = [];
    for ($i = 0; $i < count($tokens) - 1; $i++) {
      $keyword = strtoupper($tokens[$i]);
      if ($keyword === 'FROM' || $keyword === 'INTO' || $keyword === 'UPDATE') {
        $candidate = strtolower($tokens[$i + 1]);
        if ($candidate !== 'information_schema') $referenced[] = $candidate;
      }
    }
    foreach ($referenced as $table) {
      if (!in_array($table, $GLOBALS['fakeTables'], true)) return false;
    }
    return new FakeStmt($this->handler($query));
  }
}
$GLOBALS['fakeTables'] = [];
$GLOBALS['fakeRows'] = [];
`;

/**
 * Run one scenario in its own PHP process.
 *
 * A fresh process matters: lib/community/core.php caches vayuma_cm_table_exists() results in
 * a static, so a single process reporting several table states would mask the very failure
 * these tests are about.
 */
function run(scenario) {
  const harness = [
    DOUBLES,
    'mysqli_report(MYSQLI_REPORT_OFF);',
    // lib/community/core.php is not required: it pulls config/db.php, which opens a real
    // connection. The one helper these endpoints rely on is lifted out instead.
    phpFunction('lib/community/core.php', 'vayuma_cm_table_exists'),
    phpFunction('api/community/feed.php', 'vayuma_cm_feed_social_rows'),
    phpFunction('api/community/vote.php', 'vayuma_cm_vote_store_available'),
    `$GLOBALS['fakeTables'] = ${JSON.stringify(scenario.tables)};`,
    // Rows are handed over as JSON and decoded in PHP: JSON object syntax is not a
    // valid PHP array literal, and these fixtures are nested key/value maps.
    `$GLOBALS['fakeRows'] = json_decode(${JSON.stringify(JSON.stringify(scenario.rows || {}))}, true) ?: [];`,
    `$conn = new FakeDb(${JSON.stringify(scenario.tables)}, ${JSON.stringify(scenario.failPrepareFor || [])}, ${JSON.stringify(scenario.throwFor || [])});`,
    '[$metrics, $votes, $bookmarks] = vayuma_cm_feed_social_rows($conn, ["k1", "k2"], ' + (scenario.uid ?? 7) + ');',
    'echo json_encode([',
    '  "metrics" => $metrics, "votes" => $votes, "bookmarks" => $bookmarks,',
    '  "store" => vayuma_cm_vote_store_available($conn),',
    ']);',
  ].join('\n');
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', harness], { encoding: 'utf8', timeout: 40000 });
  return result;
}

/** An empty PHP array serialises as [] not {}, so compare by keys. */
function assertEmptyMap(value, label) {
  assert.deepEqual(Object.keys(value), [], `${label}: expected an empty map, got ${JSON.stringify(value)}`);
}

/** Assert the run degraded instead of dying, and hand back its JSON. */
function okJson(result, label) {
  assert.equal(result.status, 0, `${label}: process exited ${result.status}\n${result.stderr}`);
  assert.doesNotMatch(result.stderr || '', /Fatal error/i, `${label}: fatal error leaked: ${result.stderr}`);
  assert.doesNotMatch(result.stdout, /Fatal error|Uncaught/i, `${label}: fatal text in body`);
  const parsed = JSON.parse(result.stdout);
  assert.equal(typeof parsed, 'object', `${label}: body is a JSON object`);
  return parsed;
}

const ROWS_BY_NEEDLE = {
  'SELECT post_key, upvotes, downvotes': [
    { post_key: 'k1', upvotes: 5, downvotes: 2, score: 3, comment_count: 7 },
    { post_key: 'k2', upvotes: 1, downvotes: 0, score: 1, comment_count: 0 },
  ],
  'SELECT post_key, vote FROM community_post_votes': [{ post_key: 'k1', vote: 1 }],
  'SELECT post_key FROM community_post_bookmarks': [{ post_key: 'k2' }],
};
const ALL_TABLES = ['community_post_metrics', 'community_post_votes', 'community_post_bookmarks'];

test('feed: signed-in member gets metrics, votes and bookmarks when every table exists', () => {
  const body = okJson(run({ tables: ALL_TABLES, rows: ROWS_BY_NEEDLE, uid: 7 }), 'all present');
  assert.equal(body.store, null, 'vote store reports itself available');
  assert.equal(body.metrics.k1.score, 3);
  assert.equal(body.metrics.k2.comment_count, 0);
  assert.deepEqual(body.votes, { k1: 1 }, 'the viewer vote is attached');
  assert.deepEqual(body.bookmarks, { k2: true }, 'the viewer bookmark is attached');
});

test('feed: a host missing community_post_votes still renders, with no fatal error', () => {
  // This is the shipped-state reproduction: the rebuild migration dropped the table, so
  // information_schema reports it absent while the other two still resolve.
  const tables = ['community_post_metrics', 'community_post_bookmarks'];
  const body = okJson(run({ tables, rows: ROWS_BY_NEEDLE, uid: 7 }), 'votes table missing');
  assertEmptyMap(body.votes, 'viewer votes degrade to empty')
  assert.equal(body.metrics.k1.score, 3, 'metrics still served — the page is a feed, not an error');
  assert.deepEqual(body.bookmarks, { k2: true }, 'bookmarks still served');
  assert.equal(body.store, 'community_post_votes', 'vote.php names the missing table instead of dying');
});

test('feed: prepare() returning false is null-checked before bind_param()', () => {
  // Reproduce the exact fatal: the table probe succeeds but the SELECT cannot be prepared.
  const body = okJson(run({
    tables: ALL_TABLES,
    rows: ROWS_BY_NEEDLE,
    failPrepareFor: ['FROM community_post_votes'],
    uid: 7,
  }), 'prepare false');
  assertEmptyMap(body.votes, 'no bind_param() on false')
  assert.equal(body.metrics.k1.upvotes, 5, 'other lookups unaffected');
});

test('feed: a throwing driver lookup is caught per table', () => {
  const body = okJson(run({
    tables: ALL_TABLES,
    rows: ROWS_BY_NEEDLE,
    throwFor: ['FROM community_post_bookmarks'],
    uid: 7,
  }), 'throwing lookup');
  assertEmptyMap(body.bookmarks, 'failed lookup yields empty')
  assert.equal(body.metrics.k1.downvotes, 2, 'feed survives a partial failure');
  assert.deepEqual(body.votes, { k1: 1 });
});

test('feed: every table absent still returns a feed-shaped result for a logged-in member', () => {
  const body = okJson(run({ tables: [], rows: {}, uid: 7 }), 'no decoupled tables');
  assertEmptyMap(body.metrics, 'metrics')
  assertEmptyMap(body.votes, 'votes')
  assertEmptyMap(body.bookmarks, 'bookmarks')
  assert.equal(body.store, 'community_post_votes', 'vote.php reports the first missing table by name');
});

test('feed: an anonymous visitor skips the per-viewer lookups entirely', () => {
  const body = okJson(run({ tables: ['community_post_metrics'], rows: ROWS_BY_NEEDLE, uid: 0 }), 'anonymous');
  assert.equal(body.metrics.k1.score, 3);
  assertEmptyMap(body.votes, 'votes')
  assertEmptyMap(body.bookmarks, 'bookmarks')
});

test('vote: store availability distinguishes metrics-missing from votes-missing', () => {
  const missingVotes = okJson(run({ tables: ['community_post_metrics', 'community_post_bookmarks'], rows: ROWS_BY_NEEDLE }), 'votes missing');
  assert.equal(missingVotes.store, 'community_post_votes');
  const missingMetrics = okJson(run({ tables: ['community_post_votes', 'community_post_bookmarks'], rows: ROWS_BY_NEEDLE }), 'metrics missing');
  assert.equal(missingMetrics.store, 'community_post_metrics', 'the metrics counter is equally load-bearing for a vote');
});

test('vote: a 503 JSON envelope, not an HTML 500, and never queued as if offline', () => {
  const feed = fs.readFileSync(path.join(app, 'api/community/feed.php'), 'utf8');
  const vote = fs.readFileSync(path.join(app, 'api/community/vote.php'), 'utf8');
  const js = fs.readFileSync(path.join(app, 'assets/js/community.js'), 'utf8');
  const start = vote.indexOf('function vayuma_cm_vote_store_available(');
  const gate = vote.slice(vote.indexOf('$missingStore = vayuma_cm_vote_store_available($conn);'), start);
  assert.match(gate, /vayuma_cm_fail\('server'/, 'unavailable storage answers as "server", not "offline"');
  assert.match(gate, /503/, 'and with a retry-later status, not a 500');
  // outboxFlush() stops at the first failure and requeues everything, so a permanently
  // unavailable table must not look like a transient network blip.
  const push = js.slice(js.indexOf('function outboxPush('), js.indexOf('async function outboxFlush('));
  const flush = js.slice(js.indexOf('async function outboxFlush('), js.indexOf("window.addEventListener('online'"));
  assert.ok(push && flush, 'outbox helpers still present');
  assert.match(flush, /retry\.push\(\.\.\.eligible\.slice\(index\)\)/, 'a kept failure requeues the whole backlog');
  assert.match(js, /error\.code === 'offline'\)\s*\{\s*keepPendingLocally\(\); return;/,
    'only an explicit offline code keeps a vote pending locally');
  assert.ok(!/vayuma_cm_fail\('offline'/.test(vote), 'vote.php never claims a storage fault is a network fault');
  assert.match(feed, /\[\$metrics, \$userVotes, \$userBookmarks\] = vayuma_cm_feed_social_rows\(\$conn, \$postKeys, \$uid\);/,
    'feed routes all three lookups through the guarded helper');
});

test('the fake reproduces the shipped fault: unguarded bind_param() on a missing table is fatal', () => {
  // The lookups exactly as they ran before this fix (api/community/feed.php, 2026-12-23).
  // Pinned here so the double cannot silently become permissive and turn tests 2-5 green
  // against a fake that never fails.
  const unpatched = `
    mysqli_report(MYSQLI_REPORT_OFF);
    ${DOUBLES}
    $GLOBALS['fakeTables'] = ['community_post_metrics', 'community_post_bookmarks'];
    $GLOBALS['fakeRows'] = json_decode(${JSON.stringify(JSON.stringify(ROWS_BY_NEEDLE))}, true) ?: [];
    $conn = new FakeDb($GLOBALS['fakeTables'], [], []);
    $postKeys = ['k1', 'k2'];
    $uid = 7;
    $keyList = implode(',', array_fill(0, count($postKeys), '?'));
    $userVotes = [];
    $stmt = $conn->prepare("SELECT post_key, vote FROM community_post_votes WHERE user_id = ? AND post_key IN ($keyList)");
    $stmt->bind_param('i' . str_repeat('s', count($postKeys)), $uid, ...$postKeys);
    echo 'NOT REACHED';
  `;
  const result = spawnSync(php, ['-d', 'display_errors=1', '-r', unpatched], { encoding: 'utf8', timeout: 40000 });
  const combined = (result.stdout || '') + (result.stderr || '');
  assert.match(combined, /bind_param\(\) on false|Uncaught Error/i,
    'the double must reproduce "Call to a member function bind_param() on false"');
  assert.doesNotMatch(combined, /NOT REACHED/, 'execution stops before any output');
  assert.ok(!/^[[{]/.test(result.stdout.trim()), 'and the body it leaves is not JSON');
});
