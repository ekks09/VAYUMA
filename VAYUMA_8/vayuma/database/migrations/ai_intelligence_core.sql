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
