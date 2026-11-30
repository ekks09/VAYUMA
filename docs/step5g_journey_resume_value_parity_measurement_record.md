# VAYUMA — Journey Steps 4–7: Resume Routing, Plan Value, Buyer Parity, Funnel Measurement

Branch `arena/63f476a7-vayuma`. The remaining roadmap items, built on real data only.

## 4. Resume-where-you-left-off (login routing)

`auth/login.php`: after a successful farmer sign-in, the guided farm-setup wizard state (`farmer_onboarding_progress`) is checked — if the wizard was **started but not finished** (`review_done = 0`, `current_step` ∈ identity/location/baseline), the member is routed to `farm_setup.php?step=<saved step>&start=1` instead of being dropped on a dashboard or bounced by the subscription guard. The check runs before the pending-feature redirect, requires an actually-started wizard (never hijacks fresh logins), and any lookup failure falls back to normal routing with a categorical log line. Profile-setup completion and subscription guards keep their existing precedence.

## 5. "What your plan gives you" on the Billing page

`subscription.php` renders a per-role value card from a **real-feature map** (`$valueMap`) keyed by the member's actual session role — no invented features, no testimonials:

- **Farmer**: farm/crop records; farm calendar with activity planning and reminders; marketplace listings with buyer requests and order management; weather and agronomic guidance when eligible.
- **Buyer-type categories** (buyer, consumer, retailer, agribusiness, input supplier, manufacturer, warehouse): search & discover produce; save and compare produce; request produce and track orders; in-app request notifications.
- **Transport provider**: delivery requests from the marketplace workflow; delivery history; in-app notifications.
- **All others** (cooperative, researcher, extension, financial, insurance, government, NGO, strategic, veterinary, service providers): the accurate generic list — category dashboard/workspace, VAYUMA TRIX AI, in-app notifications, billing history and receipts.

Every list states "feature access depends on your category and plan." Fully translated (en + sw) via `value_*` keys.

## 6. Buyer/consumer first-run parity

`includes/activation_checklist.php` now serves **buyer and consumer** members their own real-state checklist: claim the one-time free access (gold CTA while pending) → save produce (`saved_items` for this user) → request produce (`orders` with `buyer_id = user`). Same self-hiding rule (card disappears when complete), same graceful degradation, ownership-scoped queries only. Rendered on **buyer_dashboard.php** and **consumer_dashboard.php** (conditionally, only while steps remain); the farmer dashboard now passes the session role rather than assuming. Labels localized (`checklist_step_save`, `checklist_step_request`).

## 7. Privacy-respecting funnel measurement

New **additive, optional** migration `database/migrations/funnel_measurement.sql`: `vayuma_funnel_counts (day, step, count, updated_at)` with `PRIMARY KEY (day, step)`. **No user identifiers, sessions, cookies or third-party trackers** — one atomic daily counter per funnel step (`INSERT ... ON DUPLICATE KEY UPDATE count = count + 1`).

`lib/funnel_measurement.php` (`vayuma_funnel_measure`) with a strict step allow-list, wired at the five real funnel moments — all already inside committed transactions or after success checks:

| Step | Fires when |
|---|---|
| `signup_complete` | registration creates the account (`register_process.php`) |
| `role_chosen` | a member chooses a category for the first time (`save_role.php`, first-time only) |
| `farm_setup_complete` | the farm-setup wizard review step commits (`save_farm_step.php`) |
| `profile_saved` | personal details commit (`save_farmer.php`) |
| `trial_claimed` | the one-time free access is granted (`claim_trial.php`, `$granted === true`) |

A missing migration or DB fault degrades to a logged note — member flows never break. Read aggregate counts with `SELECT day, step, count FROM vayuma_funnel_counts ORDER BY day, step;` (noted in the migration header). The migration is listed as **optional** in `VAYUMA_MASTER_INSTALL.md` (step 18).

## Verification (real PHP 8.2.35 runtime)

- **13/13 changed PHP files compile clean, 0 parse errors** (11 clean-execute; 2 expected context stops: the suite and the POST-guarded claim endpoint).
- **Suite Parts A–Q: 268 passed, 0 failed, exit 0.** New Part Q (32 checks): resume wiring (exact-step redirect, started-incomplete gate, precedence before pending-feature, safe fallback); buyer checklist (real tables, own-orders scoping, self-hiding, both dashboards render conditionally, translated labels); value map (per-role lists, translations in both languages, honest note, generic fallback); funnel measurement (idempotent migration, atomic counters, **no user_id anywhere**, allow-listed steps, all five call sites, first-time-only role counting, install doc listed). One Part P assertion updated for the new buyer/consumer branch.
- `node --check sw.js` valid (SW unchanged, v28 — no asset changes).
- **Blocked (environment, unchanged):** live MySQL run (resume routing against a real DB, counter increments, checklist states); browser rendering.

## Deferred

- Per-role funnel breakdown (current counters are per-step aggregate; a role dimension would still be anonymous but was kept out to minimise surface).
- Admin UI for reading funnel counts (SQL read documented; a small admin card can follow).
- Additional value bullets per sub-role and more languages follow the same dictionary/map patterns.
