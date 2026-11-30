# VAYUMA — Journey: Activation Checklist, Trial Reminders, Swahili Funnel

Branch `arena/63f476a7-vayuma`. The three journey improvements from the roadmap: (1) first-login activation checklist with real completion states, (2) trial lifecycle reminders, (3) Swahili localization of the funnel. **No schema changes, no CSS/JS asset changes (SW stays v28)** — checklist styles are inline like the subscription banner.

## 1. Activation checklist (real-state, self-hiding)

`includes/activation_checklist.php` — a "Getting started" card whose four steps are computed from the member's own database state, never fabricated:

1. **Set up your farm profile** — done when a `farmer_profiles` row exists for the user.
2. **Claim your one-time free access** — done only when `subscription_is_accessible()` says so (gold-highlighted CTA while pending).
3. **Add your first crop** — done when `farm_crops` exist on the user's own farms (ownership-joined).
4. **List produce on the marketplace** — done when `produce_listings` exist for the farmer.

Behaviour: ownership-scoped queries only; the card **disappears entirely when all steps are complete**; any query failure degrades to "no checklist" (never a wrong status); links go to the real destinations (`profile_setup.php`, `subscription.php`, `farm_setup.php?step=baseline`, `add_produce.php`). Rendered on the farmer dashboard (after the subscription banner) and on the farm-setup welcome screen (guides setup → claim); labels localized.

## 2. Trial lifecycle reminders (honest, in-app only)

`lib/trial_reminders.php` — `vayuma_trial_reminders_sync($conn, $userId)` is called opportunistically on pages members actually visit (farmer dashboard, buyer dashboard, billing page, farm setup), so reminders work without any cron dependency:

- **Ends within 5 days** → "Your free access ends in N days" (per-subscription dedupe key `trial_ending_5d_{id}` — fires once).
- **Last day** → separate reminder (`trial_ending_1d_{id}`).
- **Recently ended** → "Your free access has ended — renew on the Billing page…" (`trial_ended_{id}`), only after the real `trialing → payment_due` transition.

Implementation notes: new allowed notification types `trial_ending` / `trial_ended` in `farm_notifications.php`; `notifications.php` gains a **Subscription** group + filter chip; everything idempotent (dedupe keys survive re-runs), failures caught and logged; **in-app rows only — no SMS/email channel is claimed**; reminder copy is localized (Swahili members read Swahili).

## 3. Swahili localization of the funnel

~50 new keys in BOTH dictionaries (`includes/language.php`, en + sw; `t()` falls back en → key so nothing can break). Now fully translated: `join.php` (all copy, cards, fine print), the PWA intro (`pwa_welcome.php` — all four slides, pill, controls, aria-live strings), the subscription funnel CTAs (`claim_cta`, `claim_note`, `trial_active_copy`, `get_started_cta` via `sprintf(t(...), value)`), the role-screen farmer question, the signup "Start for free" CTA, and all session notices — which were refactored from hardcoded English strings to **translation keys with safe arguments** (`onboarding_notice_key`, `registration_notice_key`, `trial_notice_key` + args in `claim_trial.php`, `save_farmer.php`, `register_process.php`; rendered through `t()`/`sprintf` in `subscription.php` and `login.php`).

## Verification (real PHP 8.2.35 runtime)

- **16/16 changed PHP files compile clean, 0 parse errors.**
- **Suite Parts A–P: 236 passed, 0 failed, exit 0.** New Part P (32 checks): ownership-scoped checklist queries, real claim state, self-hiding, graceful degradation, render wiring on both pages, translated labels; idempotent reminder keys, three trigger windows, allowed types, notifications group/filter, sync on all four pages, in-app-only honesty; dictionaries present in both languages with real Swahili (not copied English), `t()` fallback intact, sprintf-based CTAs. Stale Part N/O literal-string assertions updated to translation-key assertions.
- `node --check sw.js` valid (unchanged, v28).
- **Blocked (environment, unchanged):** live MySQL run of the reminder lifecycle and checklist states against a real DB; browser rendering.

## Deferred

- Buyer/other-role checklists (component returns null for non-farmers by design).
- Digest-style daily notification runs via cron (current opportunistic sync is sufficient and dependency-free).
- Additional languages beyond en/sw follow the documented dictionary extension pattern.
