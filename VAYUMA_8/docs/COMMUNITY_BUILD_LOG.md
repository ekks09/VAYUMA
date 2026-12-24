# VAYUMA COMMUNITY REBUILD — BUILD LOG

**Order (2026-12-12):** "drop existing design and create a new Community (Social)
Feed first service with multiple feed managing algorithms" — executed against
`docs/COMMUNITY_SPEC.md` (v2, pasted by the owner, copied into the repo).

## Phase 0 — recon (spec §1.1)

| # | Question | Answer |
|---|----------|--------|
| 1 | DB engine | TiDB Cloud in production (env `DB_HOST` gateway…tidbcloud.com). FULLTEXT unavailable → `search_text` + `LIKE` as specced. |
| 2 | `users.id` type | **INT** — every existing FK reference in the repo (`onboarding_records`, `user_avatars`, `password_reset_tokens`) binds `user_id INT`; `2026_12_password_reset_tokens.sql` states "Requires users(id) INT". `<USERS_ID_TYPE>` = `INT`. |
| 3 | Plumbing | `config/db.php` → **mysqli** `$conn` (never modified); `includes/csrf.php` → `vayuma_csrf_field()/vayuma_csrf_valid()`; session = `$_SESSION['user_id']` + `$_SESSION['logged_in']`. **Deviation A:** the spec asks for PDO; rule 3 (follow the repo on plumbing) → mysqli prepared statements everywhere (`$conn->prepare`), never string-interpolated values. |
| 4 | Old community files to drop | `farmer_community.php`, `community_inbox.php`, `api/community/{feed,comments,vote,moderate}.php`, `lib/community_reddit.php`, `assets/css/community-{feed,media,social}.css`, `assets/js/community-{reddit,votes}.js`, `assets/js/social-community.js`, legacy tables (see migration 000). The two pages are now **redirect stubs**; old CSS/JS/lib remain on disk because `profile.php`/`produce_details.php` still reference some helpers (dead but harmless). | **Executed 2026-12-24:** `lib/community_reddit.php` and `assets/js/community-reddit.js` are deleted (no `include`/`require`, no `<script src>`, and no migration creates a reddit-era table any more — see `tests/community_reddit_teardown.test.cjs`). The other names in this row are still present: `api/community/{feed,comments,vote,moderate}.php` are live HTTP endpoints routed by `api/community/.htaccess`, and `community-feed.css` / `community-social.css` are loaded by no page but still pinned by `social_store_audit`, `storefront_staff_flows` and `value_chain_community`, so removing them is a separate decision.
| 5 | Bottom nav + AI shield | Real nav renders `includes/components/floating_nav.php` → `.m-nav` dock; measured into `--bottom-nav-h` via ResizeObserver. AI shield = `.vayuma-ai-fab`; hidden on `body.community-route` (spec §4.12). |
| 6 | DB round-trip | Cannot measure from the build sandbox (no live DB). Budget "≤3 round trips per feed request" enforced structurally: snapshot (session-cached 5 min) + one `UNION ALL` + at most one recycle fill. **Flagged to owner:** measure `SELECT 1` ×20 from Render before launch. |
| 7 | Render plan | Free tier sleeps → stale-while-revalidate cached feed page (`#boot` + IndexedDB playbook) implemented in the client; recommend always-on instance before launch. |
| 8 | PHP modules | Local harness is php-wasm (no GD/Imagick guarantees). Image re-encode degrades gracefully (upload accepted, EXIF stripped by re-encode when GD exists; WebP when `imagewebp` exists). **Known stub S1.** |

## Phases shipped in this pass

- **Phase 1** — `database/migrations/community/000_drop_legacy.sql` (children-first teardown),
  `001_core.sql` (15 tables, no FK/FULLTEXT/AFTER), `002_seed.sql` (15 circles +
  official `@Vayuma_VC` as `user_id NULL`). Editor bundle:
  `staging/sql/20_community_rebuild_ALL_IN_ONE.sql`; plus
  `staging/sql/21_safe_topup_otp_reset.sql` (idempotent OTP/reset tables).
