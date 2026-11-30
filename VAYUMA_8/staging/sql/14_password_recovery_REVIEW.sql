-- MANUAL REVIEW ONLY. Back up vayuma_db before applying.
-- Confirm users.id is INT, email_identity exists and is uniquely indexed.
-- Run only after reviewing all existing tables, indexes and definitions below.
-- IF NOT EXISTS does not repair an incompatible table. No account records are deleted.
USE vayuma_db;

SELECT table_name, column_name, column_type, is_nullable, extra
FROM information_schema.columns
WHERE table_schema=DATABASE() AND table_name IN ('users','password_reset_tokens','password_reset_limits')
ORDER BY table_name, ordinal_position;
SELECT table_name,index_name,non_unique,seq_in_index,column_name
FROM information_schema.statistics
WHERE table_schema=DATABASE() AND table_name IN ('users','password_reset_tokens','password_reset_limits')
ORDER BY table_name,index_name,seq_in_index;

-- If password_reset_tokens already exists WITHOUT a used_at column it is the
-- old one-row-per-user shape. Apply vayuma/database/migrations/2026_12_password_reset_tokens.sql,
-- which replaces only that legacy token table (short-lived links, not account data).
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
-- Inspect the resulting definitions and foreign keys before enabling recovery.
SHOW CREATE TABLE password_reset_tokens;
SHOW CREATE TABLE password_reset_limits;
SELECT table_name,index_name,non_unique,seq_in_index,column_name
FROM information_schema.statistics
WHERE table_schema=DATABASE() AND table_name IN ('users','password_reset_tokens','password_reset_limits')
ORDER BY table_name,index_name,seq_in_index;
