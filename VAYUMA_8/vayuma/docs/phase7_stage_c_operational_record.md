# Phase 7 — Stage C record: operational intelligence (7.3) + conversational generalisation (7.2)

As-built. Suite at this commit: **337 passed / 0 failed** (Parts A–S), exit 0; 22 changed files compile clean on real PHP 8.2.35 (php-wasm), 0 parse errors. No push/PR/deploy.

## Event publishers (fire-and-forget, allow-listed, dedupe-keyed)

Every publisher is `require_once lib/ai/events.php` + `vayuma_ai_event_publish($conn, '<type>', $userId, '<entityType>', $entityId, $payload)` placed **after** the real DB moment (post-commit where transactions exist). Failures log only; core flows never depend on the publisher.

| Event | Where | Notes |
|---|---|---|
| account_registered | `auth/register_process.php` (after funnel `signup_complete`) | cast fixed: `(int)($_SESSION['user_id'] ?? 0)` |
| role_chosen | `auth/save_role.php` | first role save only (inside `if ($currentRole === '')`) |
| farm_registered / farm_setup_completed | `auth/save_farm_step.php` identity step | post-commit |
| crop_registered | `auth/save_farm_step.php` baseline step | one per saved crop (ids collected during insert loop); post-commit |
| profile_saved | `auth/save_farmer.php` | after funnel call |
| trial_claimed | `claim_trial.php` | after funnel call |
| listing_created | `auth/save_produce_listing.php` | id captured **inside** the try (`$newListingId = (int)$stmt->insert_id;`) |
| listing_paused / listing_reactivated | `auth/update_listing.php` | after affected-rows === 1 checks |
| listing_removed | `auth/remove_produce.php` | only when `$removed` |
| order_requested | `place_order.php` | post-commit |
| order_accepted / order_rejected | `update_order_status.php` | before buyer notification block, one ternary line |
| order_cancelled | `auth/cancel_order.php` | inside success branch |
| activity_completed / activity_skipped | `calendar.php` POST branches | after event-row INSERTs; payload carries farm_id |

## Deterministic evaluators (`lib/ai/evaluators.php` — new)

- `vayuma_ai_evaluator_sync(mysqli, int $userId, string $role)`: batches up to 10 `ai_platform_events` rows for **this member only** (`actor_user_id = ?`, `attempts < 5`, `processing_result = 'pending'`), called opportunistically from `farmer_dashboard.php` after trial-reminder sync. No cron dependency.
- `vayuma_ai_recommendation_upsert(...)`: INSERT IGNORE into `farm_recommendations` with `scope='account'`, `farm_id NULL`, `basis='deterministic_rule'`, `confidence='deterministic'`, `role_key`, semantic `dedupe_key`. Storage fault → error_log, page unaffected.
- `vayuma_ai_event_mark(...)`: terminal `done` (with honest note, incl. `no deterministic rule for this role`) or `failed` + `attempts+1`. Events never stay pending forever.
- Rules: `crop_registered` → listing-opportunity recommendation (crop ownership re-verified via `farms.user_id` before advising); `order_accepted` → order-followup reminder. All strings via `t()` (en+sw). **No provider/LLM dependency anywhere in this file** (Part S asserts it).
- Account-scope recommendations surface in the existing drawer (`recommendation_type` marketplace_opportunity/operational_reminder already type-hinted there) and honestly decline calendar conversion.

## Recommendation scope generalisation

`ai_recommendation_api.php` decide query `INNER JOIN farms` → **LEFT JOIN**; account-scope rows (`farm_id NULL`) answer with an honest message ("account-level and does not create a calendar activity") instead of erroring. Farm→activity conversion stays farm-only. Accept/dismiss unchanged (join-free UPDATE, safe for NULL farm).

## Chat generalisation + persisted feedback

