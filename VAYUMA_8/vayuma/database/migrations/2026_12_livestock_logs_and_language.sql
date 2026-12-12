-- =============================================================================
-- VAYUMA · Livestock daily output logs + preferred language (additive, idempotent)
-- -----------------------------------------------------------------------------
--   livestock_daily_logs
--       One row per farm/enterprise/day of recorded output: milk litres,
--       egg count and feed stock remaining (days). Powers the dashboard
--       herd metrics (today vs 7-day average, low-feed warnings) from real
--       farmer records only — no invented figures.
--   users.preferred_lang
--       'en' | 'sw' persisted preference (the language toggle also writes
--       localStorage client-side). NULL = not chosen yet.
-- =============================================================================

USE vayuma_db;

CREATE TABLE IF NOT EXISTS livestock_daily_logs (
  id BIGINT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_id INT NOT NULL,
  crop_id INT NULL,
  log_date DATE NOT NULL,
  milk_litres DECIMAL(10,2) NULL,
  eggs_count INT NULL,
  feed_stock_days INT NULL,
  notes VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_livestock_logs_user_date (user_id, log_date),
  KEY idx_livestock_logs_farm_date (farm_id, log_date),
  CONSTRAINT fk_livestock_logs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_livestock_logs_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
  CONSTRAINT fk_livestock_logs_crop FOREIGN KEY (crop_id) REFERENCES farm_crops(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'preferred_lang');
SET @s := IF(@i = 0, 'ALTER TABLE users ADD COLUMN preferred_lang VARCHAR(5) NULL', 'SELECT "preferred_lang exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Offline-sync idempotency ledger: one row per client UUID already applied.
CREATE TABLE IF NOT EXISTS synced_mutations (
  user_id INT NOT NULL,
  idempotency_key VARCHAR(64) NOT NULL,
  endpoint VARCHAR(60) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, idempotency_key),
  KEY idx_synced_mutations_created (created_at),
  CONSTRAINT fk_synced_mutations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
