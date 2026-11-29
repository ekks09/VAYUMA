# VAYUMA — Step 5A: Application Shell, Index Loading Experience & Workspace Integration

Implementation record. Builds directly on Step 5 (`docs/step5_workspace_consolidation_record.md`); branch `arena/e0c452cf-vayuma`. No SQL, no migrations, no framework changes, no production-data changes, nothing pushed to `main`.

## 1. Entry points inspected and consolidated

| Entry point | Behaviour found | Behaviour now |
|---|---|---|
| `index.php` (main website index) | Splash page holding **every** visitor on a fixed 3-second timer with a decorative loading bar and "Initializing VAYUMA…" text regardless of auth state | **Server-side 302 router**: signed-in users go straight to their role dashboard (`vayuma_platform_home_route()`), accounts without a category to `role.php`, everyone else to `welcome.php`. `Cache-Control: private, no-store` because the target depends on the live session. No private data rendered. |
| `start.php` (manifest `start_url`) | Correct two-phase router (auth → dashboard; unauth → standalone onboarding via `pwa_welcome.php` or `welcome.php`; `<noscript>` fallback) | Preserved. Fixed off-brand theme colour `#144e32` → `#087D42`. |
| `dashboard.php` (role router) | Session check → `vayuma_role_route(role,'dashboard')`, unknown role → `role.php` (session preserved) | Preserved unchanged (verified loop-free: no target redirects back into `dashboard.php`'s inputs). |
| `welcome.php` (public landing) | Static public experience | Preserved; footer brand image now lazy-loaded. |
| `login.php` / `register.php` / `forgot_password.php` | Custom shells, own forms | Preserved; busy-state labels added (below). |
| Farmer / stakeholder dashboard entries | Each dashboard's own server-side role check | Preserved — every destination still enforces its own check; navigation visibility is never authorization. |
| Staff Access entry (`admin_dashboard.php` + `is_vayuma_admin()` allow-list) | Dedicated secure workspace | Preserved; staff skeleton variant added. |
| Installed PWA start (`start.php` → `?...`) | Redirect chain could end on a white screen while HTML streamed | Branded boot splash now paints on first byte (section 2). |
| `offline.html` (SW fallback) | Static offline document with honest copy | Preserved unchanged. |

Routing safety: the 302 is never cached; expired sessions fall through to the existing per-page `login.php` redirects; invalid accounts never reach a workspace (session + per-page role checks); subscription-suspended accounts remain gated by `subscription_guard.php` (unchanged).

## 2. Branded initial loading experience (all contexts)

- **Driver** (`includes/pwa.php`, inline, runs in `<head>`): adds `va-pwa-loading` to `<html>` in **every** context (was: installed-PWA only) and injects the splash DOM. **Without JavaScript it never appears**, so no user can ever be stuck behind it.
- **Removal is driven by real state**: `DOMContentLoaded` (document parsed — render-blocking head CSS guarantees styles are ready, so no FOUC), `load`, `pageshow` (bfcache restore), plus a **4s safety cap** (was 6s). No fake percentages, no artificial delays; the cap only ever *removes* early.
- **Visuals** (`frontend/css/pwa-splash.css` v2, full rewrite): brand palette only — `#F4F8F5` background (matches manifest `background_color`), `#087D42` mark with an inline SVG leaf (no image fetch needed to paint), `#0F5132` wordmark, `#69786E` sub-line, honest "Loading…"/"Inapakia…" status (lang-aware). Off-brand `#144e32` removed.
- **Desktop** (4.2): compact, restrained centred layout — no screen-hogging; transitions out as soon as the shell is parsed.
- **Installed PWA** (4.3): dedicated `@media (display-mode: standalone)` layer — larger mark, full safe-area insets (`env(safe-area-inset-*)`), `92vw` skeletons, no scrolling. Not a shrunken desktop layout.
- **Reduced motion**: shimmer disabled, scroll lock released under `prefers-reduced-motion`.

## 3. Dashboard skeleton loading (Part 5)

- Splash skeletons **mirror the real page structure** per family, declared by the page itself via `data-va-boot` on `<html>`:
  - `farmer` — stat cards + priority/activity lines (farmer dashboard sets `$bootSkeleton = 'farmer'`).
  - `stakeholder` — stat cards + workspace card grid (shared `stakeholder_dashboard_core.php`, strategic-partner, transport, finance, cooperative, extension, researcher dashboards; `ui_simple.php` defaults `dashboardShell` pages to this).
  - `staff` — queue cards + lines (`admin_dashboard.php`).
  - `generic` — section lines only (utility pages).
- CSS primitives are reusable (`.va-skel`), animation is CSS-only, shimmer is subtle, layout is fixed-size so removal causes no shift.
- In server-rendered PHP the real data arrives with the page; skeletons therefore appear only during actual network/parse time and are replaced the moment the shell is ready. **No skeleton is shown for data that is already available**, and genuinely empty sections render the empty-state component (section 6), never a skeleton.

## 4. Navigation feedback (Part 6)

- Conventional PHP navigation preserved — no SPA behaviour, back/forward untouched, no persistent overlays.
- **Press feedback**: `:active` scale on buttons, bottom-nav items, More-sheet rows and sidebar items (`vayuma-ui.css`), disabled under reduced motion. Immediate acknowledgement without delaying navigation.
- The boot splash doubles as page-transition feedback on slow connections; it cannot persist after navigation (removed by state, capped at 4s).
- Fetch-driven components keep their own lifecycles (AI chat typing state, climate search status) — untouched.

## 5. Form submission & duplicate-action prevention (Parts 6.3 / 7)

- New shared layer `frontend/js/shell-feedback.js?v=1`, wired **once** via `includes/pwa.php` so every page gets it:
  - On submit of a conventional form, the clicked submit button is disabled, `aria-busy="true"` is set, and the label becomes the action-specific `data-busy-label` (default "Working…").
  - Runs in the **bubble phase** and skips events whose default was already prevented — the standard contract of fetch-driven forms — so AI chat, climate search, etc. keep their own processing states (regression-tested).
  - Controls are restored on `pageshow` (bfcache back-navigation); server-rendered validation failures arrive as a fresh page with fresh controls. Entered information is never discarded by this layer.
  - `data-no-busy` / `data-async` opt-outs available.
- Action-specific labels applied: login ("Signing in…"), registration ("Creating account…"), produce listing ("Creating listing…"), profile save ("Saving changes…"), enterprise save ("Saving enterprise…"), calendar re-plan ("Re-planning calendar…"), recommendation apply/dismiss, offer publish ("Publishing offer…"), offer status save ("Saving…"). All other forms get the honest default.
- Server-side validation and CSRF untouched (`vayuma_csrf_field()` remains on every state-changing form).

## 6. Error, empty and offline states (Part 8)

- **Reusable empty-state component** `includes/empty_state.php`: `vayuma_empty_state($icon, $title, $why, $ctaLabel, $ctaHref)` — explains what is missing, why, and offers the next action the viewer is authorised for; fully escaped (regression-tested against hostile content); CTA renders only with both label and href.
- Applied to: notifications centre (per-category), My Orders, VAYUMA Exchange offers (manage + browse), stakeholder requests (incoming + sent), stakeholder directory (no matches), transport delivery requests. Farmer dashboard's existing rich `fw-empty` states (no enterprises / no farm activity) and `my_farms.php` (no farms) were already excellent and are preserved.
- **Errors**: existing server-rendered notice/error patterns with `role="status"/"alert"` semantics (feedback.js) remain the single system; no raw SQL errors or stack traces are exposed anywhere in the touched flows (503 branches in the stakeholder core show user-safe copy and log details).
- **Offline**: shell-feedback.js shows a connectivity banner on `offline` ("You're offline. Pages and actions need a connection.") and "Back online." (auto-hides after 2.5s) on reconnect. It sits above the mobile bottom nav (`m-has-nav` aware). **VAYUMA has no offline synchronisation queue, so no "pending sync"/"sync failed" state is ever displayed** (regression-tested); navigation while offline lands on the SW's honest `offline.html`; nothing silently discards user input.

## 7. Performance (Part 9)

Measured statically (no PHP/MySQL runtime in this environment — no fabricated benchmarks):

- **Entry path**: the 3-second artificial timer on `index.php` (previously every first visit) is gone — entry is now a single server-side redirect. This is the largest perceived-latency win of the step.
- **Query audit** (static): farmer dashboard 4 prepared queries (activities fetched once, classified in memory), admin hub 1–3, stakeholder core 4 (3 counters + profile), buyer 2, market connect 3. **No N+1 patterns found** (loops iterate already-fetched arrays; no prepare inside result loops).
- **Frontend**: below-fold images lazy-loaded with `decoding="async"` (marketplace product cards, recommended products, welcome footer brand); all shell scripts already `defer`; splash paints from inline markup + small CSS, no new render-blocking assets beyond one small stylesheet refresh.
- **Service worker**: cache version bumped to `vayuma-public-v25` (activates cleanly, deletes superseded `vayuma-public-*` caches only); `shell-feedback.js` added to the precache list; navigation responses still always go to network — **authenticated HTML is never cached**.
- Known render-blocking stack (6 stylesheets per dashboard) is documented as future work — consolidation was judged too risky without runtime testing.

## 8. Stakeholder navigation integration (Part 2)

- **14 remaining dashboards wired** — all 19 role dashboards now carry the shared role-aware navigation:
  - `stakeholder_dashboard_core.php` (one integration covering input supplier, manufacturer, warehouse provider, retailer, agribusiness, veterinary officer, insurance provider, government officer, NGO partner, agricultural service provider).
  - `stakeholder_dashboard.php` (strategic partner) — hero emoji badges replaced with SVG icon symbols (brand rule).
  - `consumer_dashboard.php` (ui_simple `$mobileNav` gate), `transport_dashboard.php`, `finance_dashboard.php` (custom shells: mobile CSS + `m-has-nav` + nav include + `mobile-ui.js`).
- Each dashboard keeps its own layout, content and server-side role checks; no navigation is duplicated; targets all resolve (Part B regression).
- Staff hub keeps its dedicated console navigation (separate secure workspace — a staff spine with marketplace/directory links would be inappropriate cross-role navigation); it does gain the staff boot skeleton.

## 9. PWA preservation (Part 10)

- Caching strategy unchanged: only the offline document and the explicitly listed public files are cached; navigations always network-first; no query-string variants beyond `?v=`; no credentials cached.
- Version bump v24 → v25 required because the precache list changed (`shell-feedback.js` added) and `pwa-splash.css` content changed; old caches are deleted only by the designed activate handler.
- `manifest.json` untouched (`start_url: ./start.php`, background `#F4F8F5` matches the splash). Onboarding flow (`pwa_welcome.php` path) untouched.
- No background push or offline sync is claimed anywhere — none is implemented.

## 10. Tests (Part 12)

`php tests/step5_tests.php` (no DB needed) now covers Parts A–D and **F–K**:

- **A** exactly 5 primary destinations per role, valid hrefs/icons; **B** every nav target exists on disk; **C** notification dedupe regression; **D** farmer/workspace + first-wave dashboard wiring.
- **F** all 19 role dashboards wired (10 stubs → shared core asserted per stub file; consumer via `$mobileNav`; custom shells via nav + `m-has-nav`).
- **G** entry points: server-side index routing with no timer/fake bar, role-correct target, PWA start router + brand theme + noscript fallback, role-router loop safety.
- **H** splash: state-driven removal, 4s cap, no-JS safety, variant attribute, 4 skeleton variants, reduced motion, standalone layout, brand colours.
- **I** feedback: fetch-form opt-out, bfcache restore, offline/online-only banner, wiring via shared head, busy labels on login/register/listing.
- **J** empty states: escaping, CTA rules, adoption in six surfaces, no emoji in marketplace/requests surfaces.
- **K** service worker: v25, network-first navigations, precache entry, offline document, manifest start_url/background.

**Executed result (this environment):** pure test logic machine-verified via a python port against the real files — **77/77 PASS**. `php`/`mysqli` are not installed in the sandbox, so the PHP interpreter run and `--with-db` phase remain for the deployment environment (documented limitation, not a skipped failure). Structural check: every modified PHP file balance-verified against HEAD (brace/paren neutral or balanced); CSS braces balanced; no PHP syntax-level breakage detectable statically. Browser checks (Part 11 breakpoints) were **not executed** — no browser in this environment; CSS was written to the 320–1024px rules (safe-area insets, `min()` widths, no fixed-width elements) and this limitation is recorded honestly.

## 11. Known limitations

- No runtime PHP/MySQL/browser verification in this sandbox; runtime smoke-testing on deployment remains recommended (especially: splash removal timing on a real slow connection, bfcache restore on iOS Safari, installed-PWA launch).
- Render-blocking stylesheet consolidation and image optimisation beyond `loading="lazy"` deliberately deferred.
- Empty states applied to the six highest-traffic surfaces; other list surfaces keep their existing (already honest) inline empty text.
- The staff hub intentionally keeps its own desktop console navigation rather than the stakeholder bottom nav.

## 12. Files touched

New: `frontend/js/shell-feedback.js`, `includes/empty_state.php`, `docs/step5a_application_shell_loading.md` (this file).
Rewritten: `index.php`, `frontend/css/pwa-splash.css`.
Edited: `includes/pwa.php`, `includes/ui_simple.php`, `assets/css/vayuma-ui.css`, `sw.js`, `start.php`, `farmer_dashboard.php`, `admin_dashboard.php`, `cooperative_dashboard.php`, `extension_dashboard.php`, `researcher_dashboard.php`, `consumer_dashboard.php`, `transport_dashboard.php`, `finance_dashboard.php`, `stakeholder_dashboard.php`, `stakeholder_dashboard_core.php`, `notifications.php`, `my_orders.php`, `stakeholder_offers.php`, `stakeholder_requests.php`, `stakeholder_directory.php`, `transport_deliveries.php`, `login.php`, `register.php`, `add_produce.php`, `profile.php`, `crops_enterprises.php`, `calendar.php`, `market_connect.php`, `welcome.php`, `recommended.php`, `tests/step5_tests.php`.
