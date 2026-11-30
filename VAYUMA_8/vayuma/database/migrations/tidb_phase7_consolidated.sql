-- ============================================================================
-- VAYUMA TRIX — Phase 7 + UX tranches: CONSOLIDATED TiDB MIGRATION SCRIPT
-- ============================================================================
-- Generated from the repository migrations; run against your TiDB (vayuma_db).
--
-- WHAT THIS APPLIES (in order):
--   1. ai_intelligence_core.sql      — REQUIRED. AI foundation: platform event
--                                      queue, metadata-only request log,
--                                      notification preferences, recommendation
--                                      lifecycle columns (scope/priority/
--                                      snooze/expiry/NULL farm_id/presented),
--                                      notification priority+expiry, knowledge
--                                      provenance columns.
--   2. ai_answer_feedback.sql        — In-chat helpful/not-helpful ratings
--                                      (optional; without it feedback stays
--                                      session-only).
--   3. ai_chat_uploads.sql           — Photos and documents attached in the
--                                      AI chat (required for the chat attach
--                                      button).
--   4. farm_objectives.sql           — Season objectives tracker (farmer
--                                      dashboard card).
--   5. marketplace_bulletins.sql     — Admin/staff marketplace bulletins +
--                                      farmer alerts.
--   6. funnel_measurement.sql        — OPTIONAL. Aggregate funnel counters; the
--                                      admin AI dashboard shows an honest
--                                      "not applied" note without it.
--
-- SAFETY:
--   - Additive and idempotent: safe to re-run any number of times.
--   - Every ALTER is guarded by an information_schema pre-check (the
--     established VAYUMA pattern; works on TiDB and MySQL).
--   - No DROP, no DELETE, no UPDATE of member data. Rollback notes per table
--     are in the section comments.
--   - No stored procedures, no triggers, no special DELIMITER — paste the whole
--     file into phpMyAdmin / TiDB Cloud SQL editor / mysql CLI as-is.
--
-- TiDB NOTES:
--   - The PREPARE/EXECUTE guarded-ALTER pattern is supported by TiDB.
--   - On TiDB versions older than v6.6, FOREIGN KEY constraints are parsed but
--     not enforced — harmless here (the application enforces the same rules).
--   - No SQL mode changes are required.
--
-- OUTSIDE SQL (application handles automatically):
--   - uploads/ai/ directory is created on demand by ai_chat_upload.php.
--   - Environment: VAYUMA_AI_EXTERNAL_ENABLED=1 + NVIDIA_API_KEY enable
--     external AI; NVIDIA_VISION_MODEL arms photo analysis. Without them all
--     AI surfaces answer with honest unavailable copy; core flows are
--     unaffected. See docs/phase7_final_record.md.
-- ============================================================================

-- ############################################################################
-- SECTION 1 of 6 — ai_intelligence_core.sql  (REQUIRED)
-- Rollback: DROP TABLE ai_platform_events, ai_request_log, ai_notification_prefs;
--           ALTER TABLE farm_recommendations DROP COLUMN <each added column>;
--           ALTER TABLE farm_notifications DROP COLUMN priority, DROP COLUMN expires_at;
--           ALTER TABLE agro_knowledge_records DROP COLUMN source_publication_date, DROP COLUMN geographic_scope;
-- ############################################################################

-- VAYUMA — AI Intelligence Core (Phase 7, Milestone 7.1).
-- Additive and idempotent: safe to re-run. Every ALTER is guarded by an
-- information_schema pre-check (the established VAYUMA pattern), no data is
-- modified or deleted, and no statement is destructive.
-- Rollback: DROP the new tables and the columns listed below (documented
-- per item). Existing rows are never touched.

