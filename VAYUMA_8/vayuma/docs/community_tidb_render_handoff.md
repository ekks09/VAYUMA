# Community: TiDB migration and Render handoff

Status: **handoff, not deployed to Render or GitHub.** The four Community migrations in section 3.1 (stages 1 to 4) were **applied manually to the hosted TiDB database `vayuma_db` by the operator, reported as 29 December 2026** (TiDB `8.0.11-TiDB-v8.5.3-serverless`). The research queue table (stage 0) already existed and was not created or executed by this work. This repository did not run any SQL. No scheduled ingestion was observed running. Every "verified" below means a deterministic local test, not a live integration, unless it is marked as operator-reported.

Branch: `arena/6168b2dd-vayuma` (status `pr_open`). Local `HEAD` `b9b9fba`. Origin is 7 commits ahead (see section 6). Nothing has been committed, pushed, merged or deployed in this stage.

Companion documents: `docs/community_mixed_feed_architecture.md`, `docs/community_image_source_assessment.md`.

---

## 1. What this stage changes

| Area | Change | Deployed? |
|---|---|---|
| Mixed feed endpoint | `api/community/feed.php?feed=mixed` serves farmer posts and approved research posts through one keyset cursor. Dispatch is opt-in; the default feed is unchanged. | No |
| Sort views (UI) | Sort sheet gains Latest, Trending, Crop, Livestock, Kenya. These route to the mixed lane. Best, New and Top keep the existing request. | No |
| Crop and Livestock filters | The mixed lane accepts a comma-separated circle group (up to 20 validated slugs), matching the default feed. | No |
| Research lane | Research rows are projected through one canonical mapper, `vayuma_cm_research_db_post_from_row()`, and one card projection, `vayuma_mf_research_card()`. | No |
| Image rights | An external image renders only when a per-file grant in `sources.json` (`image_grants`) matches its exact URL. The grant is re-checked on every read. | No (no grants exist yet) |
| Zero-link check | Unchanged in general. It exempts exactly one case: `image.url` matching a verified per-file grant. Body-text external links remain blocked. | No |
| CSP | `img-src` gains origins only from verified grants. With no grants it is unchanged. | No |
| Research policy | Relevance scoring, canonical keys, editorial decision, geography scope, visual categories. | No |
| Re-evaluation | Dry-run by default. Apply needs an actor id and `APPLY_REEVALUATION`. Audit row per change. | No |
| Cron guard | `lib/community/cron_feed_guard.php` shares safe-execution controls (lock, cooldown) between HTTP and CLI triggers. | No |

The research lane returns no rows until `image_attribution` exists (see section 3). Farmer posts are unaffected by that gap.

---

## 2. Corrections to earlier assumptions

- **The Community scheduler is GitHub Actions, not Render Cron.** `.github/workflows/community-feed-refresh.yml` runs every 15 minutes (`*/15 * * * *`). It POSTs to `$APP_BASE_URL/cron/community_ingest.php` with header `X-Ingest-Token`. `render.yaml` defines one web service (`vayuma-staging`, `autoDeploy: true`, branch `main`) and no cron service.
- **Two ingest routes exist with different auth.** `cron/community_ingest.php` uses `X-Ingest-Token` (env `VAYUMA_COMMUNITY_INGEST_TOKEN`). `api/cron/community_feed.php` uses `X-CRON-SECRET` (env `VAYUMA_CRON_SECRET`), used by `.github/workflows/cron.yml`. Confirm which one is intended for the Community refresh before relying on either.
- **`scripts/community_seed_pipeline/requirements.txt` exists** and is committed in `HEAD`. An earlier note said it was missing. It is not missing and needs no change. It pins `certifi>=2024.8.30` and `Pillow>=10.3.0`.
- **The pipeline lives at the repository root** (`scripts/community_seed_pipeline/`), not under `VAYUMA_8/`.
- **Ingest still writes JSON caches** to `assets/community-feed/` (`community_feed_source_health.json`, `community_feed_current.json`). On Render these live on an ephemeral filesystem. They are caches only. The durable store is TiDB, written through `lib/community/research_staging.php`.

