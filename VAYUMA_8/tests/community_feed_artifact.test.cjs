'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {spawnSync} = require('node:child_process');

const php = process.env.VAYUMA_PHP || path.resolve(__dirname, '../bin/php');
const endpoint = path.resolve(__dirname, '../vayuma/api/community/feed.php');
const repoRoot = path.resolve(__dirname, '../..');
const refresh = path.join(repoRoot, 'scripts/community_seed_pipeline/refresh_feed.py');
const sourceFixture = path.join(repoRoot, 'scripts/community_seed_pipeline/fixtures/community_feed_fixture.jsonl');
const canonicalArtifact = path.resolve(__dirname, '../vayuma/assets/community-feed/community_feed_current.json');
const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'vayuma-feed-artifact-'));
function write(name, value) {
  const file = path.join(dir, name);
  fs.writeFileSync(file, typeof value === 'string' ? value : JSON.stringify(value));
  return file;
}
function request(file) {
  const setup = `putenv('VAYUMA_COMMUNITY_FEED_ARTIFACT_TEST=1'); putenv('VAYUMA_COMMUNITY_FEED_ARTIFACT_TEST_PATH=' . ${JSON.stringify(file)}); require ${JSON.stringify(endpoint)};`;
  const result = spawnSync(php, ['-r', setup], {encoding: 'utf8'});
  assert.equal(result.status, 0, result.stderr || 'PHP feed endpoint exited unsuccessfully');
  return {body: JSON.parse(result.stdout), diagnostics: result.stderr};
}

test('pipeline fixture artifact loads into the PHP feed schema; empty, missing and invalid stay distinct', {concurrency: false}, () => {
  try {
    const publish = spawnSync('python3', [refresh, '--fixture', '--input', sourceFixture,
      '--limit', '3', '--pool-target', '3', '--min-posts', '3'], {cwd: repoRoot, encoding: 'utf8'});
    assert.equal(publish.status, 0, publish.stderr || publish.stdout);
    const generated = JSON.parse(fs.readFileSync(canonicalArtifact, 'utf8'));
    assert.equal(generated.count, 3);
    assert.equal(generated.pool_meta.content_origin, 'fixture_only');
    assert.equal(generated.pool_meta.source_health.live_fetch_performed, false);
    const endpointResult = request(canonicalArtifact);
    const endpointResponse = endpointResult.body;
    assert.match(endpointResult.diagnostics, /HTTP_STATUS=200/);
    assert.equal(endpointResponse.ok, true);
    assert.equal(endpointResponse.data.count, 3);
    assert.ok(endpointResponse.data.posts.every(post => /^0{63}[1-3]$/.test(post.post_key)));

    const fixture = write('fixture.json', {
      count: 1,
      pool_meta: {cursor_version: 'fixture-v1'},
      posts: [{post_key: 'a'.repeat(64), title: 'Local fixture post', body_paragraphs: ['A validated fixture row.']}],
    });
    const loaded = request(fixture);
    assert.match(loaded.diagnostics, /HTTP_STATUS=200/);
    assert.equal(loaded.body.ok, true);
    assert.equal(loaded.body.data.posts.length, 1);
    assert.equal(loaded.body.data.posts[0].post_key, 'a'.repeat(64));
    assert.equal(loaded.body.data.pool_version, 'fixture-v1');

    const empty = request(write('empty.json', {count: 0, posts: []}));
    assert.match(empty.diagnostics, /HTTP_STATUS=200/);
    assert.equal(empty.body.ok, true);
    assert.deepEqual(empty.body.data.posts, []);
    assert.equal(empty.body.data.count, 0);

    const malformed = request(write('malformed.json', '{not-json'));
    assert.match(malformed.diagnostics, /HTTP_STATUS=503/);
    assert.equal(malformed.body.ok, false);
    assert.equal(malformed.body.error.code, 'server');

    const invalidRow = request(write('invalid-row.json', {posts: [{title: 'missing key'}]}));
    assert.match(invalidRow.diagnostics, /HTTP_STATUS=503/);
    assert.equal(invalidRow.body.ok, false);
    assert.equal(invalidRow.body.error.code, 'server');

    const missing = request(path.join(dir, 'missing.json'));
    assert.match(missing.diagnostics, /HTTP_STATUS=503/);
    assert.equal(missing.body.ok, false);
    assert.equal(missing.body.error.code, 'migrate');
  } finally {
    fs.rmSync(dir, {recursive: true, force: true});
  }
});
