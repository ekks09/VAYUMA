# VAYUMA Stabilisation Fixes — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [x]`) syntax for tracking.

**Goal:** Fix the verified P0/P1 gaps from the 2026-12-25 whole-repo audit (checkout 403, missing prod migration 023, claim key, migration-runner footguns, blueprint/env drift, stale payments docs) in small verified batches.

**Architecture:** Keep the existing PHP/Apache/Render design. Repo-code fixes only where the code is wrong; operator-only steps (Render env values, applying SQL to prod TiDB, GitHub secrets) are documented checklists, never committed secrets. The curated Admin → Database Setup runner (`lib/setup_databases.php`) stays the interim canonical migration path.

**Tech Stack:** PHP 8.3 (mysqli/TiDB), Apache `.htaccess` allowlists, Render Blueprint YAML, Node `.cjs` source tests, GitHub Actions.

**Spec:** Whole-repo audit performed 2026-12-25 (app workflow, 99 migrations + staging SQL, Render deploy) plus live probes of `vayuma-app.onrender.com/health.php?check=*` and the operator-supplied production env export (presence/mode only, values never printed).

## Global Constraints

- No secret values in repo, logs, plans, or chat beyond prefix/length classification.
- Never run either `auto_migrate.php` against production TiDB as-is after these fixes without a backup; rollback/`000_drop_legacy` files must never be glob-applied.
- Payments gates stay fail-closed: no change may weaken `includes/payment_gate.php`.
- Production is a separate Render service outside `render.yaml`; blueprint changes affect staging only.
- Every code batch ends with `php -l` (XAMPP PHP) and the relevant node tests.

## Review Focus

- `api/market/quote.php` must return non-403 on Apache (checkout depends on its session token).
- Admin endpoints `heartbeat.php`/`health.php` must be reachable by the admin UI, still session/CSRF-guarded in PHP.
- Migration runner must skip `*_rollback.sql` and `community/000_drop_legacy.sql`, must not skip comment-headed statements, and must fail on checksum drift for already-applied files.
- Blueprint additions are `sync: false` (dashboard-prompted) — no defaults that look like real secrets.
- Docs must stop claiming payments are "hard locked / cannot be enabled"; the gate is opt-in (`PAYMENTS_ENABLED=1` + full mode-matched config).

---

### Task 1 (P0): Apache allowlists for quote + admin community endpoints

**Files:**
- Modify: `VAYUMA_8/vayuma/api/market/.htaccess` (add `quote`)
- Modify: `VAYUMA_8/vayuma/api/admin/community/.htaccess` (add `health|heartbeat`)
- Modify: `VAYUMA_8/tests/api_allowlist.test.cjs` (subdir allowlist completeness test)
- Modify: `VAYUMA_8/tests/community_ingestion.test.cjs` (expected admin allowlist regex)

- [x] **Step 1:** Add the subdir-completeness test first; run it and confirm it fails naming `quote`, `health`, `heartbeat`.
- [x] **Step 2:** Add the three names to the two `.htaccess` FilesMatch lists.
- [x] **Step 3:** Update `community_ingestion.test.cjs` expected regex.
- [x] **Step 4:** Run `api_allowlist`, `community_ingestion`, `market_store_feed`, `store_checkout`, `marketplace_mobile` tests; expect pass.
- [x] **Step 5:** Commit.

### Task 2 (P0/P1): Migration runner safety

**Files:**
- Modify: `VAYUMA_8/scripts/auto_migrate.php` (canonical runner: CLI guard, exclusions, comment-aware splitter, checksum verification)
- Modify: `scripts/auto_migrate.php` (replace broken duplicate with thin CLI wrapper requiring the canonical runner)

