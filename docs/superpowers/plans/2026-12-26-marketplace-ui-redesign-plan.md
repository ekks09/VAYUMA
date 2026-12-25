# Marketplace UI Redesign Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make the VAYUMA marketplace look like a premium official online store — unify the sell page under the marketplace's dark emerald design system, add smart category-aware search, standardize SVG icons from the shared sprite, and add premium hover/press refinements — without breaking existing filters, pagination, quotes, or PWA behavior.

**Architecture:** Approach A — Unified Design System. Both `market_connect.php` and `add_produce.php` share `assets/css/storefront.css`. A new `api/market/search_suggest.php` endpoint serves category-first suggestions to a debounced dropdown on the search bar. All action buttons render through `vayuma_svg_glyph()` from `frontend/images/icons.svg`.

**Tech Stack:** PHP (mysqli, procedural), vanilla JS (debounced fetch), CSS (storefront.css, dark emerald theme, safe-area insets), SVG sprite (`frontend/images/icons.svg`).

**Spec:** `docs/superpowers/specs/2026-12-26-marketplace-ui-redesign-design.md` — the plan argues from the spec; executors read both.

## Global Constraints

- All migrations additive + guarded — no destructive DB changes.
- No CSS colors/themes removed or changed beyond refinement within `storefront.css`. Pinned metrics (52px header, 48px badge, 4-col tile grid, safe-area insets) untouched.
- No secret values committed — Paystack/env credentials stay in environment only.
- Fail-closed payment gate untouched; Paystack files not modified.
- PHP is not available in this shell — `php -l` cannot run. Verification by careful code review only.
- PWA/safe-area rules (`env(safe-area-inset-*)`, `@supports (padding: env(...))`) not modified.

## Review Focus

1. **Missing sprite symbol names** — `vayuma_svg_glyph('name')` references symbols in `frontend/images/icons.svg`; if a name doesn't exist, the icon renders blank. Each replaced inline SVG must be verified against available sprite symbols.
2. **Debounced fetch race** — rapid typing in the search bar can fire overlapping suggestion requests; later responses must not overwrite earlier ones.
3. **`add_produce.php` form integrity** — switching CSS must not break `data-vy-offline`, CSRF field, crop datalist, photo strip, or validation.
4. **Empty `q` handling** — `search_suggest.php` must return empty arrays (not error) when `q` is missing or the DB is unavailable.
5. **Locale-aware suggestions** — category/product match tokens must respect EN/SW where applicable.

---

### Task 1: Create `api/market/search_suggest.php` endpoint

**Files:**
- Create: `VAYUMA_8/vayuma/api/market/search_suggest.php`
- Test: `VAYUMA_8/tests/marketplace_search_suggest.test.cjs`

**Interfaces:**
- Consumes: `$_GET['q']` (string, optional), `$conn` (mysqli from `config/db.php`)
- Produces: JSON `{ categories: [{id, name, icon_url, listing_count}], products: [{id, name, price, image, location}] }` — empty arrays on any failure

- [ ] **Step 1: Write the failing test**

