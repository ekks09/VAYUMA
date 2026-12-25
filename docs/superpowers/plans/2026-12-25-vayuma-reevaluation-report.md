# VAYUMA — Reevaluation of Preexisting Uncommitted Changes + Continued Inspection Report

**Date:** 2026-12-25 (UTC)  
**Repo:** `C:\Users\USER\Downloads\VAYUMA PROJECT` (`main` @ `5b608e8`)  
**Working tree:** 10 modified files (7 preexisting + 3 fixed in this session)

---

## Part 1: Preexisting Uncommitted Changes — Reevaluation

The working tree had 7 preexisting modified PHP files before this session. All were read in full, their `git diff`s examined, and integration verified against the schema/migrations.

### Summary of All 7 Changes

| # | File | Change | Integration Status | Needs Improvement? |
|---|------|--------|-------------------|-------------------|
| 1 | `admin_dashboard.php` | `marketplace_orders` → `mp_orders` for orders count | ✅ `mp_orders` is the real table (created by `2026_12_marketplace_store.sql` line 32); `marketplace_orders` never existed (count always read 0) | No |
| 2 | `api/fd_market_prices.php` | Eliminated N+1 query + SQL injection: replaced per-crop interpolated `real_escape_string` query with single grouped SQL using `AVG(IF(...))` conditional aggregation | ✅ Same table `produce_listings`, same output fields (`crop`, `avg`, `unit`, `trend`), removes injection surface entirely | No |
| 3 | `auth/save_profile.php` | Added missing NOT NULL columns for buyer, consumer, transport, researcher, cooperative, financial_institution roles; aligned column mappings with corresponding `auth/save_*.php` files | ✅ Fixes "fill details which can not save" white-screen on TiDB strict mode. Each role now validates and inserts all required columns matching `save_buyer.php`, `save_consumer.php`, etc. | No |
| 4 | `includes/admin_console.php` | `marketplace_orders` → `mp_orders` for orders count | ✅ Consistent with `admin_dashboard.php` change | No |
| 5 | `includes/agronomy_rules.php` | Added `schema_guard.php` require + table-existence guard before querying `vayuma_agronomy_advice` (avoids error 1146 on every call when table absent) | ✅ `vayuma_schema_has_table()` defined in `schema_guard.php:66`; table is not created by any migration, so guard is correct | No |
| 6 | `lib/setup_databases.php` | Registered `025_produce_listings_status_created_index.sql` in `vayuma_setup_files()` | ✅ Migration file exists (untracked), uses `information_schema` guards for idempotency (TiDB has no `CREATE INDEX IF NOT EXISTS`) | No |
| 7 | `my_farms.php` | Eliminated N+1: replaced per-farm prepared SELECT inside loop with single `IN (...)` query indexed by `farm_id` | ✅ Same data, batched fetch; `$locByFarm` array used in existing loop below | No |

**Verdict:** All 7 preexisting changes are **well-integrated, correct, and need no further improvements**. They address real bugs (phantom table, N+1 queries, missing NOT NULL columns, SQL injection, migration registration, missing table guard).

---

## Part 2: Fixes Applied in This Session

### Fix 1: `VAYUMA_8/vayuma/manifest.json` — Duplicate `shortcuts` key merged

**Problem:** PWA manifest declared `shortcuts` twice. JSON keeps only the last occurrence, silently dropping **"Soko - Marketplace"** (`market_connect.php`) and **"My Orders"** (`marketplace_orders.php`).

**Fix:** Removed duplicate first array; merged those two entries into the single remaining array. Manifest now has 7 shortcuts (Soko–Marketplace, My Orders, Farm setup, Market, My produce, Subscription, Community).

**No CSS, colors, or UI materials touched.** Pure data fix.

---

### Fix 2: `VAYUMA_8/vayuma/community.php` — Per-request migration removed

**Problem:** Line 61 called `vayuma_setup_autoload($conn, 700)` on every community page visit. This runs `SHOW TABLES` checks + schema convergence on every request — a deploy-time operation misplaced in a page request.

**Fix:** Removed the call. Schema is provisioned once via Admin → Database Setup. Page reads only.

**No CSS, colors, or UI materials touched.**

---

### Fix 3: `VAYUMA_8/vayuma/market_connect.php` — Same per-request migration bug

