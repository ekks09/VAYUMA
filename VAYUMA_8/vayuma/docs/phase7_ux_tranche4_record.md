# Phase 7 — UX elevation tranche 4 record (role intelligence cards, billing glance, offline-draft decision)

As-built. Suite at this commit: **513 passed / 0 failed** (Parts A–AB), exit 0; 32 changed files compile clean on real PHP 8.2.35, 0 parse errors. No push/PR/deploy.

## 1. Role intelligence cards (per-role card sets, real data)

New `lib/role_intelligence.php` — deterministic only (no LLM, no network; asserted):

- **Market pulse** (aggregate, no member identities): produce buyers are requesting across VAYUMA — real orders of the last 30 days grouped by produce with live listing counts; honest demand threshold (≥ 2 orders) and an honest wait state when the marketplace is still quiet ("fills in as real orders arrive"); prose states counts come from real orders and are never estimated.
- **Personal context** (user-scoped): the member's own request pipeline (pending/accepted/completed/rejected/cancelled counts) and saved-items count.
- **Wired**: buyer and consumer dashboards (standalone pages) and `stakeholder_dashboard_core.php` — which serves retailer, agribusiness, input supplier, manufacturer, warehouse provider (+ buyer/consumer paths) — one card system, five-plus roles.
- Transport, extension, cooperative dashboards were **deliberately not** given duplicate cards: they already carry their own summaries (transport summary, workspace stats) — recorded to avoid double surfaces.

## 2. Billing at a glance (subscription page)

New band above billing history: plan price (KSh/month, or Free/Negotiated with honest explanations), current subscription state, trial end date ("no automatic charge"), paid-access-until date — all from the real subscription record; a dash means that state does not apply; degrades honestly when the plan is temporarily unavailable. Billing history table (tranche 2) stays below it.

## 3. Offline-drafts decision — implemented honestly

Decision: **writes stay server-authoritative; drafts are client-side only.** Implemented for the highest-value form (the AI chat composer): typed questions persist to `localStorage` on the device, restore on return, clear on send and on chat clear. Never auto-submitted, never synced to any server (asserted — no draft payload to any endpoint). The workbox/IndexedDB queue pattern from the research was rejected because it implies server reconciliation that VAYUMA's auth model does not offer; this is recorded rather than simulated.

## 4. Push notifications — deferred with reasons (not silently dropped)

Full web push requires: VAPID key management, a push-subscription backend, per-member permission UX, and the standing rule "no notification permission is requested" (`frontend/js/pwa.js`) being consciously reversed as a product decision. In-app notifications (priority, quiet hours, bulletins, dedupe) already cover every current use case without requesting permissions. Deferred until those decisions are made — not simulated.

## Verification

Part AB: 16 new checks (497 → **513**): deterministic pulse over real orders, honest threshold/wait-state/prose, user-scoped personal rows + aggregate pulse separation, graceful degradation, all three wiring points, billing band real dates + honest dashes + degradation, device-only drafts with clears on send/clear, no server sync, decisions recorded. Passed 513 / Failed 0 / Blocked 0. Not tested: browser runtime, live DB behaviour (documented).

## Tranche 4 outcome

All items from the tranche-3 deferred list are now either **built** (role cards, billing glance), **decided and implemented honestly** (offline drafts), or **deferred with explicit reasons** (push notifications). The UX elevation programme is complete pending real-device validation.