- **Phase 2** — `lib/community/Feed.php`: the feed-managing algorithms
  1 For You (A/F/D/P slot plan + largest-remainder circle allocation + 64-bucket
  walk), 2 Following (1:2 interleave with unseen VC pool), 3 Circle best,
  4 Circle new, 5 Top (day/week/month/all), 6 Recap recycle (≥30 d),
  7 Search (`search_text LIKE`). `api/community/mark_seen.php` (INSERT IGNORE ≤50),
  `vote.php` (transaction, absolute-vote idempotent, karma). Loader
  `scripts/seed_vc_posts.php`; fixture/orphan tools `scripts/community_orphans.php`.
- **Phase 3** — UI shell `community.php` + `assets/css/community.css` (spec §3
  tokens verbatim) + `assets/js/community.js`; `.cm-*` class contract; nav-height
  variable; AI shield hidden on community routes.
- **Phase 4** — post detail, comment tree (depth ≤ 6, Best/New/Top), lightbox
  (pinch/double-tap/swipe-dismiss), Me sheet, post menu (save/share/copy/follow/
  mute/hide/report/block/Ask Vayuma AI).
- **Phase 5** — handle sheet (1.5 s auto-open, 3 dismissals, live availability),
  composer (client compression WebP q78 ≤1000 px, draft autosave, risk safety
  hints), follow, circle join/leave/mute, notifications inbox + 60 s poll.
- **Phase 6** — circle directory/page, profile (posts/comments/saved), search
  (posts/circles/people), reports (3 distinct → auto-hide + author notice),
  block/hide, `api/community/moderate.php` admin actions.
- **Phase 7 (partial)** — offline outbox (localStorage queue + `online` flush),
  seen tracking (IO 65%/1.2 s → sendBeacon 4 s/`visibilitychange`/`pagehide`),
  data-saver image gate, EN/SW strings (Appendix B). **Standalone service worker
  `community/sw.js` not built** — the app-wide sw (network-first navigations)
  already owns the scope. **Known stub S2.**

## Known stubs (spec rule 9 — honest list)

- **S1** server-side image pipeline: WebP re-encode depends on GD/Imagick on the
  Render image (`php -m` there); degrade path uploads the compressed client blob.
- **S2** `community/sw.js` scoped SW + IndexedDB playbook cache (Phase 7 full) —
  app-level SW currently covers offline navigations.
- **S3** content pipeline (spec §9): harvest/extract/generate/QA tooling and the
  300→50k waves are **owner-run by design** (LLM + source downloads + review
  gate). Loader `scripts/seed_vc_posts.php` is ready; `tools/content/` and
  `storage/facts.csv` await the owner-approved Wave 0 process. KALRO/KEPHIS/PCPB/
  KAMIS/FAO remain verification-only per licence policy.
- **S4** Playwright geometry suite (`tests/community_geometry.js`, spec §13.1)
  ships in the repo but needs a live `BASE_URL` + `tests/auth.json` (same
  staging-runtime gate as earlier Playwright passes).
- **S5** admin moderation screen `/admin/community_moderation.php` — API actions
  exist (`api/community/moderate.php`); the queue list page is not built yet.

## Deviations

- **A.** mysqli prepared statements instead of PDO (repo plumbing, spec rule 3).
- **B.** Community routes are `community.php[?view=…]` instead of a
  `/community/` rewrite directory (repo serves flat PHP entry points);
  client History API views match the spec URL shapes where possible.
- **C.** Icons: exact Lucide SVGs via `assets/icons.svg` sprite (built from
  `lucide-static`), not a hand-fetched bundle — same names, same licence (ISC).

## Shipped follow-ups (2026-12-12)