**Problem:** Line 26 called `vayuma_setup_autoload($conn, 300)` on every market page load — identical bug pattern to `community.php`.

**Fix:** Removed the `vayuma_setup_autoload()` call. Kept `require_once` for `setup_databases.php` (harmless, may be needed by other code paths). Schema provisioned via Admin → Database Setup only.

**No CSS, colors, or UI materials touched.**

---

## Part 3: Continued Inspection — Additional Bugs Found

During this thorough inspection, the following additional issues were identified across the codebase. None were fixed (some require operator action, some need careful design decisions).

### A. Critical — Hardcoded Admin ID (security / environment drift)
**File:** `VAYUMA_8/vayuma/config/admin.php:16`  
`$ADMIN_USER_IDS = [120001];` is a committed default. `is_vayuma_admin()` returns true for user ID 120001 in **every** environment unless overridden by `config/admin.local.php` or `VAYUMA_ADMIN_USER_IDS` env.  
**Risk:** If production TiDB has a user with id 120001, that account is a site admin by default with no operator action.  
**Fix:** Remove hardcoded default; start empty `[]`; require explicit configuration via env or `admin.local.php`.

### B. Critical — Silent Exception Swallowing (observability)
**Pattern:** Dozens of `catch (Throwable $ignored) {}` blocks discard errors with no visibility. Confirmed in `admin_dashboard.php:25,31,96,106,116,140`; `buyer_dashboard.php`; `crop_health.php`; `ai_chat_api.php`; `admin_ai_dashboard.php`; `admin_marketplace.php`; `admin_subscriptions.php`; `verify_otp.php`; `forgot_password.php`; `cron/*.php`.  
**Risk:** In production, failures are invisible — operators cannot tell if DB, Paystack, community feed, or subscriptions are broken.  
**Fix:** Never swallow with empty catch; where graceful fallback is intended, set a clearly-named availability flag and surface it in UI/health endpoint.

### C. High — Interpolated SQL in Community Admin Endpoints (SQL injection surface)
**Files:** `api/community/moderate.php:38` (`UPDATE {$table} SET status = '{$status}' WHERE id = {$targetId}`), `api/community/report.php:57` (interpolated `$targetFields`, `$targetTable`), `api/community/set_handle.php:77`, `api/community/follow.php:30,31,46,47`.  
**Risk:** Identifiers interpolated directly into SQL — injection surface on admin write endpoints.  
**Fix:** Replace identifier interpolation with allowlist maps (`$allowedTables`, `$allowedStatuses`); use prepared statements for all values.

### D. High — `market_connect.php` per-request migration (✅ FIXED)
Already fixed in this session (Fix 3 above).

### E. Medium — Stale Asset Cache Tokens (build identity not applied)
**Evidence:** `app_version.php` docs state 149 page scripts hand-mint `?v=2`, `?v=brand-2`, `?v=20261218` tokens. `scripts/versioning/build_stamp.php --write` normalises them but has not been run.  
**Risk:** After deploy, browsers keep serving stale CSS/JS — "I edited it but the app still shows the old version."  
**Fix:** Run `php scripts/versioning/build_stamp.php --write` as its own commit; re-pin audit suites; add `--check --fail-on-drift` to CI. (PHP not available in this shell to run it.)

### F. Medium — Config / Env Fragmentation
Multiple config sources with unclear precedence: `config/admin.php` (hardcoded PHP array), `config/env.example.php` (array), Render environment variables, `.env` files, `paystack.local.php`. `env.example.php` omits several `render.yaml` secrets.  
**Risk:** Operators can't tell which source wins; local setup error-prone; Render env drift.  
**Fix:** Document single precedence order; expand `env.example.php` to list every `render.yaml` key; add config-validation health check.

### G. Medium — Hardcoded Environment Assumptions
- `config/admin.php:16` hardcodes `[120001]` (see A above)
- `Dockerfile` hardcodes `/var/www/html/vayuma` document root and port `8080`
- Build paths hardcoded to repository-root `scripts/community_seed_pipeline/` with no feed artifact provisioning into app context  
**Fix:** Parameterise document root/port via env; remove hardcoded admin ID; decide feed-artifact packaging story (Render local disk is ephemeral).

