'use strict';
/**
 * Community management panel + feed-ingestion pipeline contracts (2026-12-22).
 *
 * Written after the live report against commit 143b364:
 *  - the Community panel exposed four developer CTAs (dry-run ingest, live
 *    ingest, feed health check, seed starter content) whose failure printed a
 *    raw JSON payload (`{"http_response":403,"ok":false,"error":"admin_required"}`);
 *  - the source card rendered one `never_run · HTTP — · received 0` line per
 *    publisher, mixing disabled sources into active monitoring;
 *  - GitHub Actions reported VAYUMA_COMMUNITY_INGEST_TOKEN as unset, fell back
 *    to runner-side fetching, and only failed at the end of the job;
 *  - safic_strathmore_news died on CERTIFICATE_VERIFY_FAILED (publisher serves
 *    an incomplete chain) and actions/checkout@v4 + actions/setup-python@v5
 *    logged a Node.js 20 deprecation.
 *
 * These are static contracts; runtime behaviour of the pipeline is covered by
 * scripts/community_seed_pipeline/tests/test_pipeline.py.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..');
const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8');
const dashboard = read('VAYUMA_8/vayuma/admin_dashboard.php');
const messages = read('VAYUMA_8/vayuma/includes/community_ingest_messages.php');
const trigger = read('VAYUMA_8/vayuma/api/admin/community/trigger_ingest.php');
const consoleLib = read('VAYUMA_8/vayuma/includes/admin_console.php');
const styles = read('VAYUMA_8/vayuma/assets/css/admin-control.css');
const workflow = read('.github/workflows/community-feed-refresh.yml');
const manifest = JSON.parse(read('scripts/community_seed_pipeline/sources.json'));
const requirements = read('scripts/community_seed_pipeline/requirements.txt');
const fetcher = read('scripts/community_seed_pipeline/fetch_sources.py');
const tlsLib = read('scripts/community_seed_pipeline/pipeline_tls.py');

test('developer CTAs and the raw JSON dump box are gone from the Community panel', () => {
  for (const label of ['Run Dry-Run Ingest', 'Run Live Ingest', 'Run feed health check', 'Seed starter content']) {
    assert.ok(!dashboard.includes(label), `removed button still rendered: ${label}`);
  }
  assert.ok(!dashboard.includes('community-ingest-result'), 'raw JSON result box removed');
  assert.ok(!dashboard.includes('JSON.stringify'), 'the panel never serialises an API payload into the page');
  assert.ok(!dashboard.includes('"http_response"') && !dashboard.includes('http_response:'),
    'no raw HTTP status field is surfaced to admins');
  assert.ok(!dashboard.includes('manifest_mismatches'), 'no internal stage counters are dumped into the UI');
  assert.ok(!dashboard.includes('fetched_count'), 'no raw ingestion stage stats are dumped into the UI');
  assert.ok(!styles.includes('community-ingest-result'), 'the monospace JSON box styling is retired too');
});

test('one guarded Sync External Feeds action with quick navigation, no clickable 403', () => {
  const syncButtons = dashboard.match(/Sync External Feeds/g) || [];
  assert.equal(syncButtons.length, 1, 'exactly one sync control');
  assert.ok(dashboard.includes('action="api/admin/community/trigger_ingest.php"'), 'posts to the authenticated endpoint');
  assert.ok(dashboard.includes('class="community-sync-form"'), 'a single named form drives the control');
  assert.ok(dashboard.includes('<?= vayuma_csrf_field() ?>'), 'CSRF comes from the shared helper, not a hand-read token');
  // Gating happens before the click: disabled + stated reason instead of a 403.
  assert.ok(dashboard.includes('$canSyncCommunityFeeds'), 'server-side capability decides the button state');
  assert.ok(dashboard.includes("'Admin session required'"), 'missing admin session is named, not thrown');
  assert.ok(dashboard.includes('title="<?= $h($canSyncCommunityFeeds'), 'the disabled button carries a tooltip reason');
  assert.ok(dashboard.includes('<?= $canSyncCommunityFeeds ? \'\' : \'disabled\' ?>'), 'the button is disabled when blocked');
  assert.ok(dashboard.includes('ac-sync-note--blocked'), 'the blocked state is explained in visible text');
  // Human-readable outcome only.
  assert.ok(dashboard.includes("typeof data.message === 'string'"), 'the response message is rendered as a sentence');
  assert.ok(dashboard.includes('data.tone'), 'the response tone drives the styling');
  // Quick navigation survives the cleanup.
  assert.ok(dashboard.includes('href="community_inbox.php"'), 'Community inbox link kept');
  assert.ok(dashboard.includes('Open Community <span>'), 'Open Community link kept');
});

test('panel leads with a compact KPI strip and a moderation queue', () => {
  assert.ok(dashboard.includes('ac-kpi-strip'), 'KPI strip rendered');
  for (const kpi of ['Feed-visible posts', 'Pending review', 'Active sources', 'Last sync']) {
    assert.ok(dashboard.includes(kpi), `KPI missing: ${kpi}`);
  }
  assert.ok(dashboard.includes('<?= (int)$communityCounts[\'healthy\'] ?> / <?= (int)$communityCounts[\'active\'] ?>'),
    'active sources show healthy of total');
  assert.ok(dashboard.includes('<h3>Pending posts</h3>'), 'moderation queue stays in the panel');
  assert.ok(dashboard.includes('value="ad_post_moderate"'), 'publish/reject writes stay available');
});

test('source health is a scannable table with disabled sources folded away', () => {
  assert.ok(dashboard.includes('<table class="ac-source-table">'), 'compact table replaces the vertical wall');
  for (const column of ['>Source<', '>Status<', '>Last sync<', '>Items<']) {
    assert.ok(dashboard.includes(column), `table column missing: ${column}`);
  }
  assert.ok(dashboard.includes('ac-badge--<?= $h($src[\'badge\']) ?>'), 'status renders as a badge');
  assert.ok(consoleLib.includes("return ['disabled', 'Disabled']"), 'badge vocabulary includes Disabled');
  assert.ok(consoleLib.includes("return ['healthy', 'Healthy']"), 'badge vocabulary includes Healthy');
  assert.ok(consoleLib.includes("return ['degraded', 'Degraded']"), 'badge vocabulary includes Degraded');
  assert.ok(dashboard.includes('<details class="ac-disclosure">'), 'disabled sources collapse');
  assert.ok(dashboard.includes("Disabled sources (<?= count($communityDiag['disabled_sources']) ?>)"), 'counted accordion label');
  assert.ok(!dashboard.includes("· received <?= (int)$src['records_received'] ?> · dup"),
    'the never_run/dup line-per-source dump is gone');
  assert.ok(!dashboard.includes("· HTTP ' . ($src['last_http_status']"), 'no HTTP dash column in the removed dump');

  const diag = consoleLib;
  assert.ok(diag.includes("'active_sources' => $active"), 'diagnostics split active sources');
  assert.ok(diag.includes("'disabled_sources' => $disabled"), 'diagnostics split disabled sources');
  assert.ok(diag.includes("'counts' => $counts"), 'diagnostics aggregate counts');
  assert.ok(diag.includes("'status_line' => $statusLine"), 'one honest status sentence');
  assert.ok(diag.includes("'runtime_state' => $runtimeState"), 'never_run is an explicit state');
  assert.ok(diag.includes('Settings → Secrets and variables → Actions'),
    'the never_run guidance names the GitHub secret location that blocked production ingestion');
  assert.ok(diag.includes('Read-only diagnostics'), 'still read-only: no manifest writes from the web');
  assert.ok(diag.includes('community_feed_source_health.json'), 'runtime health report is the source of truth');
});

test('ingestion endpoints answer with a sentence and a tone, never a bare error code', () => {
  assert.ok(trigger.includes("require_once dirname(__DIR__, 3) . '/includes/community_ingest_messages.php'"),
    'shared message map is loaded by the endpoint');
  assert.ok(/\$data \+= \[.*'message' => \$notice\['message'\], 'tone' => \$notice\['tone'\]/s.test(trigger),
    'every response carries message + tone');
  assert.ok(trigger.includes("'error'=>'admin_required'") && messages.includes('Admin session required'),
    'admin_required is translated into an instruction');
  for (const code of ['csrf_invalid', 'ingest_token_not_configured', 'ingestion_already_running',
    'min_interval', 'python_unavailable', 'pipeline_unavailable', 'timeout', 'health_report_missing',
    'research_stage_failed', 'forwarding_unavailable', 'ingest_forward_failed', 'invalid_ingest_response',
    'invalid_host', 'method_not_allowed', 'unauthorized', 'trigger_not_configured']) {
    assert.ok(messages.includes(`case '${code}'`), `message map is missing ${code}`);
  }
  assert.ok(messages.includes('pipeline_exit_'), 'pipeline exit codes get an explanation too');
  // The shared secret stays server-side: it is only ever placed in the forwarded
  // request header and never echoed into a response or log line.
  assert.ok(!trigger.includes('echo $token') && !trigger.includes("'message' => $token"),
    'the ingestion secret is never echoed');
  assert.equal((trigger.match(/X-Ingest-Token/g) || []).length, 1, 'the secret is forwarded in exactly one header');
  assert.ok(trigger.includes("getenv('VAYUMA_COMMUNITY_INGEST_TOKEN')"), 'the secret comes from the environment');
  assert.ok(dashboard.includes('data-community-sync'), 'the UI targets the guarded control by data attribute');
});

test('refresh workflow fails immediately when the ingestion secret is missing', () => {
  assert.ok(workflow.includes('Require the server-side ingestion secret'), 'explicit gate step exists');
  assert.ok(workflow.includes('VAYUMA_COMMUNITY_INGEST_TOKEN is not configured'), 'names the missing secret');
  assert.ok(workflow.includes('Settings → Secrets and variables → Actions'), 'names where to add it');
  assert.ok(workflow.includes('::error title=VAYUMA_COMMUNITY_INGEST_TOKEN is not configured::'),
    'surfaces as an actionable annotation, not a notice');
  const gate = workflow.slice(workflow.indexOf('Require the server-side ingestion secret'));
  assert.ok(gate.includes('exit 1'), 'the job fails instead of falling back');
  assert.ok(workflow.includes("echo \"present=true\" >> \"$GITHUB_OUTPUT\""), 'gate reports presence downstream');
  assert.ok(workflow.includes('Runner-side ingestion fallback'), 'diagnostics remain available when the host refuses');
  assert.ok(workflow.includes('cannot publish to the deployed Community API'), 'runner output is still never success');
});

test('workflow actions run on Node 24 and install the declared pipeline dependencies', () => {
  assert.ok(!/actions\/checkout@v[45]/.test(workflow), 'checkout@v4/v5 (Node 20) is gone');
  assert.ok(!/actions\/setup-python@v[45]/.test(workflow), 'setup-python@v4/v5 (Node 20) is gone');
  assert.ok(workflow.includes('actions/checkout@v7'), 'checkout upgraded');
  assert.ok(workflow.includes('actions/setup-python@v7'), 'setup-python upgraded');
  assert.ok(workflow.includes('-r scripts/community_seed_pipeline/requirements.txt'),
    'pipeline dependencies come from requirements.txt');
  assert.ok(workflow.includes('import certifi'), 'the run proves the CA bundle resolved');
  assert.ok(workflow.includes('failure_severity=degrade'), 'annotations distinguish non-blocking sources');
  for (const sibling of ['verify-render-docker-context', 'production-smoke']) {
    const other = read(`.github/workflows/${sibling}.yml`);
    assert.ok(!/actions\/(checkout|setup-python|setup-node)@v[1-5]\b/.test(other),
      `${sibling}: no action still runs on Node 20`);
  }
});

test('TLS: verification is strict, certifi is the default bundle, and one bad chain cannot fail the run', () => {
  assert.match(requirements, /^certifi>=/m, 'certifi is a declared dependency');
  assert.ok(requirements.includes('Pillow'), 'image mirroring dependency stays declared');
  assert.ok(fetcher.includes('from pipeline_tls import'), 'the fetcher delegates TLS to the policy module');
  assert.ok(fetcher.includes('urllib.request.HTTPSHandler(context=context)'), 'fetches use the verified context');
  assert.ok(tlsLib.includes('SUPPORTED_VERIFY_POLICIES = ("strict",)'), 'only the strict policy exists');
  assert.ok(tlsLib.includes('INSECURE_VERIFY_WORDS'), 'insecure values are named and refused');
  assert.ok(!/verify_mode\s*=\s*ssl\.CERT_NONE|check_hostname\s*=\s*False/.test(tlsLib),
    'the policy module never disables verification');
  assert.ok(fetcher.includes("entry[\"status\"] = \"failed\" if blocking else \"degraded\""), 'degrade severity is honoured');
  assert.ok(fetcher.includes('health["sources_degraded"]'), 'degraded sources are counted in the report');
  assert.ok(fetcher.includes('"ssl_certificate"'), 'SSL failures are classified for the admin table');

  const tls = manifest.tls_policy;
  assert.equal(tls.verification, 'strict_always', 'manifest states the policy');
  assert.ok(tls.ca_bundle.includes('certifi'), 'manifest names the CA bundle');
  assert.ok(tls.ssl_ca_bundle.includes('intermediate'), 'manifest documents the chain-completion remedy');

  const byId = Object.fromEntries(manifest.sources.map((s) => [s.id, s]));
  const safic = byId.safic_strathmore_news;
  assert.equal(safic.enabled, true, 'the publisher stays enabled');
  assert.equal(safic.ssl_verify, 'strict', 'explicit strict verification');
  assert.equal(safic.failure_severity, 'degrade', 'a flaky university cert cannot fail the scheduled run');
  assert.ok(safic.ssl_note.includes('ssl_ca_bundle'), 'the source records how to repair its chain');
  for (const source of manifest.sources) {
    if ('ssl_verify' in source) assert.equal(source.ssl_verify, 'strict', `${source.id} must stay strict`);
    assert.ok(!('ssl_ca_bundle' in source) || typeof source.ssl_ca_bundle === 'string',
      `${source.id} bundle reference must be a manifest-relative file`);
  }
});

test('Docker image ships certifi so runtime ingestion verifies with the same roots', () => {
  const dockerfile = read('VAYUMA_8/Dockerfile');
  assert.ok(dockerfile.includes('python3-certifi'), 'certifi is installed in the web image');
  assert.ok(dockerfile.includes('python3 python3-pil'), 'existing pipeline packages stay installed');
  assert.ok(!dockerfile.includes('refresh_feed.py'), 'image build still performs no live ingestion');
});

test('stylesheet ships the new panel classes and cache-busts the admin bundle', () => {
  for (const cls of ['ac-kpi-strip', 'ac-kpi--warn', 'ac-sync-note', 'ac-sync-status.is-success',
    'ac-sync-status.is-error', 'ac-source-table', 'ac-badge--healthy', 'ac-badge--degraded',
    'ac-badge--disabled', 'ac-badge--awaiting', 'ac-disclosure', 'ac-button--primary',
    // Payments readiness block (2026-12-24): the Control Room names failing checks.
    'ac-pay-readiness', 'ac-pay-checks', 'ac-pay-state']) {
    assert.ok(styles.includes(cls), `missing style: ${cls}`);
  }
  assert.ok(styles.includes('.ac-button[disabled]'), 'disabled controls are visibly inert');
  // Bumped to v=5 with the payments readiness rules (2026-12-24). The token is handed to
  // vayuma_asset(), which appends the file content hash, so it only has to move when the
  // stylesheet does — and it must move, or browsers keep the old rules for a year.
  assert.ok(dashboard.includes("vayuma_asset('assets/css/admin-control.css?v=5')"),
    'stylesheet cache-busted through the content-hash fingerprinter');
});
