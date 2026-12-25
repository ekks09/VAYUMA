# VAYUMA — Comprehensive Backend & Frontend Stabilisation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Fix all verified workflow bugs, architectural flaws, silent failures, SQL injection surfaces, N+1 queries, phantom-table metrics, per-request migration calls, hardcoded admin IDs, Paystack split/subaccount failure modes, and UI/UX inconsistencies across password recovery, sign-in/sign-up, marketplace, community feed, and dashboards — without touching CSS colors/themes or removing working UI materials.

**Architecture:** Incremental, batch-based fixes. Each batch ends with `php -l` on touched files and the relevant Node test suite. No destructive DB changes (all migrations additive + guarded). Payments gate stays fail-closed. Production is a separate Render service; blueprint changes affect staging only. No secret values committed.

**Tech Stack:** PHP 8.3 + MySQL/TiDB + Apache, vanilla HTML/CSS/JS, PWA, 19 stakeholder roles, EN/SW, Paystack hosted checkout, Render auto-deploy.

**Spec:** Merged findings from:
- `docs/superpowers/plans/2026-12-25-vayuma-audit-report.md` (backend/architecture audit)
- `docs/superpowers/plans/2026-12-25-vayuma-ui-ux-audit-report.md` (UI/UX audit)
- `docs/superpowers/plans/2026-12-25-vayuma-reevaluation-report.md` (reevaluation of preexisting uncommitted changes)
- Additional AI-noted gaps (password recovery, sign-in/sign-up, marketplace, community, dashboards)

## Global Constraints

- No secret values in repo, logs, plans, or chat beyond prefix/length classification.
- Never run `auto_migrate.php` against production TiDB as-is after these fixes without a backup; rollback/`000_drop_legacy` files must never be glob-applied.
- Payments gates stay fail-closed: no change may weaken `includes/payment_gate.php`.
- Production is a separate Render service outside `render.yaml`; blueprint changes affect staging only.
- Every code batch ends with `php -l` (XAMPP PHP) and the relevant Node tests.
- No CSS color/theme changes; no removal of working UI materials. UI fixes are structural only (malformed DOCTYPE, duplicate manifest key, per-request migration removal).
- All migrations additive + guarded with `information_schema` checks; idempotent.

## Review Focus

These are the five input classes / failure modes most likely to bite a person using this software, each pinned to a task:

1. **Phone-only account cannot reset password** — email-only recovery with no SMS/OTP fallback → Task PWR-3 adds optional SMS fallback path.
2. **Duplicate/ambiguous phone identity locks out login** — `LIMIT 2` ambiguity check invalidates login for `0712345678` vs `+254712345678` variants → Task AUTH-2 normalises phone before lookup.
3. **Marketplace order metrics always read 0** — `admin_dashboard.php` queries `mp_orders` while other code paths reference `orders` → Task MP-1 unifies to canonical `mp_orders` table.
4. **Community moderation SQL injection surface** — `moderate.php`/`report.php` interpolate `{$table}`/`{$status}` into SQL → Task CM-4 replaces with allowlist maps + prepared statements.
5. **Silent swallowed exceptions leave dashboards empty** — `catch (Throwable $ignored) {}` on data queries masks missing tables → Task DB-1 replaces empty catches with availability flags surfaced in health endpoint.

---

## File Map

