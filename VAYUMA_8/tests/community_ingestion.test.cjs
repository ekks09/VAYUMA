'use strict';
/**
 * Runtime Community ingestion + deterministic Docker build contracts.
 *
 * Covers Priority 1 (build determinism), Priority 2 (verified source
 * manifest), Priority 4 (resilient runtime ingestion + circuit breaker) and
 * Priority 6 (read-only admin diagnostics) as static contracts. Live
 * per-source behaviour is verified by the Community Feed Refresh Canary
 * workflow (real network) and by scripts/community_seed_pipeline/tests.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..');
const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8');
const exists = (rel) => fs.existsSync(path.join(ROOT, rel));

test('Dockerfile builds deterministically with offline verification only', () => {
  const dockerfile = read('VAYUMA_8/Dockerfile');
  assert.ok(!dockerfile.includes('refresh_feed.py'),
    'image build must never run live external ingestion');
  assert.ok(!dockerfile.includes('--public-feed-only'),
    'image build must never fetch publisher endpoints');
  assert.ok(!dockerfile.includes('--min-posts'),
    'image build must not depend on minimum live-post counts');
  assert.ok(dockerfile.includes('verify_packaged_artifacts.py --offline'),
    'static package verification must run in offline (no-network) mode');
  assert.ok(dockerfile.includes('test -s /opt/vayuma/community_seed_pipeline/sources.json'),
    'source manifest presence check retained');
  assert.ok(dockerfile.includes('test -s /opt/vayuma/community_seed_pipeline/fixtures/community_feed_fixture.jsonl'),
    'fixture catalogue presence check retained');
  assert.ok(dockerfile.includes('VAYUMA_FEED_APP_ROOT=/var/www/html/vayuma'),
    'application root must be pinned for runtime asset resolution');
  assert.ok(dockerfile.includes('COPY scripts/community_seed_pipeline/'),
    'pipeline (runtime ingestion code) must ship in the image');
});

test('.dockerignore excludes runtime feed cache from the build context', () => {
  const dockerignore = read('.dockerignore');
  assert.ok(dockerignore.includes('VAYUMA_8/vayuma/assets/community-feed/*.json'),
    'machine-local feed artifacts must never leak into image content');
});

test('offline verifier enforces static package integrity without network', () => {
  const verifier = read('scripts/community_seed_pipeline/verify_packaged_artifacts.py');
  assert.ok(verifier.includes('--offline'), 'offline mode flag required');
  assert.ok(verifier.includes('offline package verification passed'),
    'explicit offline success line required');
  assert.ok(verifier.includes('VAYUMA_FEED_APP_ROOT'), 'app-root override required');
  assert.ok(verifier.includes('VAYUMA_FEED_PIPELINE_DIR'), 'pipeline-dir override required');
  assert.ok(verifier.includes('validate_static_package'),
    'static package validation must run in every mode');
  assert.ok(verifier.includes('fixture-only'), 'fixture-only content must stay rejected');
  assert.ok(verifier.includes('missing local media'), 'media completeness must stay enforced');
  assert.ok(verifier.includes('a validated non-fixture Community feed artifact pair is required for the web image'),
    'default (post-refresh) mode must keep the strict artifact-pair contract');
  assert.ok(verifier.includes('stale'), 'default mode must keep the freshness window');
});

test('CLI ingestion worker is CLI-only and runs the packaged pipeline', () => {
  const cli = read('VAYUMA_8/vayuma/cron/refresh_community_feed.php');
  assert.ok(cli.includes("PHP_SAPI !== 'cli'"), 'web access must be refused');
  assert.ok(cli.includes('lib/community/ingest.php'), 'shared runner required');
  assert.ok(cli.includes('exit($result[\'ok\'] ? 0 : 1)'), 'honest exit code required');
});

test('Apache allowlists the Community admin endpoints under the API deny-all rule', () => {
  const apiRules = read('VAYUMA_8/vayuma/api/.htaccess');
  const adminRules = read('VAYUMA_8/vayuma/api/admin/community/.htaccess');
  assert.ok(apiRules.includes('Require all denied'), 'API root remains deny-by-default');
  assert.ok(adminRules.includes('Require all granted'), 'Apache can hand allowlisted endpoints to PHP');
  assert.ok(!adminRules.includes('Files *'), 'the admin subdirectory must not broadly expose PHP files');
  // 2026-12-22 live defect: this test used to assert a hard-coded pair of names, so a
  // new endpoint that was never added to the allowlist still satisfied it - while Apache
  // answered the browser with 403 HTML before PHP ran, and the Control Room reported
  // "the heartbeat could not run". The allowlist is now derived from the directory, so a
  // file that exists but is unreachable (or a grant with no file) fails the suite.
  const listed = (adminRules.match(/<FilesMatch "\^\(([^)]+)\)\\\.php\$">/) || [null, ''])[1]
    .split('|').map((x) => x.trim()).filter(Boolean).sort();
  const onDisk = fs.readdirSync(path.join(ROOT, 'VAYUMA_8/vayuma/api/admin/community'))
    .filter((f) => f.endsWith('.php')).map((f) => f.replace(/\.php$/, '')).sort();
  assert.deepEqual(listed, onDisk,
    'the Apache allowlist must match the endpoints on disk, exactly');
  for (const name of ['trigger_ingest', 'review_source', 'heartbeat', 'health']) {
    assert.ok(exists('VAYUMA_8/vayuma/api/admin/community/' + name + '.php'), name + ' must exist');
  }
});

test('HTTP ingestion trigger is token-guarded with cooldown and no secret leakage', () => {
  const web = read('VAYUMA_8/vayuma/cron/community_ingest.php');
  assert.ok(web.includes("REQUEST_METHOD") && web.includes('method_not_allowed'),
    'POST-only contract required');
  assert.ok(web.includes('VAYUMA_COMMUNITY_INGEST_TOKEN'), 'shared-secret env required');
  assert.ok(web.includes('hash_equals'), 'timing-safe token comparison required');
  assert.ok(web.includes('trigger_not_configured'),
    'missing secret must fail closed (503), never run open');
  assert.ok(web.includes('unauthorized'), 'invalid token must be rejected');
  assert.ok(web.includes('min_interval'), 'cooldown guard between runs required');
  assert.ok(!web.includes('echo $expected') && !web.includes('$_ENV'),
    'token value must never be echoed');
  assert.ok(!web.includes('session_start'), 'no session dependency for the scheduler');
});

test('ingestion runner preserves cache on failure and redacts URLs', () => {
  const lib = read('VAYUMA_8/vayuma/lib/community/ingest.php');
  assert.ok(lib.includes('--public-feed-only'), 'public-feed-only ingestion retained');
  assert.ok(lib.includes('--min-posts'), 'minimum post validation retained at runtime');
  assert.ok(lib.includes("VAYUMA_FEED_APP_ROOT"), 'app root passed to the pipeline');
  assert.ok(lib.includes('vayuma_community_redact_urls'), 'captured output must be URL-redacted');
  assert.ok(lib.includes('proc_open'), 'subprocess with supervision required');
  assert.ok(lib.includes('timeout'), 'bounded runtime required');
  assert.ok(lib.includes('pipeline_unavailable'), 'honest failure codes required');
  assert.ok(lib.includes('refresh_feed.py'), 'packaged pipeline entry point required');
  assert.ok(lib.includes('artifact_generated_at'), 'cache state must be reported');
});

test('health check reports artifact freshness and per-source ingestion state', () => {
  const health = read('VAYUMA_8/vayuma/health.php');
  assert.ok(health.includes("'artifact_ready'"), 'existing readiness contract retained');
  assert.ok(health.includes("'artifact_age_minutes'"), 'artifact age must be visible');
  assert.ok(health.includes("'artifact_generated_at'"), 'cache timestamp must be visible');
  assert.ok(health.includes("'ingestion'"), 'ingestion block required');
  assert.ok(health.includes('trigger_configured'),
    'trigger configuration reported as boolean only');
  assert.ok(health.includes('community_feed_source_health.json'),
    'per-source health report wired in');
  assert.ok(health.includes('VAYUMA_COMMUNITY_INGEST_TOKEN'),
    'trigger presence read from env (value never echoed)');
});

test('admin console exposes read-only source diagnostics without config writes', () => {
  const admin = read('VAYUMA_8/vayuma/admin_dashboard.php');
  assert.ok(admin.includes('vayuma_admin_source_diagnostics'), 'diagnostics helper wired');
  // Pin update 2026-12-22: the Community panel block is now a compact source
  // health table (the old card printed one never_run line per publisher).
  assert.ok(admin.includes('External source ingestion'), 'Community source health block required');
  assert.ok(admin.includes('ac-source-table'), 'source health renders as a table');
  assert.ok(!admin.includes("ad_action'] === 'ad_source"),
    'no source enable/disable admin action may exist (repository-managed config)');

  const lib = read('VAYUMA_8/vayuma/includes/admin_console.php');
  assert.ok(lib.includes('function vayuma_admin_source_diagnostics'), 'helper defined');
  assert.ok(lib.includes('Read-only diagnostics'), 'read-only limitation documented');
  assert.ok(lib.includes('repository-managed'), 'source of truth documented');
  assert.ok(lib.includes('community_feed_source_health.json'), 'health report wired');
  assert.ok(lib.includes("preg_replace"), 'failure text URL-redacted');
  assert.ok(!lib.includes('file_put_contents($pipelineDir'),
    'diagnostics must never write the manifest');
});

test('refresh workflow runs server-side on a 15-minute cadence and fails closed on runner-only fetch', () => {
  const wf = read('.github/workflows/community-feed-refresh.yml');
  assert.ok(wf.includes('workflow_dispatch'), 'manual dispatch required');
  assert.ok(wf.includes("cron: '*/15 * * * *'"), 'quarter-hour recurring schedule required');
  assert.ok(wf.includes('group: community-feed-refresh-production'), 'overlapping scheduled runs are serialized');
  assert.ok(wf.includes('cron/community_ingest.php'), 'server-side trigger endpoint required');
  assert.ok(wf.includes('X-Ingest-Token'), 'token header required');
  assert.ok(wf.includes('Runner-side ingestion fallback'), 'runner diagnostic fallback is available');
  assert.ok(wf.includes('cannot publish to the deployed Community API'), 'runner-only fetch cannot count as a successful production refresh');
  assert.ok(wf.includes('verify_packaged_artifacts.py --offline'),
    'offline static verification must run in CI too');
  assert.ok(wf.includes('community-summary.json'), 'normalised per-source summary required');
  assert.ok(wf.includes('secrets.VAYUMA_COMMUNITY_INGEST_TOKEN'),
    'token must be read from the repository secret');
  assert.ok(wf.includes('VAYUMA_FEED_APP_ROOT: ${{ github.workspace }}/VAYUMA_8/vayuma'),
    'runner-side verification must target the repository app tree');
});

