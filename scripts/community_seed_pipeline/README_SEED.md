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

`refresh_feed.py` writes current, pool, and source-health JSON by default to `VAYUMA_8/vayuma/assets/community-feed/`; mirrored WebP is under `VAYUMA_8/vayuma/assets/community-media/`. The PHP loader checks `VAYUMA_COMMUNITY_FEED_ARTIFACT` first, then the app-local current JSON, the legacy current path, and finally the paired pool artifact as a degraded fallback. `render.yaml` uses repository-root Docker context (`.`). The Docker build runs `refresh_feed.py --public-feed-only` against the explicitly public-feed-approved sources, then requires a valid non-fixture current/pool pair; it fails rather than publishing an image guaranteed to return HTTP 503 when the source pipeline or artifact validation fails. The fixture marker is rejected during image creation. Do not bake the locally generated fixture output into an image.

Generated JSON/WebP are gitignored intentionally. The Docker build now creates its own non-fixture artifact pair inside the image build instead of relying on ignored local files or production DB writes. Render's configured container has no persistent disk; each deployment refreshes the public-feed artifact from the configured public sources and packages matching local assets. If no configured agricultural source can produce a buildable artifact (fetch failures, rate limits, zero eligible records), the build fails visibly and the previous release remains in place rather than silently launching a web image whose Community feed always returns `503 migrate`. Weather model data (Open-Meteo) is served exclusively by the app's weather features and is never a Community post source.

Render's container filesystem is ephemeral across deploys/restarts unless a persistent disk is explicitly attached and mounted. Do not treat a mirrored image written to the container as durable. The deterministic circle SVGs are local, regenerable fallbacks; for durable mirrored media, either mount a persistent disk and point the pipeline at its media directory, or regenerate/ship media with each artifact build. Keep artifact publication atomic and deploy matching feed JSON and media as one release. The free Render service configuration in this repository does not declare a persistent disk, so deployment must currently assume feed artifacts and WebP media are replaced on each build/restart.

## Source status and policy

The manifest records an endpoint, parser, category mapping, localization behavior, timeouts, retries, failure state, and reliability class for every connector. KALRO and KAMIS stay disabled pending endpoint/terms confirmation; FAO, CGIAR, ILRI and ReliefWeb are metadata-fetch enabled and public-feed eligible under the metadata-only attribution tier (headline, summary and publication date with attribution — no source text beyond the feed excerpt, no photos, no serialized external links). Canonical source links live only in the `community_feed_source_index.json` sidecar, never in served artifacts. A configured endpoint is not evidence of availability or permission. `community_feed_source_health.json` is the runtime evidence record and distinguishes received, ingested, curated accepted, duplicates, invalid/policy rejection, last attempt, and last successful fetch. Do not present a source as healthy when that report says otherwise.

## Tests

The tests use temporary JSONL sources, local parser fixtures, stubbed image I/O, subprocess failure injection, corrupt artifacts, and rename failure injection. They make no external network requests and do not access a database.
