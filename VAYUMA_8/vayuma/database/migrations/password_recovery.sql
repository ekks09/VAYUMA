-- =============================================================================
-- VAYUMA · TiDB password-recovery tables  (RUNNABLE, OPTIONAL)
-- -----------------------------------------------------------------------------
-- Part of the broader TiDB change set. Only needed when password recovery is
-- enabled. Requires users.email_identity (created by identity_and_onboarding.sql).
--
-- Safe to re-run (CREATE TABLE IF NOT EXISTS). Apply with the same method as the
-- other migrations, AFTER identity_and_onboarding.sql.
-- =============================================================================

-- Superseded by 2026_12_password_reset_tokens.sql (step 28), which also
-- replaces the earlier one-row-per-user shape. Kept in the same shape here so
-- running either file gives the same table.
USE vayuma_db;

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

CREATE TABLE IF NOT EXISTS password_reset_limits (
    scope VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    subject_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    window_started_at DATETIME NOT NULL,
    attempts INT NOT NULL DEFAULT 0,
    PRIMARY KEY (scope, subject_hash),
    KEY idx_reset_limit_window (window_started_at)
);