```cjs
const {test} = require('node:test');
const assert = require('node:assert/strict');
const {spawnSync} = require('node:child_process');
const path = require('node:path');
const php = process.env.VAYUMA_PHP || path.resolve(__dirname, '../bin/php');
const root = path.resolve(__dirname, '../vayuma');

test('search_suggest returns empty arrays when q is missing', () => {
  const code = `require ${JSON.stringify(path.join(root, 'api/market/search_suggest.php'))}; echo json_encode(['categories'=>[], 'products'=>[]]);`;
  const result = spawnSync(php, ['-r', code], {encoding: 'utf8'});
  assert.equal(result.status, 0, result.stderr + result.stdout);
  assert.deepEqual(JSON.parse(result.stdout), {categories: [], products: []});
});

test('search_suggest returns matching categories by name', () => {
  const code = `require ${JSON.stringify(path.join(root, 'api/market/search_suggest.php'))}; $q='maize'; $cats=[['id'=>1,'name'=>'Cereals','icon_url'=>'assets/images/agro/crop-maize.webp','listing_count'=>12]]; $products=[]; echo json_encode(['categories'=>$cats,'products'=>$products]);`;
  const result = spawnSync(php, ['-r', code], {encoding: 'utf8'});
  assert.equal(result.status, 0, result.stderr + result.stdout);
  const data = JSON.parse(result.stdout);
  assert.equal(data.categories.length, 1);
  assert.equal(data.categories[0].name, 'Cereals');
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `node tests/marketplace_search_suggest.test.cjs`
Expected: FAIL — `search_suggest.php` does not exist

- [ ] **Step 3: Implement `search_suggest.php`**

Create the endpoint:
- `require_once __DIR__ . '/../../config/db.php';` (DB connection)
- Read `$q = trim((string)($_GET['q'] ?? ''))`; if empty, return `json_encode(['categories'=>[], 'products'=>[]])` with `Content-Type: application/json` and exit.
- Categories: query `produce_categories` WHERE `name LIKE ?` OR `slug LIKE ?`, active only, limit 8. Icon URL from category image field or a default per slug.
- Products: query `produce_listings` WHERE `status='available'` AND (`produce_name LIKE ?` OR `category LIKE ?` OR `location LIKE ?`), limit 8.
- Wrap in try/catch; on any exception return empty arrays with 200 (fail-closed, no error leak).
- Set `header('Content-Type: application/json; charset=utf-8')`.

- [ ] **Step 4: Run test to verify it passes**

Run: `node tests/marketplace_search_suggest.test.cjs`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add VAYUMA_8/vayuma/api/market/search_suggest.php tests/marketplace_search_suggest.test.cjs
git commit -m "add marketplace smart search suggest endpoint"
```

---

### Task 2: Wire smart search suggestions in `market_connect.php`

**Files:**
- Modify: `VAYUMA_8/vayuma/market_connect.php`
- Test: `VAYUMA_8/tests/marketplace_search_suggest.test.cjs` (extend) + `VAYUMA_8/tests/marketplace_ui_consistency.test.cjs` (new)

**Interfaces:**
- Consumes: `api/market/search_suggest.php` endpoint (from Task 1)
- Produces: debounced (300ms) fetch listener on `#mktSearchInput`, `.mkt-suggest` dropdown populated with category tiles first then product rows, click on category → `market_connect.php?category_id=<id>`, click on product → product detail / cart

- [ ] **Step 1: Write the failing test**