test('source manifest: broken endpoints removed, verified replacements recorded', () => {
  const manifest = JSON.parse(read('scripts/community_seed_pipeline/sources.json'));
  const endpoints = manifest.sources.map((s) => s.endpoint);
  for (const broken of [
    'https://www.fao.org/feeds/news-en.xml',
    'https://cgiar.org/news/rss.xml',
    'https://ilri.org/news/rss',
    'https://api.reliefweb.int/v1/reports',
  ]) {
    assert.ok(!endpoints.includes(broken), `broken endpoint still present: ${broken}`);
  }
  assert.ok(endpoints.includes('https://www.fao.org/feeds/fao-newsroom-rss'));
  assert.ok(endpoints.includes('https://www.cgiar.org/rss.xml'));
  assert.ok(endpoints.includes('https://www.ilri.org/rss'));
  assert.ok(endpoints.includes('https://api.reliefweb.int/v2/reports'),
    'canonical ReliefWeb v2 endpoint recorded');

  const byId = Object.fromEntries(manifest.sources.map((s) => [s.id, s]));
  assert.equal(byId.kalro_official_feed.enabled, true, 'KALRO enabled after verification');
  assert.equal(byId.kalro_official_feed.endpoint_status, 'verified_live');
  for (const id of ['kilimo_news', 'safic_strathmore_news', 'asareca_news', 'kmd_cap_alerts']) {
    assert.ok(byId[id], `new source missing: ${id}`);
    assert.equal(byId[id].enabled, true, `${id} must be enabled`);
    assert.equal(byId[id].endpoint_status, 'verified_live', `${id} must carry live verification`);
    assert.ok(byId[id].verification && byId[id].verification.method === 'live_fetch',
      `${id} must record live-fetch evidence`);
  }
  assert.equal(byId.kamis_market_bulletins.enabled, false,
    'KAMIS stays disabled while reuse terms are unconfirmed');
  assert.equal(byId.reliefweb_kenya_agriculture.enabled, false,
    'ReliefWeb stays disabled after the live canary recorded HTTP 403 (appname approval required)');
  assert.equal(byId.reliefweb_kenya_agriculture.endpoint_status, 'appname_rejected_403');
  assert.equal(manifest.category_catalog.length, 10, 'source network organised into 10 categories');
  assert.ok(Array.isArray(manifest.discovery_log) && manifest.discovery_log.length >= 5,
    'discovery log must record tested candidates and outcomes');
  assert.equal(manifest.cdn_fallback_enabled, false);
  assert.equal(manifest.image_cdn_allowlist.length, 0);
});

