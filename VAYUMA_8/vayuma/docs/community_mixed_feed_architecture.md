# VAYUMA Community: mixed feed, sorts, Kenya filter and image rights

Status: implementation on branch `arena/6168b2dd-vayuma`. Not committed, not pushed,
not migrated, not deployed. Nothing here has been run against TiDB, Render or a browser.

## 1. Architecture

Lifecycle: extraction → validation → rights → normalised record → DB → PHP retrieval →
sanitisation → frontend card. Every layer uses the same research post shape
(`lib/community/research_feed.php`, `vayuma_cm_research_db_post_from_row`). The legacy
card shape (`vayuma_mf_research_card`) is a projection of that canonical post, not a
second schema.

Opt-in mixed lane: `api/community/feed.php?feed=mixed` (`vayuma_cm_feed_mixed_response`).
Default requests are unchanged and still use the artifact and deck paths.

| Piece | File | Role |
|---|---|---|
| Pure ordering, cursor, trending, Kenya rules | `lib/community/mixed_feed.php` | No database |
| SQL builders and page assembly | `lib/community/mixed_feed_db.php` | Not executed against a database |
| Canonical research post and projection | `lib/community/research_feed.php` | Pure |
| Image object validation and output | `lib/community/research_image.php` | Shared by both research paths |
| Research policy, visual categories, geo scope | `lib/community/research_policy.php` | Pure |

## 2. Ordering, cursor and pagination

- Chronological key: `publication_time|rank|id`. Farmer rank `1`, research rank `0`.
  Descending order therefore puts farmer posts first at an identical instant.
- Farmer id is zero-padded to 20 digits. Research id is the 64-hex `external_id`.
- Per-side keyset: the cursor carries the last farmer key and the last research key.
  Both sides are merged before paging, so research is reachable beyond page one.
- Cursor: versioned (`v=1`), bound to a filter-context hash (sort, geo, circle, tab).
  Strict decode: size limit, base64url, version, key format, integer as-of time. A cursor
  from one filter context is rejected under another. Malformed cursors return
  `invalid_cursor` (HTTP 400).
- Trending: score `engagement / (ageHours + 2)^1.5`; 14-day window; pool of 300;
  engagement = net score + 2 × comment_count. Research is excluded from Trending
  because it has no stored engagement. Trending pages use a fixed as-of time in the cursor.
- Fallback: when the genuine trending pool is exhausted, the remainder is chronological
  and labelled `recent_fallback`. The fallback excludes every engaged in-window post that
  trending already covers, so no record repeats.

## 3. Kenya filter

- Farmer location: a closed list of 47 counties plus `all kenya` / `kenya` national tags.
  Free text is never parsed for Kenya. Unlisted sub-areas stay unverified.
- Research: a row qualifies only when `geo_country_code='KE'`, `geo_verification='verified'`,
  and the county, if present, is on the list. A conflicting country (for example UG with a
  Kenyan county) does not qualify. "Africa" alone is `unspecified`.
- Geography is set only by an editorial action or a verified source manifest, never from
  article text. Existing research rows default to `unverified`, so none enter the Kenya
  filter until verified.

## 4. Migrations (applied manually to hosted TiDB, reported 29 December 2026)

Applied in this order (see `docs/community_tidb_render_handoff.md` section 8.7). The research queue table already existed and was not executed by this work:

1. `database/migrations/2026_12_30_community_research_policy.sql` — image policy columns.
2. `database/migrations/2026_12_31_community_research_reevaluation_audit.sql` — audit table
   for editorial re-evaluation.
3. `database/migrations/2026_12_31_community_mixed_feed_geo_indexes.sql` — geo columns
   (`geo_country_code`, `geo_county`, `geo_verification`, `geo_basis`, `geo_verified_at`)
   and the mixed-feed indexes on `community_research_sources` and `community_posts`.

Migration 3 is additive only. It creates nullable or defaulted columns and creates indexes
only when they are missing. It does not change or delete existing rows. It was not run.

Before applying, on the isolated staging TiDB only:

1. Take a backup or snapshot.
2. Apply 1 → 2 → 3 in order.
3. Verify: `SHOW COLUMNS FROM community_research_sources` shows the five geo columns;
   `SHOW INDEX FROM community_research_sources` shows `idx_research_mixed_time` and
   `idx_research_geo`; `SHOW INDEX FROM community_posts` shows `idx_mixed_chrono` and
   `idx_mixed_trend`; row counts before and after are equal.
4. Run `EXPLAIN` on the two mixed-lane queries and confirm index use.

Production migration requires explicit approval after staging verification.

## 5. Image rights

Per-image rights are recorded, not inferred from the domain. A grant is an exact file match
in `sources.json` (`image_grants`) with: source, original URL, host, rights status, licence
or permission basis, required attribution and verification status. Read-time output
re-checks the grant. The sanitiser allows only that exact URL. CSP `img-src` adds only the
origins of verified grants.

Current state: **no approved image host and no verified per-image grant exists.** Nothing
external can render. Candidates found by web search were NOT verified and NOT enabled:
Wikimedia Commons files (for example "Maize farming in Kenya", "Maize push-pull farm at
ICIPE, Mbita", "Women smallholder farmers in Kenya") showed CC licences on search snippets
only. The Commons page fetch returned HTTP 500 and the sandbox cannot reach
`commons.wikimedia.org`. Each would need a direct licence and author check, and the host
would need explicit approval before a CSP change.

## 6. Dependency inventory (read-only, no deletion)

Untracked feed-engine files (`lib/feed/feed_engine.php`, `lib/feed/feed_policy.php`,
`config/feed_sources.php`, `cron/feed_ingest.php`,
`database/migrations/2026_12_29_feed_engine.sql`):

- Referenced only by themselves. No endpoint, Render cron, Dockerfile or CI config calls them.
- Writes its own tables (`feed_sources`, `feed_items`, `feed_source_daily_usage`,
  `feed_ingestion_runs`, `feed_ingestion_locks`). It does not write `community_posts` or
  `community_research_sources`. It is a second, competing store.
- Recommendation: retire, after approval. Functions in `feed_policy.php` that are pure
  (item status, image rights, clean text, date parsing, canonical hash) can migrate into the
  community pipeline if still wanted. Nothing is deleted until the exact list is approved.

## 7. Tests

See the section "Verification" in the final report. Mocked database tests are labelled as
mocked. The mixed-feed SQL (`mixed_feed_db.php`) has no executed test; it needs the staging
TiDB checklist below.

## 8. Live checklist (not yet run)

- Staging TiDB: apply migrations; seed one verified-rights research row and one farmer post;
  call `feed.php?feed=mixed` for `sort=new` and `sort=trending`, `geo=kenya`, and two pages;
  confirm no duplicates, research on page two, and `invalid_cursor` for a tampered cursor.
- Render: confirm the scheduled ingestion writes to TiDB (not to artifacts) and that the
  request path never calls an external provider.
- Browser: reader cards for research (source line, attribution link, no broken media).