| File | Responsibility | Change Type |
|------|---------------|-------------|
| `config/admin.php` | Admin allow-list | Modify — remove hardcoded `[120001]` default |
| `config/password_recovery.php` | Recovery config + send | Modify — add optional SMS/OTP path config |
| `includes/password_recovery.php` | Recovery logic | Modify — add phone-only recovery path |
| `forgot_password.php` | Recovery UI | Modify — show SMS fallback when email not available |
| `auth/login.php` | Sign-in | Modify — normalise phone variants before `LIMIT 2` ambiguity check |
| `includes/auth_session_guard.php` | Session guard | Modify — no structural change (already solid) |
| `admin_dashboard.php` | Admin metrics | Modify — unify `mp_orders` references (already done preexisting) |
| `includes/admin_console.php` | Admin console | Modify — unify `mp_orders` references (already done preexisting) |
| `api/community/moderate.php` | Community moderation | Modify — allowlist `$table`/`$status`, prepared statements |
| `api/community/report.php` | Community reporting | Modify — allowlist `$targetTable`/`$targetFields`, prepared statements |
| `api/community/create_post.php` | Community post creation | Modify — no structural change (already solid) |
| `api/community/feed.php` | Community feed | Modify — no structural change (already solid) |
| `community.php` | Community page | Modify — already fixed (per-request migration removed) |
| `market_connect.php` | Marketplace page | Modify — already fixed (per-request migration removed) |
| `manifest.json` | PWA manifest | Modify — already fixed (duplicate shortcuts merged) |
| `assets/js/store-cart.js` | Cart client | Modify — add retry/order-status link on checkout hang |
| `assets/js/market-orders.js` | Order modal client | Modify — fetch server quote before displaying total |
| `api/market/checkout.php` | Marketplace checkout | Modify — add order-status retry guidance |
| `api/market/order_create.php` | Single order checkout | Modify — add retry guidance |
| `lib/market_orders.php` | Market order engine | Modify — add consolidated batch status endpoint |
| `includes/payment_gate.php` | Payment gate | Modify — no change (already solid, fail-closed) |
| `scripts/versioning/build_stamp.php` | Build identity | Run — `--write` to normalize asset cache tokens |
| `scripts/verify_render_docker_context.py` | Docker context guard | Run — confirm build context isn't empty |

---

## Phase A: Critical User-Facing Workflow Fixes (P0)

### Task AUTH-1: Normalise phone variants before login ambiguity check

**Files:**
- Modify: `VAYUMA_8/vayuma/auth/login.php`

**Interfaces:**
- Consumes: `$_POST['identifier']` (phone/email), `$_POST['password']`
- Produces: normalised identifier passed to existing lookup

- [ ] **Step 1: Write failing test**
  - Add test pinning that `0712345678` and `+254712345678` resolve to the same user without ambiguity rejection.
- [ ] **Step 2: Run test to verify it fails**
- [ ] **Step 3: Implement phone normalisation**
  - Strip `+254` → `0`, strip spaces/dashes, before the `LIMIT 2` ambiguity query.
- [ ] **Step 4: Run test to verify it passes**
- [ ] **Step 5: Commit**

---

### Task AUTH-2: Prevent redirect loops from missing auxiliary tables

**Files:**
- Modify: `VAYUMA_8/vayuma/auth/login.php` (post-sign-in routing)
- Modify: `VAYUMA_8/vayuma/lib/subscription_lib.php` (guard missing tables)

**Interfaces:**
- Consumes: `vayuma_setup_gate_state()`, `ensure_user_subscription()`, farmer profile lookup
- Produces: graceful degradation when auxiliary tables missing (no redirect loop)

- [ ] **Step 1: Write failing test** — pin that sign-in completes when `onboarding_records` or `farmer_onboarding_progress` is absent.
- [ ] **Step 2: Run test to verify it fails**
- [ ] **Step 3: Implement** — wrap each auxiliary check in try/catch; if table missing, log and continue to dashboard instead of redirecting.
- [ ] **Step 4: Run test to verify it passes**
- [ ] **Step 5: Commit**

---

### Task PWR-1: Password recovery renders form even when Brevo unconfigured

**Files:**
- Modify: `VAYUMA_8/vayuma/forgot_password.php`
- Modify: `VAYUMA_8/vayuma/includes/password_recovery.php`

**Interfaces:**
- Consumes: `vayuma_recovery_config()` (may return null)
- Produces: form renders with honest "email recovery not configured" message instead of refusing to render

- [ ] **Step 1: Write failing test** — pin that `forgot_password.php` renders when `BREVO_API_KEY` is unset.
- [ ] **Step 2: Run test to verify it fails**
- [ ] **Step 3: Implement** — if `$config === null`, render form with a banner "Password reset by email is not configured on this host" instead of refusing.
- [ ] **Step 4: Run test to verify it passes**
- [ ] **Step 5: Commit**

---

### Task PWR-2: Missing migration table errors surface instead of silently swallowed

**Files:**
- Modify: `VAYUMA_8/vayuma/forgot_password.php`
- Modify: `VAYUMA_8/vayuma/includes/password_recovery.php`

**Interfaces:**
- Consumes: `password_reset_tokens` table (may be absent)
- Produces: honest 503/health signal instead of uncaught exception swallowed

