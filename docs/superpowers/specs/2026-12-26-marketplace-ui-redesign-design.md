# VAYUMA Marketplace UI Redesign — Design Doc

**Date:** 2026-12-26  
**Status:** Approved (user said "proceed with all changes")  
**Approach:** A — Unified Design System  
**Scope:** `market_connect.php` (market first page), `add_produce.php` (sell page), `assets/css/storefront.css`

---

## Intent and Why

The marketplace first page (`market_connect.php`) already uses the dark emerald storefront theme from `storefront.css`, but the "Sell" flow (`add_produce.php`) uses an entirely different CSS system (`frontend/css/tokens.css`, `components.css`, `layout.css`, `pages.css`) with a light theme, different spacing, different buttons, and different typography. Navigating from browsing to selling feels like switching apps.

The user also wants:
- **Smart searching** — search should be category-aware, suggesting categories and matching products as the user types.
- **Premium look** — the marketplace should look like an official online store (Kilimall/Jumia caliber).
- **Consistent SVG icons** — all buttons should use the shared `icons.svg` sprite via `vayuma_svg_glyph()`, not a mix of inline SVGs and sprite icons.

---

## Goals

1. **Visual consistency** — `add_produce.php` reuses `storefront.css` so the sell flow matches the browse flow (dark emerald theme, same buttons, chips, cards, typography).
2. **Smart category-aware search** — typing in the market search bar shows category matches (with icons) first, then product matches, scoped to the user's locale (EN/SW).
3. **Premium feel** — deeper card elevation, smoother press/hover states, tabular-num pricing, glassmorphism sticky header, refined category squircle tiles.
4. **Consistent SVG icons** — all action/search/category icons rendered from the shared `icons.svg` sprite via `vayuma_svg_glyph()`.
5. **No regressions** — existing filters (county, price, availability, verified, sort), pagination, quotes flow, and PWA behavior continue to work.

## Non-Goals

- Rebuilding the marketplace as a SPA or changing page architecture.
- Adding real-time search (WebSocket/live backend). Suggestions are computed server-side from the existing `produce_categories` table and `$mktQuickDefs` match tokens.
- Changing Paystack payments, subscription logic, or any backend contract.
- Modifying `config/admin.php`, `config/paystack.php`, or any payment file.

## Constraints

- All migrations additive + guarded — no destructive DB changes.
- No CSS colors/themes removed or changed beyond refinement within `storefront.css` (the pinned 52px header, 48px badge, 4-col tile grid, and safe-area insets stay).
- No secret values committed — Paystack/env credentials stay in environment only.
- Fail-closed payment gate untouched.
- PHP is not available in this shell — cannot run `php -l`. Verification is by careful code review only.

---

## Approaches Considered

| Approach | Description | Trade-off | Verdict |
|----------|-------------|-----------|---------|
| **A — Unified Design System** (chosen) | Both pages under `storefront.css`; smart search; SVG sprite standardization; premium polish | Touches two PHP files + one CSS file; moderate surface area | Best fit — fixes root inconsistency |
| B — Light Touch | Only inline SVG → sprite swap + basic suggestions | Doesn't fix add_produce inconsistency | Rejected |
| C — Full Premium Rebuild | New CSS/theme from scratch | High risk, large surface, regressions likely | Rejected |

---

## Parts of the How (Decided)

### 1. `add_produce.php` — Switch to storefront.css

Remove the `frontend/css/` imports (`tokens.css`, `components.css`, `components_addition.css`, `layout.css`, `pages.css`) and replace with `assets/css/storefront.css?v=20261226-market-redesign`.

Re-style the sell form using marketplace components:
- Header: sticky dark bar with back arrow + "List Your Produce" title + sell CTA (emerald pill).
- Form fields: dark inputs with emerald focus ring, matching storefront form scale.
- Chips: `mkt-chip` style (44px thumb-safe, emerald active).
- Photo strip: keep existing structure but restyle to match dark cards.
- Submit button: emerald `mkt-btn--primary` full width.
- Keep the `data-vy-offline` attributes and CSRF field intact.
- Keep the AI FAB hidden rule (`data-no-ai-fab` already set).
- Keep crop suggestion datalist + quick chips.

### 2. Smart Category-Aware Search (`market_connect.php`)