-- ---------------------------------------------------------------------------
-- 1. Platform event queue (feeds deterministic evaluators + AI interpretation)
--    Publishers are allow-listed in lib/ai/events.php. Dedupe: (event_type,
--    payload_md5) — publishers include a date/nonce in the payload when a
--    recurrence of the same logical event is legal.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ai_platform_events (
  id BIGINT NOT NULL AUTO_INCREMENT,
  event_type VARCHAR(60) NOT NULL,
  actor_user_id INT NULL,
  entity_type VARCHAR(40) NOT NULL DEFAULT '',
  entity_id INT NULL,
  payload_md5 CHAR(32) NOT NULL,
  occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_at DATETIME NULL,
  processing_result ENUM('pending','done','skipped','failed') NOT NULL DEFAULT 'pending',
  processing_note VARCHAR(200) NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ai_event_dedupe (event_type, payload_md5),
  KEY idx_ai_events_pending (processing_result, occurred_at),
  KEY idx_ai_events_actor (actor_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------------------
-- 2. AI request log (metadata only — NEVER prompt or response bodies).
--    Powers the administrator reliability/cost dashboard. request_ref ties a
--    generated recommendation back to the exact model call (same contract as
--    farm_recommendations.ai_request_ref).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ai_request_log (
  id BIGINT NOT NULL AUTO_INCREMENT,
  user_id INT NULL,
  task VARCHAR(40) NOT NULL,
  provider VARCHAR(40) NOT NULL,
  model VARCHAR(120) NOT NULL DEFAULT '',
  prompt_tokens INT UNSIGNED NULL,
  completion_tokens INT UNSIGNED NULL,
  latency_ms INT UNSIGNED NULL,
  cost_estimate_usd DECIMAL(10,6) NULL,
  status ENUM('ok','timeout','provider_error','circuit_open','not_configured','validation_failed') NOT NULL,
  error_code VARCHAR(60) NULL,
  request_ref CHAR(24) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ai_request_ref (request_ref),
  KEY idx_ai_request_task (task, status),
  KEY idx_ai_request_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------------------
-- 3. farm_recommendations: one recommendation system, extended additively so
--    account/platform-scope intelligence can live beside farm-scoped rows.
--    farm_id becomes NULL-able (relaxing NOT NULL preserves all existing
--    rows; the FK continues to apply whenever a farm IS referenced).
--    Lifecycle ENUM widens only ADD values — no existing value is removed.
-- ---------------------------------------------------------------------------
SET @col_is_nullable := (SELECT IS_NULLABLE FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_recommendations' AND COLUMN_NAME='farm_id');
SET @stmt := IF(@col_is_nullable='NO',
  'ALTER TABLE farm_recommendations MODIFY COLUMN farm_id INT NULL',
  'SELECT 1');
PREPARE vayuma_stmt FROM @stmt; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_recommendations' AND COLUMN_NAME='scope');
SET @stmt := IF(@col_exists=0,
  'ALTER TABLE farm_recommendations ADD COLUMN scope ENUM(''farm'',''account'',''platform'') NOT NULL DEFAULT ''farm'' AFTER crop_id',
  'SELECT 1');
PREPARE vayuma_stmt FROM @stmt; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_recommendations' AND COLUMN_NAME='role_key');
SET @stmt := IF(@col_exists=0,
  'ALTER TABLE farm_recommendations ADD COLUMN role_key VARCHAR(40) NULL AFTER scope',
  'SELECT 1');
PREPARE vayuma_stmt FROM @stmt; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_recommendations' AND COLUMN_NAME='priority');
SET @stmt := IF(@col_exists=0,
  'ALTER TABLE farm_recommendations ADD COLUMN priority ENUM(''low'',''normal'',''high'',''urgent'') NOT NULL DEFAULT ''normal'' AFTER status',
  'SELECT 1');
PREPARE vayuma_stmt FROM @stmt; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_recommendations' AND COLUMN_NAME='snoozed_until');
SET @stmt := IF(@col_exists=0,
  'ALTER TABLE farm_recommendations ADD COLUMN snoozed_until DATETIME NULL AFTER priority',
  'SELECT 1');
PREPARE vayuma_stmt FROM @stmt; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_recommendations' AND COLUMN_NAME='expires_at');
SET @stmt := IF(@col_exists=0,
  'ALTER TABLE farm_recommendations ADD COLUMN expires_at DATETIME NULL AFTER snoozed_until',
  'SELECT 1');
PREPARE vayuma_stmt FROM @stmt; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- Lifecycle: add 'presented' and 'snoozed' (brief lifecycle minus states that
-- cannot occur in this backend: execution is synchronous, so 'executing' and
-- 'failed' would never be written; 'completed' maps to the accepted outcome).
SET @status_type := (SELECT COLUMN_TYPE FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_recommendations' AND COLUMN_NAME='status');
SET @stmt := IF(@status_type NOT LIKE '%presented%',
  'ALTER TABLE farm_recommendations MODIFY COLUMN status ENUM(''pending'',''presented'',''accepted'',''dismissed'',''snoozed'',''expired'') NOT NULL DEFAULT ''pending''',
  'SELECT 1');
PREPARE vayuma_stmt FROM @stmt; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- Basis: deterministic platform rules join the existing sources.
SET @basis_type := (SELECT COLUMN_TYPE FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_recommendations' AND COLUMN_NAME='basis');
SET @stmt := IF(@basis_type NOT LIKE '%deterministic_rule%',
  'ALTER TABLE farm_recommendations MODIFY COLUMN basis ENUM(''knowledge_base'',''weather_rule'',''ai_rag'',''deterministic_rule'') NOT NULL DEFAULT ''general''',
  'SELECT 1');
PREPARE vayuma_stmt FROM @stmt; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- Types: platform categories join the farm categories (existing values kept).
SET @type_type := (SELECT COLUMN_TYPE FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_recommendations' AND COLUMN_NAME='recommendation_type');
SET @stmt := IF(@type_type NOT LIKE '%marketplace_opportunity%',
  'ALTER TABLE farm_recommendations MODIFY COLUMN recommendation_type ENUM(''weather_alert'',''agronomic_tip'',''schedule_change'',''general'',''marketplace_opportunity'',''operational_reminder'',''onboarding_nudge'',''account_alert'') NOT NULL DEFAULT ''general''',
  'SELECT 1');
PREPARE vayuma_stmt FROM @stmt; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- ---------------------------------------------------------------------------
-- 4. Notification intelligence: per-user preferences + priority/expiration.
--    vayuma_notification_push() stays the single writer; preferences are
--    honoured there (priority 'urgent' bypasses quiet hours and daily caps).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ai_notification_prefs (
  user_id INT NOT NULL,
  quiet_hours_start TIME NULL,
  quiet_hours_end TIME NULL,
  max_per_day TINYINT UNSIGNED NOT NULL DEFAULT 20,
  enabled_categories SET('agricultural','activities','marketplace','operational','account') NOT NULL DEFAULT 'agricultural,activities,marketplace,operational,account',
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_ai_prefs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='priority');
SET @stmt := IF(@col_exists=0,
  'ALTER TABLE farm_notifications ADD COLUMN priority ENUM(''normal'',''low'',''high'',''urgent'') NOT NULL DEFAULT ''normal'' AFTER type',
  'SELECT 1');
PREPARE vayuma_stmt FROM @stmt; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='expires_at');
SET @stmt := IF(@col_exists=0,
  'ALTER TABLE farm_notifications ADD COLUMN expires_at DATETIME NULL AFTER priority',
  'SELECT 1');
PREPARE vayuma_stmt FROM @stmt; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- ---------------------------------------------------------------------------
-- 5. Knowledge enrichment (Milestone 7.4 readiness): source metadata columns.
-- ---------------------------------------------------------------------------
SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='agro_knowledge_records' AND COLUMN_NAME='source_publication_date');
SET @stmt := IF(@col_exists=0,
  'ALTER TABLE agro_knowledge_records ADD COLUMN source_publication_date DATE NULL',
  'SELECT 1');
PREPARE vayuma_stmt FROM @stmt; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='agro_knowledge_records' AND COLUMN_NAME='geographic_scope');
SET @stmt := IF(@col_exists=0,
  'ALTER TABLE agro_knowledge_records ADD COLUMN geographic_scope VARCHAR(120) NULL',
  'SELECT 1');
PREPARE vayuma_stmt FROM @stmt; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- ############################################################################
-- SECTION 2 of 6 — ai_answer_feedback.sql  (optional)
-- Rollback: DROP TABLE ai_answer_feedback;
-- ############################################################################

-- VAYUMA — AI answer feedback (Phase 7, Milestone 7.2).
-- Additive and idempotent. Persists the existing in-chat helpful/not-helpful
-- ratings (previously session-only) as anonymous per-answer rows for the
-- administrator quality dashboard. No conversation text is stored — only the
-- response identifier, the rating, and which member gave it (for abuse
-- accounting). Rollback: DROP TABLE ai_answer_feedback;

CREATE TABLE IF NOT EXISTS ai_answer_feedback (
  id BIGINT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  message_id CHAR(32) NOT NULL,
  helpful TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ai_feedback_message (user_id, message_id),
  KEY idx_ai_feedback_helpful (helpful),
  CONSTRAINT fk_ai_feedback_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ############################################################################
-- SECTION 3 of 6 — ai_chat_uploads.sql  (required for chat photo/document attach)
-- Rollback: DROP TABLE ai_chat_uploads; (and delete the uploads/ai directory)
-- ############################################################################

-- VAYUMA — AI chat image uploads (Phase 7 hardening+, migration 21).
-- Additive and idempotent. Tracks farmer-attached crop photos used for
-- vision-assisted advice. Only metadata is stored here; the image files
-- themselves live under uploads/ai/ with random names. Rollback:
-- DROP TABLE ai_chat_uploads; (and delete the uploads/ai directory).

CREATE TABLE IF NOT EXISTS ai_chat_uploads (
  id BIGINT NOT NULL AUTO_INCREMENT,
  attachment_id CHAR(32) NOT NULL,
  user_id INT NOT NULL,
  stored_name VARCHAR(80) NOT NULL,
  mime_type VARCHAR(100) NOT NULL,
  size_bytes INT UNSIGNED NOT NULL,
  width_px INT UNSIGNED NULL,
  height_px INT UNSIGNED NULL,
  used_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ai_upload_attachment (attachment_id),
  KEY idx_ai_upload_user (user_id),
  CONSTRAINT fk_ai_upload_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Document attachments (PDF, Word, TXT, CSV, Markdown) arrived after this
-- table was first created. The Word mime type is 71 characters, so widen
-- mime_type on existing installs. Guarded and idempotent; widening a VARCHAR
-- never truncates or rewrites existing values. Rollback: not needed (a wider
-- column is backward compatible).
SET @col_len := (SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ai_chat_uploads' AND COLUMN_NAME='mime_type');
SET @stmt := IF(@col_len IS NOT NULL AND @col_len < 100,
  'ALTER TABLE ai_chat_uploads MODIFY COLUMN mime_type VARCHAR(100) NOT NULL',
  'SELECT 1');
PREPARE vayuma_stmt FROM @stmt; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;


-- ############################################################################
-- SECTION 4 of 6 — farm_objectives.sql  (season objectives tracker)
-- Rollback: DROP TABLE farm_objectives;
-- ############################################################################

-- VAYUMA — Farm season objectives (Phase 7 UX tranche).
-- Motivating, farmer-owned objectives to track per farm/season. Honest and
-- self-reported: progress is entered by the farmer, never estimated.
-- Additive and idempotent. Rollback: DROP TABLE farm_objectives;

CREATE TABLE IF NOT EXISTS farm_objectives (
  id BIGINT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_id INT NULL,
  title VARCHAR(160) NOT NULL,
  target_note VARCHAR(300) NULL,
  due_date DATE NULL,
  progress TINYINT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('open','achieved','closed') NOT NULL DEFAULT 'open',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_objectives_user (user_id, status),
  KEY idx_objectives_farm (farm_id),
  CONSTRAINT fk_objectives_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ############################################################################
-- SECTION 5 of 6 — marketplace_bulletins.sql  (admin bulletins + farmer alerts)
-- Rollback: DROP TABLE marketplace_bulletins;
-- ############################################################################

-- VAYUMA — Marketplace bulletins (Phase 7 UX tranche).
-- Admin/staff-curated availability announcements: what produce is available,
-- in what quantity/region. Farmers are alerted through the ONE notification
-- writer when a bulletin is published. Contact details are never stored.
-- Additive and idempotent. Rollback: DROP TABLE marketplace_bulletins;

CREATE TABLE IF NOT EXISTS marketplace_bulletins (
  id BIGINT NOT NULL AUTO_INCREMENT,
  title VARCHAR(160) NOT NULL,
  produce_name VARCHAR(120) NOT NULL,
  category VARCHAR(60) NULL,
  quantity_available VARCHAR(120) NULL,
  unit VARCHAR(30) NULL,
  price_range VARCHAR(120) NULL,
  region VARCHAR(120) NULL,
  notes VARCHAR(500) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 0,
  created_by INT NOT NULL,
  published_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_bulletins_active (is_active, published_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ############################################################################
-- SECTION 6 of 6 — funnel_measurement.sql  (OPTIONAL; admin funnel panel)
-- Rollback: DROP TABLE vayuma_funnel_counts;
-- ############################################################################

-- VAYUMA — Privacy-respecting funnel measurement (aggregate only).
-- Counts FIRST-STEP arrivals per day. No user identifiers, no sessions, no
-- cookies, no third-party trackers: a single daily counter per funnel step.
-- Read with: SELECT day, step, `count` FROM vayuma_funnel_counts ORDER BY day, step;

CREATE TABLE IF NOT EXISTS vayuma_funnel_counts (
  day DATE NOT NULL,
  step VARCHAR(32) NOT NULL,
  `count` INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (day, step)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================================
-- VERIFICATION (read-only) — run after the script; compare with expectations.
-- ============================================================================
-- Expect 6 rows (one per new table):
SELECT table_name FROM information_schema.tables
 WHERE table_schema = DATABASE()
   AND table_name IN ('ai_platform_events','ai_request_log','ai_notification_prefs',
                      'ai_answer_feedback','ai_chat_uploads','farm_objectives',
                      'marketplace_bulletins','vayuma_funnel_counts')
 ORDER BY table_name;

-- Expect 'snoozed' present in farm_recommendations.status ENUM (lifecycle widened):
SELECT column_type FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'farm_recommendations'
   AND column_name = 'status';

-- Expect farm_id to be NULLABLE (account-scope recommendations):
SELECT is_nullable FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'farm_recommendations'
   AND column_name = 'farm_id';

-- Expect the KB provenance columns:
SELECT column_name FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'agro_knowledge_records'
   AND column_name IN ('source_publication_date','geographic_scope');

-- Expect notification priority + expiry:
SELECT column_name FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'farm_notifications'
   AND column_name IN ('priority','expires_at');
-- ============================================================================
-- END OF CONSOLIDATED SCRIPT — re-running any part is safe.
-- ============================================================================
