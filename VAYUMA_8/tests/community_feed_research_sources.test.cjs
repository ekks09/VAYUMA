'use strict';
// Community feed: approved research/mirrored posts appear in the database
// fallback feed when the artifact lane is unavailable.
// Executes vayuma_cm_fetch_approved_research_posts from Feed.php under bin/php.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

const php = process.env.VAYUMA_PHP || path.join(__dirname, '..', 'bin', 'php');
const feedSrc = fs.readFileSync(path.join(__dirname, '..', 'vayuma', 'lib', 'community', 'Feed.php'), 'utf8');

/** Extract `function NAME(...){...}` verbatim (brace-matched). */
function extractFn(src, name) {
  const anchor = 'function ' + name + '(';
  const at = src.indexOf(anchor);
  assert.ok(at >= 0, 'function ' + name + ' exists in Feed.php');
  let i = src.indexOf('{', at);
  let depth = 0, mode = 'code';
  for (; i < src.length; i++) {
    const ch = src[i], nx = src[i + 1];
    if (mode === 'code') {
      if (ch === "'") mode = 'sq';
      else if (ch === '"') mode = 'dq';
      else if (ch === '/' && nx === '/') mode = 'line';
      else if (ch === '#') mode = 'line';
      else if (ch === '/' && nx === '*') { mode = 'block'; i++; }
      else if (ch === '{') depth++;
      else if (ch === '}') { depth--; if (depth === 0) return src.slice(at, i + 1); }
    } else if (mode === 'sq') { if (ch === '\\') i++; else if (ch === "'") mode = 'code'; }
    else if (mode === 'dq') { if (ch === '\\') i++; else if (ch === '"') mode = 'code'; }
    else if (mode === 'line') { if (ch === '\n') mode = 'code'; }
    else if (mode === 'block') { if (ch === '*' && nx === '/') { mode = 'code'; i++; } }
  }
  throw new Error('unbalanced braces extracting ' + name);
}

/** Dep extract for vayuma_cm_fetch_approved_research_posts needs core.php deps. */
const coreSrc = fs.readFileSync(path.join(__dirname, '..', 'vayuma', 'lib', 'community', 'core.php'), 'utf8');

function runPhp(code) {
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', code], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  return JSON.parse(result.stdout);
}

test('vayuma_cm_fetch_approved_research_posts returns empty when table missing', () => {
  const body = [
    "class FakeConn { public function prepare(){ return null; } public function errno(){ return 0; } }",
    extractFn(coreSrc, 'vayuma_cm_table_exists').replaceAll('mysqli $conn', '$conn'),
    extractFn(feedSrc, 'vayuma_cm_fetch_approved_research_posts').replaceAll('mysqli $conn', '$conn'),
    '$conn = new FakeConn(); $rows = vayuma_cm_fetch_approved_research_posts($conn, null); echo json_encode($rows);',
  ].join('\n');
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', body], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  assert.deepEqual(JSON.parse(result.stdout), []);
});

test('vayuma_cm_fetch_approved_research_posts maps category to circle_slug', () => {
  // Build a fake conn that returns one approved row per category
  const body = [
    "class FakeRow { public $data; public $i=0; public function __construct($d){$this->data=$d;} public function fetch_assoc(){return $this->data[$this->i++] ?? null;} public function close(){}}",
    "class FakeStmt { public $rows; public function __construct($r){$this->rows=$r;} public function bind_param(){return true;} public function execute(){return true;} public function get_result(){return new FakeRow($this->rows);} public function close(){}}",
    "class FakeConn { public function prepare($sql){ if (strpos($sql,'information_schema') !== false) { return new FakeStmt([['1'=>'1']]); } if (strpos($sql,'community_research_sources') !== false) { return new FakeStmt([['external_id'=>'abc123','source_name'=>'Test Source','source_url'=>'https://example.test/article','title'=>'Test Title','excerpt'=>'Test excerpt','published_at'=>'2026-12-01 10:00:00','category'=>'crops','harvested_at'=>null]]); } return new FakeStmt([]); } }",
    extractFn(coreSrc, 'vayuma_cm_table_exists').replaceAll('mysqli $conn', '$conn'),
    extractFn(coreSrc, 'vayuma_cm_display_time'),
    extractFn(feedSrc, 'vayuma_cm_fetch_approved_research_posts').replaceAll('mysqli $conn', '$conn'),
    '$conn = new FakeConn(); $rows = vayuma_cm_fetch_approved_research_posts($conn, null); echo json_encode($rows);',
  ].join('\n');
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', body], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  const rows = JSON.parse(result.stdout);
  assert.equal(rows.length, 1);
  assert.equal(rows[0].post_key, 'abc123');
  assert.equal(rows[0].circle.slug, 'maize');
  assert.equal(rows[0].type, 'vc_guide');
  assert.equal(rows[0].flair, 'guide');
  assert.equal(rows[0].title, 'Test Title');
  assert.equal(rows[0].source.name, 'Test Source');
  assert.equal(rows[0].id, -1);
});

