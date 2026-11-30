# Phase 7 — Stage E record: marketplace demand signals + admin operational intelligence (Milestone 7.5)

As-built. Suite at this commit: **404 passed / 0 failed** (Parts A–V), exit 0; changed files compile clean on real PHP 8.2.35 (php-wasm), 0 parse errors. No push/PR/deploy.

Scope per the approved Stage A assessment (§7/§14): marketplace demand signals from real listings/orders; admin operational intelligence (aggregate); trend views only where data honestly supports.

## 1. Marketplace demand signals (farmer-facing, deterministic, real data)

New `lib/ai/marketplace_signals.php` — `vayuma_ai_marketplace_signals($conn, $userId)`, called opportunistically on the farmer dashboard right after the evaluator sync. **No LLM anywhere in the file** (Part V asserts no provider call, no curl, no direct notifications, no member enumeration):

- **Rule A — paused listing with waiting buyers**: a member's `paused` produce listing that still has `pending` orders produces an account-scope `operational_reminder` (high priority): "Requests are waiting on your paused <produce> listing".
- **Rule B — crop demand without an active listing**: marketplace orders (`pending`/`accepted`) in the **last 30 days** grouped by produce name; when a crop the member grows has **≥ 3 real requests** and the member has **zero active listings** for it, an account-scope `marketplace_opportunity` is stored: "Buyers are requesting <crop>" — with the count's provenance stated in the copy ("The count comes from real orders on the marketplace").
- Deterministic matching (`LOWER(TRIM(...))` on both sides), honest threshold (no noise below 3 requests), per-sync cap (max 3 signals), dedupe keys per calendar month (`crop_demand_<id>_<YYYY-MM>` / `paused_demand_<id>_<YYYY-MM>`), rows **expire** (14/21 days) via the upsert's new optional `expires_at`, bilingual strings (`t()`, en+sw).
- `vayuma_ai_recommendation_upsert` gained an optional trailing `?string $expiresAt = null` — backward compatible with all Stage C callers.
- Any missing table/fault degrades to a logged note; dashboards never break.

## 2. Drawer lifecycle correctness (Stage C leftover closed)

Both recommendation surfaces now honour snooze/expiry/priority:
- `includes/recommendations_drawer.php` (dialog list + badge count) and the calendar's server-rendered section exclude `expires_at` in the future and `snoozed_until` in the future, and order by `FIELD(priority,"urgent","high","normal","low")` then newest.
- **Pre-migration safety**: prepare failures fall back to the original plain query inside `try/catch` — the codebase runs PHP 8.1+ default mysqli exception mode (no `mysqli_report` override found), so a bare `if (!$stmt)` fallback would never have executed; the try/catch fallback is the real safety net (Part V asserts the catch clauses).

## 3. Admin operational intelligence (aggregate only)

`admin_ai_dashboard.php` gains an "Operational intelligence — marketplace, subscriptions, funnel (aggregate only)" section:

- **Marketplace pulse**: active listings, pending produce requests, requests accepted (30 days) — real counts, honest "Unavailable — migration not applied or query failed" via the existing metric renderer.
- **Trend views only where data supports**: orders/new-listings "this week vs previous 7 days" deltas render **only when the previous period has ≥ 5 rows**; otherwise the panel says literally "**not enough data yet for a trend**". No direction is ever invented from sparse data (the Stage A honesty rule).
- **Subscription exceptions**: trialing / payment-due / suspended / expired counts (aggregate `GROUP BY status`; "—" when the table is unreadable).
- **Funnel**: `vayuma_funnel_counts` last-14-days arrivals per step, aggregate only (no user identifiers), with an explicit "Funnel measurement is not applied yet (funnel_measurement.sql is optional)" when absent.

## Tests

Part V (25 new checks, total 379 → **404**): deterministic-only signals; both rules' real-data conditions; member-scoped reads; no member enumeration; monthly dedupe; expiry support (upsert signature + column); existing types reused; no direct notification pushes; logged-note degradation; flood cap; dashboard hook; bilingual signal strings with real-orders provenance; drawer + calendar expiry/snooze exclusion and priority ordering (both surfaces + badge); pre-migration fallbacks; exception-mode-safe catch clauses; admin section presence; trend threshold guard (`minPrevious = 5`) + honest sparse-data copy; real 7-day window queries; aggregate subscription counts; aggregate funnel with optional-migration honesty.

Known intentional statuses: DB-backed behaviour verified by design + additive migrations (no live DB in this environment); browser/PWA checks remain documented-environment-blocked.
