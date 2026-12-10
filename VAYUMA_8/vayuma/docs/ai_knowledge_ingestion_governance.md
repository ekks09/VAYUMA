# AI knowledge ingestion governance (Phase 7, Milestone 7.4)

Applies to: `agro_knowledge_records`, the admin knowledge console (`admin_agro_knowledge.php`), and every AI surface that retrieves knowledge (`lib/agronomy_knowledge.php`, the RAG advisor, deterministic scheduling rules).

## The rule

**Knowledge enters VAYUMA only through manual, reviewed entry.** There is no automatic scraping, crawling or network fetching of external sources anywhere in the codebase. The only ingestion path is `vayuma_knowledge_ingest_sections` / `record_create` in the admin console, operated by an administrator who has the material in hand.

External sources (KALRO, FAO, KMD, CABI, WorldVeg and any other publisher) are **fetched-and-reviewed by a person first**; their material is keyed in manually afterwards, and only when permission is established. The platform never requests their sites programmatically, and no scheduled task ingests content.

## Before ingesting from a source — checklist

1. **Terms**: confirm the publisher's terms of use (or a written permission) allow storing and displaying the material inside an agricultural platform. If terms are unclear, do not ingest; record the open question in the review note instead.
2. **Provenance**: record `source_institution`, `source_document`, `source_url` and `source_date`. Where the source states them, also record `source_publication_date` (publication date of the material itself) and `geographic_scope` (applicability, e.g. "Kenya — highland maize"). Leave fields empty when the source does not state them — **never guess or fabricate metadata**.
3. **Sectioning**: ingest titled sections with their own recommendations rather than whole documents, so retrieval can cite precisely.
4. **Review status**: every ingested section becomes `pending_review`. Only a reviewer promotes it to `verified_institutional`, `reviewed_extension` or `vayuma_authored`. `ai_generated` material can never be relabelled as verified institutional guidance (enforced in code).
5. **History**: edits snapshot into `agro_knowledge_revisions` with the actor and note; provenance metadata changes are versioned like any other field.

## Review-status ladder (what the AI may cite)

| Status | Meaning | AI retrieval |
|---|---|---|
| `verified_institutional` | Reviewed institutional guidance | Preferred, highest rank |
| `reviewed_extension` | Reviewed extension material | Allowed |
| `vayuma_authored` | VAYUMA-authored content | Allowed |
| `pending_review` | Awaiting review | Lowest rank; must not be presented as verified |
| `ai_generated` | Model-drafted, marked as such | Lowest rank; never relabelled verified |

Retrieval orders by this rank (`vayuma_knowledge_for_crop` / `vayuma_knowledge_search`) and the RAG prompt requires the model to cite the extracts it used, so provenance travels with every AI answer.

## Deterministic scheduling rules

`agro_scheduling_rules` rows derive their authority from a linked knowledge record (`knowledge_record_id`) and carry `rule_version`. Rule changes follow the same manual-review discipline; the calendar blueprint feature (Milestone 7.4) presents rule-generated plans for farmer review before any calendar write.

## What this document does not permit

- No bulk import of copyrighted publications without item-level permission.
- No automated refresh/sync from external publishers (even "open" ones) without a new reviewed decision recorded here.
- No fabricated metadata: an unknown publication date or geographic scope is left empty, not invented.

## Seed migrations

Curated seed migrations (for example `database/migrations/2026_12_kalro_soil_practices.sql`)
follow the same discipline as manual entry: each row is a summary written for
VAYUMA — never copied source text — with source institution, document pointer,
URL, and an explicit `verification_status`. Unknown publication dates are left
empty. Seeds use `INSERT IGNORE`, so admin edits made through
`admin_agro_knowledge.php` are never overwritten, and each seed migration ships
a rollback that removes only rows still in their original seeded state.
