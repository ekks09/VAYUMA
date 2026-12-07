# VAYUMA PHP + PWA UI DISCIPLINE & PRESERVATION SPEC

> Standing rules for every UI/PWA refinement pass. Enforced by
> `VAYUMA_8/tests/standards_audit.test.cjs` (token fingerprints, geometry,
> preservation manifest, manifest/SW/offline checks) and
> `VAYUMA_8/tests/ai_trigger_dom.test.cjs` (functional DOM proof).
> Written 2026-12-07 after the 4-zone dashboard pass shipped unverified.

## Objective
Refine the Vayuma PHP application UI and Progressive Web App (PWA) behavior without breaking existing CSS tokens, card/button proportions, scroll behavior, or working interactive features (including the floating AI assistant trigger).

## 1. CSS & Layout Integrity Rules
- **Preserve Existing Tokens:** Do not rename, delete, or alter existing `:root` CSS custom properties or core color tokens. Place new or adjusted rules in a dedicated stylesheet loaded after base styles.
- **Card & Button Proportions:**
  - Keep grid cards aligned with consistent internal padding, border radius, and `1px` hairline borders; avoid nested double-bordered boxes.
  - Standardize button heights (`>= 44px` on mobile touch targets, `38px–44px` on desktop) and prevent mid-word text wrapping or `...` truncation on badges, headers, and navigation items.
  - Use `font-variant-numeric: tabular-nums` on all prices, weather figures, yields, and counts.
- **Scrolling & Viewport Dimensions:**
  - Use `100dvh` (with `100vh` fallback) for full-height shells/drawers and prevent unintended horizontal page scroll (`overflow-x: clip` where safe without breaking sticky positioning).
  - Add bottom padding (`calc(88px + env(safe-area-inset-bottom))`) to main scroll containers, drawers, and forms so bottom navigation never covers submit buttons or last items.

## 2. Feature Preservation (Do Not Break Working Controls)
- Explicitly preserve existing working features unless removal is requested—especially the **floating AI button/assistant**—and ensure it never overlaps text inputs, form fields, or bottom navigation edges.
- Keep server-side PHP validation, CSRF tokens, prepared statements, and `EN` / `SW` localization intact.

## 3. PWA Standards to Verify
- **Manifest & Installability:** Valid `manifest.json` (`name`, `short_name`, `start_url`, `display: standalone`, theme/background colors, and valid PNG icons).
- **Service Worker & Offline Behavior:** Cache static shell assets and offline fallback cleanly; avoid caching sensitive authenticated user pages in shared caches; keep queued offline actions idempotent and visible with sync status.
- **Accessibility & Mobile Ergonomics:** Every icon-only button must include a clear `aria-label` and `title`; test at `360x800`, `390x844`, and `1280x800`.

## 4. Required Output Before Finishing
1. List every file modified and summarize what changed.
2. Confirm explicitly that existing CSS tokens and the floating AI button were preserved and how overlap/scroll issues were resolved.
3. List any remaining risks, browser quirks, or untested edge cases honestly.

## Enforcement notes (2026-12-07)
- Token fingerprints: sha256 over sorted custom-property declarations per
  base stylesheet, locked in `standards_audit.test.cjs`. A failure means a
  token changed — update only with a deliberate, reviewed token change.
- New feature CSS goes in a dedicated file loaded after the base sheet
  (e.g. `assets/css/four-zone-overview.css` after `farmer-dashboard.css`)
  and must reference tokens via `var(...)`, never redefine them.
- Every new route/form must be traced to its handler before shipping
  (the Zone 1 weather bar initially rendered before its data was fetched —
  caught by the ordering assertion in the standards audit).
