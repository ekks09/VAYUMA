# Phase 7 — Stage D record: agricultural intelligence (Milestone 7.4)

As-built. Suite at this commit: **379 passed / 0 failed** (Parts A–U), exit 0; changed files compile clean on real PHP 8.2.35 (php-wasm), 0 parse errors. No push/PR/deploy.

Scope per the approved Stage A assessment (§7/§14/§15): KB source-metadata enrichment; external-source ingestion governance (manual fetched-and-reviewed, never auto-scraped); deterministic blueprint review step before calendar write.

## 1. Deterministic blueprint review (schedule generation)

The rule-based scheduler (`lib/agronomy_scheduler.php`) was split — behaviour-preserving, no new dependencies:

- **`vayuma_schedule_blueprint($conn,$farmId,$userId,$cropId)`** — pure compute: verifies the enterprise belongs to the farm, loads the crop's verified scheduling rules, computes the anchor and honest gaps, returns the proposed activity rows. **Contains no INSERT and no notification** (Part U asserts the function body is write-free).
- **`vayuma_schedule_commit_blueprint(...)`** — writes only the confirmed rows (same insert columns as before: `farm_calendar_activities` + `farm_activity_events` 'created' + `farm_schedule_generations` + `schedule_change` notification). Re-runs the duplicate guard at commit time; already-present activities are skipped and reported honestly ("N already on the calendar were skipped").
- **`vayuma_schedule_generate(...)`** = blueprint + commit, byte-compatible result shape — the verified enterprise-add path (`auth/update_farm_crops.php`) and recalculate flow keep their direct behaviour (the write there is part of an action the farmer just confirmed).

**Calendar review flow (`calendar.php`):**
- `POST schedule_generate` → computes the blueprint, stores a server-side draft in `$_SESSION['schedule_blueprint_draft']` (bound to `user_id`, random key, 1-hour TTL), redirects to `calendar.php?review=<key>`. Empty plan → the same honest "already up to date" flash + gaps as before, nothing stored.
- `GET ?review=<key>` → review panel ("**Review planned activities — nothing added yet**"): per-row include checkbox (pre-ticked), per-row date input, category/window/priority shown, gaps disclosed, explicitly labelled deterministic with no AI. Discard link (`review_cancel`) unsets the draft.
- `POST schedule_commit` → CSRF-gated (all calendar POSTs are); validates draft key with `hash_equals`, owner, farm/crop binding and TTL; normalises every adjusted date through `vayuma_cal_valid_date` (invalid date → error, nothing written); unknown indexes ignored; commits via `vayuma_schedule_commit_blueprint` with reason `Farmer requested schedule (reviewed blueprint)`.
- **Bug found and fixed during this stage**: `vayuma_cal_query()`'s fixed parameter list dropped `review`/`review_cancel` from redirects — the key list now carries both (Part U regression checks).
- Draft expiry/cancel degrades silently to the normal calendar; no orphan writes possible.

## 2. Knowledge-base source-metadata enrichment

The `source_publication_date DATE NULL` / `geographic_scope VARCHAR(120) NULL` columns (migration 19, applied in Stage B) are now end-to-end live:

- `lib/agronomy_knowledge.php`: `vayuma_knowledge_update` whitelist carries both fields (versioned + snapshotted like all edits); `vayuma_knowledge_ingest_sections` persists them from meta.
- `admin_agro_knowledge.php`: create, edit and ingest forms offer publication date + geographic scope; create/update/ingest handlers validate the date shape server-side (`^\d{4}-\d{2}-\d{2}$`, else NULL — never a guessed value); the edit view shows provenance with an honest "publication date not recorded" state.
- `lib/ai_advisor.php` RAG payload: knowledge extract lines gain `— published <date>` and `— applicability: <scope>` **only when the source states them** (`!empty` guards), so model answers carry provenance without invented metadata.
- Retrieval queries use `SELECT *`, so the metadata flows to ranking/admin/AI surfaces without schema-coupled SQL changes.

## 3. Ingestion governance (manual fetched-and-reviewed)

- **New deliverable `docs/ai_knowledge_ingestion_governance.md`**: the manual-only rule (no scraping/crawling/network fetch anywhere in the codebase — Part U asserts the knowledge library contains no `curl_init`/HTTP fetch); the per-source checklist (terms → provenance → sectioning → review status → history); the review-status ladder with AI-citation ranks; the `ai_generated` never-relabelled-verified rule; explicit "unknown metadata is left empty, not invented"; KALRO/FAO/KMD/CABI/WorldVeg named (Part U checks all five).
- The admin knowledge console shows a governance notice linking the document above the workflows.

## Tests

Part U (31 new checks, total 348 → **379**): blueprint purity (no write/no notification); commit duplicate-guard + honest skips; compatibility generate path; enterprise-add path retained; review draft binding/key/TTL; per-row include + server-side date validation; commit-only-selected; honest panel copy + gaps; discard; calendar query carries review params; redirect to review; KB whitelist + ingestion columns; no network fetch in knowledge lib; admin create persistence with validated dates (≥2 sites); all three forms expose the metadata; honest missing-provenance state; governance doc link + no-auto-scrape statement; five sources covered; fetched-and-reviewed + never-programmatic; never-fabricate + never-relabelled rules; RAG provenance only-when-present.

Known intentional statuses: DB-backed behaviour verified by design + additive migrations (no live DB in this environment); endpoint files exit with session/auth redirects under bare CLI — expected, not regressions. Browser/PWA checks remain documented-environment-blocked.
