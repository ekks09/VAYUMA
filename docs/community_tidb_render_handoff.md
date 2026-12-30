# Community feed: TiDB and Render handoff

Branch `arena/6168b2dd-vayuma` (base `b9b9fba`). **Update:** the four Community migrations
(post signals, research policy, mixed-feed geo indexes, research re-evaluation audit) were
applied manually to the hosted TiDB database `vayuma_db` by the operator, reported as
29 December 2026. See section 8.7. Nothing in this document has been deployed to Render or pushed,
and this work executed no SQL. Items marked **NOT TESTED** have
no evidence yet.

## 1. What changed in this stage

Frontend (`VAYUMA_8/vayuma/`):

- `assets/js/community-routing.js` (new, pure): resolves the three control levels
  (tab, sort, filter) into one request. Each request names its lane (`mixed` or
  `legacy`). Combinations that no lane can serve return a stated reason; no request
  is sent and the reason is shown.
- `assets/js/community.js`: uses the routing module; `applyFeedFilters()` no longer
  resets the sort; Crops, Livestock and Kenya are filter pills; the sort sheet holds
  Latest, Trending, Best and Top; a county picker appears under the Kenya filter;
  `openCircle()` is now defined (it was called but never declared, so tapping a circle
  name threw `ReferenceError`); the new-posts poller runs only on the default Latest
  view.
- `community.php`: county row and conflict note markup; `boot.counties` from the
  config; loads `lib/community/kenya_counties.php`.
- `lib/community/kenya_counties.php` (new, pure): flattens `config/kenya_counties.php`
  (47 counties). No DB connection.
- `assets/css/community.css`: county row and conflict note styles (appended).

Tests added:

- `tests/community_frontend_routing.test.cjs`: 15/0 (Node, pure). Covers the tab x
  sort x filter matrix, backend parameter keys, county handling, conflict reasons,
  and the cursor-context guarantee.
- `tests/community_county_source_tests.php`: 11/0. Drift test between the config
  list, the picker source and the backend list after key normalisation; validates
  spelling variants and rejects SQL-looking input.

### Decisions to confirm

1. **Cache version (open).** `community.js` changed but its script tag still reads
   `?v=community-19`. I bumped it to `community-20` and two existing tests failed
   because they pin `community-19` (`community_shuffle_algorithms.test.cjs:65`,
   `community_social_feed.test.cjs:114`). I restored `community-19` rather than edit
   those assertions. Consequence: returning browsers may keep the previous
   `community.js`. The previous file still works with the new markup, but the new
   behaviour will not reach them until the cache expires. **Decision needed:** approve
   bumping to `community-20` and updating those two assertions in the same commit.
   `community.css` and the new `community-routing.js` import are unaffected.
2. **Post identity.** Report, hide, comments and detail paths use `post_key` where it
   exists. Hide keeps its pinned body (`post_id: post.id`); `hide_post.php` ignores
   `post_id` when a 64-hex `post_key` is present and the column exists. Report uses a
   numeric-only `target_id` because `report.php` treats any `target_id` of 1 or more
   as a real post. **Residual risk:** if `community_hidden_posts.post_key` is missing
   (migration not applied), a research hide would store a wrong `post_id`. Apply the
   migrations before shipping the frontend.
3. **County names.** The picker shows config spellings (`Muranga`). The backend
   accepts any spelling of the same county. The sign-in handle sheet still has its own
   list (`community.js`, `Murang'a`); I left it so existing saved values do not change.

## 2. Sort and filter behaviour

| Control | Lane | Notes |
| --- | --- | --- |
| Latest, no filter | legacy (unchanged default) | bootstrap cache and poller unchanged |
| Latest + Crops/Livestock/Kenya | mixed `sort=new` | county refines Kenya |
| Trending | mixed `sort=trending` | 14-day window; research excluded |
| Best, Top | legacy | incompatible with Kenya, county, or a group; stated conflict |
| Search or post type | legacy | incompatible with any filter other than All; stated conflict |
| Trending + search | none | stated conflict |

Pagination: the mixed lane is keyset-paginated (`{v,c,m,pu,pr,phase,tk,as}` cursor,
context hash over sort, geo, circle, tab and county, so a stale cursor from another
view is rejected). The legacy lane keeps its existing paging.