---

## 3. TiDB migration handoff

### 3.1 Order

The order below was followed when the stages were applied manually to the hosted TiDB database `vayuma_db` (reported 29 December 2026). Status per stage is recorded in `vayuma/database/migrations/COMMUNITY_UNAPPLIED_MIGRATIONS.md`. For any future change, test on an isolated staging TiDB first. Do not run against production without a backup.

1. `database/migrations/2026_12_community_research_queue.sql`: creates `community_research_sources`. **Pre-existing: the table already existed before this work, and this work did not execute this file.** Uses `IF NOT EXISTS`.
2. `database/migrations/2026_12_30_community_research_policy.sql`: adds policy and image-rights columns (`relevance_score`, `content_format`, `canonical_key`, `policy_reason`, `terms_basis`, `image_attribution`, `image_host`, `image_width`, `image_height`, `image_content_type`, `image_licence`, `image_kind`, `image_rights_basis`, `image_verified_at`). Creates a **non-unique** index `idx_research_canonical` on `canonical_key` (guarded: only if the table exists and no index has that name or that column list). Record uniqueness is enforced by the primary key on `external_id`. Canonical-key dedupe is enforced **only by application code** (a SELECT before insert in `research_staging.php`), not by a database constraint.
3. `database/migrations/2026_12_31_community_research_reevaluation_audit.sql`: creates `community_research_policy_audit`.
4. `database/migrations/2026_12_31_community_mixed_feed_geo_indexes.sql`: adds geography columns (`geo_country_code`, `geo_county`, `geo_verification` default `unverified`, `geo_basis`, `geo_verified_at`) and mixed-feed indexes, each guarded by `information_schema` checks.

Do **not** apply `database/migrations/2026_12_29_feed_engine.sql`. It creates a separate competing store (`feed_items`) with no production caller. It is untracked and not deleted, pending approval (section 7).

### 3.2 Before you run anything (these are open risks, not checked)

- **`ADD COLUMN IF NOT EXISTS` is used throughout.** Operator-reported: the statements ran without error on the hosted TiDB `8.0.11-TiDB-v8.5.3-serverless` when stages 2 and 3 were applied. This was not tested on a separate staging copy. Any future migration should still be run on an isolated copy first.
- **Each file hard-codes `USE vayuma_db;`.** This matched the target when the stages were applied. For any other schema, replace it or remove it and select the schema on the connection. A wrong database name will apply DDL to the wrong schema.
- **Existing rows are preserved.** Every change is additive: new nullable or defaulted columns, new tables, new indexes. No `DROP`, no `RENAME`, no data rewrite. Confirm this by re-reading each file before running it.
- **Taking a backup is required before production.** Use TiDB's backup mechanism for the target cluster. Record the backup id. Whether a backup was taken before the manual application is not recorded in this repository.

### 3.3 Exact procedure (staging TiDB)

Set connection details in your shell from your own secret store. Do not paste credentials into logs or chat.

```
# Connection values come from your secret store. Replace the placeholders.
export TIDB_HOST='<staging-host>'
export TIDB_PORT='4000'
export TIDB_USER='<staging-user>'
export TIDB_DB='<staging-schema>'
# Password: supplied by your secret store, not typed here.

mysql --host "$TIDB_HOST" --port "$TIDB_PORT" --user "$TIDB_USER" --password --database "$TIDB_DB" --ssl-mode=VERIFY_IDENTITY \
  --execute "SELECT DATABASE() AS db, VERSION() AS server;"
```

Then for each file in section 3.1 order, after confirming the `USE` line matches `$TIDB_DB`:

```
mysql ... --database "$TIDB_DB" < VAYUMA_8/vayuma/database/migrations/<file>.sql
```

Record: file name, timestamp, exit code, and any error text. Stop at the first error.

### 3.4 Post-migration verification (SQL, run against the same staging schema)

