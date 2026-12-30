# Community feed pipeline

This directory contains the source-ingestion, curation, and artifact-refresh pipeline. The production refresh path is:

1. `fetch_sources.py` fetches enabled configured sources into a fresh temporary-workdir `fetched_sources.jsonl`.
2. `curate_and_dedupe.py` validates/deduplicates those records and emits a curated JSONL stage plus a JSON pool object.
3. `refresh_feed.py` validates and mirrors/falls back images, then publishes `community_feed_current.json` and `community_feed_pool.json` only after both candidates pass validation.

Run the configured-source refresh from the repository root:

```sh
python3 scripts/community_seed_pipeline/refresh_feed.py
```

That command performs network ingestion. It does not reuse previous stage output: required subprocess failure, no fresh records, malformed stage data, insufficient `--min-posts`, or artifact validation failure aborts before replacing published content artifacts. Current defaults require at least one valid post; production should set a suitable minimum. A smaller-than-target feed is an honest partial result, never filled with generic posts.

## Offline fixture publication (no network)

To prove the full artifact-to-PHP handoff without querying any configured source, run:

```sh
python3 scripts/community_seed_pipeline/refresh_feed.py \
  --fixture \
  --input scripts/community_seed_pipeline/fixtures/community_feed_fixture.jsonl \
  --limit 3 --pool-target 3 --min-posts 3
```

This consumes only the committed, explicitly synthetic fixture JSONL; `--fixture` rejects input outside `scripts/community_seed_pipeline/fixtures/`. The generated artifacts go to `VAYUMA_8/vayuma/assets/community-feed/`, which is the canonical path used by the PHP loader. Their pool metadata says `content_origin: fixture_only`, and each post is visibly marked `TEST FIXTURE ONLY`. **Never deploy or present this fixture artifact as production content.** A Docker build containing a fixture-only artifact fails by design. The local endpoint test uses a CLI-only hook in `api/community/feed.php` to consume this exact artifact and independently check successful, empty, missing, and malformed responses without a database or public HTTP bypass.

For explicit operator-supplied curated input that is not in the fixture directory, `--input` still skips network fetching but does not claim fixture origin. Use that only when the provenance is known and record it in the corresponding source-health report.

Refreshes targeting the same current artifact serialize through a process lock. Both current and pool JSON are staged in their destination directories, re-parsed and validated, then replaced; a publication error rolls back to the previous pair. Invalid rows, zero records, or a minimum-count failure happen before replacement. The source-health report is separate from feed publication and is emitted beside the current artifact by default; pass `--health-output` to choose another path.

`allow_image_mirror` is enforced per source. Disabled mirroring, missing image URLs, or failed image fetch/conversion use a first-party circle SVG. An allowlisted external CDN fallback is deliberately not emitted: the PHP community feed allows only first-party image paths. If mirroring is enabled, generated WebP files are on the pipeline host's filesystem; this alone does **not** ensure they persist across a Render redeploy or exist on the serving web instance.

## Artifact contract and deployment note

Both published artifacts are JSON objects with `posts`, `count`, and `pool_meta`; `community_feed_pool.json` is read/written as JSON. The refresh reader can read legacy JSONL pool data for migration/testing, but the publisher writes JSON. The PHP feed currently loads only `community_feed_current.json`; no PHP consumer of `community_feed_pool.json` was found.

`refresh_feed.py` writes current, pool, and source-health JSON by default to `VAYUMA_8/vayuma/assets/community-feed/`; mirrored WebP is under `VAYUMA_8/vayuma/assets/community-media/`. The PHP loader checks `VAYUMA_COMMUNITY_FEED_ARTIFACT` first, then the app-local current JSON, the legacy current path, and finally the paired pool artifact as a degraded fallback. `render.yaml` uses repository-root Docker context (`.`). The Docker build verifies the packaged source manifest and fixture catalogue **offline**. It does not fetch publishers or package a harvested feed pair. The runtime scheduler refreshes the cache on the deployed host after each push and on a 15-minute schedule. Do not bake a locally generated fixture or machine-local harvest into an image.

Generated JSON/WebP are gitignored intentionally. A provider failure during ingestion preserves any previous published artifact pair on that host, but it cannot populate a newly deployed or restarted container that has no cache. In that case the runtime refresh and health report must show a real successful fetch before external updates can be displayed. Weather model data (Open-Meteo) is served exclusively by the app's weather features and is never a Community post source.

Render's container filesystem is ephemeral across deploys/restarts unless a persistent disk is explicitly attached and mounted. Do not treat a mirrored image written to the container as durable. The deterministic circle SVGs are local, regenerable fallbacks; for durable mirrored media, either mount a persistent disk and point the pipeline at its media directory, or regenerate media with each runtime refresh. The free Render service configuration in this repository does not declare a persistent disk, so deployment and restarts must assume feed artifacts and WebP media need a new successful refresh.

## Source status and policy

The manifest records an endpoint, parser, category mapping, localization behavior, timeouts, retries, failure state, and reliability class for every connector. KALRO and KAMIS stay disabled pending endpoint/terms confirmation; FAO, CGIAR, ILRI and ReliefWeb are metadata-fetch enabled and public-feed eligible under the metadata-only attribution tier (headline, summary and publication date with attribution — no source text beyond the feed excerpt, no photos, no serialized external links). Canonical source links live only in the `community_feed_source_index.json` sidecar, never in served artifacts. A configured endpoint is not evidence of availability or permission. `community_feed_source_health.json` is the runtime evidence record and distinguishes received, ingested, curated accepted, duplicates, invalid/policy rejection, last attempt, and last successful fetch. Do not present a source as healthy when that report says otherwise.

