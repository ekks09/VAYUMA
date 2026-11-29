# VAYUMA — Build Step 4 Implementation Record

Agronomic intelligence: knowledge base, deterministic farm scheduling, weather
integration, calendar backend and contextual AI recommendations.

## Architecture principle

**Deterministic agricultural rules control all calculations and schedules.
AI provides contextual interpretation only** — it can never invent agronomic
facts into records, alter farm data or execute consequential operations. The
engine is a pure, rule-driven date calculator; the AI advisor is a grounded
RAG responder whose output is validated, stored as clearly-labelled
*AI-generated (unverified)* material, and never auto-applied.

## Reused (unchanged or extended)

- Step 1/2 farm domain: `farms`, `farm_locations`, `farm_crops`, `farm_activities` (manual history log), `farmer_onboarding_progress.agronomic_consent_at` (recommendation consent).
- NVIDIA AI stack: `config/ai.php`, `includes/nvidia_advisor.php` usage reservation, `VAYUMA_AI_EXTERNAL_ENABLED` gate, key-in-env posture.
- Weather precedent: `get_climate.php` (Open-Meteo, session-rate-limited, HTTPS-only) — kept working; farm weather adds a server-side cached service.
- Existing static `crop_calendar.php` guide page (preserved; superseded for real scheduling by the new calendar).
- Auth, CSRF (`vayuma_csrf_*`), admin allow-list (`config/admin.php`), subscription guard, design tokens, PWA shell (sw v22).

## Added

| File | Purpose |
|---|---|
| `database/migrations/agronomy_intelligence_core.sql` | Knowledge records + revisions, scheduling rules, weather rules, schedule generations, calendar activities, activity events, weather cache, recommendations, notifications + sourced seeds (KALRO, KALRO-cited extension guidance, FAO GIEWS, VAYUMA education) |
| `lib/agronomy_scheduler.php` | Deterministic engine: pure date math, rule instance computation (anchor offset / recurring interval / seasonal date), central status derivation, idempotent generation with batch keys + duplicate guards, recalculation (cancels future, keeps history), farmer action transitions, activity provenance ("why this was planned") |
| `lib/agronomy_knowledge.php` | Knowledge retrieval (crop + keyword scoring, verification-ranked), versioned updates with revision snapshots, controlled section ingestion (always `pending_review`) |
| `lib/weather_service.php` | Provider-abstracted farm weather: coordinates resolution (GPS or clearly-labelled county-centre fallback), ~1 km grid cache with TTL/stale-serve, timeouts, single retry, error logging, attribution, pure rule evaluation |
| `lib/ai_advisor.php` | Controlled RAG: authorised context pack (owned records only, data-minimised), knowledge retrieval, grounded NVIDIA call, strict reply parsing (structured trailer, source-ID validation against supplied records, confidence), storage as AI-generated recommendation |
| `lib/farm_notifications.php` | In-app notifications with unique dedupe keys (safe to rerun); SMS/email/PWA channels deliberately NOT claimed |
| `cron/farm_calendar_tick.php` | Lifecycle processor: persists due-soon/due-today/overdue transitions, deduplicated notifications, weather-rule recommendations (consent-gated), recommendation expiry; documented cron, CLI-only |
| `calendar.php` | Farmer calendar: month/week/day/agenda views, filters (farm/category/status/search), overdue panel, notifications bell, recommendations with Keep/Dismiss, weather card (precision-labelled, attributed), per-enterprise schedule generation, manual activity entry, per-activity actions (complete+notes, skip+reason, reschedule, cancel-with-confirmation) and "why this was planned" |
| `includes/calendar_activity_card.php` | Shared activity detail/actions partial |
| `includes/recommendations_drawer.php` + `ai_recommendation_api.php` | Workspace-wide **suggestions drawer** replacing a standalone advisor page: badge-indicated trigger on every farmer page opens an accessible dialog with pending AI advisories + weather checks (provenance, Keep/Dismiss) and a contextual ask box; single CSRF/throttle/ownership-checked endpoint; no-JS fallback to the calendar's server-rendered section |
| `admin_agro_knowledge.php` | Knowledge console: search/filter, create, versioned edit (revision history), status workflow (AI-generated can never be relabelled verified), section ingestion as pending review |
| `admin_agro_rules.php` | Scheduling-rule console: toggle/edit (versioned) with timing maths, rule creation; weather-rule toggles |
| `frontend/css/farm-calendar.css`, icons `bell`/`calendar-days`, sw v22 | Presentation (tokens, restrained palette, WCAG-minded, no emoji) |

## Modified

- `auth/update_farm_crops.php` — after an enterprise is added its schedule is generated; new `anchor` action updates planting/establishment date and **re-plans future activities without deleting completed history** (events record why).
- `crops_enterprises.php` — inline "Change date" per crop (drives recalculation).
- `auth/update_farm.php` + `farm_edit.php` — optional exact farm coordinates (Kenya-bounds validated, clear-checkbox, "use my location" button) so weather can be farm-level; without them weather is labelled approximate county-centre.
- Farmer/admin navigation, `dashboard_farmer_icon.php`, `VAYUMA_MASTER_INSTALL.md`.
- All seven farmer workspace pages (dashboard, calendar, my farms, farm, crops & enterprises, services, help) include the suggestions drawer so AI suggestions are reachable after any dashboard action, with a pending-count badge as the indicator.

## Seeds and their provenance

Knowledge seeds carry explicit statuses and source URLs: KALRO banana training
manual + banana bacterial wilt factsheet (`verified_institutional`),
KALRO-cited Kenya maize extension guidance and Kenya tea/coffee extension
summaries (`reviewed_extension`), FAO GIEWS Kenya seasons
(`verified_institutional`), VAYUMA's own previously published crop-calendar
content (`vayuma_authored`). Scheduling offsets derive from those sources
(maize land prep −14d, gap fill +7d, weed rounds +21d/21d×3, CAN top-dress
~+32d knee-height window +28..+42, optional second split ~+63d, scouting
rounds, variety-dependent harvest windows 120–180d; beans/tomato/potato
windows; perennial tea plucking rounds 7–14d → 10d interval, banana
maintenance/wilt monitoring from KALRO, coffee post-harvest pruning seasonal).
Weather rules are configurable triggers (wind ≥15 km/h spray caution, rain
probability ≥60% spray wash-off, ≥70% planting flag, ≥20 mm fertiliser flag,
≥32 °C irrigation check) with confidence notes — advisory, never universal law.

## Safety posture

- Ownership checks on every read/write (farms, crops, activities, recommendations).
- CSRF on every POST; consequential actions (skip, cancel) require reason/confirmation.
- Statuses derived centrally (`vayuma_activity_effective_status`), never frontend text.
- Idempotency: batch keys + (farm, rule, date) guards + notification dedupe keys.
- Weather failures degrade gracefully (stale cache flagged → otherwise neutral state); calendar never depends on weather.
- AI gating: env-enabled, metered by existing daily quota, consent required, bounded context, source validation, stored as unverified.
- No fake data anywhere; gaps are stated honestly (missing planting date, no rules for a crop, no coordinates).

## Testing

`php tests/step4_tests.php` (pure, 50+ assertions: date arithmetic incl. leap
years, central status derivation, all three trigger types with windows/caps/
grace suppression/seasonal roll-over, knowledge scoring, weather evaluation,
AI reply validation incl. invented-source rejection) + `--with-db` read-only
schema/seed checks. All pure logic machine-verified during development.