```sql
-- A. Table and column presence
SELECT table_name FROM information_schema.tables
 WHERE table_schema = DATABASE()
   AND table_name IN ('community_research_sources','community_research_policy_audit','community_posts');

SELECT column_name FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'community_research_sources'
   AND column_name IN ('image_attribution','image_licence','image_kind','geo_verification','geo_country_code','canonical_key','editorial_status','source_terms_status','public_feed_eligible','image_rights_status');
-- Expect 10 rows.

-- B. Existing Community data is intact (compare with the pre-migration counts you recorded)
SELECT COUNT(*) AS community_posts FROM community_posts;
SELECT COUNT(*) AS research_rows FROM community_research_sources;

-- C. Harvested rows are never publicly visible by default
SELECT editorial_status, source_terms_status, public_feed_eligible, COUNT(*) n
  FROM community_research_sources GROUP BY 1,2,3;

-- D. No image is publicly rendered without a verified rights record
SELECT COUNT(*) AS unverified_images_marked_reusable
  FROM community_research_sources
 WHERE image_rights_status = 'verified_reusable' AND (image_attribution IS NULL OR image_licence IS NULL);
-- Expect 0.

-- E. Record uniqueness and canonical-key index
SELECT index_name, non_unique FROM information_schema.statistics
 WHERE table_schema = DATABASE() AND table_name = 'community_research_sources'
   AND (column_name = 'external_id' OR column_name = 'canonical_key');
-- Expect: PRIMARY on external_id (non_unique = 0), and idx_research_canonical on canonical_key (non_unique = 1).
-- There is NO unique constraint on canonical_key. Duplicates across concurrent runs are possible.

-- F. Duplicate canonical keys that already exist (should be 0 before relying on dedupe)
SELECT canonical_key, COUNT(*) n FROM community_research_sources
 WHERE canonical_key IS NOT NULL GROUP BY canonical_key HAVING n > 1;
```

Expected on a fresh staging schema: research rows 0 and audit rows 0. Nothing has been created by this stage, so any rows you see came from a real ingestion run that you must account for.

### 3.5 Staging-writer checks (run on staging, not production)

Verify that the research staging writer agrees with the DDL. This is **mocked** in this repo (`tests/research_staging_mock_tests.php`, 32/0). The live check is:

1. Run the ingestion trigger once against staging with a single known fixture source.
2. Confirm one row per fixture in `community_research_sources`, with the expected `canonical_key`.
3. Run it again. Confirm **no new rows** (dedupe) and that `editorial_status` set by an editor is **unchanged** (harvest must never overwrite editorial decisions).
4. Confirm `image_*` columns are NULL unless a grant matched.


### 3.6 Application record (operator-reported)

| Stage | File | Status |
|---|---|---|
| 0 | `2026_12_community_research_queue.sql` | Pre-existing table. Not executed by this work. |
| 1 | `2026_12_29_community_post_signals.sql` | Applied manually to `vayuma_db`, reported 29 December 2026. `profile_id BIGINT UNSIGNED`. |
| 2 | `2026_12_30_community_research_policy.sql` | Applied manually. 14 columns and `idx_research_canonical`. |
| 3 | `2026_12_31_community_mixed_feed_geo_indexes.sql` | Applied manually. 5 geo columns and 4 indexes. |
| 4 | `2026_12_31_community_research_reevaluation_audit.sql` | Applied manually. `community_research_policy_audit`, `actor_user_id INT`. |

Operator-reported post-migration state: 19 new research columns (39 total); eight planned indexes each present once; `community_posts` 53 rows; `community_research_sources` 0 rows; `community_post_signals` 0 rows; `community_research_policy_audit` 0 rows. Note: the date 29 December 2026 is as reported by the operator. The repository's working date at the time of this record was 28 December 2026.

The research table is empty, so the mixed feed's research lane returns no rows. This is accurate. No research post was created to fill it.

Open gaps found in this pass (not fixed here):
- No code path writes `geo_verification` or `geo_verified_at`, so the Kenya-filtered research lane cannot return rows until an editorial or verified-manifest action sets them.
- `cron/community_ingest.php` and `api/cron/community_feed.php` both call `vayuma_community_run_ingestion()`, which stages research metadata into `community_research_sources`. The comment at the top of `.github/workflows/community-feed-refresh.yml` says external sources are never stored in the database; that comment does not match the code.
- `lib/community/research_reevaluation.php` has no caller in this repository. It is a library, not a scheduled or endpoint-driven tool.
- Date: 29 December 2026 is as reported by the operator. The repository working date was 28 December 2026.

