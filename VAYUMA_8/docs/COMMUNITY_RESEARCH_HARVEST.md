# Community research sourcing (pre-launch)

The harvest tool is a **private source index**, not a community-post publisher. Run it only after confirming that the selected feeds and APIs permit the requested metadata collection. The tool does not scrape Reddit, fetch full article bodies, download photos, invent comments/votes/authors, or write to `community_posts`.

## Run

From `VAYUMA_8/`:

```sh
python3 scripts/harvest_community_research.py --target 500
```

Outputs are written under `storage/community_research/` (ignored by Git):

- `community_research_sources.jsonl`
- `community_research_sources.csv` — suitable for TiDB Cloud CSV import

The process deduplicates by normalized source URL, applies a one-second request spacing, retries limited failures, uses an allowlist for fetch hosts, and caps response size. It returns exit code 2 and reports the shortfall if the available sources cannot provide 500 unique, relevant records. It does not pad with duplicates or fabricate records. This sandbox cannot access the listed source hosts, so no live harvest has been run and no 500-row dataset is claimed.

RSS descriptions are capped at 500 characters as source notes. ReliefWeb and Wikipedia are indexed as references (title and link only). Source terms and image rights are recorded as unknown/unverified. An RSS image enclosure, when present, is metadata only and must not be rendered until rights are checked.

## Database workflow

1. Back up the intended TiDB database and confirm its schema name.
2. Review the targeted cleanup preview in `vayuma/database/operations/community_seed_cleanup.sql`. It targets only seeded posts by the official Vayuma profile; it does not touch member-authored posts. Its optional UPDATE is reversible. If you need a permanent purge instead, use `vayuma/database/operations/community_seed_purge.sql` only after backup and preview: it defaults to confirmation off, deletes associated interactions too, and cannot be undone after commit.
3. Apply `vayuma/database/migrations/2026_12_community_research_queue.sql`.
4. Import the CSV into `community_research_sources`, mapping the matching columns. Do **not** import into `community_posts`.
5. Check each source's terms and each image's license/attribution. Reject or remove anything that does not permit the intended use. Write original, locally relevant question/prompt cards with factual claims reviewed against suitable agricultural sources, then publish through the normal moderated VAYUMA workflow.

The existing checked-in seed corpus and Admin dashboard seed action are left intact for rollback/audit. Do not click “Seed starter content” after purging unless you deliberately want that old corpus reinserted. This change does not connect to TiDB or delete production data. Public-feed publication, engagement numbers, and image rights must remain honest; do not impersonate contributors or manufacture social proof.