- [ ] **Step 1: Write failing test** — pin that recovery request returns clear error when `password_reset_tokens` table missing.
- [ ] **Step 2: Run test to verify it fails**
- [ ] **Step 3: Implement** — wrap token-table queries in schema_guard check; if table absent, return 503 with "password recovery schema not applied — run Admin → Database Setup".
- [ ] **Step 4: Run test to verify it passes**
- [ ] **Step 5: Commit**

---

### Task PWR-3: Optional SMS/OTP fallback for phone-only accounts

**Files:**
- Modify: `VAYUMA_8/vayuma/config/password_recovery.php`
- Modify: `VAYUMA_8/vayuma/includes/password_recovery.php`
- Modify: `VAYUMA_8/vayuma/forgot_password.php`

**Interfaces:**
- Consumes: `VAYUMA_SMS_PROVIDER` env, phone number from user
- Produces: SMS OTP recovery path when no email on account

- [ ] **Step 1: Write failing test** — pin that phone-only account can initiate SMS recovery.
- [ ] **Step 2: Run test to verify it fails**
- [ ] **Step 3: Implement** — add optional SMS/OTP fallback gated behind `VAYUMA_SMS_ENABLED=1`; recovery UI offers SMS when email field empty.
- [ ] **Step 4: Run test to verify it passes**
- [ ] **Step 5: Commit**

---

## Phase B: Marketplace / Paystack Workflow Fixes (P0/P1)

### Task MP-1: Unify canonical orders table references

**Files:**
- Modify: `VAYUMA_8/vayuma/admin_dashboard.php` (already done preexisting — verify)
- Modify: `VAYUMA_8/vayuma/includes/admin_console.php` (already done preexisting — verify)
- Modify: `VAYUMA_8/vayuma/lib/market_orders.php` (ensure canonical `mp_orders`)
- Modify: `VAYUMA_8/vayuma/database/migrations/2026_12_marketplace_store.sql` (verify creates `mp_orders`)

**Interfaces:**
- Consumes: `mp_orders` table (canonical)
- Produces: consistent order count across dashboard + admin console

- [ ] **Step 1: Write failing test** — pin that admin dashboard orders count queries `mp_orders`, not `marketplace_orders`.
- [ ] **Step 2: Run test to verify it fails** (should already pass from preexisting fix — verify)
- [ ] **Step 3: Implement** — no change needed if preexisting fixes are correct; verify `orders_marketplace.sql` doesn't conflict.
- [ ] **Step 4: Run test to verify it passes**
- [ ] **Step 5: Commit**

---

### Task MP-2: Paystack split/subaccount failure modes — notify buyer/seller

**Files:**
- Modify: `VAYUMA_8/vayuma/lib/paystack_marketplace.php`
- Modify: `VAYUMA_8/vayuma/api/market/paystack_return.php`
- Modify: `VAYUMA_8/vayuma/marketplace_orders.php`

**Interfaces:**
- Consumes: `vayuma_mp_paystack_settle()`, `vayuma_mp_paystack_fail()` results
- Produces: session notice + order status update when seller subaccount missing/unverified or mode mismatch

- [ ] **Step 1: Write failing test** — pin that failed split settlement sets `payment_failed` notice and releases stock.
- [ ] **Step 2: Run test to verify it fails**
- [ ] **Step 3: Implement** — in `vayuma_mp_paystack_start`, if subaccount missing/unverified, throw DomainException with clear message; surface in `marketplace_orders.php` notice labels.
- [ ] **Step 4: Run test to verify it passes**
- [ ] **Step 5: Commit**

---

### Task MP-3: Cart checkout retry / order-status link on hang

**Files:**
- Modify: `VAYUMA_8/vayuma/assets/js/store-cart.js`
- Modify: `VAYUMA_8/vayuma/cart.php` (add retry link in UI)

**Interfaces:**
- Consumes: `api/market/checkout.php` response
- Produces: retry path + link to `marketplace_orders.php` when checkout hangs

- [ ] **Step 1: Write failing test** — pin that checkout failure offers "Check My Orders" link.
- [ ] **Step 2: Run test to verify it fails**
- [ ] **Step 3: Implement** — in `store-cart.js` catch block, show status with link to My Orders; disable place button with retry option.
- [ ] **Step 4: Run test to verify it passes**
- [ ] **Step 5: Commit**