---

## 4. Render configuration checklist

Names only. Values are set in Render and GitHub, never in this repository.

**Web service `vayuma-staging` (`render.yaml`)**

- [ ] `autoDeploy: true` on branch `main` means **merging PR #141 deploys to staging automatically.** Do not merge until the staging migration (section 3) has been run and checked, and the browser checks have passed, or the user has accepted in writing.
- [ ] Env var names the Community path reads: `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `VAYUMA_COMMUNITY_INGEST_TOKEN`, `VAYUMA_CRON_SECRET`, `VAYUMA_FEED_PIPELINE_DIR` (optional; the default `/opt/vayuma/community_seed_pipeline` is in the image).
- [ ] `VAYUMA_COMMUNITY_INGEST_TOKEN` is set on Render **and** as the GitHub Actions secret of the same name. A mismatch returns 403 on every scheduled run.
- [ ] `VAYUMA_CRON_SECRET` is set on Render and as the GitHub secret used by `.github/workflows/cron.yml`.
- [ ] The Dockerfile copies the pipeline to `/opt/vayuma/community_seed_pipeline` and runs `verify_packaged_artifacts.py --offline` at build time. A build failure there means a packaged file is missing.

**GitHub Actions (`community-feed-refresh.yml`)**

- [ ] Secret `VAYUMA_APP_URL`: the **public https origin of the Render service** that runs the app (scheme and host, optional port, no path, no trailing slash). Copy it from that service's Render dashboard. There is **no default**: the workflow's first step fails with `VAYUMA_APP_URL is not configured` or `is malformed` rather than guessing a hostname. The value is never printed in logs. Do not use the service name `vayuma-staging` unless it is the actual public origin.
- [ ] Secret `VAYUMA_COMMUNITY_INGEST_TOKEN`: must equal the Render environment variable of the same name. A mismatch returns 403 on every scheduled run.
- [ ] The workflow's `*/15` schedule is the scheduler. There is no Render Cron to configure. Only this workflow schedules Community ingestion (`cron.yml` deliberately does not).

**First scheduled ingestion: how to run and inspect it**

1. Confirm the three configuration items above, then run the workflow manually: Actions, *Community Feed Refresh*, *Run workflow*.
2. Read the step *Validate the application URL secret* (passes with a notice) and *Require the server-side ingestion secret*.
3. In *Trigger server-side ingestion*, HTTP 200 with `ok: true` means the application host refreshed the cache. HTTP 429 is a deliberate skip (cooldown or another run holds the lock). Any other code fails the run with the reason.
4. On Render, the application logs show the `cron/community_ingest.php` run. Research records land in `community_research_sources` as `needs_review` until an editor approves them in the admin review page. Nothing publishes automatically.
5. Until a research item is approved and eligible, the public feed shows farmer posts only. This is expected; the research feed is not populated by configuration alone.

**Not verified by this stage**

- The live Render service, its env values, its build, and whether a scheduled ingest has ever run successfully against it.
- The `api/cron/community_feed.php` route on Render. Its 403 history was caused by a header mismatch in an earlier version. The current version is tested with mocks only.

---

## 5. Database verification procedure (live endpoint, after migration on staging)

1. `GET /api/community/feed.php?feed=mixed&sort=new&tab=foryou&limit=30` (signed in). Expect `ok: true`, `data.posts` (array), `data.next_cursor`, `data.has_more`, `data.mode`.
2. `sort=trending` with a non-empty `cursor` from step 1. Expect a page that does not repeat a post key from page 1.
3. `geo=kenya`. Every research post must show `geo_country_code=KE` and `geo_verification=verified` in the database.
4. `circle=maize,legumes,potatoes,vegetables,fruits,cash-crops,pests,soil,irrigation,weather` (Crops group). Expect only crop-circle posts.
5. A malformed circle such as `circle=Maize!` returns 400 `invalid_circle`.
6. With the policy migration **not** applied, the mixed feed still returns farmer posts and no research posts (the research lane is gated off).
7. Every returned post passes the zero-link check: no body-text URL, and no `image.url` other than a granted URL.
8. Browser (not yet run): open Community with no user posts. Expect relevant content or an accurate empty state. Each card shows source name at the bottom. No broken image placeholder. No empty media container.

Record each step's status code and response shape. Do not mark a step passed from a mocked run.

---

## 6. Git state and the seven remote-only commits

- Local `HEAD` `b9b9fba` (merge of PR #140). Origin branch is **seven commits ahead** and local has no commits of its own. `git merge-base` is `b9b9fba`.
- Origin-only commits, oldest first: `4023be3` (crop stage rollback, explicit per-crop lock), `2a5354a` (crop stage locks on every path, lock columns migration), `23e1ef0` (atomic stage idempotency, recovery queue), `9426249` (offline queue, account-scoped replay), `c520939` (subscription staff-only exemption, free-to-paid reconciliation), `a2b6770` (admin free-days control; Strategic Partner classified negotiated), `9cc63f4` (source credit at bottom of each card).
- Origin-only commits touch 45 files, including `lib/crop_stage_service.php`, `includes/sync_idempotency.php`, `lib/subscription_lib.php`, `assets/js/community.js`, `api/.htaccess`, and the crop-stage and fingerprint migrations.
- The working tree already contains origin's content for 42 of the overlapping files. Byte comparison shows they are identical to `origin/arena/6168b2dd-vayuma`.
- `assets/js/community.js` is the only overlapping file whose working copy differs from origin. Its difference is this stage's sort routing and labels. The local `cm-source-row` move already matches origin's `9cc63f4`, so nothing is duplicated.
- **Integration needs approval.** The clean path is a fast-forward of the local branch to origin, then a commit of this stage's Community files on top. That moves `HEAD`, which is not done here. Local modifications to files that origin also changed may block a fast-forward. Resolve that deliberately, not with a reset.
- Untracked files are not deleted. They are inventoried in section 7.

---

## 7. Feed-engine retirement proposal (for approval, nothing deleted)

Untracked files from an earlier competing feed design, with no production caller (verified by reading references only):

- `lib/feed/feed_engine.php`, `lib/feed/feed_policy.php`
- `config/feed_sources.php`
- `cron/feed_ingest.php`
- `database/migrations/2026_12_29_feed_engine.sql` (creates `feed_items`)

Functionality to keep or migrate: the per-source daily cap idea, which the mixed-feed policy already implements against `community_research_sources`. Functionality to retire: the separate `feed_items` store and its ingest. Approval needed for the exact list before any file is removed.

---

## 8. Tests run in this stage

Actual output from this session. Mocked means a mocked database. Live integration means a real TiDB, which has **not** been run.

**PHP** (PHP 8.5.14 wasm wrapper, not the real Docker PHP version)

| Suite | Result | Type |
|---|---|---|
| `mixed_feed_tests` | 69 passed, 0 failed | pure logic |
| `research_feed_mixed_tests` | 30 passed, 0 failed | static and mapper |
| `research_image_tests` | 79 passed, 0 failed | probe and grant logic, mocked transport |
| `research_policy_tests` | 25 passed, 0 failed | pure policy |
| `research_staging_mock_tests` | 32 passed, 0 failed | **MOCKED database, not integration** |
| `research_reevaluation_tests` | 21 passed, 0 failed | **mocked**, dry-run and apply guards |
| `feed_publisher_url_tests` | 12 passed, 0 failed | manifest and URL policy |
| `community_feed_cron_endpoint_tests` | 40 passed, 0 failed | **mocks**, no real ingestion |
| `research_image_card_contract_tests` (new) | 16 passed, 0 failed | fixture: grant → image object → card → zero-link |
| `research_mapper_parity_tests` | 44 passed, 0 failed | drift guard; the earlier 4/31 failure no longer reproduces |
| `community_feed_safety` | PASS on working tree and on `git archive HEAD` baseline | sanitiser and zero-link |

Negative control for the contract test: removing the grant from the fixture produces 6 failures, so the test depends on the rights ledger rather than passing trivially.

**Node** (identical on working tree and `HEAD` baseline)

| Suite | Result |
|---|---|
| `community_ingestion` | 14 pass, 0 fail (test file unchanged from HEAD) |
| `community_feed_research_sources` | 5 pass, 0 fail |
| `community_rebuild` | 12 pass, 0 fail |
| `community_social_feed` | 5 pass, 0 fail |
| `community_dom` | 0 pass, 1 fail, **pre-existing at HEAD** |
| `market_store_feed` | 5 pass, 1 fail, **pre-existing at HEAD** |

**Python** (earlier stage, not rerun here): pipeline `unittest` 62/62 OK; `verify_packaged_artifacts.py --offline` passed.

**Not run by this work:** live TiDB SQL, Render, scheduled ingestion, live endpoint, network tests. (The four migration stages were applied manually by the operator; see section 3.6.)

**Pre-existing failures at HEAD, not caused by this work:** `test_harvest_community_research.py` purge test (missing `community_seed_purge.sql`); `next_steps_tests.php` TypeError; `farmer_dashboard_cleanup_tests.php` 5 failed; `step5_tests.php` 42 failed.

**Assertion changes, disclosed:** `research_image_tests.php` (a `category` key) and the static guard in `research_feed_mixed_tests.php` were updated to the canonical mapper. `community_ingestion.test.cjs` was **not** changed.

---

## 9. Image rights and sources

- No external image is approved. `image_grants` is empty in `sources.json`, so no external image can render. This is the intended state.
- A grant needs: exact file URL on an allowlisted HTTPS host, `verified_reusable` rights, a licence from the allowed set, commercial use permitted, creator, institution, verifier, verification process, a licence URL, and an attribution string with no link.
- Candidate Wikimedia Commons files from web search are **unverified**. Their file pages returned HTTP 500 when fetched, so no licence is confirmed. None is approved or enabled.
- FAO: text reusable with attribution; FAO photographs not reusable. CGIAR, ILRI and KALRO terms unreviewed or unreachable. KAMIS has no documented public API or confirmed reuse terms and stays disabled. No new source is enabled.
- Full assessment: `docs/community_image_source_assessment.md`.

---

## 10. Remaining infrastructure requirements

1. An isolated staging TiDB for any future migration. `ADD COLUMN IF NOT EXISTS` is operator-confirmed on the hosted TiDB version only (section 3.2).
2. A decision on the Community ingest route (`X-Ingest-Token` versus `X-CRON-SECRET`).
3. Approval of the PR #141 path (Option A or B) and of the seven-commit integration (section 6).
4. A reviewed source, per image, with verified rights, before any image grant is added.
5. Real Docker PHP for the suites that matter, in place of the 8.5 wasm proxy.

## 11. Unresolved risks

- **Canonical-key dedupe is application-enforced only.** There is no unique constraint on `canonical_key`. Two overlapping ingest runs can both pass the SELECT check and insert duplicates. Mitigation before relying on dedupe: serialise ingest with the lock, or add a unique constraint after the duplicate check in section 3.4 F returns 0 rows on staging. Adding it is a schema decision, so it is not made here.
- The DB layer is unverified against live TiDB. The mixed-feed SQL has been reviewed, and interpolated values are validated or cast, but it has never been executed.
- The research lane is gated off until the policy migration is applied. Until then the mixed feed shows only farmer posts, which is the intended degradation.
- The mixed feed's fallback labels `recent_fallback` and excludes trend-eligible farmer posts. Its behaviour under real traffic is untested.
- The Kenya sort filters by county tag. The county list is a closed set of 47 counties plus national tags. Free text is never parsed, so posts with an unlisted tag will not appear under Kenya.
- The `api/cron/community_feed.php` route is tested with mocks only. Its live behaviour on Render is unknown.
- The `?feed=mixed` branch has no browser test yet. Sort buttons and load-more behaviour are unverified in a real browser.
- Subscription and crop-stage work in the origin commits is outside this stage and is not reviewed here.
