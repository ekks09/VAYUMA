# Phase 7 — UX elevation tranche 2 record (PWA research + dashboard weather/calendar + billing + moderation)

As-built. Suite at this commit: **477 passed / 0 failed** (Parts A–Y), exit 0; 27 changed files compile clean on real PHP 8.2.35, 0 parse errors. No push/PR/deploy.

## Online research applied (agri-PWA sources)

Findings from agricultural-PWA builds and PWA guides (Agri-fund offline issue #1145, Khet Ka Saathi farmer-first PR #2, AgriTrust field-data PWA issue #166, PWA installability guides): rural users need (a) a visible connectivity indicator with honest copy, (b) installable manifest + prompt update flow, (c) network-first data with cache-first static assets, (d) no fabricated background-sync claims, (e) opt-in location weather. Applied within VAYUMA's honesty rules (no workbox/IndexedDB queue — VAYUMA's writes are server-authoritative; AI/auth stay network-only by design):

- **`self.skipWaiting()`** added to the service worker install (updates activate immediately; old `vayuma-public-*` caches still purge on activate) — members are never stuck on a stale shell. CACHE bumped **v29 → v30** (pwa.js changed).
- **Connectivity indicator**: `frontend/js/pwa.js` renders a fixed, bilingual (EN/SW) offline banner on `offline` events and clears on `online` — copy promises nothing: "pages will not load until the connection returns. Your installed app stays ready." No background-sync claim anywhere (asserted).
- Existing strengths confirmed against research: installable manifest (name/short_name/theme_color/icons incl. maskable/shortcuts), install guidance dialog (iOS/Android/desktop paths), splash, POST-bypass + allow-list SW. Opt-in weather already farm-based (better than geolocation prompts; noted as future option).

## Weather v2 (visually appealing, real data only)

Farmer-dashboard weather card rebuilt (`.m-weather--v2`, elevate.css): brand-gradient card, large temperature, condition **SVG icon chosen by the real today-rain-probability** (rain/cloud-sun/sun — decorative `aria-hidden`), humidity + wind from the current payload, and a **3-day rain outlook strip** (day name, probability, gold bar scaled to %, mm, high/low). Honesty markers preserved: approximate-location chip, stale-cache note, retrieval timestamp + attribution; every value falls back to "—" rather than invented numbers (asserted).

## Working plan — next 7 days (properly stacked inside the farmer dashboard)

New stacked agenda block between "Today on the farm" and weather: real calendar rows (overdue + due-today + upcoming merged, sorted by date, capped 6) rendered as date-chip rows with title, category label (SVG-icon vocabulary, no emoji), farm name, high-priority marker, and status chip; overdue rows carry a red edge. Honest empty state points to Plan activities. Links go to the calendar day view.

## Billing history rebuild (subscription page)

"Subscription receipts" became **"Billing history"**: a proper table (date paid, amount, method, M-Pesa receipt or transaction reference, View-receipt button), still confirmed-payments-only (server re-checks ownership on the receipt endpoint), with an expectation-setting empty state ("After your first payment, every receipt is listed here.").

## Marketplace moderation (admin console)

`admin_marketplace.php` listings panel is now actionable: **Pause** (available → paused) and **Release** (paused → available, stock-constrained exactly like the farmer flow `quantity > 0`), CSRF-gated, honest per-outcome flashes, copy stating farmers keep full control of listing content.

## Farm-scoped objectives

Objectives now bind to a farm: the form offers a farm selector when the member has multiple farms (single-farm accounts get an automatic binding; "Whole farm operation" remains the default), ownership is verified server-side (`farms.id + user_id`), and cards display the farm name.

## Deliberately deferred (tranche 3 candidates — honest)

Per-role dashboard restructures (buyer/transport/officer), signup wizard step polish, PWA geolocation-weather option, IndexedDB offline drafts (needs a product decision on server-authoritative writes), push notifications.

## Verification

Part Y: 20 new checks (471 → 477 net of version-pin updates), covering skipWaiting + cache bump, bilingual offline banner with no sync claims, weather v2 with honesty markers + real-value fallbacks, stacked agenda from real rows, billing table + confirmed-only + honest empty state, moderation constraints, farm-scoped objectives with ownership check. Passed 477 / Failed 0 / Blocked 0; Not tested: browser/PWA runtime (still environment-blocked), live weather/vision provider behaviour.