---

### Task MP-4: Order modal fetches server quote before displaying total

**Files:**
- Modify: `VAYUMA_8/vayuma/assets/js/market-orders.js`

**Interfaces:**
- Consumes: `api/market/quote.php`
- Produces: server-verified total before "confirm" button enables

- [ ] **Step 1: Write failing test** — pin that modal disables confirm until server quote received.
- [ ] **Step 2: Run test to verify it fails**
- [ ] **Step 3: Implement** — on modal open, fetch quote; only enable "Confirm total" after server response; display server total, not client-calculated.
- [ ] **Step 4: Run test to verify it passes**
- [ ] **Step 5: Commit**

---

### Task MP-5: Replace `prompt()` report reason with in-page sheet

**Files:**
- Modify: `VAYUMA_8/vayuma/assets/js/market-orders.js`
- Modify: `VAYUMA_8/vayuma/assets/css/storefront.css` (structural only — no color changes)

**Interfaces:**
- Consumes: `api/market/report.php`
- Produces: in-page reason sheet (consistent with `cm-sheet` pattern)

- [ ] **Step 1: Write failing test** — pin that report action opens sheet, not native `prompt()`.
- [ ] **Step 2: Run test to verify it fails**
- [ ] **Step 3: Implement** — replace `prompt()` with sheet UI listing reasons (scam, wrong_price, prohibited, duplicate, inappropriate, other).
- [ ] **Step 4: Run test to verify it passes**
- [ ] **Step 5: Commit**

---

## Phase C: Community Feed Fixes (P0/P1)

### Task CM-1: Community posts — per-request migration already removed (verify)

**Files:**
- Modify: `VAYUMA_8/vayuma/community.php` (already done in this session)
- Modify: `VAYUMA_8/vayuma/market_connect.php` (already done in this session)

**Interfaces:**
- N/A (read-only page)

- [ ] **Step 1: Verify** — confirm `vayuma_setup_autoload()` removed from both pages.
- [ ] **Step 2: Commit** (if not already committed)

---

### Task CM-2: Community composer — restore optional circle/category selection

**Files:**
- Modify: `VAYUMA_8/vayuma/api/community/create_post.php`
- Modify: `VAYUMA_8/vayuma/assets/js/community.js` (composer UI)
- Modify: `VAYUMA_8/vayuma/assets/css/community.css` (structural only)

**Interfaces:**
- Consumes: `circle`, `flair`, `county` from composer
- Produces: posts tagged with user-selected circle/flair (server-validated)

- [ ] **Step 1: Write failing test** — pin that composer accepts optional circle/flair/county.
- [ ] **Step 2: Run test to verify it fails**
- [ ] **Step 3: Implement** — restore optional circle picker, category pills, flair in composer; server validates against `community_circles`.
- [ ] **Step 4: Run test to verify it passes**
- [ ] **Step 5: Commit**

---

### Task CM-3: Community — inline join sheet for logged-in users without profile

**Files:**
- Modify: `VAYUMA_8/vayuma/community.php`
- Modify: `VAYUMA_8/vayuma/assets/js/community.js`

**Interfaces:**
- Consumes: user session, community profile existence
- Produces: inline `cmHandleSheet` instead of login redirect

- [ ] **Step 1: Write failing test** — pin that logged-in user without community profile sees join sheet inline.
- [ ] **Step 2: Run test to verify it fails**
- [ ] **Step 3: Implement** — if `$_SESSION['user_id']` set but no `community_profiles` row, render `cmHandleSheet` inline instead of `header('Location: login.php')`.
- [ ] **Step 4: Run test to verify it passes**
- [ ] **Step 5: Commit**

---

### Task CM-4: SQL identifier interpolation in moderation/report endpoints

**Files:**
- Modify: `VAYUMA_8/vayuma/api/community/moderate.php`
- Modify: `VAYUMA_8/vayuma/api/community/report.php`

**Interfaces:**
- Consumes: `target_type`, `action`, `status`, `target_id`
- Produces: allowlist-validated table/status + prepared statements

