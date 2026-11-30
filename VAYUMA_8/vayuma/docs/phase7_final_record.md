# Phase 7 — Unified AI Intelligence: final record (7.1–7.6 complete)

Phase status: **all six milestones delivered** across Stages A–F on `arena/63f476a7-vayuma`, suite green at every commit on the real PHP 8.2.35 runtime. This record is the deployment-oriented summary; per-stage as-built details live in `phase7_stage_b_foundation_record.md`, `phase7_stage_c_operational_record.md`, `phase7_stage_d_agricultural_record.md`, `phase7_stage_e_operational_intel_record.md`.

## What exists, per milestone

| Milestone | Delivered |
|---|---|
| 7.1 Foundation | `lib/ai/provider.php` (single model entry point: metadata-only `ai_request_log`, circuit breaker 5 failures/120 s, 1 retry, per-task config), `lib/ai/context.php` (role-aware, contact-free, capped context engine), `lib/ai/events.php` (allow-listed fire-and-forget publisher, md5-payload dedupe), migration 19 `ai_intelligence_core.sql`, `admin_ai_dashboard.php` (RBAC, aggregates, honest unavailable-vs-zero) |
| 7.2 Conversational | Role-aware general chat (buyer/transport/officer/admin packs; farmers keep the farm-question path when sharing farm details), drawer ask routed through `recommendation_interpret`, thumbs feedback persisted (`ai_answer_feedback`, migration 20), disclosure + session-only history + quotas unchanged |
| 7.3 Operational | 15 event publishers at real workflow moments, deterministic evaluators (`lib/ai/evaluators.php`) with terminal-state marking, account-scope recommendations (`LEFT JOIN` + honest decline of calendar conversion), notification preferences (quiet hours incl. overnight, daily cap, `urgent` bypass) + preferences UI on notifications.php |
| 7.4 Agricultural | Deterministic blueprint review before any calendar write (pure builder + commit writer, 1-hour member-bound drafts, per-row include/date adjust, gaps disclosed), KB provenance metadata end-to-end (`source_publication_date`, `geographic_scope`), ingestion governance (`docs/ai_knowledge_ingestion_governance.md` — manual fetched-and-reviewed, never auto-scraped) |
| 7.5 Marketplace & admin intel | Deterministic demand signals from real orders/listings (`lib/ai/marketplace_signals.php`, monthly dedupe, expiring rows), drawer/calendar honour snooze/expiry/priority with pre-migration fallbacks, admin operational intelligence (marketplace pulse, subscription exceptions, aggregate funnel; trend deltas only with ≥ 5 prior-period rows) |
| 7.6 Hardening | Security sweep (Part W): session+CSRF on every AI endpoint, admin RBAC, AI write-surface audit (writes limited to `farm_recommendations` + `ai_platform_events`), request-log privacy, context scoping; PWA offline honesty (SW never caches AI/authenticated pages, chat refuses to fake answers offline); cost caps verified (below); full regression + this record |

## Deployment notes

1. **Migrations (additive, idempotent, TiDB-ready):** run `database/migrations/ai_intelligence_core.sql` (required for events/recommendations lifecycle/prefs), then `database/migrations/ai_answer_feedback.sql` (optional — feedback degrades to session-only without it). `database/migrations/funnel_measurement.sql` remains optional (admin funnel panel states when absent).
2. **Environment:** `VAYUMA_AI_EXTERNAL_ENABLED=1` enables external AI features (chat + advisor interpretation); `NVIDIA_API_KEY` (+ optional `NVIDIA_MODEL`) configures the provider; `VAYUMA_AI_FALLBACK_KEY` arms the disabled fallback slot. Without the enable flag/key every AI surface answers with honest unavailable copy — **no core feature depends on the LLM**.
3. **No cron required:** evaluators/signals run opportunistically on the farmer dashboard; calendar lifecycles use the existing sync.
4. **No new runtime dependencies, no vector DB, no separate AI service** — per the approved Stage A architecture.

## Cost controls (reviewed, 7.6)

- **Deterministic-first:** evaluators and marketplace signals never call the model (asserted); the model is used only for chat and advisor interpretation.
- **Hard daily quota:** `vayuma_reserve_ai_request` — atomic per-user counter capped at 10,000 external calls/day (`ai_daily_usage`), enforced in both chat and advisor.
- **Throttles:** drawer asks ≤ 10/hour per session; chat history ≤ 6 turns × 2000 chars.
- **Provider ceilings:** 30 s timeout per call (per-task overridable), 1 retry (transport/5xx only, 429 no-retry), circuit opens after 5 failures within 120 s (per task) and fails fast with honest copy.
- **Fallback disabled by design:** empty provider + absent env key = slot inert, never invented.
- **Observability without content:** `ai_request_log` stores task/provider/model/tokens/latency/status only (no prompt/response bodies — asserted); admin dashboard reports real counts, unavailable-vs-zero.

## Security posture (sweep results)

- Every AI surface: authenticated session + CSRF (fetch header or form field), farmer RBAC where applicable, admin `is_vayuma_admin` for the dashboard, ownership checks on every write.
- AI never executes actions: intelligence components write only `farm_recommendations` and `ai_platform_events` (audit-asserted); the single conversion path (recommendation → calendar activity) remains a CSRF'd, farmer-gated, ownership-checked endpoint the user must trigger.
- Cross-tenant isolation: context engine receives only `(int)$_SESSION['user_id']`; evaluator rules re-verify ownership before advising; signals read only the member's rows; officers/admins get aggregates only.
- Ingestion governance: no programmatic fetching of external sources anywhere; provenance metadata never fabricated.

## PWA offline honesty (verified)

- Service worker caches only the offline document and an explicit public-asset allow-list (no server pages); AI endpoints, the admin AI dashboard and the notification centre are explicitly never intercepted (7.6 network-only rule); non-GET requests bypass the worker entirely.
- Chat: honest offline message (question kept, nothing fabricated) via the online probe, and the fetch-failure path remains the honest fallback when the probe is wrong; provider outages return graceful copy, never invented answers.

## Verification & known limits

- Suite: **425 checks, Parts A–W** (Parts A–Q 268 pre-existing + R foundation 30 + S operational 39 + T conversational 11 + U agricultural 31 + V marketplace/admin 25 + W hardening 21), 0 failed, exit 0 on PHP 8.2.35 (php-wasm); changed files compile clean, 0 parse errors.
- Reports per round separate Passed/Failed/Blocked/Not tested; DB-backed behaviour is verified by design + additive migrations (no live MySQL in this environment); browser/PWA runtime checks remain documented-environment-blocked.
- Future work (documented, not simulated): 7.5+ trend depth as datasets grow; external-source ingestion only after the terms review in the governance doc; events purge policy (rows currently persist after terminal marking — safe, additive, and reported on the admin dashboard).