test('fetch stage implements cooldown, HTTP status tracking and honest overall state', () => {
  const fetch = read('scripts/community_seed_pipeline/fetch_sources.py');
  assert.ok(fetch.includes('PERMANENT_HTTP_STATUSES = {400, 401, 403, 404, 410, 451}'),
    'permanently broken HTTP statuses must cool down');
  assert.ok(fetch.includes('def failure_cooldown_seconds'), 'cooldown backoff required');
  assert.ok(fetch.includes('def cooldown_until'), 'cross-run circuit breaker required');
  assert.ok(fetch.includes('"status": "cooldown"') || fetch.includes("'status': 'cooldown'") || fetch.includes('status=cooldown'),
    'cooldown state surfaced in health');
  assert.ok(fetch.includes('next_retry_at'), 'next retry time reported per source');
  assert.ok(fetch.includes('last_http_status'), 'HTTP status tracked per source');
  assert.ok(fetch.includes('consecutive_failures'), 'failure streak tracked per source');
  assert.ok(fetch.includes('def compute_overall'), 'overall healthy/degraded/unavailable required');
  assert.ok(fetch.includes('health["overall"]'), 'overall written into the health report');
});

test('research staging upserts only metadata and preserves editorial review on retry', () => {
  const staging = read('VAYUMA_8/vayuma/lib/community/research_staging.php');
  assert.ok(staging.includes('INSERT INTO community_research_sources'), 'staging writes to existing table');
  assert.ok(staging.includes('ON DUPLICATE KEY UPDATE'), 'external_id retries are idempotent');
  const update = staging.slice(staging.indexOf('ON DUPLICATE KEY UPDATE'), staging.indexOf('\n    if (!$stmt)'));
  for (const reviewed of ['editorial_status', 'source_terms_status', 'image_rights_status', 'public_feed_eligible', 'reviewed_by', 'reviewed_at', 'review_note']) {
    assert.ok(!update.includes(reviewed), `${reviewed} is not overwritten on retry`);
  }
  assert.ok(staging.includes("'needs_review','unknown','unverified',0"), 'safe insert defaults are explicit');
  assert.ok(staging.includes('function vayuma_community_review_research_source'), 'review service helper exists');
  assert.ok(staging.includes("$terms === 'reviewed_allowed'"), 'terms gate required');
  assert.ok(staging.includes("['verified_reusable', 'not_provided']"), 'image rights gate required');
  assert.ok(staging.includes("$editorial === 'approved'"), 'editorial approval gate required');
  const runner = read('VAYUMA_8/vayuma/lib/community/ingest.php');
  assert.ok(runner.includes('vayuma_community_stage_research_metadata'), 'scheduled runner invokes metadata persistence');
  assert.ok(runner.includes("$workDir . '/fetched_sources.jsonl'"), 'stages the raw source metadata output');
});

test('approved research records are gated in the Community API', () => {
  const feed = read('VAYUMA_8/vayuma/api/community/feed.php');
  assert.ok(feed.includes("editorial_status='approved' AND source_terms_status='reviewed_allowed'"));
  assert.ok(feed.includes("image_rights_status IN ('verified_reusable','not_provided') AND public_feed_eligible=1"));
  assert.ok(feed.includes("'source_url' => (string)$item['source_url']"), 'attribution URL remains metadata');
  assert.ok(feed.includes('LIMIT 10000'), 'large approved archive remains cursor/offset pageable');
  assert.ok(feed.includes("$_GET['post_type']"), 'post_type alias is supported alongside type');
  assert.ok(feed.includes("$_GET['offset']"), 'bounded offset pagination is supported when cursor is absent');
  assert.ok(feed.includes("'next_offset'"), 'offset continuation token is returned');
  assert.ok(read('VAYUMA_8/vayuma/assets/js/community.js').includes('isResearchItem'), 'research cards render without farmer vote/comment actions');
  const safety = read('VAYUMA_8/vayuma/lib/community/feed_safety.php');
  assert.ok(safety.includes('vayuma_cm_is_approved_publisher_url'), 'publisher URL is allowlisted for source attribution only');
});