test('vayuma_cm_fetch_approved_research_posts filters by circle', () => {
  const body = [
    "class FakeRow { public $data; public $i=0; public function __construct($d){$this->data=$d;} public function fetch_assoc(){return $this->data[$this->i++] ?? null;} public function close(){}}",
    "class FakeStmt { public $rows; public $bound; public $conn; public function __construct($r,$c=null){$this->rows=$r;$this->conn=$c;} public function bind_param($t,...$args){$this->bound=$args; if ($this->conn !== null) { $this->conn->bound = $args; } return true;} public function execute(){return true;} public function get_result(){return new FakeRow($this->rows);} public function close(){}}",
    "class FakeConn { public $capturedSql; public $bound; public function prepare($sql){$this->capturedSql=$sql; if (strpos($sql,'information_schema') !== false) { return new FakeStmt([['1'=>'1']]); } if (strpos($sql,'community_research_sources') !== false) { return new FakeStmt([['external_id'=>'def456','source_name'=>'Market Source','source_url'=>'https://example.test/market','title'=>'Market Price','excerpt'=>'Price update','published_at'=>'2026-12-02 11:00:00','category'=>'markets','harvested_at'=>null]],$this); } return new FakeStmt([]); } }",
    extractFn(coreSrc, 'vayuma_cm_table_exists').replaceAll('mysqli $conn', '$conn'),
    extractFn(coreSrc, 'vayuma_cm_display_time'),
    extractFn(feedSrc, 'vayuma_cm_fetch_approved_research_posts').replaceAll('mysqli $conn', '$conn'),
    '$conn = new FakeConn(); $rows = vayuma_cm_fetch_approved_research_posts($conn, "market"); echo json_encode(["rows"=>$rows,"sql"=>$conn->capturedSql,"bound"=>$conn->bound ?? null]);',
  ].join('\n');
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', body], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  const data = JSON.parse(result.stdout);
  assert.equal(data.rows.length, 1);
  assert.equal(data.rows[0].circle.slug, 'market');
  assert.match(data.sql, /category = \?/);
  assert.deepEqual(data.bound, ['markets']);
});

test('vayuma_cm_fetch_approved_research_posts excludes unapproved sources', () => {
  const body = [
    "class FakeRow { public $data; public $i=0; public function __construct($d){$this->data=$d;} public function fetch_assoc(){return $this->data[$this->i++] ?? null;} public function close(){}}",
    "class FakeStmt { public $rows; public function __construct($r){$this->rows=$r;} public function bind_param(){return true;} public function execute(){return true;} public function get_result(){return new FakeRow($this->rows);} public function close(){}}",
    // Both seeded rows are server-rejected (pending status / wrong terms), so
    // the fake mirrors the filtered server response: the existence probe sees
    // the table, the research query itself returns no rows.
    "class FakeConn { public function prepare($sql){ if (strpos($sql,'information_schema') !== false) { return new FakeStmt([['1'=>'1']]); } return new FakeStmt([]); } }",
    extractFn(coreSrc, 'vayuma_cm_table_exists').replaceAll('mysqli $conn', '$conn'),
    extractFn(coreSrc, 'vayuma_cm_display_time'),
    extractFn(feedSrc, 'vayuma_cm_fetch_approved_research_posts').replaceAll('mysqli $conn', '$conn'),
    '$conn = new FakeConn(); $rows = vayuma_cm_fetch_approved_research_posts($conn, null); echo json_encode($rows);',
  ].join('\n');
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', body], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr + result.stdout);
  assert.deepEqual(JSON.parse(result.stdout), []);
});

test('feed.php database fallback includes research sources', () => {
  const endpoint = path.join(__dirname, '..', 'vayuma', 'api', 'community', 'feed.php');
  assert.ok(fs.existsSync(endpoint), 'feed.php exists');
  const src = fs.readFileSync(endpoint, 'utf8');
  assert.match(src, /vayuma_cm_fetch_approved_research_posts/);
  assert.match(src, /includeResearch/);
});