- [ ] **Step 1: Write failing test** — pin that `moderate.php` rejects non-allowlisted table names.
- [ ] **Step 2: Run test to verify it fails**
- [ ] **Step 3: Implement** — add `$allowedTables = ['community_posts' => 'community_posts', 'community_comments' => 'community_comments']`; `$allowedStatuses = ['published' => 'published', 'hidden' => 'hidden', 'removed' => 'removed', 'pending_review' => 'pending_review']`; use prepared statements for all values.
- [ ] **Step 4: Run test to verify it passes**
- [ ] **Step 5: Commit**

---

## Phase D: Dashboard / Silent Failure Fixes (P1)

### Task DB-1: Replace silent exception swallowing with availability flags

**Files:**
- Modify: `VAYUMA_8/vayuma/admin_dashboard.php`
- Modify: `VAYUMA_8/vayuma/admin_marketplace.php`
- Modify: `VAYUMA_8/vayuma/buyer_dashboard.php`
- Modify: `VAYUMA_8/vayuma/crop_health.php`
- Modify: `VAYUMA_8/vayuma/verify_otp.php`
- Modify: `VAYUMA_8/vayuma/forgot_password.php`

**Interfaces:**
- Consumes: database query results (may fail)
- Produces: `$<subsystem>Available = false` flag + UI/health surface instead of silent empty cards

- [ ] **Step 1: Write failing test** — pin that dashboard renders availability flag instead of empty card when table missing.
- [ ] **Step 2: Run test to verify it fails**
- [ ] **Step 3: Implement** — replace `catch (Throwable $ignored) {}` with `catch (Throwable $e) { $communityAvailable = false; error_log(...); }`; surface in health endpoint.
- [ ] **Step 4: Run test to verify it passes**
- [ ] **Step 5: Commit**

---

### Task DB-2: N+1 query elimination in farm/location listings

**Files:**
- Modify: `VAYUMA_8/vayuma/my_farms.php` (already done preexisting — verify)
- Modify: `VAYUMA_8/vayuma/farmer_dashboard.php` (check for remaining N+1)

**Interfaces:**
- Consumes: batched farm IDs
- Produces: single `IN (...)` query for locations

- [ ] **Step 1: Write failing test** — pin that farm locations loaded in one query, not per-farm.
- [ ] **Step 2: Run test to verify it fails** (should pass from preexisting fix — verify `my_farms.php`)
- [ ] **Step 3: Implement** — check `farmer_dashboard.php` for remaining per-farm queries in loops; batch them.
- [ ] **Step 4: Run test to verify it passes**
- [ ] **Step 5: Commit**

---

## Phase E: Config / Env / Versioning (P1)

### Task CFG-1: Remove hardcoded admin ID default

**Files:**
- Modify: `VAYUMA_8/vayuma/config/admin.php`

**Interfaces:**
- Consumes: `VAYUMA_ADMIN_USER_IDS` env or `config/admin.local.php`
- Produces: empty allow-list by default; admin access explicitly provisioned per environment

- [ ] **Step 1: Write failing test** — pin that `is_vayuma_admin()` returns false for all IDs until explicitly configured.
- [ ] **Step 2: Run test to verify it fails**
- [ ] **Step 3: Implement** — `$ADMIN_USER_IDS = [];` remove `[120001]` default.
- [ ] **Step 4: Run test to verify it passes**
- [ ] **Step 5: Commit**

---

### Task CFG-2: Expand env.example.php + document precedence

**Files:**
- Modify: `VAYUMA_8/vayuma/config/env.example.php`

**Interfaces:**
- Consumes: all `render.yaml` keys
- Produces: complete env example with empty placeholders for every secret