## 3. Migrations (the four stages were applied manually; see section 8.7)

Apply in this order, on the target TiDB database only after review:

1. `VAYUMA_8/vayuma/database/migrations/2026_12_30_community_research_policy.sql`
   (adds `image_attribution`, `image_licence`, `image_kind` and policy columns)
2. `VAYUMA_8/vayuma/database/migrations/2026_12_31_community_mixed_feed_geo_indexes.sql`
3. `VAYUMA_8/vayuma/database/migrations/2026_12_31_community_research_reevaluation_audit.sql`

Do **not** apply `2026_12_29_feed_engine.sql` as part of this stage. It belongs to the
untracked feed-engine work, which is awaiting approval.

Until migration 1 is applied, the research lane returns no rows (the feed does not
fail). Read-only checks before and after:

```sql
SHOW COLUMNS FROM community_research_sources LIKE 'image_%';
SHOW COLUMNS FROM community_hidden_posts LIKE 'post_key';
SELECT COUNT(*) FROM community_research_sources;
```

Preserve existing rows: none of the three migrations drops or rewrites data. Take a
TiDB backup before applying. **NOT TESTED:** none of the SQL has run against TiDB.

## 4. Render

- No Render change was made. `render.yaml`, the Dockerfile, and the cron workflows are
  untouched.
- The scheduled refresh (`api/cron/community_feed.php` through
  `lib/community/cron_feed_guard.php`) was tested with mocks only. **NOT TESTED** on
  Render.
- Artifacts under `assets/community-feed/` are caches. The DB is the durable store.

## 5. Tests and results (this stage)

| Suite | Result | Type |
| --- | --- | --- |
| `community_frontend_routing.test.cjs` | 15 pass, 0 fail | pure logic |
| `community_county_source_tests.php` | 11 pass, 0 fail | pure, static |
| `mixed_feed_tests.php` | 69/0 | pure |
| `mixed_feed_scope_tests.php` | 37/0 | static + pure |
| `research_feed_mixed_tests.php` | 30/0 | pure |
| `research_image_card_contract_tests.php` | 16/0 | deterministic |
| `research_mapper_parity_tests.php` | 44/0 | in-process |
| `research_image_tests.php` | 79/0 | deterministic |
| `research_policy_tests.php` | 25/0 | deterministic |
| `feed_publisher_url_tests.php` | 12/0 | deterministic |
| `research_staging_mock_tests.php` | 32/0 | **mocked DB, not integration** |
| `research_reevaluation_tests.php` | 21/0 | **mocked DB, not integration** |
| `community_feed_cron_endpoint_tests.php` | 40/0 | **mocked, not integration** |
| `tests/community_feed_safety.php` | PASS | static + sanitiser |

Node Community sweep (32 files): identical to the pre-frontend baseline, except
`community_social_feed`, `community_shuffle_algorithms`, `community_feed_interaction`
and `community_phase1_feed`. Those four failed after my first frontend edit (version
pin and pinned literals) and pass again after I restored the pinned text. The
existing `market_store_feed.test.cjs` failure (5/1) is present on `HEAD` and is not
caused by this work. `community_dom.cjs` and `community_geometry.js` are not suites.

PHP runtime: the wasm PHP 8.5 wrapper (`/tmp/phpbin/php`), not a Docker PHP build.

## 6. Gaps (not done)

- **Browser verification: NOT DONE.** The Community page needs a DB-backed boot, and no
  DB is available for this sandbox. Layout (desktop and mobile), the county row, and
  the conflict note are unverified in a browser.
- **`vayuma_cm_feed_serialize_post()` and `?feed=mixed` have no deterministic test.**
  `api/community/feed.php` opens a DB connection when included. Extracting the
  serialiser into a pure file would close this; it is recommended before merge.
- `vayuma_mf_build_page()` SQL has not been executed against any database.
- No image source is approved. `image_grants` is empty in `sources.json`, so no
  external image renders. Wikimedia Commons candidates could not be verified
  (HTTP 500 on the file page).
