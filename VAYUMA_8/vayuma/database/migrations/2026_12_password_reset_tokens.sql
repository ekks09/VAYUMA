-- =============================================================================
-- VAYUMA · Email password reset tokens (Brevo template 2)          2026-12
-- -----------------------------------------------------------------------------
-- Single-use, hashed reset tokens (45-minute expiry, set by the app) plus the
-- shared request-rate limit table. Safe to re-run.
--
-- Upgrade note: the earlier optional password_recovery.sql created a
-- password_reset_tokens table keyed one-row-per-user without used_at. Those rows
-- are only short-lived reset links, not account data. If that OLD shape is
-- found, it is dropped and recreated in the new shape below. Outstanding old
-- links simply stop working, and users can request a new one. The new table,
-- once present, is never touched.
--
-- Requires users(id) INT. Run after identity_and_onboarding.sql.
-- =============================================================================

-- 1) Replace the legacy table only if it exists AND lacks used_at.
USE vayuma_db;

SET @legacy := (SELECT COUNT(*) FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'password_reset_tokens');
SET @modern := (SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'password_reset_tokens' AND COLUMN_NAME = 'used_at');
SET @s := IF(@legacy > 0 AND @modern = 0, 'DROP TABLE password_reset_tokens', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- 2) Token table.
CREATE TABLE IF NOT EXISTS password_reset_tokens (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  email_snapshot VARCHAR(255) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  request_ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_password_reset_token_hash (token_hash),
  KEY idx_password_reset_user_active (user_id, used_at, expires_at),
  KEY idx_password_reset_expires (expires_at),
  CONSTRAINT fk_password_reset_user
    FOREIGN KEY (user_id) REFERENCES users(id)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) Hourly request limits, keyed by HMAC only and never by raw email/IP
--    (unchanged from password_recovery.sql; created here if missing).
CREATE TABLE IF NOT EXISTS password_reset_limits (
  scope VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  subject_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  window_started_at DATETIME NOT NULL,
  attempts INT NOT NULL DEFAULT 0,
  PRIMARY KEY (scope, subject_hash),
  KEY idx_reset_limit_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Verify (optional):
--   SHOW CREATE TABLE password_reset_tokens;
--   SELECT COUNT(*) FROM information_schema.COLUMNS
--    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'password_reset_tokens' AND COLUMN_NAME = 'used_at';  -- expect 1