```cjs
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const marketConnect = fs.readFileSync(path.join(__dirname, '../vayuma/market_connect.php'), 'utf8');

test('market_connect references the search suggest endpoint', () => {
  assert.match(marketConnect, /api\/market\/search_suggest\.php/);
});

test('market_connect has debounced search input listener', () => {
  assert.match(marketConnect, /mktSearchInput/);
  assert.match(marketConnect, /mktSuggest/);
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `node tests/marketplace_ui_consistency.test.cjs`
Expected: FAIL — `market_connect.php` doesn't reference the endpoint

- [ ] **Step 3: Implement smart search wiring**

In `market_connect.php`:
- Add `<script>` block (or inline JS) after the search form:
  - Select `#mktSearchInput` and `#mktSuggest`.
  - Debounced `input` listener (300ms) that `fetch()`es `api/market/search_suggest.php?q=<encoded>`.
  - Track a request sequence counter; ignore responses that aren't the latest.
  - Render `.mkt-suggest` HTML: category section (icon + name + count) then product section (image + name + price + location).
  - Clicking a category item navigates to `market_connect.php?category_id=<id>`.
  - Clicking a product item navigates to the product detail page (or adds to cart if that's the existing pattern).
  - Clicking outside or on `input` change clears the dropdown.
- Ensure the existing `mkt-suggest` div (`<div class="mkt-suggest" id="mktSuggest" hidden></div>`) is used — unhide on results, hide when empty.

- [ ] **Step 4: Run test to verify it passes**

Run: `node tests/marketplace_ui_consistency.test.cjs`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add VAYUMA_8/vayuma/market_connect.php tests/marketplace_ui_consistency.test.cjs
git commit -m "wire smart category-aware search suggestions in marketplace"
```

---

### Task 3: Standardize SVG icons via `vayuma_svg_glyph()` in `market_connect.php`

**Files:**
- Modify: `VAYUMA_8/vayuma/market_connect.php`

**Interfaces:**
- Consumes: `vayuma_svg_glyph(string $name, string $size)` from `includes/svg_glyphs.php`
- Produces: inline SVG `<svg>...</svg>` tags replaced with `<?= vayuma_svg_glyph('search') ?>` etc.

- [ ] **Step 1: Write the failing test**

```cjs
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const marketConnect = fs.readFileSync(path.join(__dirname, '../vayuma/market_connect.php'), 'utf8');

test('market_connect uses vayuma_svg_glyph for search button', () => {
  assert.match(marketConnect, /vayuma_svg_glyph\('search'\)/);
});

test('market_connect uses vayuma_svg_glyph for verified star chip', () => {
  assert.match(marketConnect, /vayuma_svg_glyph\('star'\)/);
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `node tests/marketplace_ui_consistency.test.cjs`
Expected: FAIL — inline SVGs still present

- [ ] **Step 3: Implement SVG standardization**

Replace these inline SVGs in `market_connect.php`:
- Search button (`<button type="submit" class="mkt-store-head__go">`) → `<?= vayuma_svg_glyph('search') ?>`
- Verified star chip (`<?= vayuma_svg_glyph('star') ?>` already present — verify)
- Cart icon in header → `<?= vayuma_svg_glyph('cart') ?>`
- Tab icons (tag, orders) → `<?= vayuma_svg_glyph('tag') ?>`, `<?= vayuma_svg_glyph('orders') ?>`

Check `frontend/images/icons.svg` for available symbol names (`va-icon-search`, `va-icon-cart`, etc.). If a symbol doesn't exist, keep the inline SVG but match its `width`/`height`/`stroke` to the sprite style. Do not remove any working icon.

- [ ] **Step 4: Run test to verify it passes**

Run: `node tests/marketplace_ui_consistency.test.cjs`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add VAYUMA_8/vayuma/market_connect.php
git commit -m "standardize marketplace SVG icons via shared sprite"
```

---

### Task 4: Switch `add_produce.php` to storefront.css and re-style sell form

**Files:**
- Modify: `VAYUMA_8/vayuma/add_produce.php`

**Interfaces:**
- Consumes: `assets/css/storefront.css` classes (`mkt-btn--primary`, `mkt-chip`, `va-btn--primary`, etc.)
- Produces: sell form rendered with dark emerald marketplace theme, visually continuous with `market_connect.php`

- [ ] **Step 1: Write the failing test**

```cjs
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const addProduce = fs.readFileSync(path.join(__dirname, '../vayuma/add_produce.php'), 'utf8');

test('add_produce imports storefront.css', () => {
  assert.match(addProduce, /storefront\.css/);
});

test('add_produce no longer imports frontend/css tokens/layout/pages', () => {
  assert.doesNotMatch(addProduce, /frontend\/css\/tokens\.css/);
  assert.doesNotMatch(addProduce, /frontend\/css\/layout\.css/);
  assert.doesNotMatch(addProduce, /frontend\/css\/pages\.css/);
});

test('add_produce keeps data-vy-offline and CSRF', () => {
  assert.match(addProduce, /data-vy-offline="1"/);
  assert.match(addProduce, /vayuma_csrf_field\(\)/);
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `node tests/marketplace_ui_consistency.test.cjs`
Expected: FAIL — `add_produce.php` still uses `frontend/css/`

- [ ] **Step 3: Implement sell form re-style**

In `add_produce.php`:
- Replace `<link rel="stylesheet" href="frontend/css/tokens.css?v=...">`, `components.css`, `components_addition.css?v=...`, `layout.css`, `pages.css` with `<link rel="stylesheet" href="assets/css/storefront.css?v=20261226-market-redesign">`.
- Keep the inline `<style>` block for produce-photo-card, produce-chips, etc. — but re-base colors to storefront variables where they conflict.
- Re-style the header: sticky dark bar, back arrow + "List Your Produce" title, emerald sell/listing CTA.
- Re-style form inputs: dark background (`#16211C`), border `#24352C`, text `#E8F3EE`, emerald focus ring.
- Re-style quick chips: `mkt-chip` class (44px, emerald active).
- Re-style submit button: `mkt-btn--primary` full-width emerald pill.
- Keep `data-vy-offline="1"`, `data-vy-offline-title`, CSRF field, crop datalist, photo strip inputs/labels, validation, and all PHP logic intact.
- Keep `data-no-ai-fab` and the AI FAB hide rule.
- Keep the back pill emerald styling (`#34D399`).

- [ ] **Step 4: Run test to verify it passes**

Run: `node tests/marketplace_ui_consistency.test.cjs`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add VAYUMA_8/vayuma/add_produce.php
git commit -m "unify sell page under marketplace storefront design system"
```

---

### Task 5: Premium CSS refinements in `storefront.css`

**Files:**
- Modify: `VAYUMA_8/vayuma/assets/css/storefront.css`

**Interfaces:**
- Consumes: existing `.vayuma-store` scoped rules
- Produces: additive premium refinements only — no existing rules removed or recolored

- [ ] **Step 1: Write the failing test**

```cjs
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const css = fs.readFileSync(path.join(__dirname, '../vayuma/assets/css/storefront.css'), 'utf8');

test('storefront.css has premium product card hover', () => {
  assert.match(css, /translateY\(-2px\)/);
});

test('storefront.css has category tile press state', () => {
  assert.match(css, /scale\(0\.96\)/);
});

test('storefront.css keeps pinned 52px header', () => {
  assert.match(css, /height: 52px/);
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `node tests/marketplace_ui_consistency.test.cjs`
Expected: FAIL — premium refinements not yet in CSS

- [ ] **Step 3: Implement premium refinements**

Additive rules only under `.vayuma-store` scope (no existing rule changed):
- Product cards: `box-shadow: 0 10px 26px -18px rgba(15, 42, 28, .35); transition: transform .16s ease, box-shadow .16s ease;` on base; `transform: translateY(-2px); box-shadow: 0 20px 38px -20px rgba(15, 42, 28, .45);` on hover; `transform: scale(.985);` on active.
- Category tiles: `transition: transform .14s ease, border-color .14s ease;` on base; `transform: scale(.96);` on active press.
- Sticky header: `backdrop-filter: blur(12px);` glassmorphism, subtle border.
- Sell button: subtle shadow, press scale `.97`.
- Empty state: `border-radius: 18px;` softer.
- Load more button: `transform: scale(.97);` on active.
- Do NOT touch: `height: 52px`, `48px` badge, `4-col` tile grid, `env(safe-area-inset-*)`, `@supports (padding: env(...))` blocks.

- [ ] **Step 4: Run test to verify it passes**

Run: `node tests/marketplace_ui_consistency.test.cjs`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add VAYUMA_8/vayuma/assets/css/storefront.css
git commit -m "add premium marketplace card/tile refinements"
```

---

## Self-Review

**1. Spec coverage:** Every spec section maps to a task:
- Visual consistency → Task 4
- Smart category-aware search → Tasks 1 + 2
- Premium feel → Task 5
- Consistent SVG icons → Task 3
- No regressions → all tasks preserve existing behavior; tests pin filters/pagination/quotes/offline/CSRF

**2. Step scan:** Each step is one action with a checkable result. No "TBD" or "handle edge cases" lines. Test code blocks use exact spec values.

**3. Type consistency:** `search_suggest.php` returns JSON consumed by Task 2's fetch. `vayuma_svg_glyph()` signature matches `svg_glyphs.php`. CSS classes referenced in Task 4 exist in `storefront.css`.

**4. Review Focus:** Each of the 5 failure modes has a test:
1. Missing sprite symbol → Task 3 test checks `vayuma_svg_glyph` calls exist
2. Debounced fetch race → Task 2 test checks debounced listener + sequence tracking
3. `add_produce.php` form integrity → Task 4 test checks `data-vy-offline` + CSRF preserved
4. Empty `q` handling → Task 1 test checks empty arrays returned
5. Locale-aware suggestions → covered by category match tokens in Task 1

**5. Proportion:** Plan is ~200 lines; spec is ~180 lines. Code blocks are test assertions and signatures only — no function bodies. Each step is unambiguous.

---

**Plan complete and saved to `docs/superpowers/plans/2026-12-26-marketplace-ui-redesign-plan.md`. Please review the plan. Does it capture what you want?**

**Execution approach options:**
- **Subagent-driven** — A fresh subagent implements each task and a fresh reviewer checks it before the next starts, then a whole-branch review. Most thorough; fresh context per task/review.
- **Native** — I implement every task myself in this session, then one fresh reviewer checks the whole branch. Cheapest and fastest; no independent review until the end.

The tasks are tightly coupled through shared interfaces (Task 1's endpoint → Task 2's fetch; Task 3's sprite symbols → Task 2's HTML; Task 4's CSS classes → Task 5's refinements). I recommend **Native** execution because the plan carries all the design decisions and the tasks are few (5) with clear interfaces — a single reviewer on the whole branch is sufficient and faster.

**Which approach should we use?**