- Sources: FAO newsroom text is reusable with attribution; FAO images are not. CGIAR,
  ILRI and KALRO terms are unreviewed. KAMIS is disabled. No new source is enabled.

## 7. Git state and risks

- Uncommitted: the Community files listed above plus the earlier stage files (see
  `git status`). `community.js` differs from origin commit `9cc63f4` in intent; resolve
  before committing. Origin has seven commits this branch lacks. Do not merge or
  deploy until both are reconciled.
- PR #141 (Track A, subscriptions) is open and unrelated; merging it auto-deploys to
  `vayuma-staging`.
- Untracked feed-engine files (`lib/feed/`, `config/feed_sources.php`,
  `cron/feed_ingest.php`, `2026_12_29_feed_engine.sql`) are retained and need explicit
  approval before any deletion.

---

## 8. Stage 3: default For You routing, research actions, owner delete (this turn)

### 8.1 Routing audit: For You + Latest + All

Trace (no artifact file exists in this checkout, so the database fallback serves the request):

| Request | Lane | Research | Ranking |
| --- | --- | --- | --- |
| `feed.php?tab=foryou&sort=new` (no filter) | legacy DB fallback `vayuma_cm_feed_database_response` → `vayuma_cf_foryou(...,'best')` | **first page only** (fixed this turn) | seeded personalised For You, screen seed in cursor |
| same, with an artifact present | artifact path (ranked, cursor applied after ranking) | only if the artifact contains research | artifact ranking |
| `feed.php?feed=mixed&tab=foryou&sort=new` | mixed lane `vayuma_mf_build_page` | merged, keyset | recency |
| `feed.php?feed=mixed&sort=trending` | mixed lane | excluded from Trending | trending score |

**Defect fixed:** research was appended on every cursor page of the fallback, so the same
card repeated across pages (negative control: old rule 2 repeats, new rule 0).

**Decision needed (not made):** the brief asks that the main For You feed expose the mixed
architecture. Switching the default to the mixed lane would replace the seeded personalised
ranking with recency. I did not make that change. Options: (a) keep personalised ranking with
first-page research (current); (b) move For You to the mixed lane and accept recency ordering.

### 8.2 Hidden research (Not Interested)

Research cards have no numeric id, so hides are keyed by `post_key` in
`community_hidden_posts` (requires migration 023 `post_key` column). The fallback feed and
the mixed lane both drop hidden research keys (`vayuma_mf_drop_hidden_research`). Without
the column the filter is skipped and research is shown as before (no failure).

### 8.3 Owner delete

`api/community/delete_post.php` enforces authorship (`author_id` or admin). The UI shows
Delete only for the viewer's own numeric posts, asks for confirmation, and removes the card
only after the server confirms. The delete is a soft delete (`status = 'removed'`); the
record and comments are kept for moderation. **Undo is not implemented** (no restore path).

### 8.4 Asset versions

- `community.js?v=community-20` (approved bump), `community.css?v=community-21` (CSS changed).
- Pinned tests updated for the version only: `community_shuffle_algorithms.test.cjs`,
  `community_social_feed.test.cjs`, `value_chain_community.test.cjs`.
- Returning PWA users: the new URLs force a fetch. No service-worker precache change was
  needed (community assets are not precached in `sw.js`).

### 8.5 Migration reconciliation (no migration applied)

Community-scope migrations in `VAYUMA_8/vayuma/database/migrations/`:

| File | Status | Notes |
| --- | --- | --- |
| `2026_12_community_research_queue.sql` | pre-existing; table existed before this work | not executed by this work (see 8.7) |
| `2026_12_community_social.sql`, `_posts_repair.sql`, `_media_profiles.sql`, `_reddit_feed.sql`, `_general_circle.sql`, `_z_tidb_media.sql` | existing, applied status **unknown** | read each header for dependencies before ordering |
| `2026_12_30_community_research_policy.sql` | applied manually (reported 29 Dec 2026) | `ADD COLUMN IF NOT EXISTS` ×13 and `CREATE INDEX` via prepared statements |
| `2026_12_31_community_mixed_feed_geo_indexes.sql` | applied manually (reported 29 Dec 2026) | `ADD COLUMN IF NOT EXISTS` ×5, `CREATE INDEX` ×4 |
| `2026_12_31_community_research_reevaluation_audit.sql` | applied manually (reported 29 Dec 2026) | `CREATE TABLE IF NOT EXISTS` |

