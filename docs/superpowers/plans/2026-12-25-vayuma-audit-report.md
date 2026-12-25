# VAYUMA — Repo Audit: Gaps, Consistent Bugs, Architectural Flaws & Fix Plan

**Date:** 2026-12-25 (UTC)  
**Repo:** `C:\Users\USER\Downloads\VAYUMA PROJECT` (clone of https://github.com/ekks09/VAYUMA.git)  
**Branch:** `main`, up to date with `origin/main`, latest commit `5b608e8`  
**Working tree:** 7 modified (uncommitted) PHP files + 3 untracked items  
**Deploy target:** Render (staging `vayuma-staging` via `render.yaml`; production is a separate Render service outside the Blueprint)  
**Database:** MySQL-compatible, TiDB under evaluation (port 4000)  
**Stack:** PHP 8.3 + Apache, no framework; ~100 includes, ~150 migrations, ~200 Node/jsdom tests, community feed Python pipeline, PWA, 19 stakeholder roles, EN/SW, Paystack opt-in fail-closed

---

## 0. Executive Summary

The codebase is actively maintained (recent stabilisation commits are present) and several security-critical areas are well handled (TLS-forced DB connections, CSRF via `random_bytes`+`hash_equals`, session fingerprint + idle/absolute timeouts, fail-closed Paystack gate, allowlist-based `.htaccess`). However, the audit found **one committed security-default flaw, one recurring silent-failure pattern, recurring interpolated SQL, a phantom-table metric, uncommitted working-tree fixes, config/env drift, stale asset cache tokens, and production-schema drift** (migration 023 not applied to prod TiDB). The production deploy is currently BLOCKED (Render still serves an old commit; no Render credentials/GitHub Deployment records in this sandbox).

**Top risks:** hardcoded admin ID `120001` in `config/admin.php`; errors silently swallowed across the app (blind in production); SQL string interpolation in community admin endpoints; `mp_orders`/`marketplace_orders` phantom metric; 7 uncommitted fixes not in the deployed commit; migration 023 missing on prod TiDB.

---

## 1. Repo & Deploy State (facts)

| Area | Detail |
|------|--------|
| Git | `main` @ `5b608e8` "fix(stabilisation): unblock marketplace quote, guard migration runners, declare missing env"; origin `ekks09/VAYUMA.git`; clean vs origin |
| Uncommitted modified (7) | `admin_dashboard.php`, `api/fd_market_prices.php`, `auth/save_profile.php`, `includes/admin_console.php`, `includes/agronomy_rules.php`, `lib/setup_databases.php`, `my_farms.php` |
| Untracked | `skills-lock.json`, `.agents/`, `database/migrations/025_produce_listings_status_created_index.sql` |
| `render.yaml` | staging-only Blueprint; `vayuma-staging`, docker, free plan, `autoDeploy: true`, branch `main`, `dockerContext: .`, `dockerfilePath: ./VAYUMA_8/Dockerfile`, `/health.php`, `DB_PORT=4000` (TiDB), `APP_ENV=staging`, `PAYMENTS_ENABLED=1`, `PAYSTACK_ENV=test`, `KES`; secrets `sync:false` |
| Dockerfile | `php:8.3-apache-bookworm`; `mysqli mbstring curl gd sodium zip exif` + python3/pil/certifi; copies `VAYUMA_8/vayuma/` and `scripts/community_seed_pipeline/`; listens `8080` |
| Production | Separate Render service outside `render.yaml`; serves commit `0421033` (stale); no deploy credentials/Deployment records in sandbox (PHASE8_ACCEPTANCE_REPORT.md) |
| Tests | `VAYUMA_8/tests/` ~200 files; local suite 878/846/32 (32 = pre-existing baseline, zero regressions) |
| Today's stabilisation plan | Tasks 1-4 marked done (htaccess allowlists, migration-runner safety, blueprint/env completeness, payments docs truth); Task 5 operator-only; Task 6 open P2 follow-ups |

---

## 2. Consistent Bugs & Gaps (prioritized)

### B1 — Hardcoded admin ID default (security / environment drift) — P0
**File:** `VAYUMA_8/vayuma/config/admin.php:16`  
`$ADMIN_USER_IDS = [120001];` is a committed default. `is_vayuma_admin()` (line 29-32) returns true for user ID 120001 in **every** environment unless overridden by `config/admin.local.php` or `VAYUMA_ADMIN_USER_IDS` env.  
**Impact:** If production TiDB happens to have a user with id 120001, that account is a site admin by default with no operator action. If not, the default is misleading dead weight that drifts from real admin allow-lists. Violates the "no secrets/hardcoded access in repo" principle.  
**Fix:** Remove the hardcoded `[120001]` default; start empty `[]` and require explicit configuration via `VAYUMA_ADMIN_USER_IDS` env or `admin.local.php`. Document that admin access must be explicitly provisioned per environment.

### B2 — Silent exception swallowing (observability / debuggability) — P0
**Pattern:** Dozens of `catch (Throwable $ignored) {}` / `catch (Throwable $e) { error_log(...) }` blocks that discard errors. Confirmed in: `admin_dashboard.php:25,31,96,106,116,140`; `buyer_dashboard.php:66,94`; `crop_health.php:109,201,218,236,250`; `deliveries.php:7`; `extension_*.php`; `ai_chat_api.php:160,195,208`; `admin_ai_dashboard.php:38,50`; `admin_marketplace.php:71,109,141,170,207`; `admin_subscriptions.php:313`; `verify_otp.php:65,127`; `forgot_password.php:65`; `cron/*.php`.  
**Impact:** In production, failures are invisible (logged only, if at all). Operators cannot tell whether the DB, Paystack, community feed, or subscriptions are broken. This is the single biggest debuggability gap.  
**Fix:** Adopt a fail-loud-or-degrade-explicitly rule: (a) never swallow with an empty catch; (b) where a graceful fallback is intended, set a clearly-named availability flag (`$communityAvailable = false`) and surface it in the UI/health endpoint; (c) add a `DB_DIAGNOSTICS`-gated health endpoint that reports which subsystems are down instead of silent 503s.

### B3 — Interpolated / non-prepared SQL in community admin endpoints — P0
**Files:** `api/community/moderate.php:38` (`UPDATE {$table} SET status = '{$status}' WHERE id = {$targetId}`), `api/community/report.php:57` (`SELECT ' . $targetFields . ' FROM ' . $targetTable . ...`), `api/community/set_handle.php:77` (`INSERT IGNORE INTO community_circle_members (profile_id, circle_slug) VALUES ({$pid}, '...')`), `api/community/follow.php:30,31,46,47`, `api/community/mark_seen.php:22,25`, `api/community/notifications_read.php:16,20`, `lib/Feed.php:460,538,644` (ORDER BY with interpolated ints), `lib/setup_databases.php:189` (CREATE TABLE from migration body — internal, lower risk).  
**Impact:** `real_escape_string`-guarded value interpolation is better than raw, but interpolating identifiers (`$table`, `$targetFields`, `$targetTable`) and status strings is SQL injection surface if any of those ever derive from request input. `moderate.php` and `report.php` are admin-write endpoints — high value target.  
**Fix:** Replace identifier interpolation with an allowlist map (e.g. `$allowedTables = ['community_posts'=>..., 'community_reports'=>...]`; `$allowedStatuses = ['published','removed','hidden','pending_review']`) and use prepared statements for all values. Audit every `$conn->query("...{$var}...")` occurrence.

### B4 — Phantom / ambiguous table references (marketplace orders metric) — P1
**File:** `admin_dashboard.php:79` — `'orders' => $scalar('SELECT COUNT(*) FROM mp_orders'), // new store table; marketplace_orders never existed (count always read 0)`  
**Context:** `orders_marketplace.sql` alters an `orders` table (adds `produce_listing_id`, `seller_id`, etc.), but the dashboard queries `mp_orders`. `account_admin.php:265` references `orders o LEFT JOIN produce_listings pl`. No migration found that creates `mp_orders` (only alters `orders`).  
**Impact:** The admin "orders" metric always reads 0 — misleading ops dashboard; the codebase cannot decide whether the orders table is `orders`, `mp_orders`, or `marketplace_orders`.  
**Fix:** Decide the canonical orders table (`mp_orders` per the store pattern), create it via a dedicated idempotent migration, update `admin_dashboard.php` and `account_admin.php` to use it consistently, and remove the `marketplace_orders` ghost comment.

### B5 — Uncommitted working-tree fixes not in the deployed commit — P0 (deploy risk)
The 7 modified files are **not committed**. `render.yaml` auto-deploys from `main` (`5b608e8`), so a Render rebuild ships code **without** these fixes: `save_profile.php` white-screen-on-missing-tables fix, `fd_market_prices.php` N+1→grouped-SQL fix, `admin_dashboard.php` community sync guard (disabled-with-reason), `admin_console.php` read-only diagnostics, `agronomy_rules.php`, `setup_databases.php` (migration runner incl. `025_*`), `my_farms.php` (batched locations, no N+1).  
**Impact:** The live deployment is running older, buggier code than the working tree. Any redeploy loses these fixes.  
**Fix:** Commit the 7 modified files (and the untracked `025_*` migration + `skills-lock.json` if intended) to `main` before any redeploy.

### B6 — Stale asset cache tokens (build identity not applied) — P1
**Evidence:** `app_version.php` docs state 149 page scripts still hand-mint `?v=2`, `?v=brand-2`, `?v=20261218` tokens; `scripts/versioning/build_stamp.php --write` normalises them but has **not** been run (it warns it touches 139 page scripts and invalidates 18 audit suites). `vayuma-sw-cache-v54` literal referenced in docs.  
**Impact:** After a deploy, browsers keep serving stale HTML/CSS/JS because asset URLs lack content hashes — "I edited it but the app still shows the old version."  
**Fix:** Run `php scripts/versioning/build_stamp.php --write` as its own reviewed commit, then run `node --test VAYUMA_8/tests/*.test.cjs` to re-pin any suites asserting exact `?v=` strings. Make `--check --fail-on-drift` part of CI pre-deploy.

### B7 — Config / env fragmentation — P1
Multiple config sources with unclear precedence: `config/admin.php` (hardcoded PHP array), `config/env.example.php` (array, copy-to-env.php pattern), Render environment variables, `.env` files, `paystack.local.php`. `env.example.php` omits several `render.yaml` secrets (`DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `PAYSTACK_SECRET_KEY`, `PAYSTACK_WEBHOOK_SECRET`, `PAYSTACK_WEBHOOK_SECRETS`, `PAYSTACK_SUBSCRIPTION_CALLBACK_URL`, `PAYSTACK_MARKETPLACE_CALLBACK_URL`, `PAYSTACK_WEBHOOK_URL`, `DB_SSL_CA`).  
**Impact:** Operators can't tell which source wins; local setup is error-prone; Render env drift vs the blueprint.  
**Fix:** Document a single precedence order (Render env > `config/env.php` > `config/env.example.php` defaults > no fallback for secrets). Expand `env.example.php` to list every `render.yaml` key with empty placeholders. Add a config-validation health check that reports missing/undefined keys at startup.

### B8 — Production schema drift (migration 023 not applied) — P0 (operator task)
**File:** `database/migrations/023_community_artifact_post_keys.sql` exists on disk (24-Dec-26) and is registered in `lib/setup_databases.php:41`, but per PHASE8_ACCEPTANCE_REPORT.md it is **not applied to production TiDB**. The app code expects `community_hidden_posts.post_key` and `community_reports.post_key` columns.  
**Impact:** Community hide/report/artifact features fail on production (schema mismatch).  
**Fix:** Operator applies 023 via Admin → Database Setup (one-tap runner) on prod TiDB; verify `health.php?check=community` schema flips true. (Cannot be done from repo — see Operator checklist below.)

---

## 3. Architectural Flaws (prioritized)

### A1 — God / shallow modules — P1
- `lib/setup_databases.php`: migration runner + status reporter + community-schema converger + sample-data seeder (multiple responsibilities in one file).
- `includes/admin_console.php`: mixes market listings, community moderation, source-ingestion diagnostics, heartbeat, and artifact publishing.
- `includes/language.php`: 73 KB i18n god module.
**Fix:** Decompose into focused modules with small interfaces (per `codebase-design` depth principles): a `migration_runner.php` (apply/skip/checksum only), a `community_diagnostics.php` (read-only source health), and keep `language.php` as a pure translation map with a thin loader.

### A2 — No repository/data-access abstraction — P1
Raw `mysqli` calls are scattered across ~100 PHP files (`api/community/*`, `admin_dashboard.php`, `lib/Feed.php`, `config/db.php` callers). No Repository/DAO layer, no query builder, no central transaction boundary.  
**Impact:** Hard to unit-test, hard to migrate off TiDB/MySQL, SQL injection surface (B3) is distributed instead of centralised.  
**Fix:** Introduce a thin database adapter seam (e.g. `Vayuma_DB` with `select`, `insert`, `update`, `delete`, `transaction`) and route all new queries through it; migrate high-risk paths (community writes, admin moderation) first.

### A3 — Hardcoded environment assumptions — P1
- `config/admin.php:16` hardcodes `[120001]` (B1).
- `Dockerfile` hardcodes `/var/www/html/vayuma` document root and port `8080`.
- Build paths hardcoded to repository-root `scripts/community_seed_pipeline/` with no provisioning of feed artifacts into the app context (noted in `community_pipeline_stage.patch`).
**Fix:** Parameterise document root/port via env; remove hardcoded admin ID; decide and implement the feed-artifact packaging story (build from repository root, or fetch versioned artifacts from durable object storage at deploy/runtime) — Render local disk is ephemeral.

### A4 — Ephemeral local storage on Render — P1
Uploads (`vayuma/uploads`), backups, sessions, and mirrored feed images (`assets/community-media/`) live on local disk. Render's free tier disk is ephemeral; `.dockerignore` excludes `uploads` and `backups`. The community pipeline note states mirrored WebP files "do not ensure they persist across a Render redeploy."  
**Impact:** User uploads and feed images lost on redeploy; sessions not durable.  
**Fix:** Document that durable storage (object store for uploads/feed media, external session store) is required before production; gate avatar/produce uploads behind `VAYUMA_AVATAR_STORAGE=tidb` only after TiDB capacity/backup/restore verification.

### A5 — Duplicated / divergent schema definitions — P1 (Task 6)
Task 6 lists "duplicate schema definitions (core vs Reddit community, paybill trial ENUM, bundle-only columns)". `schema_guard.php` lists requirements keyed by migration file; `staging/sql/` has review/`ALL_IN_ONE` candidates that may duplicate migration definitions.  
**Fix:** Consolidate to one canonical migration per table/column; mark `staging/sql/` as reference-only (not applied); add a CI check that `setup_databases.php` `vayuma_setup_files()` matches the actual migration files on disk.

### A6 — Production not declared in `render.yaml` — P0 (deploy governance)
`render.yaml` is explicitly "staging service only"; production config lives in Render's protected settings outside this repo.  
**Impact:** Staging/prod config drift is invisible; no Infrastructure-as-Code for production.  
**Fix:** Maintain a separate, access-controlled production Blueprint (or document the exact production env set in a `PRODUCTION_ENV.md` checklist) and a pre-deploy diff check between staging and production `sync:false` keys.

---

## 4. Workflow & Deploy Issues

| # | Issue | Severity |
|---|-------|----------|
| W1 | 7 uncommitted fixes; auto-deploy builds `main` only | P0 |
| W2 | Production deploy BLOCKED (stale commit `0421033`, no creds/Deployment records in sandbox) | P0 |
| W3 | Task 5 operator steps cannot be performed from repo (Render env values, prod SQL, GitHub ingest token, passphrase rotation, dead-ticks scheduler) | P0 |
| W4 | `build_stamp.php --write` not run; 149 files keep hand-minted `?v=` tokens | P1 |
| W5 | `verify_render_docker_context.py` not yet run in CI to guard the empty-context bug (prior 2B-context deploy) | P1 |
| W6 | No staging↔production config diff process | P1 |

---

## 5. Fix Plan (prioritized batches)

> Per `writing-plans`: every code batch ends with `php -l` (XAMPP PHP) and the relevant Node tests. No secret values committed. Payments gate stays fail-closed. Production is a separate Render service; blueprint changes affect staging only.

### Batch 1 — Security & observability (P0) — do first
1. **Remove hardcoded admin default** — `config/admin.php:16`: `$ADMIN_USER_IDS = [];` (require explicit env/local config). Verify `is_vayuma_admin()` returns false for all IDs until configured.
2. **Stop silent swallowing** — Replace empty `catch (Throwable $ignored) {}` blocks on user-facing write paths (`admin_dashboard.php`, `admin_marketplace.php`, `admin_subscriptions.php`, `verify_otp.php`, `forgot_password.php`) with either a rethrow, a 503, or an explicit availability flag surfaced in UI/health.
3. **Commit working-tree changes** — `git add` the 7 modified PHP files + `025_*` migration; commit to `main` before any redeploy.

**Verification:** `php -l` on every touched file; `git status` clean; `admin_dashboard.php` loads with a non-admin session → 403.

### Batch 2 — SQL safety & phantom tables (P0/P1)
1. **Allowlist + prepared statements** for interpolated identifiers in `api/community/moderate.php`, `api/community/report.php`, `api/community/set_handle.php`, `api/community/follow.php`, `api/community/notifications_read.php`. Add `$allowedTables`/`$allowedStatuses` maps.
2. **Canonical orders table** — confirm whether `mp_orders` or `orders` is canonical; add an idempotent migration creating `mp_orders` if missing; update `admin_dashboard.php:79` and `account_admin.php:265` to use it consistently; remove the `marketplace_orders` ghost comment.
3. **Audit remaining `{$var}` interpolations** — grep `->query\(.*{$` across `vayuma/` and convert or allowlist each.

**Verification:** `php -l`; write a focused test asserting `moderate.php` rejects a non-allowlisted table name; run `tests/api_allowlist.test.cjs` and `tests/community_ingestion.test.cjs`.

### Batch 3 — Config, env & versioning (P1)
1. **Expand `config/env.example.php`** to list every `render.yaml` key (DB creds, Paystack secrets, Brevo, ingest token, staff/claim keys, NVIDIA) with empty placeholders.
2. **Document config precedence** (Render env > `config/env.php` > example defaults; no fallback for secrets).
3. **Run build stamp** — `php scripts/versioning/build_stamp.php --write` as its own commit; re-pin audit suites asserting exact `?v=` strings; add `--check --fail-on-drift` to CI pre-deploy.
4. **Run `scripts/verify_render_docker_context.py`** to confirm the build context isn't empty (guard against the 2B-context deploy).

**Verification:** YAML parses; `build_stamp.php --check --fail-on-drift` exits 0; context verifier prints "Render Docker context verification passed".

### Batch 4 — Architecture cleanup (P1/P2)
1. **Decompose `lib/setup_databases.php`** — split migration runner from community converger and sample data.
2. **Introduce a thin DB adapter seam** — route community write paths through it first.
3. **Resolve schema duplication** — align `schema_guard.php` requirements with actual migration files; add CI check.
4. **Document durable-storage requirement** for Render (object store for uploads/feed media; external session store) before production.

**Verification:** `php -l`; relevant test suites green.

### Batch 5 — Operator checklist (cannot be done from repo) — P0
1. Generate stable base64 32-byte `VAYUMA_FARMER_ID_KEY`; set on production Render (+ optionally `VAYUMA_ONBOARDING_PHONES`, `VAYUMA_ADMIN_USER_IDS`); verify `health.php?check=onboarding` → `claim: ready`.
2. Admin → Database Setup → Apply migration 023 on prod TiDB; verify `health.php?check=community` schema true.
3. Ensure GitHub Actions secret `VAYUMA_COMMUNITY_INGEST_TOKEN` matches Render value; re-run Community Feed Refresh; verify ingestion leaves `never_run`.
4. Rotate short staff passphrases (10/13 chars) to long random passphrases in Render → Environment.
5. Decide dead-ticks scheduler (Render cron services vs token-guarded HTTP ticks).

**Verification:** production `health.php?check=payments` / `?check=community` / `?check=onboarding` report ready; deployed commit advances past `0421033`.

---

## 6. What is already good (do not regress)

- DB TLS forced for all non-loopback connections (`db.php`, `db_tls.php`).
- CSRF via `random_bytes(32)` + `hash_equals` (`csrf.php`).
- Session fingerprint + 30-min idle / 12-h absolute timeouts (`auth_session_guard.php`).
- Paystack fail-closed gate (`payment_gate.php`, mode-matched keys, KES, HTTPS callbacks, 299 bps fee preserved).
- `.htaccess` allowlists: `api/market/.htaccess` includes `quote`; `api/admin/community/.htaccess` includes `health|heartbeat` (stabilisation Tasks 1-2 complete).
- `trigger_ingest.php` / `health.php` are properly session+CSRF+token-gated with human-readable `message`+`tone` responses (no raw payload dump).

---

**Recommended next step:** Start with Batch 1 (remove hardcoded admin ID, stop silent swallowing, commit the 7 working-tree files), then run Batch 2 verification tests. I can execute any batch once you confirm the approach.