## TLS verification (publisher certificate chains)

Every fetch in `fetch_sources.py` (and any image mirror in `refresh_feed.py`)
verifies the publisher strictly: `ssl.create_default_context()` built on the
**certifi** CA bundle from `requirements.txt`, TLS 1.2 minimum, hostname
checking on. The bundle is chosen in this order:

1. `VAYUMA_FEED_CA_BUNDLE` — an explicit operator-supplied CA file.
2. `certifi.where()` — the portable bundle (apt `python3-certifi` in the web image,
   `pip install -r scripts/community_seed_pipeline/requirements.txt` in CI).
3. the system trust store — fallback, still verified.

`ssl_verify` accepts only `"strict"`. Manifest values that mean "don't verify"
(`none`, `insecure`, `off`, `false`, `skip`) make `load_manifest()` fail closed:
an unverified HTTPS fetch would let anyone on the network impersonate a
publisher whose metadata the public Community feed renders.

When a publisher serves an **incomplete chain** (leaf without its intermediate —
this is what GitHub Actions runners hit on `safic.strathmore.edu`:
`CERTIFICATE_VERIFY_FAILED … unable to get local issuer certificate`), repair
the chain instead of loosening verification:

```sh
openssl s_client -connect safic.strathmore.edu:443 -showcerts </dev/null  # copy the issuer PEM
# save the missing intermediate as scripts/community_seed_pipeline/tls/<source>-intermediate.pem
```

then add to that source in `sources.json`:

```json
"ssl_ca_bundle": "tls/<source>-intermediate.pem"
```

Paths are resolved inside the manifest directory only (absolute paths and `..`
escapes are refused), and the extra certificate is *added* to the trust store —
verification stays strict. The per-source `tls` block in
`community_feed_source_health.json` records which trust store and bundles a
fetch actually used, and the admin Community panel shows it.

`failure_severity` controls blast radius: the default `"blocking"` fails the
run; `"degrade"` records the source as `degraded` (with its normal retry
cooldown and a `remediation` hint) so one flaky publisher cannot turn an
otherwise healthy scheduled refresh red. `safic_strathmore_news` uses
`"degrade"` until its intermediate certificate is committed — it stays enabled,
and the workflow annotates it as a warning rather than an error.

## Tests

The pipeline tests (`scripts/community_seed_pipeline/tests/test_pipeline.py`)
make no external network requests: the TLS contracts run against a local HTTPS
listener that presents a leaf whose CA is not in the client store, which
reproduces the incomplete-chain failure exactly.

```sh
python3 scripts/community_seed_pipeline/tests/test_pipeline.py
```

## Admin Community panel

`admin_dashboard.php` renders the Community panel as a moderation view: a
compact KPI strip (published posts, pending review, active sources healthy /
total, last sync), **one** `Sync External Feeds` control that posts to
`api/admin/community/trigger_ingest.php`, the pending-post queue, and a compact
source-health table with disabled sources folded into a collapsed section.

* The control is disabled with a stated reason (admin session, unreadable
  manifest, or no `VAYUMA_COMMUNITY_INGEST_TOKEN` on the host) rather than
  letting an admin click into a `403 admin_required` response.
* Every ingestion response carries a human `message` + `tone` from
  `includes/community_ingest_messages.php`; the UI renders the sentence and
  never a raw JSON payload.
* Developer actions that used to sit here (`Run Dry-Run Ingest`,
  `Run Live Ingest`, `Run feed health check`, `Seed starter content`) were
  removed: seeding lives in System setup → Database Setup, dry runs are a CLI
  concern (`python3 fetch_sources.py --dry-run`), and live feed state is
  reported by `health.php?check=community` and this read-only table.
* Sources are never enabled or disabled from the web UI — `sources.json` is
  repository-managed and changes through a reviewed commit.

### Why the panel can say "never run" while Actions ingested records

Server-side ingestion writes the cache **on the application host**. A run that
falls back to fetching on the GitHub runner writes into the runner's checkout,
which the deployed app never reads — that is why the workflow fails in that mode
instead of reporting success.

Community Feed Refresh uses one guarded server-side endpoint per run:

1. Preferred: set `VAYUMA_COMMUNITY_INGEST_TOKEN` to the **same value** on the
   Render service and in GitHub **Settings → Secrets and variables → Actions**.
   This calls `POST /cron/community_ingest.php` and also enables the admin
   refresh control (the panel reports whether this *dedicated* token is set).
2. If the GitHub dedicated secret is absent, the workflow uses the existing
   `VAYUMA_CRON_SECRET` (also the **same value** on Render and in Actions) with
   `POST /api/cron/community_feed.php`. This endpoint invokes the same ingestion
   and lock/cooldown, but the admin refresh control still requires its own
   dedicated token. The general cron workflow does **not** schedule this path.

If neither credential is set in GitHub, the workflow fails closed without
claiming runner-side output is the deployed feed. A 401/503 on the chosen
endpoint still fails: check Render's matching secret and runtime diagnostics;
there is no automatic retry with a different credential after a host rejection.

