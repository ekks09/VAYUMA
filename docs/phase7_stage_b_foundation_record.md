# VAYUMA Phase 7 — Stage B: AI Foundation (Milestone 7.1)

Branch `arena/63f476a7-vayuma`. Implements the approved Stage A architecture. **No behaviour change for members yet** — this milestone is the infrastructure layer the rest of Phase 7 builds on.

## Created files

- `database/migrations/ai_intelligence_core.sql` — additive, idempotent migration: `ai_platform_events` (allow-listed event queue, `(event_type, payload_md5)` dedupe), `ai_request_log` (**metadata only** — task, provider, model, tokens, latency, status; **never prompt/response bodies**), `ai_notification_prefs`; guarded `ADD COLUMN IF NOT EXISTS`-style pre-checks for `farm_recommendations` (`farm_id` → NULL-able via information_schema-guarded MODIFY, `scope`, `role_key`, `priority`, `snoozed_until`, `expires_at`; lifecycle ENUM widened with **only** `presented`/`snoozed` — states that cannot occur in this backend are deliberately not added; `basis` + `deterministic_rule`; platform recommendation types), `farm_notifications` (`priority`, `expires_at`), `agro_knowledge_records` (`source_publication_date`, `geographic_scope`). No DROP/DELETE anywhere; rollback = drop the new tables/columns (header documents each).
- `lib/ai/provider.php` — the **single external-model entry point** `vayuma_ai_complete($conn, $task, $payload)`: per-task config, allow-listed tasks, one retry max (4xx never retried), stateless circuit breaker (5 consecutive failures/120s per task), metadata-only logging with unique `request_ref`, graceful `ok=false` on not-configured/timeout/provider-error/validation-failed. Roles restricted to system/user/assistant; user text passes as data.
- `lib/ai/context.php` — role-aware context engine: farmer (reuses the verified Step 4 pack — one source of truth), buyer-type (saved items, own orders, public listings), transport (`delivery_requests`), aggregates-only for officers/admins (never per-member data). Ownership-scoped queries, no contact details, 9,000-char cap, honest "unavailable" sections on failure.
- `lib/ai/events.php` — event publisher with a strict allow-list of **real** platform events (onboarding/farm/marketplace/calendar/subscription/delivery), md5 payload dedupe, fire-and-forget safety. Publishers are wired in Milestone 7.3 (nothing publishes yet, by design).
- `admin_ai_dashboard.php` — RBAC-gated (`is_vayuma_admin`) reliability/cost dashboard: request totals/status/task/model/token aggregates, event queue state, recommendation lifecycle and basis, knowledge review coverage, notification types by real rows. **Every metric distinguishes "Unavailable (migration not applied)" from a genuine zero** — no fabricated analytics.

## Modified files

- `config/ai.php` — per-task model configuration (`chat`, `recommendation_interpret`, `summary`, `blueprint_review`, `classification`), env-driven secrets unchanged, **fallback provider slot present but disabled** (empty key = disabled, never invented).
- `lib/farm_notifications.php` — `vayuma_notification_push` gains an optional `$options` param (priority, expires_at) plus the new intelligence types (`ai_insight`, `marketplace_opportunity`, `operational_reminder`); **backward compatible** — with a prepare-failure fallback to the legacy insert, deployments that have not run the new migration keep working unchanged.

## Deployment

Apply `database/migrations/ai_intelligence_core.sql` (phpMyAdmin/CLI copy-paste, safe to re-run). Until applied, all new code degrades gracefully (logged notes; legacy notification insert path; AI calls log as `not_configured`/unavailable).

## Verification (real PHP 8.2.35 runtime)

- **7/7 changed PHP files compile clean, 0 parse errors** (6 clean-execute; 1 expected runtime stop: the suite).
- **Suite Parts A–R: 298 passed, 0 failed, exit 0.** New Part R (30 checks): env-driven config with per-task tasks and disabled fallback; provider allow-list/circuit/retry/logging-privacy (the `ai_request_log` INSERT asserted to contain no `content`/`messages` columns)/graceful degradation; events allow-list/md5/idempotence; migration shape (3 idempotent CREATEs, ≥12 guarded ALTERs, honest lifecycle widening, no DROP/DELETE); admin dashboard RBAC + unavailable-vs-zero + no per-member queries; context role-switch/ownership-scoping/no-contact-fields/caps/Step-4 reuse; notification backward compatibility + legacy fallback + new types.
- `node --check sw.js` unchanged (v28 — no assets touched this stage).
- **Blocked (environment, unchanged):** live MySQL run of the migration itself, circuit-breaker state transitions and event dedupe against a real database; browser rendering.

## Deliberately not wired yet (staged per plan)

- No module publishes events yet (Milestone 7.3 wires publishers + deterministic evaluators).
- No member-visible UI change; the admin dashboard is the only new surface.
- `vayuma_ai_events_claim_batch` from the Stage A sketch was **removed** before commit: a claim helper that marks rows done without evaluating them could lose events. Milestone 7.3 implements the real claim→evaluate→done/failed loop atomically.
- Fallback provider and cost estimates stay disabled/NULL until real credentials/pricing exist — never invented.
