# Community migrations: application record and order

Filename note: this file keeps its original name for existing references. Its content is now a record of what was applied, not a list of pending work.

## Status

- **Applied manually to the hosted TiDB database `vayuma_db`** (TiDB `8.0.11-TiDB-v8.5.3-serverless`), reported by the operator as **29 December 2026**. The operator ran the SQL by hand in the hosted TiDB SQL editor. This repository did not execute it.
- Post-migration verification queries were reported as passing by the operator (19 new research columns, 39 total research columns, the eight planned indexes present, the column types below).
- The repository does not run migrations automatically. Any further schema change needs its own reviewed migration file.

## Stages

| # | File | Status | What it did |
|---|------|--------|-------------|
| 0 | `2026_12_community_research_queue.sql` | **Pre-existing. Not executed by this work.** The table `community_research_sources` already existed with its base structure before this work. | Creates the base research table (kept as is). |
| 1 | `2026_12_29_community_post_signals.sql` | Applied manually | Creates `community_post_signals`. `profile_id` is `BIGINT UNSIGNED`, matching `community_profiles.id`. Unique key `uq_post_signal (profile_id, post_key, signal)`. Index `idx_post_signal_post (post_key)`. |
| 2 | `2026_12_30_community_research_policy.sql` | Applied manually | Adds 14 policy and image-rights columns to `community_research_sources`. Index `idx_research_canonical (canonical_key)`. |
| 3 | `2026_12_31_community_mixed_feed_geo_indexes.sql` | Applied manually | Adds 5 geography columns to `community_research_sources` (`geo_verification` defaults to `unverified`). Indexes `idx_research_mixed_time`, `idx_research_geo` (research), `idx_mixed_chrono`, `idx_mixed_trend` (`community_posts`). |
| 4 | `2026_12_31_community_research_reevaluation_audit.sql` | Applied manually | Creates `community_research_policy_audit`. `actor_user_id` is `INT`, matching `users.id`. `before_state` and `after_state` are `JSON`. |

Stage 0 was not run by this work. Stages 1 to 4 were run by the operator from SQL equivalent to these files. The operator's version was executed after `USE vayuma_db;`. Its index guards compare the index name and the column list from `information_schema.statistics`, which is the same logic as the repository files.

## Verified state after application (operator-reported)

- New tables: `community_post_signals`, `community_research_policy_audit`.
- Research columns: 19 new, 39 total.
- Indexes: all eight planned indexes present, each once.
- Types: `community_post_signals.profile_id` `BIGINT UNSIGNED NOT NULL`; `community_research_policy_audit.actor_user_id` `INT NOT NULL`; `before_state` and `after_state` `JSON NOT NULL`.
- Row counts: `community_posts` 53; `community_research_sources` 0; `community_post_signals` 0; `community_research_policy_audit` 0.
- No destructive change was made. No existing row was modified or deleted.

## Not covered by this record

- `2026_12_29_feed_engine.sql` is a separate feed-engine migration. It is not part of these stages, was not applied, and is not required by the code paths checked. See `docs/community_tidb_render_handoff.md`, section 7.
- `2026_12_community_reddit_feed.sql`, `2026_12_14_full_rebuild.sql` (destructive) and any other earlier Community migration are not part of this record and were not run by this work.
- `2026_12_crop_stage_lock.sql` and `2026_12_synced_mutation_fingerprint.sql` are unrelated to Community.

## Notes

- Re-running a stage should be a no-op, because each statement uses `IF NOT EXISTS` or an `information_schema` guard. This has not been run against the hosted database. Do not re-run a stage unless its pre-check shows it is needed.
- Any future change to these tables must be a new, reviewed migration file. Do not alter applied tables by editing old files.