Suggested order: existing files in their documented dependency order first, then
`2026_12_30_…policy`, then `2026_12_31_…geo_indexes`, then `…reevaluation_audit`.
Dated files sort by filename, but the undated `2026_12_community_*` files have no day
prefix, so their order relative to the dated files must be confirmed from each header.
Not verified in this turn.

**TiDB compatibility (static review only, NOT TESTED):**

- `ADD COLUMN IF NOT EXISTS` is a MariaDB/extension form. Confirm the target TiDB version
  accepts it on a staging clone before use.
- `CREATE INDEX` runs through prepared statements. Confirm TiDB accepts prepared DDL.
- Indexes on `community_posts` (`idx_mixed_chrono`, `idx_mixed_trend`) are online DDL on a
  live table. Schedule them off-peak.
- Rollback: column additions are not dropped automatically. Dropping them later loses any
  values written by the new code.

Preflight (read-only):

```sql
SELECT VERSION();
SHOW COLUMNS FROM community_research_sources LIKE 'image_%';
SHOW COLUMNS FROM community_hidden_posts LIKE 'post_key';
SHOW INDEX FROM community_posts WHERE Key_name IN ('idx_mixed_chrono','idx_mixed_trend');
```

### 8.6 Not built in this stage

- Desktop three-column layout (the existing single-column layout is unchanged).
- Interested and "Show me more like this" (no preference table exists; a migration would be
  needed, so nothing is simulated).
- "Less from this source" (no per-source preference store).
- Delete Undo.
- Stable feed-generation identifiers beyond the existing screen seed.
- Browser validation of any change in this stage.

### 8.7 Application record (operator-reported)

| Stage | File | Status |
|---|---|---|
| 0 | `2026_12_community_research_queue.sql` | Pre-existing table. Not executed by this work. |
| 1 | `2026_12_29_community_post_signals.sql` | Applied manually to `vayuma_db`, reported 29 Dec 2026. `profile_id BIGINT UNSIGNED`. |
| 2 | `2026_12_30_community_research_policy.sql` | Applied manually. 14 columns, `idx_research_canonical`. |
| 3 | `2026_12_31_community_mixed_feed_geo_indexes.sql` | Applied manually. 5 geo columns, 4 indexes. |
| 4 | `2026_12_31_community_research_reevaluation_audit.sql` | Applied manually. `community_research_policy_audit`, `actor_user_id INT`. |

Operator-reported state: 19 new research columns (39 total); eight planned indexes each present once; `community_posts` 53 rows; `community_research_sources` 0 rows; `community_post_signals` 0; `community_research_policy_audit` 0.

What this means for the feed:
- The research table is empty. The mixed feed and the For You research lane therefore return no research cards. Nothing has been fabricated to fill it.
- The eligibility gates are `editorial_status = 'approved'`, `source_terms_status = 'reviewed_allowed'`, `image_rights_status IN ('verified_reusable','not_provided')`, `public_feed_eligible = 1`. Kenya geography also requires `geo_verification = 'verified'`.
- No code path writes `geo_verification` or `geo_verified_at`. Until an editorial action or a verified source sets them, the Kenya-filtered research lane cannot return rows. This is an open gap.
- Ingestion: `.github/workflows/community-feed-refresh.yml` is the sole scheduled owner. It prefers `cron/community_ingest.php` with the dedicated ingestion token and falls back to `api/cron/community_feed.php` with the existing cron secret if the dedicated Actions secret is absent. The general `.github/workflows/cron.yml` does not invoke Community ingestion. Both triggers run `vayuma_community_run_ingestion()` under the same lock, which stages research metadata into `community_research_sources` after the Python fetch. This does not make staged items public before editorial approval. Whether a run has succeeded against `vayuma_db` requires a deployed-run check; repository tests alone cannot establish it.
- Date: 29 December 2026 is as reported by the operator. The repository working date when this record was written was 28 December 2026.