In the sticky search header, as the user types:
- Server-side endpoint returns JSON: matching categories (name + icon + count) first, then matching products (name + price + image).
- Categories matched via the existing `$mktQuickDefs` `match` tokens + `produce_categories` table.
- Dropdown renders below the search input (existing `.mkt-suggest` structure).
- Clicking a category suggestion navigates to `market_connect.php?category_id=<id>`.
- Clicking a product suggestion navigates to the product detail / adds to cart.

The search input gets an `input` event listener that debounces (300ms) and fetches suggestions via `fetch()` to a new lightweight endpoint.

### 3. New Endpoint: `api/market/search_suggest.php`

- Reads `q` (query string), `category_id` (optional context).
- Returns JSON: `{ categories: [...], products: [...] }`.
- Categories: from `produce_categories` where name LIKE %q%, with icon from category image/color.
- Products: from `produce_listings` where status='available' AND (produce_name LIKE %q% OR category LIKE %q% OR location LIKE %q%), limited to 8.
- Reuses `paystack_client_config()`-style env validation? No — this is read-only, no payment gate needed. But it needs DB connection (`config/db.php`).
- Fail-closed: if DB unavailable, returns empty arrays.

### 4. SVG Icon Standardization

Replace inline SVGs on `market_connect.php` with `vayuma_svg_glyph('name')` calls:
- Search button → `vayuma_svg_glyph('search')`
- Back arrow → `vayuma_svg_glyph('arrow-left')` or keep inline if no sprite match
- Cart → `vayuma_svg_glyph('cart')`
- Tag (store tab) → `vayuma_svg_glyph('tag')`
- Orders tab → `vayuma_svg_glyph('orders')`
- Star (verified) → `vayuma_svg_glyph('star')`

Check `frontend/images/icons.svg` for available symbol names. If a name doesn't exist in the sprite, keep the inline SVG but match its size/color to the sprite style.

### 5. Premium Refinements (`storefront.css`)

Additive only — no existing rules removed or recolored:
- Product cards: deeper shadow on hover (`0 20px 38px -20px`), `transform: translateY(-2px)`, press state `scale(.985)`.
- Category tiles: 48px squircle, press `scale(.96)`, emerald border on active.
- Sticky header: `backdrop-filter: blur(12px)` glassmorphism, subtle border.
- Sell button: larger emerald pill with subtle shadow.
- Tabular-num pricing already present — keep.
- Empty state: rounded to 18px, softer border.
- Load more button: press scale `.97`.

### 6. PWA / Safe-Area Preservation

All `env(safe-area-inset-*)` rules and the pinned 52px header / 48px badge / 4-col tile grid stay untouched. The `@supports (padding: env(...))` block is not modified.

---

## What's Left to the Builder

- Verify which symbol names exist in `frontend/images/icons.svg` before replacing inline SVGs.
- The `api/market/search_suggest.php` endpoint needs to be created (new file).
- The debounced fetch listener in `market_connect.php` needs wiring to the new endpoint.
- `add_produce.php` form restyling must preserve all existing form fields, validation, offline-sync attributes, and CSRF.
- No PHP lint available in this shell — review carefully for syntax.

---

## Files to Touch

| File | Change |
|------|--------|
| `VAYUMA_8/vayuma/market_connect.php` | Smart search suggestions wiring, SVG glyph standardization |
| `VAYUMA_8/vayuma/add_produce.php` | Switch to storefront.css, re-style sell form |
| `VAYUMA_8/vayuma/assets/css/storefront.css` | Premium refinements, smart-suggest dropdown styling, sell-form components |
| `VAYUMA_8/vayuma/api/market/search_suggest.php` | New: category-aware search suggestions endpoint |

---

## Acceptance Criteria

- [ ] `add_produce.php` loads with the dark emerald storefront theme, visually continuous with `market_connect.php`.
- [ ] Search bar on `market_connect.php` shows category suggestions (with icons) then product matches as the user types.
- [ ] Clicking a category suggestion filters the store to that category.
- [ ] All action buttons use `vayuma_svg_glyph()` from the shared sprite.
- [ ] Product cards have premium hover/press states.
- [ ] No existing filter, sort, pagination, quote, or PWA behavior is broken.
- [ ] No secrets committed; Paystack files untouched.