# VAYUMA — Onboarding & Subscription Workflow Repair, Colour Balance, PWA Polish

Branch `arena/63f476a7-vayuma` (off `main` @ `fd22007`, the merge of PR #26). Scope: the three reported defects — (1) farmer onboarding dead-ends after personal details, (2) no clear path from the subscription page to the farmer dashboard, (3) everything renders in the same green — plus PWA polish. **No schema changes.** CSS is changed, so the service worker is bumped v26 → v27 (assets are precached).

## 1. Root cause of the onboarding dead-end (fixed)

`auth/save_farmer.php` failed closed on the National ID: with `VAYUMA_FARMER_ID_KEY` unconfigured (or any missing cipher source) **every** personal-details save aborted — the farmer could never reach the subscription/trial step.

Fix (confidentiality preserved, flow unblocked):
- A new ID is **never** stored in plaintext; with the key missing the save **continues without the ID** and an honest notice is shown.
- A blank ID (no staff record, no stored cipher) now also continues — `farmer_id_ciphertext` is nullable; identity features stay honestly unavailable.
- An existing encrypted ID is **preserved** when re-encryption fails (a config gap must not destroy recorded data).
- The ID field on `profile_setup.php` is optional with an accurate hint.
- Consumers are NULL-safe (`!empty(...)` checks; `farm_setup.php` shows the honest "Add your National ID" checklist chip).

## 2. Subscription page → dashboard "getting started" (fixed)

- After claiming the trial, the hero now shows **"Get started — go to your … dashboard →"** (gold accent) using the role route; free/negotiated plans get the same CTA when accessible. The trial-claim button is now a gold accent CTA with explanatory copy ("your category dashboard opens immediately — no payment details needed for the trial").
- `subscription.php` no longer fatals when migrations are missing: `ensure_user_subscription` is wrapped — members see an honest "subscription system is not available… migrations may not have finished" state; admins get the log.
- Onboarding notices (ID skipped, trial results) surface on the subscription page.
- Deployment doc updated: full idempotent migration list (16 files) with `subscription_commercial_core.sql` and `farmer_identity_and_monthly_access.sql` marked REQUIRED for the trial flow, plus the updated ID-key behaviour.

## 3. Colour balance (fixed — brand palette only)

- **Links are no longer button-green**: text links use the darker brand green `#066A36` with a subtle underline (hover `#173D2A`); buttons/chips opt out of the underline. Applied on both live style layers (`tokens.css`, `components_addition.css`); the unreferenced `design-tokens.css` was aligned for future adoption.
- **Gold accent (`#E2B93B`, hover `#C9A22E`, text `#173D2A`)** added as `.va-btn--accent` for commercial/celebratory moments (trial claim, getting-started).
- **Neutral tertiary `.va-btn--neutral`** (`#F4F8F5` surface, `#DCE8DD` border, `#173D2A` text) so outline-green stays reserved for primary-secondary emphasis.
- Trial hero: gold tag pill, brand-only gradient (`#066A36 → #087D42`; the off-palette `#064e3b` emerald removed).
- All referencing pages cache-busted to `?v=20261130-balance` (77 pages); SW precache refreshed as v27.

## 4. Old screens and brand violations (fixed)

- `role.php`: the entire other-roles grid was emoji-driven (🛒🥬🏬🌽…) — replaced with SVG sprite symbols (`va-icon-*`, all verified to exist); the farmer hero 🌾 → SVG.
- `farm_setup.php`: five ✓ glyphs → SVG checkmarks.
- `complete.php`: ✓ glyph → inline SVG (it loads only the legacy stylesheet).
- **Duplicate manifest retired**: `manifest.webmanifest` (unreferenced, drifting copy) deleted; the live `manifest.json` (loaded by `includes/pwa.php`) gains PWA shortcuts — Farm setup, Market, My produce, Subscription.

## 5. Verification (real PHP 8.2.35 runtime — php-wasm reinstalled this session)

- **81/81 changed PHP files compile clean, 0 parse errors** (80 clean-execute; 1 runtime-stop expected: the suite itself).
- **Step 5 suite Parts A–N: 182 passed, 0 failed, exit 0.** Part K updated for v27 (v26/25/24 asserted absent); new Part N (19 checks): non-blocking ID save, plaintext-never guarantee, cipher preservation, optional ID field, graceful subscription degradation, gold CTA, getting-started CTA, notice surfacing, link/accent/neutral tokens, no emoji on role/farm pages, cache-bust consistency, manifest shortcuts, single-manifest rule.
- `node --check sw.js` valid.
- **Blocked (environment, unchanged):** MySQL-backed live runs (trial claim, guard redirect chain against a real DB) and browser rendering — no MySQL server or browser in this sandbox. The auth redirect harness from the previous session was not rebuilt; entry-point routing files are untouched this turn and remain covered by static Part G plus the prior 10/10 result.

## 6. Dependencies & deferred

- `VAYUMA_FARMER_ID_KEY` remains required to actually **store** IDs; until configured, identity features stay unavailable (documented, never simulated).
- `subscription_commercial_core.sql` must be applied for trials/plans (install doc now marks it REQUIRED); missing migrations produce a clean actionable state instead of a fatal.
- Colour balance applied at the shared-token layer + key surfaces (onboarding, subscription); a deeper per-page audit of every legacy stylesheet remains open.
- Deeper PWA work (offline dashboard data, install-promotion UX) remains open; no untested features claimed.
