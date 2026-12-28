-- ============================================================================
-- VAYUMA — Atomic idempotency for queued crop-stage changes (PR #141 final pass).
-- Additive only. Idempotent: the table is created only when missing, and each
-- column is added only when absent. Nothing is dropped and no rows are changed.
--   request_hash  CHAR(64) NULL    — fingerprint of the operation that was applied
--                                    under this key. A key replayed with a
--                                    different operation is refused, not replayed.
--   result_json   VARCHAR(255) NULL — the committed result, returned verbatim to
--                                    an identical replay.
-- Rows written before this migration have request_hash NULL. The application
-- treats them as "not reusable" (conservative), so they never match a stage op.
-- The key is still the composite primary key (user_id, idempotency_key).
-- Apply with scripts/auto_migrate.php before deploying the stage endpoints.
-- ============================================================================

CREATE TABLE IF NOT EXISTS synced_mutations (
  user_id INT NOT NULL,
  idempotency_key VARCHAR(64) NOT NULL,
  endpoint VARCHAR(60) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, idempotency_key),
  KEY idx_synced_mutations_created (created_at),
  CONSTRAINT fk_synced_mutations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'synced_mutations' AND column_name = 'request_hash');
SET @s := IF(@i = 0, 'ALTER TABLE synced_mutations ADD COLUMN request_hash CHAR(64) NULL', 'SELECT "request_hash exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'synced_mutations' AND column_name = 'result_json');
SET @s := IF(@i = 0, 'ALTER TABLE synced_mutations ADD COLUMN result_json VARCHAR(255) NULL', 'SELECT "result_json exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;
