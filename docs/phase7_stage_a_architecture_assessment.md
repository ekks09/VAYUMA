# VAYUMA Phase 7 — Stage A: Architecture Audit & Implementation Assessment

**Status: STAGE A DELIVERABLE — for review. No application code has been modified.**
Branch `arena/63f476a7-vayuma` @ `4129738`. Everything below is grounded in files verified in the repository on 2026-11-29; nothing is assumed to exist without a checked path.

---

## 1. Executive architecture assessment

VAYUMA is **not starting AI from zero**. Step 4 already shipped a disciplined, controlled AI core that matches much of the Phase 7 philosophy:

- A **deterministic-first intelligence core**: pure PHP scheduling rules (`lib/agronomy_scheduler.php`), a verified knowledge base (`agro_knowledge_records` + revisions + review status), a weather service with cache, and AI used **only to interpret** — the standing rule "deterministic rules compute, AI interprets" is already encoded in `lib/ai_advisor.php`.
- A **controlled RAG pipeline** (`lib/ai_advisor.php`): ownership-checked farm context (every query carries `user_id`), hard caps (5 knowledge records, 9,000-char context, 800-char questions), validated structured output, source attribution, and recommendations persisted with dedupe keys.
- A **recommendation lifecycle table** (`farm_recommendations`: pending/accepted/dismissed/expired, basis `knowledge_base|weather_rule|ai_rag`, source ids/labels, confidence, data freshness, `ai_request_ref`) and a **workspace-wide suggestions drawer** wired into 8 surfaces (farmer dashboard, calendar, farm, crops, intelligence hub, my farms, services, help).
- **Honest AI chat** (`ai_chat_api.php`): session-only history (never logged), CSRF + X-CSRF-token header, explicit "AI-generated" labelling.
- **In-app notifications with dedupe** (`farm_notifications`, allow-listed types, idempotent `vayuma_notification_push`).

The real Phase 7 gaps are therefore **architectural, not greenfield**: (1) the AI provider is a single hardcoded NVIDIA endpoint rather than an abstraction; (2) intelligence is farm-scoped — buyers, transporters, officers and admins have no role-aware context or recommendations; (3) there is no platform-wide event layer feeding intelligence (calendar events exist; marketplace/subscription/onboarding do not publish); (4) notifications lack priority/quiet-hours/preferences/expiration; (5) there is no AI request audit/metrics surface for administrators; (6) no circuit breaker, fallback provider, or cost accounting.