- [ ] **Step 1: Write failing test** — pin that `env.example.php` lists all `render.yaml` keys.
- [ ] **Step 2: Run test to verify it fails**
- [ ] **Step 3: Implement** — add `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `PAYSTACK_SECRET_KEY`, `PAYSTACK_WEBHOOK_SECRET`, `PAYSTACK_WEBHOOK_SECRETS`, `PAYSTACK_SUBSCRIPTION_CALLBACK_URL`, `PAYSTACK_MARKETPLACE_CALLBACK_URL`, `PAYSTACK_WEBHOOK_URL`, `DB_SSL_CA`.
- [ ] **Step 4: Run test to verify it passes**
- [ ] **Step 5: Commit**

---

### Task CFG-3: Build stamp normalisation

**Files:**
- Run: `php scripts/versioning/build_stamp.php --write` (PHP not available in this shell — operator step)

**Interfaces:**
- Consumes: 139 page scripts with hand-minted `?v=` tokens
- Produces: content-hashed asset URLs

- [ ] **Step 1: Run** `php scripts/versioning/build_stamp.php --check --fail-on-drift`
- [ ] **Step 2: Run** `php scripts/versioning/build_stamp.php --write`
- [ ] **Step 3: Run** `node --test VAYUMA_8/tests/*.test.cjs` (re-pin audit suites)
- [ ] **Step 4: Commit**

---

### Task CFG-4: Docker context verification

**Files:**
- Run: `python3 scripts/verify_render_docker_context.py`

**Interfaces:**
- N/A (static check)

- [ ] **Step 1: Run** the verifier
- [ ] **Step 2: Confirm** "Render Docker context verification passed"

---

## Phase F: Operator Checklist (P0 — cannot be done from repo)

### Task OPS-1: Production Render environment values

- [ ] Generate stable base64 32-byte `VAYUMA_FARMER_ID_KEY`; set on production Render (+ optionally `VAYUMA_ONBOARDING_PHONES`, `VAYUMA_ADMIN_USER_IDS`)
- [ ] Verify `health.php?check=onboarding` → `claim: ready`
- [ ] Rotate short staff passphrases (10/13 chars) to long random passphrases in Render → Environment
- [ ] Ensure GitHub Actions secret `VAYUMA_COMMUNITY_INGEST_TOKEN` matches Render value; re-run Community Feed Refresh; verify ingestion leaves `never_run`

### Task OPS-2: Apply migration 023 on prod TiDB

- [ ] Admin → Database Setup → Apply migration `023_community_artifact_post_keys.sql`
- [ ] Verify `health.php?check=community` schema flips true

### Task OPS-3: Dead-ticks scheduler decision

- [ ] Decide Render cron services vs token-guarded HTTP ticks (design task)

---

## Execution Order (Recommended)

1. **Batch 1 (P0, this session, already partially done):** Fix 1 (manifest), Fix 2 (community.php per-request migration), Fix 3 (market_connect.php per-request migration) — **DONE**
2. **Batch 2 (P0):** AUTH-1 (phone normalisation), AUTH-2 (redirect loop guard), PWR-1 (recovery form renders without Brevo), PWR-2 (missing migration surfaces honestly)
3. **Batch 3 (P0):** MP-1 (unify orders table — verify preexisting), MP-2 (Paystack split notifications), MP-3 (checkout retry link), MP-4 (server quote before total), MP-5 (report sheet instead of prompt)
4. **Batch 4 (P0):** CM-4 (SQL identifier allowlist), CM-2 (composer circle/flair), CM-3 (inline join sheet)
5. **Batch 5 (P1):** DB-1 (silent exception flags), DB-2 (N+1 elimination), CFG-1 (remove hardcoded admin ID), CFG-2 (env.example.php expansion)
6. **Batch 6 (P1):** CFG-3 (build stamp), CFG-4 (Docker context verify)
7. **Batch 7 (P0, operator):** OPS-1, OPS-2, OPS-3

---

## Verification Commands

```bash
# PHP syntax (XAMPP PHP path per stabilisation plan)
C:\xampp\php\php.exe -l VAYUMA_8/vayuma/<file>.php

# Node test suite (full)
node --test VAYUMA_8/tests/*.test.cjs
# Expected: 878 tests, 846 pass, 32 fail (pre-existing baseline, zero regressions)

# Docker context guard
python3 scripts/verify_render_docker_context.py

# Build stamp
php scripts/versioning/build_stamp.php --check --fail-on-drift
php scripts/versioning/build_stamp.php --write
```

---

**Plan complete and saved to `docs/superpowers/plans/2026-12-25-vayuma-comprehensive-fix-plan.md`. Please review the plan. Does it capture what you want, and which execution approach should we use?**

- **Subagent-driven** — A fresh subagent implements each task and a fresh reviewer checks it before the next one starts, then a whole-branch review at the end. Most thorough; costs a fresh context per task and per review.
- **Native** — I implement every task myself in this session, then one fresh reviewer checks the whole branch. Cheapest and fastest.

**For this plan I recommend Native**, because the tasks are mostly independent leaf-file edits with clear interfaces, there are ~27 tasks, and a shipped mistake (e.g., weakening payment gate) would be caught by the existing test suite before commit.