- **T27 content engine (PR #63, `fef9cb9`)** — 50,617 sourced free agricultural
  posts generated from 3 open sources (HuggingFace agriculture QA Apache-2.0,
  Wikipedia Agriculture in Kenya CC BY-SA, hedgerow-garden crop data CC0) with
  licence attribution per post (`source_*` + `seed_key`); tiers A 40,764 /
  B 9,519 (published with caution) / C 334 (pending review). Feed shuffle
  algorithms A1-A7 documented in `docs/FEED_ALGORITHMS.md` (never-twice via
  `community_post_views`, screen-deck partitioning, deterministic permutation).
  Registration: `php scripts/seed_vc_posts.php --file=storage/seed_ready.jsonl.gz --wave=1 --batch=500`.
- **T28 workflow + visuals (PR #64, `e956226`)** — composer rebuilt as
  "Image + Tweet" (one hero text box; title optional and derived from the body;
  any text OR any photo posts; paste/drag-drop photos; upload progress bar;
  optional title/flair toggle). `create_post.php`: EXIF orientations 2-8 fixed,
  `image_color` stored, risk tier B published live (only C queues), rates
  8/hour + 30/day. Visual system: 471 generated field-note cards mixed with
  the photo library -> 446 distinct visuals across the 50k posts (spec 9.8).
  Feed: keep-exploring end-of-feed module, card hover lift, reduced-motion
  support; assets cache-busted `v=community-3`.
- **TiDB pack** — schema + seeds for the community service are idempotent in
  `vayuma/database/migrations/community/000-002` and mirrored in
  `staging/sql/20_community_rebuild_ALL_IN_ONE.sql`; safe to re-run.

## 2026-12-13 — resilience, join + wave-2 corpus (PRs #66, #67, #69)

- **Offline/empty-feed root cause** — PHP 8's default mysqli exception mode
  turned a single missing table (partial migration) into a 500 HTML page; the
  client's `res.json()` failed and the feed reported "offline" with no posts.
  Fixed at three layers: `core.php` targets `mysqli_report(OFF)` +
  `vayuma_cm_table_exists()`; `Feed.php` drops optional fragments (A3 views,
  hidden, blocks, votes/bookmarks/follows joins) when their tables are absent;
  `feed.php` + the `community.php` boot feed always answer with the JSON
  envelope / render the page.
- **Client resilience** — honest offline-vs-server error copy, 3 escalating
  auto-retries, engaging empty states on every tab, pull-to-refresh + tab
  refocus + 60s interval refresh (never mid-scroll). Assets `v=community-5`.
- **Dock layer-stack contract** — community z-tokens (`--z-hdr:1240 …
  --z-toast:1290`) sit above the shared bottom dock (`html body .m-nav`,
  z-index 1200); regression-pinned in `value_chain_community.test.cjs`.
  `.cm-pill` alignment fixed (36px visual + 44px tap overlay).
- **Registered-username join (spec 4.8.6)** — `set_handle`/`check_handle` let
  users join with a registered community username: own rows adopted, unlinked
  rows (`user_id` NULL/0) claimed, official accounts protected.
- **Recovery + OTP delivery (PRs #66-#68)** — Brevo sends are post-then-
  inline-fallback with 5/15s timeouts (templates can no longer lose a code);
  forgot/reset/verify rebuilt on the login stylesheet stack (the `.login-form`
  flex-gap class was missing on five forms); reset links are link-only, 15 min,
  one-use; recovery OTP removed entirely (user order).
- **Wave-2 corpus** — `scripts/build_seed_wave2.py` →
  `storage/seed_ready_wave2.jsonl.gz`: 2,200 validated posts (preflight 0 bad,
  all imaged) weighted into the thin circles (livestock, poultry, dairy,
  fish-bees, weather, irrigation, market). Load with
  `php scripts/seed_vc_posts.php --file=storage/seed_ready_wave2.jsonl.gz --wave=2 --batch=500`
  alongside wave 1 (50,617). A starter-feed SQL pack (24 posts + personas) is
  documented in PR #69's conversation for instant feed population.