**Recommended strategy:** extend the existing architecture in place (new `lib/ai/` layer + additive idempotent migrations, following the repository's established `ADD COLUMN IF NOT EXISTS` pattern). Do **not** build a separate AI service, do **not** replace `farm_recommendations`/`farm_notifications`, and do **not** introduce a vector database at current data volume (see §9.2). Estimated scope: 7.1–7.4 are substantial but incremental; 7.5–7.6 build on them.

---

## 2. Existing backend architecture map (verified)

```
Public entry      index.php · welcome.php · join.php · pwa_welcome.php · start.php (PWA router)
Auth              register.php → auth/register_process.php · login.php → auth/login.php
                  (CSRF: includes/csrf.php; session fingerprint hash; claim flow: claim_account.php)
Onboarding        role.php (farmer-first) → auth/save_role.php → farm_setup.php (4-step wizard,
                  farmer_onboarding_progress) → profile_setup.php → auth/save_farmer.php
                  → subscription.php (one-time trial: claim_trial.php, SQL-enforced once)
Subscriptions     subscription_guard.php (dashboard redirect) · lib/subscription_lib.php
                  (FOR UPDATE lifecycle) · lib/subscription_commercial.php · mpesa/paystack/bank
Workspaces        farmer/buyer/consumer/transport/cooperative/extension/researcher/…
                  dashboards; includes/workspace_components.php (Step 5B shared summaries)
Farm mgmt         my_farms.php · farm.php · crops_enterprises.php · calendar.php (single task store)
Marketplace       market_connect.php (paginated) · produce_details.php · place_order.php
                  (FOR UPDATE + pending-demand guards) · update_order_status.php · my_orders.php
Intelligence      intelligence.php (hub) · lib/ai_advisor.php (RAG) · lib/agronomy_scheduler.php
                  (deterministic) · lib/agronomy_knowledge.php (KB) · lib/weather_service.php
                  · includes/recommendations_drawer.php (global drawer) · ai_chat_api.php
                  · ai_recommendation_api.php · admin_agro_knowledge.php · admin_agro_rules.php
Notifications     notifications.php (categories, read state) · lib/farm_notifications.php (dedupe)
Journey (5E–5G)   includes/activation_checklist.php · lib/trial_reminders.php ·
                  lib/funnel_measurement.php (aggregate, no user ids)
Admin             admin.php · admin_verification.php · admin_subscriptions.php · admin dashboards
Testing           tests/step5_tests.php (Parts A–Q, 268 checks, real PHP 8.2 runtime verified)
PWA               sw.js v28 (network-first navigations, no authenticated HTML cached) ·
                  pwa-splash · shell-feedback · offline.html
```

**PHP 8.0+ (verified 8.2 runtime), MySQL/MariaDB (InnoDB, utf8mb4), no frameworks, no composer dependencies at runtime.** External integrations: NVIDIA AI endpoint, M-Pesa Daraja, Paystack, Africa's Talking SMS, Open-Meteo weather (licence noted for production reliance).

## 3. Database & relevant table inventory (AI-relevant subset)

Existing and reused (no re-creation): `users` (+ role), `farmer_profiles`, `farms`, `farm_locations`, `farm_crops`, `farm_activities`, `farmer_onboarding_progress`, `farm_calendar_activities`, `farm_activity_events`, `farm_schedule_generations`, `agro_knowledge_records` (+ `agro_knowledge_revisions`, review status), `agro_scheduling_rules`, `agro_weather_rules`, `weather_cache`, `farm_recommendations` (full lifecycle as §1), `farm_notifications` (dedupe_key UNIQUE, type allow-list, read_at, farm/activity/recommendation links), `produce_listings`, `orders`, `user_subscriptions` (+ plans, history, trial fields), `subscription_status_history`, `vayuma_funnel_counts`, `saved_items`, `onboarding_records`.

## 4. Stakeholder role & permission matrix (intelligence-relevant view)

19 role_keys in `subscription_plans`; routes in `includes/role_routes.php` (dashboard/profile per role). Verified intelligence posture today: **farm-scoped AI for farmers only** (`ai_advisor` requires an owned, active farm); drawer+chat reachable from farmer surfaces; staff/admin surfaces have no AI. Target matrix (M7.3–7.5): farmer (crop/calendar/marketplace intelligence — exists, extend), buyer/consumer/retailer/agribusiness (sourcing intelligence: saved items, produce discovery, order status), transport (delivery assignments), extension/cooperative (assigned-member summaries — only where an assignments relation exists in schema; otherwise documented dependency), admin (operational intelligence: AI metrics, funnel counts, subscription exceptions — aggregate only). Every retrieval stays `user_id`-scoped; no role ever widens another member's data.

## 5. Existing notification infrastructure assessment

`farm_notifications` + `notifications.php` already provide: dedupe (unique key, INSERT IGNORE semantics via affected-rows check), type allow-list, in-app-only honesty ("does not claim SMS/email"), read/unread + mark-read (per item and bulk), category chips and counts. **Missing for Phase 7 §5:** priority, relevance ordering, quiet hours, per-user frequency caps, expiration/purge, preference storage, deep-link action buttons (partial: module links exist), delivery/failure tracking (in-app: trivially the row itself; external channels are honestly absent). Extension point: keep `vayuma_notification_push` as the single writer; add preferences + priority columns additively.

## 6. Existing workflow & event inventory (what can actually be monitored)

Verified real events with existing hooks: **onboarding** — `save_role` (first-time role), `save_farm_step` (4 steps + complete), `save_farmer` (profile saved; funnel `profile_saved` measured), `register_process` (`signup_complete`), `claim_trial` (`trial_claimed`); **calendar** — `farm_activity_events` log + statuses (scheduled/due_soon/due_today/overdue/completed/skipped) + `agronomy_scheduler` recalcs; **marketplace** — `save_produce_listing` (create), `update_listing` (quantity/price/pause/activate), `place_order` (pending request), `update_order_status` (accept/reject), `cancel_order`; **subscription** — `subscription_lib` transitions (trialing→payment_due expiry lock, suspension), `subscription_payments` paid rows; **admin** — verification status changes, bank verification decisions. **Not monitorable today (no module):** harvest records/yields, negotiation threads, external support tickets — documented as dependencies, never simulated.

## 7. AI integration gap analysis (per milestone)

| Milestone | Exists | Gap |
|---|---|---|
| 7.1 Foundation | provider config, RAG core, dedupe, ai_request_ref | Provider abstraction + per-task models; fallback + circuit breaker; token/cost + latency logging (`ai_request_log`); event publisher layer; role-aware context engine; admin metrics surface |
| 7.2 Conversational | farmer farm-context chat, session history, CSRF | Role-aware context packs (buyer/transport/officer/admin); suggested prompts; action proposals with explicit confirmation; per-answer helpful/unhelpful feedback; retention policy (stay session-only unless user saves) |
| 7.3 Operational | farm recommendations lifecycle; calendar intelligence | Platform events → intelligence pipeline (marketplace/subscription/onboarding); general recommendations beyond `farm_id` (additive scope columns or sibling table — decision in §9.3); snoozed/expiration states; notification priority/quiet hours/preferences |
| 7.4 Agricultural | KB + revisions + review status; deterministic blueprints (`schedule_generate`) | Source-metadata enrichment (publication date, geographic/crop applicability — columns exist partially); external-source ingestion governance (KALRO/FAO/KMD/CABI terms must be reviewed before any ingestion; no automatic scraping); blueprint review UX (user modifies before calendar write — backend already validates) |
| 7.5 Advanced | funnel counters, marketplace/order data | Trend/predictive only where data supports (honest: early datasets are sparse); marketplace demand signals from real listings/orders; admin operational intelligence |
| 7.6 Hardening | 268-check suite, real-runtime verification | AI-specific regression scenarios (§15), PWA offline honesty for AI surfaces, cost controls, documentation |

## 8. Proposed system architecture (extends, never replaces)

```
┌ Existing VAYUMA modules (controllers) ─────────────────────────────┐
│  auth/* market/* farm/* subscription/* admin/*                      │
│        │ publish (function call, transactional or post-commit)      │
│        ▼                                                            │
│  lib/ai/events.php          Platform event publisher                │
│        │ writes                                                     │
│        ▼                       ┌ deterministic PHP evaluators       │
│  ai_platform_events (new) ───▶│ (rules first — no LLM for simple    │
│        │                      │  conditions; cron for scheduled)    │
│        │                      ▼                                     │
│        │            lib/ai/recommendations.php                      │
│        │                      │  (validates, dedupes, persists)     │
│        ▼                      ▼                                     │
│  lib/ai/context.php ──▶ role-aware context packs (ownership-        │
│        │                 scoped, minimised, per-task sections)      │
│        │                      │                                     │
│        ▼                      ▼                                     │
│  lib/ai/provider.php ◀── config/ai.php (per-task models,            │
│        │                    fallback, circuit breaker)              │
│        │ writes                                                     │
│        ▼                                                            │
│  ai_request_log (new: model, tokens, latency, cost est, status)     │
│        │                                                            │
│        ▼                                                            │
│  farm_notifications (SINGLE writer stays) ◀─ priorities/prefs       │
│        │                                                            │
│        ▼                                                            │
│  Surfaces: existing drawer (generalised) · chat (role-aware) ·      │
│  notifications.php · admin AI dashboard (new page, RBAC)            │
└─────────────────────────────────────────────────────────────────────┘
Action proposals: JSON whitelist → existing backend endpoints execute
(calendar activity_add, listing prep, etc.). AI never writes directly.
```

**Design rules carried over from the verified codebase:** deterministic rules authoritative; AI interprets; every AI write path is a validated, dedupe-keyed insert; every context function carries `user_id`; chat history session-only; in-app notifications only; graceful provider failure (core features never depend on the LLM — already true for scheduling/calendar).

## 9. Proposed AI↔backend contracts (no LLM sees these directly)

**9.1 Provider interface** (`lib/ai/provider.php`): `vayuma_ai_complete(string $task, array $payload): array` returning `['ok'=>bool,'text'=>?string,'usage'=>['prompt_tokens','completion_tokens'],'latency_ms'=>int,'model'=>string,'request_ref'=>string,'error_code'=>?string]`. Tasks: `chat`, `recommendation_interpret`, `summary`, `blueprint_review`, `classification`. Config per task in `config/ai.php` (env-driven, same secret pattern as today). Behaviour: timeout (existing 30s default), 1 retry max, circuit breaker (open after N consecutive failures for T seconds → deterministic fallback copy), model version logged per request.

**9.2 Event contract** (`ai_platform_events`): `id, event_type (allow-listed ENUM), actor_user_id NULL, entity_type, entity_id NULL, payload_md5 (dedupe), occurred_at, processed_at NULL, processing_result ENUM('pending','done','skipped','failed'), attempts TINYINT`. Publishers call `vayuma_ai_event_publish($conn,$type,$actor,$entityType,$entityId,$payload)` inside existing flows (post-commit where transactional). Processors: existing cron pattern (admin_subscription_tick precedent) + opportunistic sync on relevant page loads (the 5G pattern) — **no new queue infrastructure**; idempotent via `payload_md5`.

**9.3 Recommendation contract:** extend `farm_recommendations` **additively**: `farm_id INT NULL` (keeping farm-scoped rows intact; FK stays for non-NULL), `scope ENUM('farm','account','platform') DEFAULT 'farm'`, `role_key VARCHAR(40) NULL`, `priority ENUM('low','normal','high','urgent') DEFAULT 'normal'`, `snoozed_until DATETIME NULL`, `expires_at DATETIME NULL`, `status` extended with `'snoozed','expired'` via idempotent ENUM widen. One recommendation system, one drawer, zero duplicates. (Rationale for ALTER over a sibling table: the brief forbids duplicate modules; the existing table already carries dedupe/attribution/lifecycle; the drawer already renders it.)

**9.4 Action-proposal contract:** `suggested_action` gains a structured JSON form `{"action":"create_calendar_activity","params":{...},"confirmation_required":true}`; execution **only** through existing endpoints (`calendar.php activity_add`, `auth/save_produce_listing.php`, `ai_recommendation_api.php` decide) with CSRF + ownership + validation unchanged. Whitelist constant in `lib/ai/actions.php`; anything not whitelisted renders as plain text advice.

**9.5 Context packs:** `vayuma_ai_context_for(string $task, int $userId, string $role): string` — role-switched builders (farmer: existing pack; buyer: saved items + recent orders + matched listings; transport: delivery rows; officer/admin: aggregate counts only). Strict SELECT-by-owner, numeric caps per section, no identifiers beyond what the task needs, contact fields excluded.

**9.6 Notification preferences:** `ai_notification_prefs` (user_id PK, quiet_hours_start/end TIME NULL, max_per_day TINYINT, categories SET) + `vayuma_notification_push` honours them (priority overrides only for `urgent`); existing types extended with `ai_insight`, `marketplace_opportunity`, `operational_reminder`.

## 10. Proposed database migration plan (all additive, idempotent, TiDB copy-paste ready)

Single file `database/migrations/ai_intelligence_core.sql`, in the established `CREATE TABLE IF NOT EXISTS` / `ADD COLUMN IF NOT EXISTS` style:

1. `ai_platform_events` (contract 9.2).
2. `ai_request_log` — `id, user_id, task, provider, model, prompt_tokens, completion_tokens, latency_ms, cost_estimate_usd DECIMAL(10,6) NULL, status ENUM('ok','timeout','provider_error','circuit_open','validation_failed'), error_code NULL, request_ref UNIQUE, created_at` (admin-visible aggregates; no prompt/response bodies — privacy by default).
3. `farm_recommendations` additive columns (9.3) + ENUM widen (with pre-check pattern used by `subscription_commercial_core.sql`).
4. `ai_notification_prefs` + `farm_notifications` additive `priority ENUM('normal','low','high','urgent') DEFAULT 'normal'` and `expires_at DATETIME NULL`.
5. `agro_knowledge_records` additive `source_publication_date DATE NULL, geographic_scope VARCHAR(120) NULL` (enrichment for 7.4).
6. Seed: no fabricated knowledge; only structure.

No destructive statements; no data backfill; rollback = drop new tables/columns (documented per column in the migration header).

## 11. AI security & privacy threat model (abridged; full register lives with 7.6)

| Threat | Existing control | Phase 7 addition |
|---|---|---|
| Prompt injection via user question | 800-char cap; AI interprets-only; validated parse | Instruction-hierarchy system prompt assembled in code; user text wrapped as quoted data; output schema validation; injection-pattern tests |
| Prompt injection via knowledge docs | review_status gate; admin-authored KB | Ingestion only from reviewed sources; document text treated as data, never instructions; source metadata honesty |
| Cross-tenant leakage | every context query carries `user_id` (verified) | Role builders reuse the same scoping rule; admin context = aggregates only; isolation tests (Scenario 8) |
| Privilege escalation by asking | AI cannot execute actions | Action whitelist; execution stays in CSRF'd existing endpoints; RBAC unchanged |
| Provider data exposure | minimal context pack; session-only chat history (never logged) | Same posture per task; no conversation persistence by default; `ai_request_log` stores metadata only |
| Cost/abuse | 30s timeout | Per-user rate limit on chat, daily cap, circuit breaker |
| Fake notifications | dedupe keys, real-data grounding | Priority/quiet-hours honoured; expired rows stop rendering |

## 12. Model provider comparison (decision input, no vendor lock-in)

| Criterion | NVIDIA NIM (current) | OpenAI | Anthropic | Google Gemini | Local/Ollama |
|---|---|---|---|---|---|
| Current integration | live, zero-config change | new client | new client | new client | hosting burden |
| Cost at VAYUMA scale | low (free/cheap tier) | metered | metered | metered | infra cost, no per-token |
| Swahili quality | moderate (model-dependent) | strong | strong | strong | model-dependent |
| Structured output | good via prompting | strong (JSON mode) | strong | strong | varies |
| Data protection | endpoint terms apply | BA/DPAs available | DPAs available | DPAs available | data never leaves host |
| Availability risk | single endpoint | high | high | high | self-managed |

**Recommendation:** keep NVIDIA as default; abstraction (9.1) makes any provider a config change; add one fallback provider slot (config only, disabled until keys exist); per-task model selection (cheap model for classification/summary, strongest for chat interpretation). **Cost model (estimate, clearly not measured):** deterministic evaluators handle ~80% of triggers without any LLM call; LLM calls only for interpretation tasks; with rate limits and caps, expected external-AI spend scales sub-linearly with users — figures recorded from `ai_request_log` once live, never fabricated before then.

## 13. Infrastructure & operating cost assessment

No new infrastructure required: events ride existing cron + opportunistic sync patterns; logging rides MySQL; no vector DB (current KB is admin-authored, small — SQL relevance selection with the existing cap is appropriate; revisit only if KB exceeds a few thousand records, per the "evaluate before adopting" rule). New operating costs: negligible DB growth (events purge after processing + 30 days), LLM tokens (§12), no additional services.

## 14. Implementation milestones (file-level plan)

- **7.1** `config/ai.php` (per-task), `lib/ai/provider.php`, `lib/ai/context.php`, `lib/ai/events.php`, `lib/ai/recommendations.php`, `database/migrations/ai_intelligence_core.sql`, `admin_ai_dashboard.php` (RBAC `VAYUMA_ADMIN_USER_IDS`), suite Parts R–T.
- **7.2** `ai_chat_api.php` (role-aware context, feedback action, suggested prompts), drawer generalisation.
- **7.3** Event publishers into existing controllers; deterministic evaluators (marketplace/subscription/calendar); notification preferences UI on profile; priorities in `notifications.php`.
- **7.4** KB enrichment columns; ingestion governance doc (source terms review — KALRO/FAO/KMD/CABI/WorldVeg are fetched-and-reviewed, never auto-scraped); blueprint review step before calendar write.
- **7.5** Marketplace demand signals (real listings/orders), admin intelligence (aggregate), trend views where data supports.
- **7.6** Security pass, PWA offline-honesty for AI surfaces, cost caps review, full regression + docs.

## 15. Test strategy & acceptance criteria

Extend `tests/step5_tests.php` (Parts R+): provider contract validation (mock/failing-provider paths, circuit breaker), event publish/dedupe/allow-list, recommendation additive-schema integrity (existing farm rows untouched), context-pack scoping (cross-user denial), action whitelist (non-whitelisted never executes), notification prefs/quiet-hours, `ai_request_log` no-bodies privacy assertion. Real-runtime scenarios map to brief scenarios 1–8: new farmer (7.2), incomplete planning (7.4 blueprint), upcoming activity (existing scheduler + notification), marketplace opportunity (listing prep proposal), extension summary (aggregate-only context), buyer sourcing (marketplace retrieval), provider outage (deterministic fallback; core flows unaffected — already structurally true, to be asserted), unauthorized access (context scoping denies). DB-backed phases (`--with-db`) where MySQL exists; browser/PWA checks remain documented-environment-blocked as before. **Acceptance gate per stage: suite green on the real PHP 8.2 runtime + no regression in Parts A–Q (currently 268 checks).**

---

## Decision request (Stage A gate)

1. Approve the extend-in-place architecture (§8, §9, §10) — one recommendation system, one notification writer, additive migrations only.
2. Confirm priority order: 7.1 → 7.3 → 7.2 → 7.4 (operational intelligence delivers member-visible value fastest; conversational generalisation follows), or adjust.
3. Confirm chat-history policy: stay session-only by default (recommended; optional user-saved conversations later).
4. Confirm external knowledge sources require a manual terms review before any ingestion (7.4), per the no-unlicensed-reliance rule.

On approval, Stage B (7.1 foundation) begins immediately on this branch.