- `ai_chat_api.php` model call now goes through `lib/ai/provider.php` (`vayuma_ai_complete($conn, 'chat', [...])`): metadata-only logging, circuit breaker, retry policy. Prompt assembly, quota (`vayuma_reserve_ai_request`), consent gate, history window and `session_write_close()` discipline unchanged. No direct NVIDIA curl remains (Part S asserts).
- New additive migration `database/migrations/ai_answer_feedback.sql`: `ai_answer_feedback` (user_id, message_id CHAR(32), helpful, unique (user_id, message_id)) — persists the previously session-only thumbs. Still gated by the `ai_feedback_ids` session registry; missing migration → session-only behaviour + log, never an error. **No conversation text stored** (migration header states it; Part S asserts).
- `admin_ai_dashboard.php`: new "Answer feedback" aggregate card (helpful / not-helpful sums; honest "Unavailable" pre-migration).
- Install doc: migrations 19 (`ai_intelligence_core.sql`, required) and 20 (`ai_answer_feedback.sql`, optional) documented.

## Notification preferences honoured

- `lib/farm_notifications.php` `vayuma_notification_push()`: before inserting, non-urgent notifications consult `ai_notification_prefs` — quiet hours (overnight windows supported) suppress; `max_per_day` counts today's rows (`created_at >= CURDATE()`) and suppresses at cap. **`urgent` bypasses both.** Missing prefs/migration → deliver as before (no suppression on faults).
- New CSRF'd endpoint `auth/save_notification_prefs.php` (POST, times validated `HH:MM`, cap 1–50, both-or-neither quiet hours, upsert, honest migration-missing notice).
- `notifications.php`: collapsible preferences card (pre-filled from `ai_notification_prefs`, honest empty state), session-flash notice; language keys `prefs_*` in en+sw.

## Provider config fix (latent fatal found & closed)

`lib/ai/provider.php` called `vayuma_ai_config()` while `config/ai.php` is a **plain array** — the old guarded `require_once` returned an array, so the first AI call would have fataled (lint can't catch it). Now provider.php defines the accessor itself when absent: `function vayuma_ai_config(): array` with a static-cached `require` of `config/ai.php`; an app-level definition still wins (`function_exists` guard kept). Covered by Part S.

## Addendum — conversational generalisation follow-through (same stage, 7.2 completion)

- **Drawer ask (`lib/ai_advisor.php` `vayuma_ai_recommendation`)**: the interpretation call now goes through `vayuma_ai_complete($conn, 'recommendation_interpret', ...)` — metadata-only logging, circuit breaker, retry policy. Deterministic retrieval (`vayuma_knowledge_for_crop` + keyword search), the RAG payload, the strict `vayuma_ai_parse_recommendation` validation and the quota gate are unchanged; the saved recommendation's `ai_request_ref` is now the provider's `request_ref`, so `farm_recommendations` rows correlate with `ai_request_log`. No direct model curl remains in the advisor.
- **General chat questions (`ai_chat_api.php`)**: questions that are not farm-specific get the member's own permission-aware, contact-free account summary via `vayuma_ai_context_for` (role-aware: farmer user summary / buyer pack / transport pack / aggregate-only for officers+admins), appended to the provider evidence before the model call. Farmers who shared farm details (crop, stage, location, weather or soil) keep the established farm-question path byte-for-byte unchanged. Disclosure stays honest: `context_used` records "Your VAYUMA account summary (role-aware; contact details excluded): included" or "…: unavailable". All context reads happen before `session_write_close()`.
- Part T added (11 checks; suite 337 → **348 passed / 0 failed**, exit 0).

## Tests

Part S (39 new checks, total 298 → **337**): publisher presence per page/event; per-crop crop_registered; pause+reactivate; rejection+skip events; evaluator deterministic-only, member-scoped with attempts guard, ownership re-verified, semantic dedupe keys, terminal-state guarantee, translated strings; dashboard sync hook; LEFT JOIN + honest account-scope decline; feedback persistence behind session gate; provider abstraction routing + no direct NVIDIA curl; quota/consent/session-close retention; additive text-free feedback migration; quiet-hours overnight logic; urgent bypass; deliver-on-fault; prefs endpoint validation; prefs form + migration notice; bilingual strings; admin feedback card; install doc migrations; config accessor regression; safe register cast.

Known intentional statuses (unchanged): endpoint files exit with session/auth redirects under bare CLI — expected, not regressions; DB-backed behaviour verified by design + additive migrations, runtime DB not available in this environment.