- [x] **Step 1:** In the canonical runner: refuse non-CLI SAPIs; exclude `*_rollback.sql` and `community/000_drop_legacy.sql` from the glob with an explanatory comment; strip leading `--`/`/* */` comment lines from a statement chunk instead of skipping the whole chunk; when fetching applied rows also fetch `checksum` and abort loudly if a recorded checksum differs from the file's current sha1.
- [x] **Step 2:** Replace root `scripts/auto_migrate.php` body with a CLI guard + `require` of `../VAYUMA_8/scripts/auto_migrate.php` (its `__DIR__`-relative paths then resolve correctly).
- [x] **Step 3:** `php -l` both files (XAMPP PHP at `C:\xampp\php\php.exe`).
- [x] **Step 4:** Run any tests pinning auto_migrate content; update pins if the wrapper changes asserted strings.
- [x] **Step 5:** Commit. (Applying 023 to prod TiDB remains an operator step via Admin → Database Setup.)

### Task 3 (P1): Blueprint + env template completeness

**Files:**
- Modify: `render.yaml` (staging-only; add `sync: false` keys: `VAYUMA_COMMUNITY_INGEST_TOKEN`, `BREVO_API_KEY`, `BREVO_SENDER_EMAIL`, `BREVO_OTP_TEMPLATE_ID`, `BREVO_RESET_TEMPLATE_ID`, `VAYUMA_PUBLIC_URL`, `NVIDIA_API_KEY`, `PAYSTACK_PUBLIC_KEY`; value keys `VAYUMA_PASSWORD_RESET_ENABLED=1`, `VAYUMA_AUTH_DIAGNOSTICS=0`)
- Modify: `VAYUMA_8/vayuma/config/env.example.php` (full key list with empty placeholders)

- [x] **Step 1:** Add keys; keep comment that production is configured separately.
- [x] **Step 2:** Expand env example to cover Brevo, NVIDIA, Paystack modes, staff/onboarding, claim key, ingest token, diagnostics.
- [x] **Step 3:** Validate YAML parses; run `scripts/verify_render_docker_context.py` checks if runnable without Docker.
- [x] **Step 4:** Commit.

### Task 4 (P1): Payments documentation truth

**Files:**
- Modify: `README.md:46`, `VAYUMA_8/README.md:9,33,252`

- [x] **Step 1:** Replace "hard locked / cannot be enabled / keep PAYMENTS_ENABLED=0" claims with the actual gate: opt-in, mode-matched (`APP_ENV=production`+`PAYSTACK_ENV=live`+`sk_live_` in prod; test keys elsewhere), `PAYMENTS_ENABLED=0` is the emergency stop; repo does not carry prod credentials.
- [x] **Step 5:** Commit. (Operator decision on prod posture already evidenced by the supplied prod env: live mode is configured; merchant-readiness checklist remains in `PAYSTACK_PRODUCTION_READINESS.md`.)

### Task 5 (Operator steps — cannot be done from the repo)

- [ ] Generate a stable base64 32-byte `VAYUMA_FARMER_ID_KEY`, set it (and optionally `VAYUMA_ONBOARDING_PHONES`, `VAYUMA_ADMIN_USER_IDS`) on the **production** Render service; verify `health.php?check=onboarding` → `claim: ready`.
- [ ] Admin → Database Setup → Apply, to land migration 023 on prod TiDB; verify `health.php?check=community` schema flips true.
- [ ] Ensure the GitHub Actions secret `VAYUMA_COMMUNITY_INGEST_TOKEN` exists and matches the Render value; re-run Community Feed Refresh; verify ingestion leaves `never_run`.
- [ ] Rotate the short staff passphrases (10/13 chars in the supplied export) to long random passphrases in Render → Environment.
- [ ] Decide the dead-ticks scheduler (Render cron services vs token-guarded HTTP ticks) — design task, deliberately not improvised here.

### Task 6 (P2, follow-up batches)

- Reconcile duplicate schema definitions (core vs Reddit community, paybill trial ENUM, bundle-only columns), `cooperative_profiles` broken save path, `marketplace_orders` phantom counts, missing `(status,created_at)` index, N+1s, interpolated SQL in `api/fd_market_prices.php`, hardcoded admin ID review, ephemeral sessions/uploads strategy.