### H. Medium — Ephemeral Local Storage on Render
Uploads (`vayuma/uploads`), backups, sessions, mirrored feed images (`assets/community-media/`) live on local disk. Render's free tier disk is ephemeral; `.dockerignore` excludes `uploads` and `backups`.  
**Risk:** User uploads and feed images lost on redeploy; sessions not durable.  
**Fix:** Document durable storage requirement before production; gate avatar/produce uploads behind `VAYUMA_AVATAR_STORAGE=tidb` only after TiDB verification.

### I. Medium — Duplicate / Divergent Schema Definitions (Task 6 from stabilisation plan)
`schema_guard.php` lists requirements keyed by migration file; `staging/sql/` has review/`ALL_IN_ONE` candidates that may duplicate migration definitions.  
**Fix:** Consolidate to one canonical migration per table/column; mark `staging/sql/` as reference-only; add CI check that `setup_databases.php` `vayuma_setup_files()` matches actual migration files on disk.

### J. Medium — Cart Persisted Only in localStorage (no cross-device sync)
**File:** `VAYUMA_8/vayuma/assets/js/store-cart.js:10-18`  
Key `vayuma_store_cart_v1` lives in `localStorage`. Items added on phone do not appear on tablet/desktop; clearing browser data wipes cart.  
**Fix:** Back cart with server-side cart table tied to user, localStorage fallback for guests.

### K. Medium — Order Modal Client-Calculated Total (before server verification)
**File:** `VAYUMA_8/vayuma/assets/js/market-orders.js:87-96`  
Request-to-Buy modal recalculates `unitPrice * qty` in JavaScript and displays it before server re-verification at `order_create.php`.  
**Risk:** Users see a total that may differ from what Paystack charges.  
**Fix:** Disable confirm button until server quote fetched (already pattern in `store-cart.js`).

---

## Part 4: What Is Solid (Do Not Regress)

- **Paystack server-side**: fail-closed gate (`payment_gate.php`), server-calculated KES minor units (`paystack_client.php`), reference+amount+currency+metadata verification (`paystack_marketplace.php`), stock reservation with `FOR UPDATE` locks, refund idempotency, `checkout.paystack.com` URL allowlisting
- **CSRF**: `random_bytes(32)` + `hash_equals` (`csrf.php`); `meta[name="csrf-token"]` present on `cart.php`, `marketplace_orders.php`, `produce_details.php`
- **Session**: fingerprint + 30-min idle / 12-h absolute timeouts (`auth_session_guard.php`)
- **store-cart.js**: re-prices every line server-side at checkout; uses `quote_token` to detect changed prices
- **market-orders.js**: redirects only to `checkout.paystack.com` after server confirmation
- **community.css**: properly uses design tokens (`var(--bg-base)`, `var(--accent-emerald)`, etc.) — no hardcoded brand colors
- **claim_account.php**: privacy-safe claiming, `FOR UPDATE` lock, CSRF validation, generic failure messages (no info leakage)
- **register.php**: proper CSRF, session checks, bilingual error translations
- **admin_categories.php**: `cat_h()` locally defined (line 19), properly escapes user data in onclick handlers and table cells

---

## Part 5: Recommended Next Steps (Priority Order)

1. **Commit the 10 modified files** to `main` so the deployed code matches the working tree (auto-deploy builds `main` only)
2. **Remove hardcoded admin ID** in `config/admin.php:16` (security)
3. **Fix `market_connect.php`** — already done (Fix 3 above)
4. **Stop silent exception swallowing** on user-facing write paths (`admin_dashboard.php`, `admin_marketplace.php`, `verify_otp.php`, `forgot_password.php`, etc.)
5. **Run `build_stamp.php --write`** to normalize asset cache tokens (requires PHP — not available in this shell)
6. **Apply migration 023 on prod TiDB** via Admin → Database Setup (operator task, cannot be done from repo)
7. **Fix interpolated SQL** in `api/community/moderate.php`, `report.php`, `set_handle.php`, `follow.php`

---

## Files Changed in This Session (3 files)

| File | Change Type | Lines Changed |
|------|-------------|---------------|
| `VAYUMA_8/vayuma/manifest.json` | Merged duplicate `shortcuts` key | 22 |
| `VAYUMA_8/vayuma/community.php` | Removed per-request `vayuma_setup_autoload()` | 5 |
| `VAYUMA_8/vayuma/market_connect.php` | Removed per-request `vayuma_setup_autoload()` | 2 |

**No CSS files were modified.** No colors, themes, or working UI materials were touched or removed.