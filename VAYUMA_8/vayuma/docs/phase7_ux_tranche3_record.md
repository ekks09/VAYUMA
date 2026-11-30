# Phase 7 — UX elevation tranche 3 record (opt-in location weather, role heroes, wizard polish)

As-built. Suite at this commit: **497 passed / 0 failed** (Parts A–Z), exit 0; 28 changed files compile clean on real PHP 8.2.35, 0 parse errors. No push/PR/deploy.

## 1. Opt-in location weather (research-backed pattern, exact coordinates)

The research pattern from tranche 2 (location requested **only after the member taps**) is now implemented end-to-end:

- **New `weather_here.php`** (POST, session + CSRF): validates coordinates (range-checked, rounded to 4 dp for the lookup), calls the existing `vayuma_weather_forecast($conn, $lat, $lon, 'Your current location', false)` — **exact** coordinates, so the approximate-location chip is not needed for this source — and holds the result in the session for **12 hours**. Coordinates are **never written to the profile** (no `users`/`farmer_profiles` writes — asserted) and exist only in the session plus the rounded-grid weather cache (same as any farm lookup). Provider failure → honest 503 copy ("Your farm weather stays available").
- **Farmer dashboard**: an opt-in pill ("Use my current location") with live status copy (getting location → fetching weather → permission-denied keeps farm weather with honest copy); when location weather is active it renders in the same v2 visual (rain outlook strip, real values, "—" fallbacks) labelled **"Using your current device location"** with the privacy microcopy and a **"Use farm weather instead"** escape hatch (`?weather_here=clear`, farm selection preserved).
- Geolocation errors (unsupported browser, denied, timeout 10 s, maximumAge 10 min) each produce their own honest status; the farm card keeps its full honesty stack (approximate chip, stale note, attribution).

## 2. Role dashboard heroes (buyer, consumer, retailer, cooperative, agribusiness, finance, extension, admins — one system)

All role/admin dashboards render their page title through `h1.va-section--title`; the elevation layer now turns those into a branded hero band (brand gradient, gold accent glow, gold-tinted leading icon). This elevates every role dashboard and admin console with a single consistent system — no per-page restructuring needed, and the visual language matches the farmer dashboard hero from tranche 1.

## 3. Signup wizard polish

`farm_setup.php` now loads the elevation layer (v3): the wizard top bar becomes a brand gradient bar, the 4-step progress indicator gets gold current-step markers, green completed dots and tinted current step — the signup flow now visually matches the rest of the platform.

## Deliberate PWA decisions (honest, recorded)

- **Installability/manifest**: already complete per tranche-2 audit (name/icons incl. maskable/shortcuts/theme_color/splash); no changes needed this round.
- **Offline drafts (IndexedDB) and push notifications**: remain deferred — they require product decisions (server-authoritative writes policy; push infrastructure keys) and must not be simulated.
- SW cache stays at v30 (asset URLs carry fresh `?v=` params; the allow-list already covers `elevate.css`; no cached asset content changed under the same URL).

## Verification

Part Z: 19 new checks (477 → **497**), covering endpoint gating/validation/exact-coords/no-profile-writes/honest failure, opt-in-only flow, permission-denied copy, privacy microcopy presence, escape hatch, 12-hour expiry, hero CSS, wizard CSS + wiring, elevation v3 across all seven linker pages. Passed 497 / Failed 0 / Blocked 0. Not tested: browser/PWA runtime (environment-blocked), live weather provider behaviour, real geolocation permission flows.

## Deferred (tranche 4 candidates)

Per-role content restructures beyond the hero system (buyer/transport/officer-specific card sets), billing plan-comparison upgrades, offline drafts decision, push notifications.
