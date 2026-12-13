# VAYUMA Community Feed — Shuffle Algorithms (2026-12-12)

The feed runs a stack of named algorithms so that **a post never appears twice
for a viewer** and **two different screens never show the same slice at the
same time**. Implementation: `vayuma/lib/community/Feed.php` +
`vayuma/api/community/feed.php` + `assets/js/community.js` (`screenNonce`).

| # | Algorithm | Guarantee | Where |
| --- | --- | --- | --- |
| A1 | **Stratified 64-bucket walk** | Deterministic per-profile walk of `shuffle_bucket 0..63` seeded by `crc32(profile)%64`; a scroll session advances bucket by bucket with an id cursor. | `vayuma_cf_foryou`, `vayuma_cf_circle` (best) |
| A2 | **Screen Deck Partitioning** | Every screen key (tab+sort+circle, plus a per-load nonce) is assigned one of 4 disjoint bucket decks (`bucket ≡ deck (mod 4)`). Different screens walk **different buckets by construction** — no shared slice, even before impressions are marked. | `vayuma_cf_deck`, `vayuma_cf_deck_sql`, deck-aligned walks |
| A3 | **Zero-Repeat Memory** | `community_post_views` (`NOT EXISTS`) excludes every post already served anywhere — across all screens and tabs. A post never appears twice. (2026-12-13: when the table is absent in a partial migration, the filter degrades out instead of failing the feed.) | `vayuma_cf_unseen_filter`, `mark_seen.php` |
| A4 | **Weighted Sampling Without Replacement** (Efraimidis–Spirakis) | Leftover fills are drawn by quality-weighted keys `u^(1/w)`, so higher-quality posts surface more often without ever repeating within the draw. | `vayuma_cf_weighted_pick` |
| A5 | **Deterministic Page Permutation** | Order keys come from a seeded RNG stream per `(profile, screen, page)` (`vayuma_cf_page_seed`). The same screen replays its exact order on refresh; a different screen (or another tab, via `nonce`) never matches it. | `mt_srand(page_seed)` + `_k` order keys |
| A6 | **Circle Interleave (anti-cluster)** | No two consecutive posts share a circle; joined circles get 4× weight in the A/F/D/P slot allocation (largest remainder + 2 county seats). | `vayuma_cf_allocate`, interleave in `vayuma_cf_foryou` |
| A7 | **Freshness Waves + Recap Recycle** | 72-hour fresh farmer slots, `valid_until` alert window, and a >30-day recap pool (badge `recap`) when the unseen pool runs dry. | `vayuma_cf_recycle`, `vayuma_cf_range_sql` |

## Screen keys

`api/community/feed.php` derives `screen = tab[:circle][:sort]` and appends the
client `nonce` when present. The key is stored in the pagination cursor
(`{v,c,fa,n,s}`) so one scroll session stays on its deck and its seeded order.

## Load & moderation states

- `risk_tier A` — safe guidance → `published`
- `risk_tier B` — doses/chemicals (generic wording only) → `published`
- `risk_tier C` — health claims → `pending_review` (human moderation)

See `storage/corpus/SOURCES.md` for content provenance and licences.
