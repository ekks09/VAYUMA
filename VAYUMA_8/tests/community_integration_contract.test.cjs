'use strict';
/**
 * Community integration contracts (Priority 3 + 5).
 *
 * External publisher updates must appear inside the EXISTING Community feed
 * with stable deterministic IDs, while imported article content is never
 * stored in the database — only interaction metadata keyed by post_key.
 * These are static contracts; behavioural coverage lives in
 * community_phase1_feed / community_feed_interaction / community_archive_paging
 * / community_production_incident and the pipeline suite.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..');
const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8');

test('external posts flow through the existing feed API with origin metadata', () => {
  const feed = read('VAYUMA_8/vayuma/api/community/feed.php');
  assert.ok(feed.includes('vayuma_cm_load_feed_artifact'),
    'external updates load through the existing artifact loader');
  assert.ok(feed.includes("'source_id'"), 'origin source id emitted');
  assert.ok(feed.includes("'source_name'"), 'origin publisher name emitted');
  assert.ok(feed.includes("'source_type'"), 'origin type emitted');
  assert.ok(feed.includes("'source_license_tier'"), 'licence/attribution emitted');
  assert.ok(feed.includes('strip_external_links_php'),
    'external HTML stripped before emission');
  assert.ok(feed.includes("'source_name'") && feed.includes("'author'"),
    'origin distinction: external byline fields vs farmer author fields both emitted');
  assert.ok(feed.includes("'desk_label'"), 'desk/category label emitted for external posts');
});

test('Me and Following views never contain external publisher posts', () => {
  const feed = read('VAYUMA_8/vayuma/api/community/feed.php');
  assert.ok(feed.includes("|| $requestedTab === 'following'"),
    'following tab routes to the database feed (farmer graph only)');
  assert.ok(feed.includes("|| $requestedTab === 'me'"),
    'me tab routes to the database feed — external posts are never the farmer\'s own');
  // Farmer/external merge only happens on the artifact discovery lane, after
  // the DB-feed early return for me/following.
  const meIdx = feed.indexOf("$requestedTab === 'me'");
  const mergeIdx = feed.indexOf('// --- Farmer posts are first-class');
  assert.ok(meIdx > -1 && mergeIdx > -1 && meIdx < mergeIdx,
    'DB-only tabs are decided before the external merge lane');
});

test('imported article content is never written to the database', () => {
  const feed = read('VAYUMA_8/vayuma/api/community/feed.php');
  assert.ok(!feed.includes('INSERT INTO community_posts'),
    'feed endpoint must not persist external articles as posts');
  assert.ok(!feed.includes('UPDATE community_posts'),
    'feed endpoint must not mutate post rows for external content');
  // Interaction/exposure metadata writes are allowed and keyed by post_key.
  assert.ok(feed.includes('community_feed_exposure'),
    'exposure tracking persists interaction metadata by post_key');

  const vote = read('VAYUMA_8/vayuma/api/community/vote.php');
  assert.ok(!vote.includes('INSERT INTO community_posts'),
    'voting must not create database rows for artifact-backed posts');
  assert.ok(vote.includes('community_post_votes'),
    'vote persisted in the post_key-keyed interaction table');
  assert.ok(vote.includes('community_post_metrics'),
    'metrics aggregated in the post_key-keyed metrics table');
  assert.ok(vote.includes('No FK to community_posts'),
    'documented decoupling: interactions do not reference article rows');

  const loader = read('VAYUMA_8/vayuma/lib/community/feed_artifact.php');
  assert.ok(!loader.includes('INSERT INTO'),
    'artifact loader is read-only — cache lives on disk, not in tables');
});

test('interactions key on stable post_key values with validation', () => {
  const vote = read('VAYUMA_8/vayuma/api/community/vote.php');
  assert.ok(vote.includes("preg_match('/^[a-f0-9]{16,64}$/', $postKey)"),
    'malformed post_key rejected with 422');
  assert.ok(vote.includes('FOR UPDATE'),
    'one effective vote per user enforced transactionally');
  assert.ok(vote.includes('64-hex keys are artifact-backed external posts with no database row'),
    'stable external key contract documented at the decision point');
  assert.ok(vote.includes('ON DUPLICATE KEY UPDATE') || vote.includes('INSERT INTO community_post_metrics'),
    'metrics upsert keeps counts consistent across refreshes');
  const comments = read('VAYUMA_8/vayuma/api/community/comments.php');
  assert.ok(comments.includes('post_key'), 'comments keyed by post_key');
  const bookmarks = read('VAYUMA_8/vayuma/api/community/bookmark.php');
  assert.ok(bookmarks.includes('post_key'), 'bookmarks keyed by post_key');
  assert.ok(bookmarks.includes('community_post_bookmarks'),
    'bookmark rows live in the post_key-keyed table');
});

test('migration 023 gives external post keys first-class columns', () => {
  const migration = read('VAYUMA_8/vayuma/database/migrations/023_community_artifact_post_keys.sql');
  assert.ok(migration.includes('post_key'), 'post_key columns added');
  assert.ok(migration.includes('community_hidden_posts'),
    'hidden-post moderation works by post_key for external posts');
  assert.ok(migration.includes('community_reports'),
    'report dedupe works by post_key for external posts');
});

test('client renders external byline from publisher data, never as official', () => {
  const js = read('VAYUMA_8/vayuma/assets/js/community.js');
  assert.ok(js.includes('external_source'), 'external origin label exists');
  assert.ok(js.includes('source_name'), 'publisher name drives the byline');
  assert.ok(js.includes('license_metadata') && js.includes('license_cc'),
    'licence tier labels for attribution');
  assert.ok(js.includes("post_key"), 'interactions reference the stable post_key');
  // DOM construction goes through the textContent helper for user-visible text.
  assert.ok(js.includes('n.textContent = txt'),
    'feed text nodes are created via textContent (no HTML injection)');
  assert.ok(!js.includes('body_html'),
    'raw article body HTML never reaches the client bundle');
  assert.ok(!/innerHTML\s*=[^;]*post\.(body|title|excerpt|content)/.test(js),
    'innerHTML is never assigned article content fields');
  assert.ok(js.includes("q.replace(/[<>&]/g, '')"),
    'search interpolation escapes HTML metacharacters');
});

test('health check exposes the community artifact contract used by the app', () => {
  const health = read('VAYUMA_8/vayuma/health.php');
  assert.ok(health.includes("'artifact_ready'"));
  assert.ok(health.includes('community_feed_current.json'));
  assert.ok(health.includes("'fixture_only'"),
    'fixture-only caches never count as ready');
});
