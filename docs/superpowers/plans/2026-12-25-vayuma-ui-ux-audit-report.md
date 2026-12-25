# VAYUMA — UI/UX, Community, Marketplace & Paystack Bug Audit

**Date:** 2026-12-25 (UTC)  
**Repo:** `C:\Users\USER\Downloads\VAYUMA PROJECT` (clone of https://github.com/ekks09/VAYUMA.git, `main` @ `5b608e8`)  
**Stack:** PHP 8.3 + Apache, vanilla HTML/CSS/JS, PWA, 19 stakeholder roles, EN/SW, Paystack-hosted checkout  
**Scope:** UI/UX overhead, workflow bugs, Community feed, Marketplace/storefront, Paystack payments

---

## 0. Executive Summary

The frontend was built incrementally ("vibe-coded") across ~50 CSS files and ~30 JS files with no single design-system owner. The result is a patchwork of demo-feeling pages, inconsistent components, and several **user-facing bugs that break core flows**: a malformed DOCTYPE on the public landing page, a silently-broken PWA manifest, a community page that runs database migrations on every visit, and a marketplace cart whose CSRF/email handling is fragile on some entry points.

**Most severe user-impacting bugs:**  
1. `welcome.php` line 22 — malformed DOCTYPE (breaks HTML parsing on the public entry page)  
2. `manifest.json` — duplicate `shortcuts` key silently drops "Soko – Marketplace" and "My Orders" PWA shortcuts  
3. `community.php` line 61 — runs `vayuma_setup_autoload()` (migration checks) on **every** page visit  
4. CSS uses hardcoded hex colors instead of design tokens — theming drifts across pages  
5. Marketplace order modal computes totals client-side before server re-verification  

No secrets were touched in this audit.

---

## 1. Critical / Showstopper UI Bugs

### U1 — Malformed DOCTYPE on `welcome.php` (public landing)
**File:** `VAYUMA_8/vayuma/welcome.php:22`  
```php
<!DOCTYPE<?php require_once __DIR__ . '/includes/svg_glyphs.php'; ?> html>
```
The `<?php ... ?>` include is placed **inside** the `<!DOCTYPE ... >` declaration. Browsers parse `<!DOCTYPE` as beginning a DOCTYPE; the embedded PHP/output and the trailing `html>` produce invalid markup that can trigger quirks-mode rendering or cause the page to fail to parse entirely.

**Impact:** The public entry page may render broken or not at all on some browsers. First-time visitors (the most important audience) see a broken site.

**Fix:** Move the `require_once` outside the DOCTYPE:
```php
<?php require_once __DIR__ . '/includes/svg_glyphs.php'; ?>
<!DOCTYPE html>
```

---

### U2 — PWA manifest has a duplicate `shortcuts` key (shortcuts silently lost)
**File:** `VAYUMA_8/vayuma/manifest.json`  
The `shortcuts` key is declared **twice** (lines ~26 and ~57). JSON does not allow duplicate keys; parsers keep the **last** one. The first array contained:
- "Soko - Marketplace" → `./market_connect.php`
- "My Orders" → `./marketplace_orders.php`

These are **silently dropped**. Only the second array (Farm setup, Market, My produce, Subscription, Community) survives.

**Impact:** Installed PWA users lose two home-screen shortcuts (Marketplace and My Orders), hurting discoverability of the core commerce flow.

**Fix:** Merge into a single `shortcuts` array containing all six entries.

---

### U3 — Community page runs database migrations on every visit
**File:** `VAYUMA_8/vayuma/community.php:61`  
```php
vayuma_setup_autoload($conn, 700);
```
`vayuma_setup_autoload()` runs the full migration autoload (schema checks + community convergence) on **every community page load**. This is a deploy-time operation being executed per-request.

**Impact:** Community page loads are slow and unpredictable; under load this can time out or race with concurrent migration runs. Users experience a laggy feed entry.

**Fix:** Move schema convergence out of the page request to the Admin → Database Setup runner or a one-time boot step; the community page should only read.

---

## 2. Marketplace / Storefront Bugs

### M1 — Order modal computes totals client-side before server verification
**File:** `VAYUMA_8/vayuma/assets/js/market-orders.js:87-96`  
The "Request-to-Buy" modal recalculates `unitPrice * qty` in JavaScript (`recalc()`) and displays it as the total. The server *does* re-verify at `order_create.php` (quote_changed handling), but the user sees a client-calculated figure first, which can be stale if the listing price changed since page load.

**Impact:** Users may be shown a total that differs from what Paystack charges, creating confusion and abandoned checkouts.

**Fix:** Disable the "confirm total" button until a server quote is fetched (already the pattern in `store-cart.js`), or fetch a quote on modal open before displaying any total.

---

### M2 — Report flow uses a native browser `prompt()` pre-filled with "scam"
**File:** `VAYUMA_8/vayuma/assets/js/market-orders.js:74`  
```js
const reason = prompt('Reason (scam / wrong_price / ...):', 'scam');
```
A native `prompt()` dialog is a low-fidelity, desktop-pattern interaction on a mobile-first app, and pre-filling "scam" biases reports.

**Impact:** Poor UX on mobile (hard to type, easy to dismiss accidentally); biased default reason.

**Fix:** Replace with an in-page reason sheet/modal (consistent with the `cm-sheet` pattern used in `community.php`).

---

### M3 — Weak client-side email validation at checkout
**File:** `VAYUMA_8/vayuma/assets/js/store-cart.js:221-226`  
```js
var atPos = receiptEmail.indexOf('@');
var dotPos = receiptEmail.lastIndexOf('.');
if (atPos < 1 || dotPos <= atPos + 1 || dotPos >= receiptEmail.length - 1 || receiptEmail.indexOf(' ') >= 0)
```
A hand-rolled email check that accepts many invalid addresses and rejects some valid ones. The server-side `paystack_client_initialize()` validates properly with `FILTER_VALIDATE_EMAIL`, but the client gives a false sense of validation.

**Impact:** Users with valid but unusual emails are blocked; invalid emails reach Paystack and fail later with a poor error.

**Fix:** Use a consistent email validation helper (or rely on `type="email"` + server validation), matching the pattern used elsewhere.

---

### M4 — Cart persisted only in localStorage (no cross-device sync)
**File:** `VAYUMA_8/vayuma/assets/js/store-cart.js:10-18`  
Key `vayuma_store_cart_v1` lives in `localStorage`. Items added on a phone do not appear on a tablet/desktop, and clearing browser data wipes the cart.

**Impact:** Farmers who browse on one device and checkout on another lose their cart — a broken multi-device workflow for a marketplace.

**Fix:** Back the cart with a server-side cart table tied to the user, falling back to localStorage for guests.

---

### M5 — Inconsistent "min-height: 44px" thumb target not universal
**File:** `VAYUMA_8/vayuma/assets/css/storefront.css` and others  
Storefront chips specify `min-height: 44px` (thumb-safe), but many other pages (auth forms, community composer, admin dashboard) use smaller touch targets without the 44px guarantee. The design system comment claims this is pinned but it isn't enforced across CSS files.

**Impact:** Inconsistent tap targets; some buttons are hard to hit on mobile.

**Fix:** Centralize touch-target rules in `tokens.css` and audit all interactive elements.

---

## 3. Community Feed Bugs

### C1 — Community page runs migrations per request (see U3 above)
Same root cause as U3: `vayuma_setup_autoload($conn, 700)` on every `community.php` load.

---

### C2 — Community composer has no circle/category/flair/county inputs
**File:** `VAYUMA_8/vayuma/community.php:207-245`  
The composer (§4.9) deliberately removed the circle picker, category pills, flair, and title field ("server auto-tags the feed"). Posts go to an auto-assigned feed with no user control over audience.

**Impact:** Users cannot target posts to a circle or topic; the feed feels like a broadcast board rather than a community. Lowers engagement.

**Fix:** Restore optional circle/category selection in the composer (server-validated), matching the COMMUNITY_SPEC.md design.

---

### C3 — Empty/community-not-yet-joined state not clearly handled
**File:** `VAYUMA_8/vayuma/community.php:21-24`  
Users without a community profile are redirected to `login.php` even if already logged in but not yet joined the community (`empty($_SESSION['user_id'])` check only). There's no "join the community" onboarding sheet presented inline — the `cmHandleSheet` exists but its trigger path isn't obvious.

**Impact:** New users land on Community and either hit a login wall or an empty feed with no clear next step.

**Fix:** Show the handle-join sheet inline for logged-in users without a community profile instead of redirecting.

---

### C4 — Interpolated SQL in community admin/write endpoints
**Files:** `api/community/moderate.php:38`, `api/community/report.php:57`, `api/community/set_handle.php:77`, `api/community/follow.php:30-31,46-47`  
Table names, status strings, and identifiers are interpolated into SQL (`"UPDATE {$table} SET status = '{$status}'..."`). While `real_escape_string` is used for some values, identifiers are not allowlisted.

**Impact:** SQL injection surface on admin write endpoints; high-value target.

**Fix:** Replace identifier interpolation with allowlist maps (`$allowedTables`, `$allowedStatuses`) and use prepared statements for all values.

---

## 4. Paystack / Payment Bugs

### P1 — Order modal total is client-calculated (see M1)
The Request-to-Buy modal shows `unitPrice * qty` computed in JavaScript before the server re-verifies at `order_create.php`. Paystack is only contacted after server quote confirmation, so no money is at risk — but the displayed total can mislead.

---

### P2 — Multi-seller cart uses sequential checkouts with no consolidated summary
**File:** `VAYUMA_8/vayuma/assets/js/store-cart.js:260-283` and `paystack_continue.php`  
A multi-seller cart starts separate Paystack checkouts one after another (`starts = starts.then(...)`), redirecting the buyer to Paystack for each seller sequentially. There is no consolidated "pay all sellers at once" option, and no clear indication of how many payments remain.

**Impact:** Buyers must complete multiple Paystack flows for one cart; confusing, high abandonment risk.

**Fix:** Add a checkout progress indicator ("Payment 1 of 3") and consider a consolidated split payment in a future version.

---

### P3 — No client-side protection against double-submitting checkout
**File:** `VAYUMA_8/vayuma/assets/js/store-cart.js:238-239`  
`quoteConfirmed = true` is set **before** the `api('api/market/checkout.php')` response, and `placeBtn.disabled = true`. But if the network call hangs, the user is stuck with a disabled button and no retry path other than refreshing (which may have already created orders).

**Impact:** Users can be stranded mid-checkout with no clear retry or status.

**Fix:** Add a retry path and a clear "checking your order status" link to My Orders when checkout is in-flight.

---

## 5. Overall UI/UX Overhead & "Demo-Feel" Issues

### V1 — 50+ CSS files with hardcoded hex colors instead of design tokens
**Files:** `assets/css/storefront.css` (uses `#0F2B1D`, `#1F6B42`, `#cfe6d6` directly), `assets/css/landing.css`, `assets/css/brand.css`, and dozens more.  
`assets/css/tokens.css` and `frontend/css/design-tokens.css` exist (`--va-brand-deep`, `--va-border`, `--va-ink`, `--va-muted`) but are not consistently used.

**Impact:** The same "green" appears as `#0F2B1D`, `#087D42`, `#1F6B42`, `#0F5132` across pages — no unified brand. Changing a color requires editing many files. This is the hallmark of a vibe-coded UI.

**Fix:** Replace hardcoded hexes with `var(--va-*)` tokens; add a CI check that flags hardcoded brand colors.

### V2 — Generic 'Inter' font on the landing page
**File:** `VAYUMA_8/vayuma/assets/css/landing.css:3`  
```css
.ld-body { font-family: 'Inter', system-ui, sans-serif; ... }
```
Inter is a generic system font. Combined with the stock "hero image + 3 CTAs" layout, the landing page looks like a template/demo rather than a purpose-built agritech product.

**Impact:** No visual distinction; the brand doesn't feel owned.

**Fix:** Select a distinctive display font pairing and apply it consistently via `tokens.css`.

### V3 — Inconsistent asset cache tokens
Files carry mixed hand-minted tokens: `?v=20261219-p4`, `?v=brand-2`, `?v=language-5`, `?v=20261130-premium`, `?v=community-20`, `?v=install-8`.  
`scripts/versioning/build_stamp.php` exists to content-hash these but **has not been run** (it warns it touches 139 page scripts and invalidates 18 audit suites).

**Impact:** After a deploy, browsers keep serving stale CSS/JS — "I edited it but the app still shows the old version."

**Fix:** Run `php scripts/versioning/build_stamp.php --write` as its own commit, then add `--check --fail-on-drift` to CI pre-deploy.

### V4 — PWA splash screen with 4-second cap and skeleton loaders
**File:** `VAYUMA_8/vayuma/includes/pwa.php:27-105`  
A branded splash with skeleton cards appears on every load and is removed after a 4s `setTimeout` safety cap. On slow connections or slow devices, users stare at skeletons.

**Impact:** "Demo-like" feel; perceived slowness; the 4s cap means content may be hidden while the app is still booting.

**Fix:** Remove the skeleton splash or tie removal strictly to real application state (no fixed 4s timeout as the primary path).

### V5 — Language detection is fragile
**File:** `VAYUMA_8/vayuma/assets/js/market-store.js:105`  
```js
document.documentElement.lang.toLowerCase().indexOf('sw') === 0
```
If `lang` is missing or empty, `''.indexOf('sw')` returns -1 (defaults to English) — works by accident but is fragile and duplicated across files instead of a shared helper.

**Impact:** Swahili UI strings may not activate on some pages.

**Fix:** Centralize language detection in `vayuma-language.js` and expose a shared `isSwahili()` helper.

---

## 6. What Works Well (Do Not Regress)

- **Paystack server-side** is strong: fail-closed gate (`payment_gate.php`), server-calculated amounts in KES minor units (`paystack_client.php`), reference+amount+currency+metadata verification (`paystack_marketplace.php`), stock reservation with `FOR UPDATE` locks, refund idempotency, and `checkout.paystack.com` URL allowlisting.
- **CSRF**: `random_bytes(32)` + `hash_equals` (`csrf.php`); `meta[name="csrf-token"]` present on `cart.php`, `marketplace_orders.php`, `produce_details.php`.
- **Session**: fingerprint + 30-min idle / 12-h absolute timeouts (`auth_session_guard.php`).
- **store-cart.js** correctly re-prices every line server-side at checkout and uses `quote_token` to detect changed prices.
- **market-orders.js** correctly redirects only to `checkout.paystack.com` after server confirmation.

---

## 7. Fix Plan (prioritized batches)

Per the repo's `writing-plans` convention: every code batch ends with `php -l` and the relevant Node tests. No secrets committed. Payments gate stays fail-closed.

### Batch 1 — Critical user-facing bugs (P0) — do first
1. **Fix welcome.php DOCTYPE** — move `require_once svg_glyphs.php` outside `<!DOCTYPE html>`.
2. **Fix manifest.json duplicate shortcuts** — merge into one array with all six entries.
3. **Stop community page from running migrations per request** — remove `vayuma_setup_autoload()` from `community.php`; keep it in Admin → Database Setup only.
4. **`php -l` on every touched file; run `node --test VAYUMA_8/tests/store_checkout.test.cjs VAYUMA_8/tests/pwa.test.cjs VAYUMA_8/tests/storefront_staff_flows.test.cjs`**

### Batch 2 — Marketplace & Community workflow (P0/P1)
1. **Market order modal** — fetch server quote before displaying any total; disable confirm until quote received.
2. **Replace `prompt()` report reason** with an in-page sheet (cm-sheet pattern).
3. **Strengthen checkout email validation** to match server-side `FILTER_VALIDATE_EMAIL`.
4. **Community composer** — restore optional circle/category selection (server-validated).
5. **Community inline join sheet** — show `cmHandleSheet` for logged-in users without a profile instead of login redirect.
6. **Allowlist + prepared statements** for interpolated SQL in `api/community/moderate.php`, `report.php`, `set_handle.php`, `follow.php`.

### Batch 3 — UI/UX overhead & design-system (P1)
1. **Replace hardcoded hex colors** with `var(--va-*)` tokens across CSS files (start with storefront.css, landing.css, brand.css).
2. **Run `build_stamp.php --write`** as its own commit; re-pin audit suites asserting exact `?v=` strings; add `--check --fail-on-drift` to CI.
3. **Centralize language detection** — shared `isSwahili()` helper in `vayuma-language.js`.
4. **Select a distinctive font pairing** and apply via `tokens.css` (replace generic 'Inter' on landing).
5. **Audit touch targets** — enforce 44px min-height on all interactive elements.
6. **Remove or shorten the PWA skeleton splash** — tie removal to real app state, not a 4s cap.

### Batch 4 — Cart & Paystack UX (P1/P2)
1. **Server-backed cart** tied to the user (localStorage fallback for guests) — cross-device sync.
2. **Checkout progress indicator** — "Payment 1 of N" for multi-seller sequential checkouts.
3. **Retry / order-status link** when checkout hangs — link to `marketplace_orders.php`.

### Batch 5 — Verification
- `php -l` on all changed PHP files
- `node --test VAYUMA_8/tests/*.test.cjs` (full suite — 878 tests, expect 846 pass / 32 pre-existing baseline failures, zero new failures)
- `scripts/verify_render_docker_context.py` (confirms build context isn't empty)
- Manual smoke: open `welcome.php` on mobile width (320/360/390/430px), verify no overflow; complete a marketplace cart → Paystack start → return flow in test mode.

---

**Recommended immediate next step:** Batch 1 — the DOCTYPE fix on `welcome.php`, the manifest shortcuts merge, and removing the per-request migration from `community.php`. These are the three bugs that most directly break a user's first experience.